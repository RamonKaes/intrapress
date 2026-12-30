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
	 * Which index the database takes for a table. That has to stand right behind the table.
	 *
	 * @since 0.1.0
	 */
	private const HINTS = '/^\s*(?:(?:USE|FORCE|IGNORE)\s+(?:INDEX|KEY)\b[^()]*\([^()]*\)\s*)+/i';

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

	/**
	 * Adds a condition to a query that others change as well. It holds whatever they write.
	 *
	 * In `WHERE` a condition holds only as long as nobody adds an `OR` without brackets, and it needs a place before a `GROUP BY` somebody attached there.
	 * As a join with a table of one row it stands beside all of `WHERE`, so the database counts without what it leaves out, too.
	 * It comes right after the table it is about: after a comma in the join of somebody else the database would not know that table any more.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $join      Joins of the query so far; another plugin may have made something else of them.
	 * @param string $condition Prepared SQL.
	 * @param string $after     What comes before the condition: that part of the joins that names the table. Empty if the query names it before its joins.
	 * @return string
	 */
	public static function limit( mixed $join, string $condition, string $after = '' ): string {
		$join = is_string( $join ) ? $join : '';
		$ours = ' ' . self::join( $join, $condition ) . ' ';
		if ( '' === $after && 1 === preg_match( self::HINTS, $join, $found ) ) {
			$after = $found[0];
		}
		$place = strpos( $join, $after );

		return substr_replace( $join, $ours, false === $place ? strlen( $join ) : $place + strlen( $after ), 0 );
	}

	/**
	 * Returns the join with which `limit()` adds a condition to a query.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $join      Joins of the query so far.
	 * @param string $condition Prepared SQL.
	 * @return string
	 */
	public static function join( mixed $join, string $condition ): string {
		$name = 'intrapress_' . ( 1 + substr_count( is_string( $join ) ? $join : '', 'INNER JOIN ( SELECT 1 AS intrapress_' ) );

		return "INNER JOIN ( SELECT 1 AS $name ) AS $name ON ( $condition )";
	}
}
