<?php
/**
 * Lists of granted roles.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Assignments\List_Query;
use IntraPress\Assignments\Status;
use IntraPress\Database\DB;
use IntraPress\Database\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the granted roles of all people, for the list and the REST API. It asks for no rights: whoever asks says which areas they may see.
 *
 * @since 0.1.0
 *
 * @phpstan-type Filters array{areas?: list<Scope>, user?: int, role?: string, departments?: list<int>, location?: int, status?: Status, search?: string}
 */
final class Grant_Query {

	/**
	 * Returns a page of grants and the number of all that match.
	 *
	 * @since 0.1.0
	 *
	 * @param array  $filters  Areas, of which one is enough, with what is below them; all if they are missing, those of committees included. Person; role;
	 *                         departments, of which one is enough, with their teams; location with its teams; status; and text in the name of the person.
	 * @param int    $page     Number of the page, from 1.
	 * @param int    $per_page Grants per page.
	 * @param string $by       `person` for their name, or `first_day`.
	 * @param bool   $is_up    Whether the first in the order come first.
	 * @return array{items: list<Grant>, total: int}|WP_Error
	 *
	 * @phpstan-param Filters $filters
	 */
	public static function find( array $filters, int $page, int $per_page, string $by = 'person', bool $is_up = true ): array|WP_Error {
		$source = self::from( $filters );
		$found  = $source instanceof WP_Error ? $source : List_Query::page( $source, $page, $per_page, $by, $is_up );
		if ( $found instanceof WP_Error ) {
			return $found;
		}

		return null === $found ? Grants::unreadable() : array(
			'items' => array_map( array( Grant::class, 'from_row' ), $found['rows'] ),
			'total' => $found['total'],
		);
	}

	/**
	 * Returns how many grants that match have each status.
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
		$source = self::from( $filters );
		if ( $source instanceof WP_Error ) {
			return $source;
		}

		return List_Query::count_by_status( $source ) ?? Grants::unreadable();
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
		$wpdb  = DB::wpdb();
		$parts = array( '1 = 1' );
		if ( isset( $filters['areas'] ) ) {
			$reach = Reach::of( $filters['areas'] );
			if ( $reach instanceof WP_Error ) {
				return $reach;
			}
			$parts[] = Reach::of_grants( $reach );
		}
		if ( isset( $filters['user'] ) ) {
			$parts[] = $wpdb->prepare( 'item.user_id = %d', $filters['user'] );
		}
		if ( isset( $filters['role'] ) ) {
			$parts[] = $wpdb->prepare( 'item.role = %s', $filters['role'] );
		}
		if ( isset( $filters['departments'] ) ) {
			$parts[] = $wpdb->prepare( 'item.scope IN ( %s, %s ) AND ', Scope_Type::Department->value, Scope_Type::Team->value ) . List_Query::is_one_of( 'scope_id', $filters['departments'] );
		}
		if ( isset( $filters['location'] ) ) {
			$parts[] = $wpdb->prepare( 'item.scope IN ( %s, %s ) AND item.location_id = %d', Scope_Type::Location->value, Scope_Type::Team->value, $filters['location'] );
		}
		if ( isset( $filters['status'] ) ) {
			$parts[] = List_Query::holds( $filters['status'] );
		}
		if ( '' !== ( $filters['search'] ?? '' ) ) {
			$parts[] = List_Query::name_contains( $filters['search'] );
		}

		return $wpdb->prepare( '%i AS item LEFT JOIN %i AS person ON person.ID = item.user_id WHERE ', Schema::table( 'grants' ), $wpdb->users ) . implode( ' AND ', $parts );
	}
}
