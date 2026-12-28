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
		$wpdb   = DB::wpdb();
		$source = self::from( $filters );
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A table of the plugin; from() is prepared, and the order is made of fixed words.
		$total = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $source );
		if ( null === $total ) {
			return Assignments::unreadable();
		}
		$found = array(
			'items' => array(),
			'total' => (int) $total,
		);
		// Compared before it becomes part of a statement: the number of a page can be larger than any the database knows.
		$offset = ( $page - 1 ) * $per_page;
		if ( $offset >= $found['total'] ) {
			return $found;
		}

		$way   = $is_up ? 'ASC' : 'DESC';
		$order = 'person' === $by ? "person.display_name $way, item.user_id $way, item.starts_at, item.id" : "item.starts_at $way, item.id $way";
		$rows  = $wpdb->get_results( 'SELECT item.* FROM ' . $source . $wpdb->prepare( " ORDER BY $order LIMIT %d OFFSET %d", $per_page, $offset ), ARRAY_A );
		// phpcs:enable
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return Assignments::unreadable();
		}
		$found['items'] = array_values( array_map( array( Assignment::class, 'from_row' ), array_filter( $rows, 'is_array' ) ) );

		return $found;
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
		$parts = array();
		foreach ( Status::cases() as $status ) {
			$parts[] = 'COALESCE( SUM( ' . self::holds( $status ) . " ), 0 ) AS {$status->value}_items";
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A table of the plugin; both parts are prepared.
		$row = DB::wpdb()->get_row( 'SELECT ' . implode( ', ', $parts ) . ' FROM ' . self::from( $filters ), ARRAY_A );
		if ( ! is_array( $row ) ) {
			return Assignments::unreadable();
		}
		$counts = array();
		foreach ( Status::cases() as $status ) {
			$number                   = $row[ "{$status->value}_items" ] ?? 0;
			$counts[ $status->value ] = is_numeric( $number ) ? (int) $number : 0;
		}

		return $counts;
	}

	/**
	 * Returns the condition for a status.
	 *
	 * @since 0.1.0
	 *
	 * @param Status $status Status.
	 * @return string Prepared SQL.
	 */
	private static function holds( Status $status ): string {
		$wpdb = DB::wpdb();
		$now  = gmdate( 'Y-m-d H:i:s' );

		return (string) match ( $status ) {
			Status::Current => $wpdb->prepare( '( item.starts_at <= %s AND ( item.ends_at IS NULL OR item.ends_at > %s ) )', $now, $now ),
			Status::Future  => $wpdb->prepare( '( item.starts_at > %s )', $now ),
			Status::Ended   => $wpdb->prepare( '( item.starts_at <= %s AND item.ends_at IS NOT NULL AND item.ends_at <= %s )', $now, $now ),
		};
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
			$parts[] = 'item.department_id IN ( ' . implode( ',', array_map( 'intval', array( -1, ...$filters['departments'] ) ) ) . ' )';
		}
		if ( isset( $filters['status'] ) ) {
			$parts[] = self::holds( $filters['status'] );
		}
		if ( '' !== ( $filters['search'] ?? '' ) ) {
			$like     = '%' . $wpdb->esc_like( $filters['search'] ) . '%';
			$searched = array( $wpdb->prepare( 'person.display_name LIKE %s', $like ) );
			// As in the list of users, but only for those who may see it.
			foreach ( current_user_can( 'list_users' ) ? array( 'user_login', 'user_email' ) : array() as $column ) {
				$searched[] = $wpdb->prepare( 'person.%i LIKE %s', $column, $like );
			}
			$parts[] = '( ' . implode( ' OR ', $searched ) . ' )';
		}

		return $wpdb->prepare( '%i AS item LEFT JOIN %i AS person ON person.ID = item.user_id WHERE ', Schema::table( 'assignments' ), $wpdb->users ) . implode( ' AND ', $parts );
	}
}
