<?php
/**
 * Reading the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Database\DB;
use IntraPress\Database\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads entries. It does not ask who reads: the REST API and the screen do, with
 * `Capabilities::READ_AUDIT_LOG`.
 *
 * Entries are ordered by time, and those of the same second by ID. Each filter for a person, an
 * object or an action has a key of the table that ends with time and ID, so the database finds a page
 * in the key without sorting.
 *
 * @since 0.1.0
 *
 * @phpstan-type Filters array{actor_id?: int, user_id?: int, people?: int[], action?: string, object_type?: string, object_id?: int, from?: string, until?: string}
 */
final class Query {

	/**
	 * Returns a page of entries and the number of all that match.
	 *
	 * @since 0.1.0
	 *
	 * @param array $filters {
	 *    Conditions, all optional; an entry has to meet all of them.
	 *
	 *     @type int    $actor_id    User who made the change, 0 for none.
	 *     @type int    $user_id     User the change is about, 0 for none.
	 *     @type int[]  $people      Users of whom one made the change or is the one it is about.
	 *     @type string $action      Action.
	 *     @type string $object_type Kind of object.
	 *     @type int    $object_id   ID of the object.
	 *     @type string $from        First moment, `Y-m-d H:i:s` in UTC.
	 *     @type string $until       Moment after the last one.
	 * }
	 * @param int   $page     Page, from 1.
	 * @param int   $per_page Entries per page.
	 * @param bool  $newest_first Order.
	 * @return array{entries: Entry[], total: int}|WP_Error Error if the database does not answer: that must
	 *                                                      not look as if there were no entries.
	 *
	 * @phpstan-param Filters $filters
	 */
	public static function find( array $filters, int $page, int $per_page, bool $newest_first = true ): array|WP_Error {
		$found = array(
			'entries' => array(),
			'total'   => 0,
		);
		if ( ! Log::exists() || array() === ( $filters['people'] ?? null ) ) {
			return $found;
		}

		$wpdb   = DB::wpdb();
		$table  = Schema::table( 'audit_log' );
		$order  = $newest_first ? 'DESC' : 'ASC';
		$source = self::from( $filters );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A table of the plugin; from() is prepared, and the order is one of two words.
		$total = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $source );
		if ( null === $total ) {
			return self::unreadable();
		}
		$found['total'] = (int) $total;
		// Compared before it becomes part of a statement: the number of a page can be larger than any the database knows.
		$offset = ( $page - 1 ) * $per_page;
		if ( $offset >= $found['total'] ) {
			return $found;
		}

		// The page is found in the key alone, and only its rows are read. A distant page is no slower than the count.
		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT entry.* FROM %i AS entry INNER JOIN ( SELECT id FROM ', $table )
			. $source
			. $wpdb->prepare( " ORDER BY created_at $order, id $order LIMIT %d OFFSET %d ) AS page ON page.id = entry.id ORDER BY entry.created_at $order, entry.id $order", $per_page, $offset ),
			ARRAY_A
		);
		// phpcs:enable
		if ( ! is_array( $rows ) || '' !== $wpdb->last_error ) {
			return self::unreadable();
		}

		$found['entries'] = array_map( array( Entry::class, 'from_row' ), $rows );

		return $found;
	}

	/**
	 * Returns an entry.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID.
	 * @return Entry|WP_Error|null Null if there is none, or none any more; an error if the database does not answer.
	 */
	public static function get( int $id ): Entry|WP_Error|null {
		if ( ! Log::exists() ) {
			return null;
		}

		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin.
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d AND created_at >= %s', Schema::table( 'audit_log' ), $id, gmdate( 'Y-m-d H:i:s', Retention::cutoff() ) ), ARRAY_A );

		if ( '' !== $wpdb->last_error ) {
			return self::unreadable();
		}

		return is_array( $row ) ? Entry::from_row( $row ) : null;
	}

	/**
	 * Returns the error for a database that does not answer.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	private static function unreadable(): WP_Error {
		return new WP_Error( 'intrapress_audit_log_unreadable', __( 'The audit log could not be read. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) );
	}

	/**
	 * Writes the entries that match as SQL, to follow `FROM`.
	 *
	 * Those made by people and those about them are looked up one after the other, each in its own
	 * key. With `OR` the database reads the rows instead, which took thirty times as long with a million
	 * entries.
	 *
	 * @since 0.1.0
	 *
	 * @param array $filters Conditions, see find().
	 * @return string
	 *
	 * @phpstan-param Filters $filters
	 */
	private static function from( array $filters ): string {
		$wpdb  = DB::wpdb();
		$table = Schema::table( 'audit_log' );
		$where = self::where( $filters );
		if ( ! isset( $filters['people'] ) ) {
			return $wpdb->prepare( '%i WHERE ', $table ) . $where;
		}

		$ids   = implode( ',', array_map( 'intval', $filters['people'] ) );
		$parts = array();
		foreach ( array( 'actor_id', 'user_id' ) as $column ) {
			$parts[] = $wpdb->prepare( 'SELECT id, created_at FROM %i WHERE ', $table ) . $where . $wpdb->prepare( ' AND %i IN ', $column ) . "( $ids )";
		}

		// UNION leaves an entry out that both have found.
		return '( ' . implode( ' UNION ', $parts ) . ' ) AS matches';
	}

	/**
	 * Writes the conditions but `people` as SQL.
	 *
	 * @since 0.1.0
	 *
	 * @param array $filters Conditions, see find().
	 * @return string
	 *
	 * @phpstan-param Filters $filters
	 */
	private static function where( array $filters ): string {
		$wpdb = DB::wpdb();
		// Entries whose time is over are not shown, even if they have not been deleted yet.
		$from  = max( $filters['from'] ?? '', gmdate( 'Y-m-d H:i:s', Retention::cutoff() ) );
		$parts = array( $wpdb->prepare( 'created_at >= %s', $from ) );
		if ( isset( $filters['until'] ) ) {
			$parts[] = $wpdb->prepare( 'created_at < %s', $filters['until'] );
		}
		foreach ( array( 'actor_id', 'user_id', 'object_id' ) as $column ) {
			if ( isset( $filters[ $column ] ) ) {
				$parts[] = $wpdb->prepare( '%i = %d', $column, $filters[ $column ] );
			}
		}
		foreach ( array( 'action', 'object_type' ) as $column ) {
			if ( isset( $filters[ $column ] ) ) {
				$parts[] = $wpdb->prepare( '%i = %s', $column, $filters[ $column ] );
			}
		}

		return implode( ' AND ', $parts );
	}
}
