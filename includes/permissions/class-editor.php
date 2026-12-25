<?php
/**
 * Changes of granted roles.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Audit\Grant_Changes;
use IntraPress\Database\DB;
use IntraPress\Database\Lock;
use IntraPress\Database\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The only way to change who has which role.
 *
 * Like the editor of the assignments it reads again while it has the lock, checks, writes, makes the cache forget and records the change. It
 * asks for no rights; whoever calls it has to.
 *
 * @since 0.1.0
 */
final class Editor {

	/**
	 * Gives a person a role in an area. Whoever is logged in is noted as the one who granted it.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id   ID of the person.
	 * @param string $role      Key of the role.
	 * @param Scope  $scope     Area.
	 * @param string $first_day First day.
	 * @param string $last_day  Last day, which still counts, or an empty text for open.
	 * @return Grant|WP_Error
	 */
	public static function add( int $user_id, string $role, Scope $scope, string $first_day, string $last_day = '' ): Grant|WP_Error {
		$error = Rules::check_days( $first_day, $last_day );

		return $error ?? self::locked(
			static function () use ( $user_id, $role, $scope, $first_day, $last_day ): Grant|WP_Error {
				$grant  = Grant::make( $user_id, $role, $scope, $first_day, $last_day, get_current_user_id() );
				$others = Grants::read( $user_id );
				if ( $others instanceof WP_Error ) {
					return $others;
				}
				$error = Rules::check( $grant ) ?? Rules::check_others( $grant, $others );
				if ( null !== $error ) {
					return $error;
				}
				$wpdb = DB::wpdb();
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin.
				if ( 1 !== $wpdb->insert( Schema::table( 'grants' ), $grant->to_row() ) ) {
					return self::not_written();
				}
				$grant = $grant->with_id( $wpdb->insert_id );
				Grant_Changes::added( $grant );

				return $grant;
			}
		);
	}

	/**
	 * Changes the days of a grant, for example to end it. Another role or area is another grant.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $id        ID.
	 * @param string $first_day First day.
	 * @param string $last_day  Last day, which still counts, or an empty text for open.
	 * @return Grant|WP_Error
	 */
	public static function change( int $id, string $first_day, string $last_day ): Grant|WP_Error {
		$error = Rules::check_days( $first_day, $last_day );

		return $error ?? self::locked(
			static function () use ( $id, $first_day, $last_day ): Grant|WP_Error {
				$before = self::find( $id );
				if ( $before instanceof WP_Error ) {
					return $before;
				}
				if ( null === $before->scope ) {
					return Rules::refuse( 'scope', __( 'This version of IntraPress does not know the area of this role.', 'intrapress' ) );
				}
				$others = Grants::read( $before->user_id );
				if ( $others instanceof WP_Error ) {
					return $others;
				}
				$after = $before->with_days( $first_day, $last_day );
				$error = Rules::check_others( $after, array_values( array_filter( $others, static fn ( Grant $other ): bool => $other->id !== $id ) ) )
					?? ( $after->is_lasting_administrator() ? null : self::keep_administrator( $before ) );
				if ( null !== $error ) {
					return $error;
				}
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin.
				if ( false === DB::wpdb()->update( Schema::table( 'grants' ), $after->to_row(), array( 'id' => $id ) ) ) {
					return self::not_written();
				}
				Grant_Changes::changed( $before, $after );

				return $after;
			}
		);
	}

	/**
	 * Takes a role back at once.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID.
	 * @return Grant|WP_Error The deleted grant.
	 */
	public static function delete( int $id ): Grant|WP_Error {
		return self::locked(
			static function () use ( $id ): Grant|WP_Error {
				$grant = self::find( $id );
				if ( $grant instanceof WP_Error ) {
					return $grant;
				}

				return self::keep_administrator( $grant ) ?? self::remove( $grant ) ?? $grant;
			}
		);
	}

	/**
	 * Deletes all grants of a person whose account is gone. Nobody inherits them, and nobody can be kept as administrator without an account.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return WP_Error|null Null if there are none any more.
	 */
	public static function delete_all_of( int $user_id ): ?WP_Error {
		$result = self::locked(
			static function () use ( $user_id ): ?WP_Error {
				$all = Grants::read( $user_id );
				if ( $all instanceof WP_Error ) {
					return $all;
				}
				foreach ( $all as $grant ) {
					$error = self::remove( $grant );
					if ( null !== $error ) {
						return $error;
					}
				}

				return null;
			}
		);

		return $result instanceof WP_Error ? $result : null;
	}

	/**
	 * Runs a change while no other one can.
	 *
	 * @since 0.1.0
	 *
	 * @template T
	 *
	 * @param callable(): T $change Change.
	 * @return T|WP_Error
	 */
	private static function locked( callable $change ): mixed {
		if ( ! Lock::take() ) {
			return Lock::refusal();
		}
		try {
			return $change();
		} finally {
			// Before the lock is free, so that the next one does not leave an old cache behind.
			Grants::forget();
			Lock::release();
		}
	}

	/**
	 * Finds a grant.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID.
	 * @return Grant|WP_Error
	 */
	private static function find( int $id ): Grant|WP_Error {
		return Grants::get( $id ) ?? new WP_Error( 'intrapress_grant_missing', __( 'This role was withdrawn in the meantime.', 'intrapress' ), array( 'status' => 404 ) );
	}

	/**
	 * Refuses to take the role from the last administrator.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant Grant that is about to end.
	 * @return WP_Error|null
	 */
	private static function keep_administrator( Grant $grant ): ?WP_Error {
		return $grant->is_lasting_administrator() && false !== Administrators::is_last( $grant->user_id, true ) ? Rules::refuse( 'role', Administrators::refusal(), 409 ) : null;
	}

	/**
	 * Deletes a row and records it.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant Grant.
	 * @return WP_Error|null
	 */
	private static function remove( Grant $grant ): ?WP_Error {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin.
		if ( false === DB::wpdb()->delete( Schema::table( 'grants' ), array( 'id' => $grant->id ) ) ) {
			return self::not_written();
		}
		Grant_Changes::deleted( $grant );

		return null;
	}

	/**
	 * Returns the error if a row could not be written.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	private static function not_written(): WP_Error {
		return new WP_Error( 'intrapress_grant_not_written', __( 'The role could not be stored. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) );
	}
}
