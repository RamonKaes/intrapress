<?php
/**
 * Lock for changes of the organization.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Database;

use IntraPress\Options;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Lets one request at a time change assignments, move departments or contents, or delete a location, department or position.
 *
 * What such a change checks, such as that a person has one main location or that a department still exists, has to hold
 * until it is written, and the database cannot hold it by a key. There is one lock per site for all of them, so
 * that two requests never wait for each other. A change takes milliseconds, and reading needs no lock.
 *
 * It is a row of the options, as `WP_Upgrader::create_lock()` makes it: that works with every storage engine
 * and in a cluster, where `GET_LOCK()` and transactions do not. Unlike there, a request waits for its turn, the lock of a
 * request that died passes on to exactly one other, and the row stays when the lock is free. Many requests that add
 * and delete the same row at once are a deadlock for InnoDB; requests that only change it are not.
 *
 * @since 0.1.0
 */
final class Lock {

	/**
	 * Seconds after which the request that holds the lock counts as dead.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const LIFETIME = MINUTE_IN_SECONDS;

	/**
	 * Seconds a request waits.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const PATIENCE = 5;

	/**
	 * Errors of the database after which a request gives up. A cluster refuses one of two changes of a row, which
	 * is no reason to do so at once.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const ERRORS = 5;

	/**
	 * Value of the row while nobody has the lock.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const FREE = '0';

	/**
	 * Locks this request holds, by the name of the options table, which is another one for each site.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, array{value: string, until: int, depth: int}>
	 */
	private static array $held = array();

	/**
	 * Waits for the lock and takes it. A request that has it already takes it once more.
	 *
	 * @since 0.1.0
	 *
	 * @return bool False if others kept it too long, or the database does not answer.
	 */
	public static function take(): bool {
		$wpdb  = DB::wpdb();
		$table = $wpdb->options;
		if ( isset( self::$held[ $table ] ) && self::$held[ $table ]['until'] > time() ) {
			++self::$held[ $table ]['depth'];

			return true;
		}

		$end    = microtime( true ) + self::PATIENCE;
		$errors = 0;
		do {
			$until = time() + self::LIFETIME;
			$value = $until . ' ' . bin2hex( random_bytes( 8 ) );
			// The last error is shown or logged as WordPress does it.
			$suppress = $wpdb->suppress_errors( $errors < self::ERRORS - 1 || $wpdb->suppress_errors );
			$taken    = self::try_to_take( $table, $value );
			$wpdb->suppress_errors( $suppress );
			if ( null === $taken && ++$errors >= self::ERRORS ) {
				return false;
			}
			if ( true === $taken ) {
				self::$held[ $table ] = array(
					'value' => $value,
					'until' => $until,
					'depth' => 1,
				);
				// WordPress can stop between the check and the change, for example because of a name that exists.
				add_action( 'shutdown', array( self::class, 'release_all' ) );

				return true;
			}
			usleep( 20000 );
		} while ( microtime( true ) < $end );

		return false;
	}

	/**
	 * Says that somebody else has the lock.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	public static function refusal(): WP_Error {
		return new WP_Error( 'intrapress_organization_locked', __( 'Somebody else is changing the organization right now, so nothing was changed. Please try again.', 'intrapress' ), array( 'status' => 503 ) );
	}

	/**
	 * Tries to take the lock once.
	 *
	 * @since 0.1.0
	 *
	 * @param string $table Table of the options.
	 * @param string $value Value that only this request knows.
	 * @return bool|null Null if the database does not answer.
	 */
	private static function try_to_take( string $table, string $value ): ?bool {
		$wpdb = DB::wpdb();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Two requests have to see the same, so no cache may be asked.
		$holder = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $table, Options::ORGANIZATION_LOCK ) );
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		if ( null === $holder ) {
			// The first time on this site. If others do the same, one of them adds the row.
			$wpdb->query( (string) $wpdb->prepare( "INSERT IGNORE INTO %i ( option_name, option_value, autoload ) VALUES ( %s, %s, 'off' )", $table, Options::ORGANIZATION_LOCK, self::FREE ) );
			$holder = self::FREE;
		}
		if ( (int) $holder > time() ) {
			return false;
		}

		// Only one of those who find a free or a dead lock still finds its value when it writes its own.
		$changed = $wpdb->query( (string) $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $table, $value, Options::ORGANIZATION_LOCK, $holder ) );

		return false === $changed ? null : 1 === $changed;
		// phpcs:enable
	}

	/**
	 * Gives the lock back, once for each time it was taken.
	 *
	 * @since 0.1.0
	 */
	public static function release(): void {
		$table = DB::wpdb()->options;
		if ( isset( self::$held[ $table ] ) && 0 === --self::$held[ $table ]['depth'] ) {
			self::free( $table );
		}
	}

	/**
	 * Gives back every lock at the end of the request.
	 *
	 * @since 0.1.0
	 */
	public static function release_all(): void {
		array_map( array( self::class, 'free' ), array_keys( self::$held ) );
	}

	/**
	 * Frees the lock, if it is still that of this request.
	 *
	 * @since 0.1.0
	 *
	 * @param string $table Table of the options.
	 */
	private static function free( string $table ): void {
		$value = self::$held[ $table ]['value'];
		unset( self::$held[ $table ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		DB::wpdb()->update(
			$table,
			array( 'option_value' => self::FREE ),
			array(
				'option_name'  => Options::ORGANIZATION_LOCK,
				'option_value' => $value,
			)
		);
	}
}
