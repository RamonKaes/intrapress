<?php
/**
 * Lists of assignments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use IntraPress\Database\DB;
use IntraPress\Database\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Finds assignments of all people, for the list and the REST API.
 *
 * @since 0.1.0
 *
 * @phpstan-type Filters array{user?: int, departments?: list<int>, location?: int, position?: int, status?: Status, search?: string}
 */
final class Query {

	/**
	 * Returns a page of assignments and the number of all that match.
	 *
	 * @since 0.1.0
	 *
	 * @param array  $filters  Person; departments, of which one is enough, 0 for the main locations; location, 0 for all;
	 *                         position, 0 for none; status; and text in the name of the person.
	 * @param int    $page     Number of the page, from 1.
	 * @param int    $per_page Assignments per page.
	 * @param string $by       `person` for their name, or `first_day`.
	 * @param bool   $is_up    Whether the first in the order come first.
	 * @return array{items: list<Assignment>, total: int}|WP_Error
	 *
	 * @phpstan-param Filters $filters
	 */
	public static function find( array $filters, int $page, int $per_page, string $by = 'person', bool $is_up = true ): array|WP_Error {
		$found = List_Query::page( self::from( $filters ), $page, $per_page, $by, $is_up );

		return null === $found ? Assignments::unreadable() : array(
			'items' => array_map( array( Assignment::class, 'from_row' ), $found['rows'] ),
			'total' => $found['total'],
		);
	}

	/**
	 * Returns how many assignments that match have each status.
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

		return List_Query::count_by_status( self::from( $filters ) ) ?? Assignments::unreadable();
	}

	/**
	 * Returns the tables and the conditions.
	 *
	 * @since 0.1.0
	 *
	 * @param array $filters Filters, see `find()`.
	 * @return string Prepared SQL.
	 *
	 * @phpstan-param Filters $filters
	 */
	private static function from( array $filters ): string {
		$wpdb  = DB::wpdb();
		$parts = array( '1 = 1' );
		foreach ( array(
			'user'     => 'user_id',
			'location' => 'location_id',
			'position' => 'position_id',
		) as $name => $column ) {
			if ( isset( $filters[ $name ] ) ) {
				$parts[] = $wpdb->prepare( 'item.%i = %d', $column, $filters[ $name ] );
			}
		}
		if ( isset( $filters['departments'] ) ) {
			$parts[] = List_Query::is_one_of( 'department_id', $filters['departments'] );
		}
		if ( isset( $filters['status'] ) ) {
			$parts[] = List_Query::holds( $filters['status'] );
		}
		if ( '' !== ( $filters['search'] ?? '' ) ) {
			$parts[] = List_Query::name_contains( $filters['search'] );
		}

		return $wpdb->prepare( '%i AS item LEFT JOIN %i AS person ON person.ID = item.user_id WHERE ', Schema::table( 'assignments' ), $wpdb->users ) . implode( ' AND ', $parts );
	}
}
