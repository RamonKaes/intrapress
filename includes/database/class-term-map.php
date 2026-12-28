<?php
/**
 * Terms that decide about rights.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what the core of the permissions has to know about all terms of a taxonomy, with one query and a cache.
 *
 * The cache works as that of WordPress for lists of terms: every change of a term or of one of its fields sets a new stamp. A stamp of our own lets
 * a change that holds the lock read again what it has read before.
 *
 * @since 0.1.0
 */
final class Term_Map {

	/**
	 * Group of the object cache.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const GROUP = 'intrapress_terms';

	/**
	 * Returns one value for each term.
	 *
	 * @since 0.1.0
	 *
	 * @param string                                                                           $taxonomy Taxonomy.
	 * @param string                                                                           $meta_key Key of the field that is needed.
	 * @param callable(array<int, array{parent: int, value: ?string}>): array<int, int|string> $make     Makes the values from the ID of the parent and the field of each term. Null stands for a field
	 *                                                                                                   that is not there.
	 * @return array<int, int|string>|null By the ID of the term. Null if the database did not answer.
	 */
	public static function of( string $taxonomy, string $meta_key, callable $make ): ?array {
		// Both stamps are taken before the tables are read, see `Person_Table::prime()`.
		$key   = $taxonomy . ':' . wp_cache_get_last_changed( 'terms' ) . ':' . wp_cache_get_last_changed( self::GROUP );
		$known = wp_cache_get( $key, self::GROUP );
		if ( is_array( $known ) ) {
			$values = array();
			foreach ( $known as $id => $value ) {
				if ( is_int( $id ) && ( is_int( $value ) || is_string( $value ) ) ) {
					$values[ $id ] = $value;
				}
			}

			return $values;
		}

		$wpdb = DB::wpdb();
		// The oldest row of a field counts, as in `get_metadata()`.
		$rows = DB::rows( (string) $wpdb->prepare( 'SELECT term.term_id, term.parent, field.meta_value AS value FROM %i AS term LEFT JOIN %i AS field ON field.term_id = term.term_id AND field.meta_key = %s WHERE term.taxonomy = %s ORDER BY term.term_id, field.meta_id', $wpdb->term_taxonomy, $wpdb->termmeta, $meta_key, $taxonomy ) );
		if ( null === $rows ) {
			return null;
		}
		$terms = array();
		foreach ( $rows as $row ) {
			$id             = is_numeric( $row['term_id'] ?? null ) ? (int) $row['term_id'] : 0;
			$terms[ $id ] ??= array(
				'parent' => is_numeric( $row['parent'] ?? null ) ? (int) $row['parent'] : 0,
				'value'  => is_string( $row['value'] ?? null ) ? $row['value'] : null,
			);
		}
		$values = $make( $terms );
		wp_cache_set( $key, $values, self::GROUP, DAY_IN_SECONDS );

		return $values;
	}

	/**
	 * Makes everybody read the terms again.
	 *
	 * @since 0.1.0
	 */
	public static function forget(): void {
		wp_cache_set_last_changed( self::GROUP );
	}
}
