<?php
/**
 * What the lists of assignments and granted roles have in common.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use IntraPress\Database\DB;

defined( 'ABSPATH' ) || exit;

/**
 * Reads pages and numbers for lists of assignments and granted roles, and has the conditions both use.
 *
 * What it takes and returns as SQL is prepared. The rows are called `item` there, and the account of the person `person`.
 *
 * @since 0.1.0
 */
final class List_Query {

	/**
	 * Returns the condition for a status.
	 *
	 * @since 0.1.0
	 *
	 * @param Status $status Status.
	 * @return string Prepared SQL.
	 */
	public static function holds( Status $status ): string {
		$wpdb = DB::wpdb();
		$now  = gmdate( 'Y-m-d H:i:s' );

		return (string) match ( $status ) {
			Status::Current => $wpdb->prepare( '( item.starts_at <= %s AND ( item.ends_at IS NULL OR item.ends_at > %s ) )', $now, $now ),
			Status::Future  => $wpdb->prepare( '( item.starts_at > %s )', $now ),
			Status::Ended   => $wpdb->prepare( '( item.starts_at <= %s AND item.ends_at IS NOT NULL AND item.ends_at <= %s )', $now, $now ),
		};
	}

	/**
	 * Returns the condition for text in the name of the person. Whoever may see the list of users also finds people by username and email address, as there.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text Text, not empty.
	 * @return string Prepared SQL.
	 */
	public static function name_contains( string $text ): string {
		$wpdb     = DB::wpdb();
		$like     = '%' . $wpdb->esc_like( $text ) . '%';
		$searched = array( $wpdb->prepare( 'person.display_name LIKE %s', $like ) );
		foreach ( current_user_can( 'list_users' ) ? array( 'user_login', 'user_email' ) : array() as $column ) {
			$searched[] = $wpdb->prepare( 'person.%i LIKE %s', $column, $like );
		}

		return '( ' . implode( ' OR ', $searched ) . ' )';
	}

	/**
	 * Returns the condition that a column has one of some IDs.
	 *
	 * @since 0.1.0
	 *
	 * @param string $column Name of the column.
	 * @param int[]  $ids    IDs. None lets nothing through.
	 * @return string Prepared SQL.
	 */
	public static function is_one_of( string $column, array $ids ): string {
		return DB::wpdb()->prepare( 'item.%i IN ', $column ) . '( ' . implode( ',', array_map( 'intval', array( -1, ...$ids ) ) ) . ' )';
	}

	/**
	 * Reads a page of a list and the number of all that match.
	 *
	 * @since 0.1.0
	 *
	 * @param string $source   Tables and conditions, prepared.
	 * @param int    $page     Number of the page, from 1.
	 * @param int    $per_page Rows per page.
	 * @param string $by       `person` for their name, or `first_day`.
	 * @param bool   $is_up    Whether the first in the order come first.
	 * @return array{rows: list<array<string>>, total: int}|null Null if the database did not answer.
	 */
	public static function page( string $source, int $page, int $per_page, string $by, bool $is_up ): ?array {
		$wpdb = DB::wpdb();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A table of the plugin; the source is prepared, and the order is made of fixed words.
		$total = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $source );
		if ( null === $total ) {
			return null;
		}
		$found = array(
			'rows'  => array(),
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
			return null;
		}
		foreach ( $rows as $row ) {
			$found['rows'][] = array_filter( (array) $row, 'is_string' );
		}

		return $found;
	}

	/**
	 * Counts how many rows meet each condition, with one query.
	 *
	 * @since 0.1.0
	 *
	 * @param string                $source     Tables and conditions, prepared.
	 * @param array<string, string> $conditions Further conditions by name, prepared. The names are fixed words.
	 * @return array<string, int>|null Numbers by name. Null if the database did not answer.
	 */
	public static function count( string $source, array $conditions ): ?array {
		$parts = array();
		foreach ( $conditions as $name => $condition ) {
			$parts[] = "COALESCE( SUM( $condition ), 0 ) AS {$name}_items";
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A table of the plugin; all parts are prepared.
		$row = DB::wpdb()->get_row( 'SELECT ' . implode( ', ', $parts ) . ' FROM ' . $source, ARRAY_A );
		if ( ! is_array( $row ) ) {
			return null;
		}
		$counts = array();
		foreach ( array_keys( $conditions ) as $name ) {
			$number          = $row[ "{$name}_items" ] ?? 0;
			$counts[ $name ] = is_numeric( $number ) ? (int) $number : 0;
		}

		return $counts;
	}

	/**
	 * Counts how many rows hold now, later and no longer.
	 *
	 * @since 0.1.0
	 *
	 * @param string $source Tables and conditions, prepared.
	 * @return array<string, int>|null Numbers by status. Null if the database did not answer.
	 */
	public static function count_by_status( string $source ): ?array {
		$conditions = array();
		foreach ( Status::cases() as $status ) {
			$conditions[ $status->value ] = self::holds( $status );
		}

		return self::count( $source, $conditions );
	}
}
