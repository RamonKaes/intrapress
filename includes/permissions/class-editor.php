<?php
/**
 * Changes of granted roles.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Assignments\Days;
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
 * decides about no rights, but asks whoever calls it: `$may` gets a grant with `Right::Edit` for what is given and with `Right::Delete` for what
 * is taken away. `Capabilities::may_grant()` is that question for whoever is logged in.
 *
 * @since 0.1.0
 */
final class Editor {

	/**
	 * Gives a person a role in an area. Whoever is logged in is noted as the one who granted it.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                 $user_id   ID of the person.
	 * @param string                              $role      Key of the role.
	 * @param Scope                               $scope     Area.
	 * @param string                              $first_day First day.
	 * @param string                              $last_day  Last day, which still counts, or an empty text for open.
	 * @param (callable(Grant, Right): bool)|null $may       Whether whoever wants it has the right, or null for a change by the system.
	 * @return Grant|WP_Error
	 */
	public static function add( int $user_id, string $role, Scope $scope, string $first_day, string $last_day = '', ?callable $may = null ): Grant|WP_Error {
		$error = Rules::check_days( $first_day, $last_day );

		return $error ?? self::locked(
			static function () use ( $user_id, $role, $scope, $first_day, $last_day, $may ): Grant|WP_Error {
				$grant = Grant::make( $user_id, $role, $scope, $first_day, $last_day, get_current_user_id() );
				// Before anything else, so that a refusal does not tell what exists.
				if ( null !== $may && ! $may( $grant, Right::Edit ) ) {
					return self::forbidden( $grant, Right::Edit );
				}
				$others = Grants::read( $user_id );
				if ( $others instanceof WP_Error ) {
					return $others;
				}
				$error = Rules::check( $grant ) ?? Rules::check_others( $grant, $others );
				if ( null !== $error ) {
					return $error;
				}

				return self::insert( $grant, false );
			}
		);
	}

	/**
	 * Writes a new grant and records it.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant    Grant.
	 * @param bool  $is_taken Whether somebody took the role of the administrator, instead of getting a role.
	 * @return Grant|WP_Error
	 */
	private static function insert( Grant $grant, bool $is_taken ): Grant|WP_Error {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin.
		if ( 1 !== $wpdb->insert( Schema::table( 'grants' ), $grant->to_row() ) ) {
			return self::not_written();
		}
		$grant = $grant->with_id( $wpdb->insert_id );
		if ( $is_taken ) {
			Grant_Changes::taken( $grant );
		} else {
			Grant_Changes::added( $grant );
		}

		return $grant;
	}

	/**
	 * Makes somebody administrator of the intranet without a last day, by the system.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id   ID of the person.
	 * @param string $first_day First day.
	 * @return Grant|WP_Error
	 */
	public static function appoint( int $user_id, string $first_day ): Grant|WP_Error {
		return self::locked( static fn (): Grant|WP_Error => self::make_administrator( $user_id, $first_day, false ) );
	}

	/**
	 * Lets whoever is logged in take the role of the administrator of the intranet, from today and without a last day.
	 *
	 * This is no grant: nobody may give themselves a role. It asks for a right in WordPress instead, see `Capabilities::BECOME_ADMINISTRATOR`, and
	 * the audit log has an action of its own for it.
	 *
	 * @since 0.1.0
	 *
	 * @param callable(): bool $may Whether they have that right.
	 * @return Grant|WP_Error
	 */
	public static function take( callable $may ): Grant|WP_Error {
		return self::locked(
			static fn (): Grant|WP_Error => $may()
				? self::make_administrator( get_current_user_id(), Days::today( Days::zone( 0 ) ), true )
				: new WP_Error( 'intrapress_grant_forbidden', __( 'Sorry, only somebody who manages this site in WordPress can take the role of the intranet administrator.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) )
		);
	}

	/**
	 * Gives the role of the administrator. If somebody has it for a time only, that goes, since nobody has the same role twice on one day.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id   ID of the person.
	 * @param string $first_day First day.
	 * @param bool   $is_taken  Whether they took it themselves.
	 * @return Grant|WP_Error
	 */
	private static function make_administrator( int $user_id, string $first_day, bool $is_taken ): Grant|WP_Error {
		$grants = Grants::read( $user_id );
		if ( $grants instanceof WP_Error ) {
			return $grants;
		}
		$limited = array();
		foreach ( $grants as $grant ) {
			if ( $grant->is_lasting_administrator() ) {
				return new WP_Error( 'intrapress_is_administrator', __( 'You are intranet administrator already.', 'intrapress' ), array( 'status' => 409 ) );
			}
			if ( Roles::ADMINISTRATOR === $grant->role && ( null === $grant->ends_at || $grant->ends_at > gmdate( 'Y-m-d H:i:s' ) ) ) {
				$limited[] = $grant->id;
			}
		}
		$new   = Grant::make( $user_id, Roles::ADMINISTRATOR, Scope::organization(), $first_day, '', get_current_user_id() );
		$error = Rules::check( $new );
		foreach ( null === $error ? $limited : array() as $id ) {
			$deleted = self::delete( $id );
			$error   = $deleted instanceof WP_Error ? $deleted : $error;
		}

		return $error ?? self::insert( $new, $is_taken );
	}

	/**
	 * Changes the days of a grant, for example to end it. Another role or area is another grant.
	 *
	 * Fewer days need the right to take the role away. More days are given, so they need the right to give it as well.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                 $id        ID.
	 * @param string                              $first_day First day.
	 * @param string                              $last_day  Last day, which still counts, or an empty text for open.
	 * @param string                              $state     What `Grant::state()` said when somebody began to edit, or an empty text for any.
	 * @param (callable(Grant, Right): bool)|null $may       Whether whoever wants it has the right, or null for a change by the system.
	 * @return Grant|WP_Error
	 */
	public static function change( int $id, string $first_day, string $last_day, string $state = '', ?callable $may = null ): Grant|WP_Error {
		$error = Rules::check_days( $first_day, $last_day );

		return $error ?? self::locked(
			static function () use ( $id, $first_day, $last_day, $state, $may ): Grant|WP_Error {
				$before = self::find( $id, $state, $may );
				if ( $before instanceof WP_Error ) {
					return $before;
				}
				if ( null === $before->scope ) {
					return Rules::refuse( 'scope', __( 'This version of IntraPress does not know the area of this role.', 'intrapress' ) );
				}
				$after = $before->with_days( $first_day, $last_day );
				if ( null !== $may && ! $after->is_within( $before ) && ! $may( $after, Right::Edit ) ) {
					return self::forbidden( $after, Right::Edit );
				}
				$others = Grants::read( $before->user_id );
				if ( $others instanceof WP_Error ) {
					return $others;
				}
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
	 * @param int                                 $id    ID.
	 * @param string                              $state What `Grant::state()` said when somebody began, or an empty text for any.
	 * @param (callable(Grant, Right): bool)|null $may   Whether whoever wants it has the right, or null for a change by the system.
	 * @return Grant|WP_Error The deleted grant.
	 */
	public static function delete( int $id, string $state = '', ?callable $may = null ): Grant|WP_Error {
		return self::locked(
			static function () use ( $id, $state, $may ): Grant|WP_Error {
				$grant = self::find( $id, $state, $may );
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
		// A role that was withdrawn while this request waited must not count, and WordPress keeps what it has read before.
		Access::forget();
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
	 * @param int                                 $id    ID.
	 * @param string                              $state State it has to have, or an empty text for any.
	 * @param (callable(Grant, Right): bool)|null $may   Whether somebody may take it away.
	 * @return Grant|WP_Error
	 */
	private static function find( int $id, string $state, ?callable $may ): Grant|WP_Error {
		$grant = Grants::get( $id ) ?? new WP_Error( 'intrapress_grant_missing', __( 'This role was withdrawn in the meantime.', 'intrapress' ), array( 'status' => 404 ) );
		if ( $grant instanceof WP_Error ) {
			return $grant;
		}
		// Before its state, which would tell somebody without the right that it was changed.
		if ( null !== $may && ! $may( $grant, Right::Delete ) ) {
			return self::forbidden( $grant, Right::Delete );
		}

		return '' === $state || $grant->state() === $state ? $grant : new WP_Error( 'intrapress_grant_changed', __( 'Somebody has changed this role in the meantime, so nothing was changed.', 'intrapress' ), array( 'status' => 409 ) );
	}

	/**
	 * Returns the refusal for somebody without the right.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant Grant that was not given or taken away.
	 * @param Right $right Right that is missing: `Right::Edit` to give it, `Right::Delete` to take it away.
	 * @return WP_Error
	 */
	public static function forbidden( Grant $grant, Right $right ): WP_Error {
		$reason = Right::Edit === $right && get_current_user_id() === $grant->user_id
			? __( 'Sorry, nobody can give themselves a role or more days for one.', 'intrapress' )
			: __( 'Sorry, you are not allowed to do that with this role in this area for this time.', 'intrapress' );

		return new WP_Error( 'intrapress_grant_forbidden', $reason, array( 'status' => rest_authorization_required_code() ) );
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
