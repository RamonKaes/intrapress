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
use IntraPress\Permissions\Reach;
use IntraPress\Permissions\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the assignments in some areas, for the list and the REST API.
 *
 * It asks for no rights. Whoever asks has to say which areas somebody may see, `Access::areas()` for whoever is logged in, and nothing outside of them has a
 * part in any answer: neither in a page nor in a number.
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
	 * @param Scope[] $areas    Areas, of which one is enough, with what is below them. The whole organization is all; none is nothing.
	 * @param array   $filters  Person; departments, of which one is enough, 0 for the main locations; location, 0 for all;
	 *                          position, 0 for none; status; and text in the name of the person.
	 * @param int     $page     Number of the page, from 1.
	 * @param int     $per_page Assignments per page.
	 * @param string  $by       `person` for their name, or `first_day`.
	 * @param bool    $is_up    Whether the first in the order come first.
	 * @return array{items: list<Assignment>, total: int}|WP_Error
	 *
	 * @phpstan-param list<Scope> $areas
	 * @phpstan-param Filters     $filters
	 */
	public static function find( array $areas, array $filters, int $page, int $per_page, string $by = 'person', bool $is_up = true ): array|WP_Error {
		$source = self::from( $areas, $filters );
		$found  = $source instanceof WP_Error ? $source : List_Query::page( $source, $page, $per_page, $by, $is_up );
		if ( $found instanceof WP_Error ) {
			return $found;
		}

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
	 * @param Scope[] $areas   Areas, see `find()`.
	 * @param array   $filters Filters, see `find()`.
	 * @return array<string, int>|WP_Error Numbers by status.
	 *
	 * @phpstan-param list<Scope> $areas
	 * @phpstan-param Filters     $filters
	 */
	public static function count_by_status( array $areas, array $filters ): array|WP_Error {
		unset( $filters['status'] );
		$source = self::from( $areas, $filters );
		if ( $source instanceof WP_Error ) {
			return $source;
		}

		return List_Query::count_by_status( $source ) ?? Assignments::unreadable();
	}

	/**
	 * Returns the tables and the conditions.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $areas   Areas, see `find()`.
	 * @param array   $filters Filters, see `find()`.
	 * @return string|WP_Error Prepared SQL. An error if the tree of the departments could not be read.
	 *
	 * @phpstan-param list<Scope> $areas
	 * @phpstan-param Filters     $filters
	 */
	private static function from( array $areas, array $filters ): string|WP_Error {
		$reach = Reach::of( $areas );
		if ( $reach instanceof WP_Error ) {
			return $reach;
		}
		$wpdb  = DB::wpdb();
		$parts = array( Reach::of_assignments( $reach ) );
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
