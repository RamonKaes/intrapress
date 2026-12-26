<?php
/**
 * Lists of the roles that come with positions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Assignments\List_Query;
use IntraPress\Assignments\Status;
use IntraPress\Database\DB;
use IntraPress\Database\Schema;
use IntraPress\Organization\Position_Role;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the assignments whose position comes with a role, for the list and the REST API.
 *
 * An assignment that is over is not among them: nobody decides about its role any more. The class asks for no rights, as `Grant_Query`. What
 * `Role_By_Position` says about one assignment stands here as a condition for the database, and a test holds that both agree.
 *
 * @since 0.1.0
 *
 * @phpstan-type Filters array{areas?: list<Scope>, user?: int, role?: string, departments?: list<int>, location?: int, status?: Role_Status, search?: string}
 */
final class Position_Role_Query {

	/**
	 * Returns a page of roles by position and the number of all that match.
	 *
	 * @since 0.1.0
	 *
	 * @param array  $filters  Filters, see `Grant_Query::find()`, with a `Role_Status`.
	 * @param int    $page     Number of the page, from 1.
	 * @param int    $per_page Roles per page.
	 * @param string $by       `person` for their name, or `first_day`.
	 * @param bool   $is_up    Whether the first in the order come first.
	 * @return array{items: list<Role_By_Position>, total: int}|WP_Error
	 *
	 * @phpstan-param Filters $filters
	 */
	public static function find( array $filters, int $page, int $per_page, string $by = 'person', bool $is_up = true ): array|WP_Error {
		$source = self::from( $filters );
		$found  = $source instanceof WP_Error ? $source : List_Query::page( $source, $page, $per_page, $by, $is_up );
		if ( $found instanceof WP_Error || null === $found ) {
			return $found ?? Assignments::unreadable();
		}
		$items = array();
		foreach ( $found['rows'] as $row ) {
			$role = Role_By_Position::of( Assignment::from_row( $row ) );
			if ( $role instanceof WP_Error ) {
				return $role;
			}
			if ( null !== $role ) {
				$items[] = $role;
			}
		}

		return array(
			'items' => $items,
			'total' => $found['total'],
		);
	}

	/**
	 * Returns how many roles that match have each status.
	 *
	 * @since 0.1.0
	 *
	 * @param array $filters Filters, see `find()`.
	 * @return array<string, int>|WP_Error Numbers by status.
	 *
	 * @phpstan-param Filters $filters
	 */
	public static function count_by_status( array $filters ): array|WP_Error {
		unset( $filters['status'] );
		$roles  = Position_Role::all();
		$source = self::from( $filters );
		if ( null === $roles || $source instanceof WP_Error ) {
			return $source instanceof WP_Error ? $source : Role_By_Position::unreadable();
		}
		$conditions = array();
		foreach ( Role_Status::cases() as $status ) {
			$conditions[ $status->value ] = self::has_status( $status, $roles );
		}

		return List_Query::count( $source, $conditions ) ?? Assignments::unreadable();
	}

	/**
	 * Returns how many roles wait for somebody: those they may confirm, see `Access::may_give()`.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of whoever may decide.
	 * @return int|WP_Error
	 */
	public static function count_for( int $user_id ): int|WP_Error {
		$roles       = Position_Role::all();
		$permissions = Access::with_right( $user_id, Module::Grants, Right::Edit );
		if ( null === $roles || $permissions instanceof WP_Error ) {
			return $permissions instanceof WP_Error ? $permissions : Role_By_Position::unreadable();
		}
		$wpdb  = DB::wpdb();
		$parts = array();
		foreach ( $permissions as $permission ) {
			$own   = array_filter( $roles, static fn ( string $role ): bool => in_array( $role, $permission->role->grants, true ) );
			$reach = Reach::of( array( $permission->scope ) );
			if ( $reach instanceof WP_Error ) {
				return $reach;
			}
			// One permission has to be enough for role, area and time.
			$last_day = $permission->grant?->last_day;
			if ( array() !== $own ) {
				$parts[] = '( ' . Reach::of_positions( $reach, $own ) . ( null === $last_day ? '' : $wpdb->prepare( ' AND item.last_day IS NOT NULL AND item.last_day <= %s', $last_day ) ) . ' )';
			}
		}
		if ( array() === $parts ) {
			return 0;
		}
		$source = self::source() . Reach::any( $parts ) . $wpdb->prepare( ' AND item.user_id <> %d', $user_id );
		$counts = List_Query::count( $source, array( 'waiting' => self::has_status( Role_Status::Waiting, $roles ) ) );

		return $counts['waiting'] ?? Assignments::unreadable();
	}

	/**
	 * Returns the condition for a status, as `Role_By_Position::status()` works it out.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_Status        $status Status.
	 * @param array<int, string> $roles  ID of each position with a role to the key of the role.
	 * @return string Prepared SQL.
	 */
	private static function has_status( Role_Status $status, array $roles ): string {
		$parts = array();
		foreach ( array_unique( $roles ) as $key ) {
			$parts[] = '( ' . List_Query::is_one_of( 'position_id', array_keys( $roles, $key, true ) ) . DB::wpdb()->prepare( ' AND item.role = %s )', $key );
		}
		// Whoever decided did so about the role the position has now.
		$is_about = Reach::any( $parts );
		// `<=>` finds two open ends equal. A row that says more days than the assignment has was not written by the plugin and confirms nothing.
		$is_confirmed = "( $is_about AND item.role_first_day IS NOT NULL AND item.role_first_day = item.first_day AND item.role_last_day <=> item.last_day )";
		$is_declined  = "( $is_about AND item.role_declined = 1 )";

		return match ( $status ) {
			Role_Status::Confirmed => $is_confirmed,
			Role_Status::Declined  => "( $is_declined AND NOT $is_confirmed )",
			Role_Status::Waiting   => "( NOT $is_declined AND NOT $is_confirmed )",
		};
	}

	/**
	 * Returns the tables, and the condition that an assignment is not over.
	 *
	 * @since 0.1.0
	 *
	 * @return string Prepared SQL that ends with `AND`.
	 */
	private static function source(): string {
		$wpdb = DB::wpdb();

		return $wpdb->prepare( '%i AS item LEFT JOIN %i AS person ON person.ID = item.user_id WHERE NOT ', Schema::table( 'assignments' ), $wpdb->users ) . List_Query::holds( Status::Ended ) . ' AND ';
	}

	/**
	 * Returns the tables and the conditions.
	 *
	 * @since 0.1.0
	 *
	 * @param array $filters Filters, see `find()`.
	 * @return string|WP_Error Prepared SQL.
	 *
	 * @phpstan-param Filters $filters
	 */
	private static function from( array $filters ): string|WP_Error {
		$roles = Position_Role::all();
		$reach = Reach::of( $filters['areas'] ?? array( Scope::organization() ) );
		if ( null === $roles || $reach instanceof WP_Error ) {
			return $reach instanceof WP_Error ? $reach : Role_By_Position::unreadable();
		}
		$wpdb  = DB::wpdb();
		$asked = $filters['role'] ?? null;
		$parts = array( Reach::of_positions( $reach, null === $asked ? $roles : array_filter( $roles, static fn ( string $role ): bool => $role === $asked ) ) );
		if ( isset( $filters['user'] ) ) {
			$parts[] = $wpdb->prepare( 'item.user_id = %d', $filters['user'] );
		}
		if ( isset( $filters['departments'] ) ) {
			$parts[] = List_Query::is_one_of( 'department_id', $filters['departments'] );
		}
		if ( isset( $filters['location'] ) ) {
			$parts[] = $wpdb->prepare( 'item.location_id = %d', $filters['location'] );
		}
		if ( isset( $filters['status'] ) ) {
			$parts[] = self::has_status( $filters['status'], $roles );
		}
		if ( '' !== ( $filters['search'] ?? '' ) ) {
			$parts[] = List_Query::name_contains( $filters['search'] );
		}

		return self::source() . implode( ' AND ', $parts );
	}
}
