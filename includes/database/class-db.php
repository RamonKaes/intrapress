<?php
/**
 * Database object.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Gives the database object of WordPress its type, which a global variable does not have.
 *
 * @since 0.1.0
 */
final class DB {

	/**
	 * Returns the database object of WordPress.
	 *
	 * @since 0.1.0
	 *
	 * @return \wpdb
	 */
	public static function wpdb(): \wpdb {
		/**
		 * Set up by WordPress before it loads a plugin.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		return $wpdb;
	}

	/**
	 * Runs a query and returns its rows.
	 *
	 * `wpdb::get_results()` returns an empty list without an error if the connection was lost and could not be made again. Only
	 * `wpdb::query()` says that there was no answer.
	 *
	 * @since 0.1.0
	 *
	 * @param string $sql Prepared statement.
	 * @return list<array<mixed>>|null Null if the database did not answer.
	 */
	public static function rows( string $sql ): ?array {
		$wpdb = self::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared -- Prepared and cached by the caller.
		return false === $wpdb->query( $sql ) ? null : array_values( array_map( 'get_object_vars', $wpdb->last_result ?? array() ) );
	}

	/**
	 * Returns IDs for the brackets of `IN ( … )`.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs. None lets nothing through.
	 * @return string SQL.
	 */
	public static function numbers( array $ids ): string {
		return implode( ', ', array_map( 'intval', array( -1, ...$ids ) ) );
	}
}
