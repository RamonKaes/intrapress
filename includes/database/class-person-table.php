<?php
/**
 * Rows of people.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Reads a table of the plugin whose rows belong to people, with a cache for each person.
 *
 * The cache has all rows of a person, whatever the time is, so nothing has to be thrown away when one begins or ends. It works
 * as those of WordPress for lists: every change of the table sets a new stamp, and nobody asks for the old one any more.
 *
 * Null always means that the database did not answer. No rows are an empty list.
 *
 * @since 0.1.0
 */
final class Person_Table {

	/**
	 * Sets up the access to a table.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name without prefixes. The table has the columns `id`, `user_id` and `starts_at`.
	 */
	public function __construct( private readonly string $name ) {}

	/**
	 * Returns the group of the object cache.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private function group(): string {
		return 'intrapress_' . $this->name;
	}

	/**
	 * Returns all rows of a person, the oldest first.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return list<array<mixed>>|null
	 */
	public function of( int $user_id ): ?array {
		return $this->prime( array( $user_id ) ) ? $this->cached( $user_id ) ?? $this->rows( 'user_id', array( $user_id ) ) : null;
	}

	/**
	 * Loads the rows of many people with one query, for a list.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $user_ids IDs of the people.
	 * @return bool Whether they are loaded.
	 *
	 * @phpstan-param list<int> $user_ids
	 */
	public function prime( array $user_ids ): bool {
		$missing = array_values( array_filter( array_unique( $user_ids ), fn ( int $user_id ): bool => null === $this->cached( $user_id ) ) );
		if ( array() === $missing ) {
			return true;
		}

		// The stamp is taken before the table is read. If somebody changes a row in between, what was read
		// is stored under the old stamp, for which nobody asks any more.
		$stamp = wp_cache_get_last_changed( $this->group() );
		$found = $this->rows( 'user_id', $missing );
		if ( null === $found ) {
			return false;
		}

		$rows = array_fill_keys( $missing, array() );
		foreach ( $found as $row ) {
			$user_id            = is_numeric( $row['user_id'] ?? null ) ? (int) $row['user_id'] : 0;
			$rows[ $user_id ][] = $row;
		}
		foreach ( $rows as $user_id => $own ) {
			wp_cache_set( "$user_id:$stamp", $own, $this->group(), DAY_IN_SECONDS );
		}

		return true;
	}

	/**
	 * Returns the rows of a person from the cache.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return list<array<mixed>>|null Null if they are not there.
	 */
	private function cached( int $user_id ): ?array {
		$rows = wp_cache_get( $user_id . ':' . wp_cache_get_last_changed( $this->group() ), $this->group() );

		return is_array( $rows ) ? array_values( array_filter( $rows, 'is_array' ) ) : null;
	}

	/**
	 * Reads rows as they are in the database now, the oldest first.
	 *
	 * @since 0.1.0
	 *
	 * @param string $column Column, `id` or `user_id`.
	 * @param int[]  $ids    Values of the column.
	 * @return list<array<mixed>>|null
	 *
	 * @phpstan-param list<int> $ids
	 */
	public function rows( string $column, array $ids ): ?array {
		$wpdb = DB::wpdb();
		$ids  = array( 0, ...$ids );
		$in   = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- A table of the plugin, and one placeholder for each number.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE %i IN ( $in ) ORDER BY starts_at, id", Schema::table( $this->name ), $column, ...$ids ), ARRAY_A );

		return is_array( $rows ) && '' === $wpdb->last_error ? array_values( array_filter( $rows, 'is_array' ) ) : null;
	}

	/**
	 * Reads rows with certain values as they are in the database now, the oldest first.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, string> $values Values by column. A row needs all of them.
	 * @return list<array<mixed>>|null
	 */
	public function rows_with( array $values ): ?array {
		$wpdb  = DB::wpdb();
		$where = implode( ' AND ', array_fill( 0, count( $values ), '%i = %s' ) );
		$parts = array();
		foreach ( $values as $column => $value ) {
			array_push( $parts, $column, $value );
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- A table of the plugin, and two placeholders for each value.
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE $where ORDER BY starts_at, id", Schema::table( $this->name ), ...$parts ), ARRAY_A );

		return is_array( $rows ) && '' === $wpdb->last_error ? array_values( array_filter( $rows, 'is_array' ) ) : null;
	}

	/**
	 * Returns rows with certain values from the cache, or reads them.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, string> $values Values by column. A row needs all of them.
	 * @return list<array<mixed>>|null
	 */
	public function with( array $values ): ?array {
		$key   = md5( (string) wp_json_encode( $values ) ) . ':' . wp_cache_get_last_changed( $this->group() );
		$known = wp_cache_get( $key, $this->group() );
		if ( is_array( $known ) ) {
			return array_values( array_filter( $known, 'is_array' ) );
		}
		$rows = $this->rows_with( $values );
		if ( null !== $rows ) {
			wp_cache_set( $key, $rows, $this->group(), DAY_IN_SECONDS );
		}

		return $rows;
	}

	/**
	 * Makes everybody read the table again. Has to follow every change of it.
	 *
	 * @since 0.1.0
	 */
	public function forget(): void {
		wp_cache_set_last_changed( $this->group() );
	}
}
