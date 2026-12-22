<?php
/**
 * Deletion of old entries of the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Database\DB;
use IntraPress\Database\Schema;
use IntraPress\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Deletes entries of the audit log once their time is over.
 *
 * A daily event does it, as `wp_scheduled_delete` empties the trash. Entries past their time are not
 * shown any more either (see `Query`), so the period holds even if WP-Cron does not run.
 *
 * @since 0.1.0
 */
final class Retention {

	/**
	 * Hook of the event.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const CRON_HOOK = 'intrapress_delete_old_audit_log_entries';

	/**
	 * Days without a choice of the site: one year, so that a yearly review sees all of it.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const DEFAULT_DAYS = 365;

	/**
	 * Fewest days. Whoever shortens the period to get rid of an entry leaves an entry about that,
	 * which others can see for this long.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const MIN_DAYS = 30;

	/**
	 * Most days: ten years.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const MAX_DAYS = 3650;

	/**
	 * Entries that are deleted with one statement, so that none holds the table for long.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const BATCH = 1000;

	/**
	 * Seconds after which a run leaves the rest to the next one.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const TIME_LIMIT = 20;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::CRON_HOOK, array( self::class, 'run' ) );
	}

	/**
	 * Schedules the event of the current site if there is none.
	 *
	 * @since 0.1.0
	 */
	public static function schedule(): void {
		if ( ! wp_installing() && false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Removes the event of the current site.
	 *
	 * @since 0.1.0
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Returns how many days entries are kept.
	 *
	 * @since 0.1.0
	 *
	 * @return int
	 */
	public static function days(): int {
		return self::to_days( get_option( Options::AUDIT_LOG_RETENTION_DAYS ) );
	}

	/**
	 * Reads a stored number of days. Nothing that is stored by mistake may delete the log.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Stored value.
	 * @return int
	 */
	public static function to_days( mixed $value ): int {
		return self::is_valid( $value ) ? (int) $value : self::DEFAULT_DAYS;
	}

	/**
	 * Tells whether a value is a number of days the plugin accepts.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return bool
	 *
	 * @phpstan-assert-if-true int|numeric-string $value
	 */
	public static function is_valid( mixed $value ): bool {
		return false !== filter_var(
			$value,
			FILTER_VALIDATE_INT,
			array(
				'options' => array(
					'min_range' => self::MIN_DAYS,
					'max_range' => self::MAX_DAYS,
				),
			)
		);
	}

	/**
	 * Returns the moment before which entries are over.
	 *
	 * @since 0.1.0
	 *
	 * @return int Timestamp.
	 */
	public static function cutoff(): int {
		return time() - self::days() * DAY_IN_SECONDS;
	}

	/**
	 * Deletes the entries that are over. Runs every day; what a missed day left goes with the next one.
	 *
	 * @since 0.1.0
	 */
	public static function run(): void {
		if ( Log::exists() && ! self::delete_expired( self::BATCH, self::TIME_LIMIT ) ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK );
		}
	}

	/**
	 * Deletes entries that are over, the oldest first.
	 *
	 * @since 0.1.0
	 *
	 * @param int $batch   Entries per statement.
	 * @param int $seconds Seconds after which no further statement begins.
	 * @return bool Whether nothing is left to do; also after an error, which the next day tries again.
	 */
	public static function delete_expired( int $batch, int $seconds ): bool {
		$wpdb   = DB::wpdb();
		$end    = time() + $seconds;
		$cutoff = gmdate( 'Y-m-d H:i:s', self::cutoff() );
		do {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin.
			$deleted = $wpdb->query( (string) $wpdb->prepare( 'DELETE FROM %i WHERE created_at < %s ORDER BY created_at, id LIMIT %d', Schema::table( 'audit_log' ), $cutoff, $batch ) );
			if ( $deleted !== $batch ) {
				return true;
			}
		} while ( time() < $end );

		return false;
	}
}
