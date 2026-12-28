<?php
/**
 * Terms that decide about rights and audiences.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Reads what the permissions and the audiences have to know about all terms of a taxonomy, with one query and a cache.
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
		$wpdb = DB::wpdb();

		return self::cached(
			"$taxonomy:$meta_key",
			// The oldest row of a field counts, as in `get_metadata()`.
			(string) $wpdb->prepare( 'SELECT term.term_id, term.parent, field.meta_value AS value FROM %i AS term LEFT JOIN %i AS field ON field.term_id = term.term_id AND field.meta_key = %s WHERE term.taxonomy = %s ORDER BY term.term_id, field.meta_id', $wpdb->term_taxonomy, $wpdb->termmeta, $meta_key, $taxonomy ),
			static function ( array $rows ) use ( $make ): array {
				$terms = array();
				foreach ( $rows as $row ) {
					$id             = is_numeric( $row['term_id'] ?? null ) ? (int) $row['term_id'] : 0;
					$terms[ $id ] ??= array(
						'parent' => is_numeric( $row['parent'] ?? null ) ? (int) $row['parent'] : 0,
						'value'  => is_string( $row['value'] ?? null ) ? $row['value'] : null,
					);
				}

				return $make( $terms );
			}
		);
	}

	/**
	 * Returns the parent of each term.
	 *
	 * @since 0.1.0
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array<int, int|string>|null By the ID of the term, 0 for none. Null if the database did not answer.
	 */
	public static function parents( string $taxonomy ): ?array {
		return self::cached( "$taxonomy:parents", (string) DB::wpdb()->prepare( 'SELECT term_id AS id, parent AS value FROM %i WHERE taxonomy = %s', DB::wpdb()->term_taxonomy, $taxonomy ), self::join( ... ) );
	}

	/**
	 * Returns the objects of each term, such as the locations of each region.
	 *
	 * @since 0.1.0
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return array<int, int|string>|null IDs by the ID of the term, joined by commas. Null if the database did not answer.
	 */
	public static function objects( string $taxonomy ): ?array {
		$wpdb = DB::wpdb();

		return self::cached( "$taxonomy:objects", (string) $wpdb->prepare( 'SELECT term.term_id AS id, relation.object_id AS value FROM %i AS term INNER JOIN %i AS relation ON relation.term_taxonomy_id = term.term_taxonomy_id WHERE term.taxonomy = %s ORDER BY relation.object_id', $wpdb->term_taxonomy, $wpdb->term_relationships, $taxonomy ), self::join( ... ) );
	}

	/**
	 * Joins the numbers of each term by commas.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, array<mixed>> $rows Rows with `id` and `value`.
	 * @return array<int, string>
	 */
	private static function join( array $rows ): array {
		$values = array();
		foreach ( $rows as $row ) {
			if ( is_numeric( $row['id'] ?? null ) && is_numeric( $row['value'] ?? null ) ) {
				$values[ (int) $row['id'] ][] = (int) $row['value'];
			}
		}

		return array_map( static fn ( array $numbers ): string => implode( ',', $numbers ), $values );
	}

	/**
	 * Returns all terms below one.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, int|string> $parents Parent of each term, 0 for none.
	 * @param int                    $term_id ID of the term.
	 * @return list<int> IDs, the nearest first.
	 */
	public static function below( array $parents, int $term_id ): array {
		$children = array();
		foreach ( $parents as $id => $parent ) {
			$children[ (int) $parent ][] = $id;
		}
		$below = array();
		$next  = array( $term_id );
		while ( array() !== $next ) {
			$id = array_shift( $next );
			foreach ( $children[ $id ] ?? array() as $child ) {
				// WordPress prevents circles, but somebody could make one in the database.
				if ( $child !== $term_id && ! in_array( $child, $below, true ) ) {
					$below[] = $child;
					$next[]  = $child;
				}
			}
		}

		return $below;
	}

	/**
	 * Returns all terms above one.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, int|string> $parents Parent of each term, 0 for none.
	 * @param int                    $term_id ID of the term.
	 * @return list<int> IDs, the nearest first.
	 */
	public static function above( array $parents, int $term_id ): array {
		$above = array();
		$id    = (int) ( $parents[ $term_id ] ?? 0 );
		while ( 0 !== $id && $id !== $term_id && ! in_array( $id, $above, true ) ) {
			$above[] = $id;
			$id      = (int) ( $parents[ $id ] ?? 0 );
		}

		return $above;
	}

	/**
	 * Returns values from the cache, or reads them.
	 *
	 * @since 0.1.0
	 *
	 * @param string                                               $name Name of the values.
	 * @param string                                               $sql  Prepared statement.
	 * @param callable(list<array<mixed>>): array<int, int|string> $make Makes the values from the rows.
	 * @return array<int, int|string>|null Null if the database did not answer.
	 */
	private static function cached( string $name, string $sql, callable $make ): ?array {
		// The stamps are taken before the tables are read, see `Person_Table::prime()`.
		$key   = "$name:" . self::stamp();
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
		$rows = DB::rows( $sql );
		if ( null === $rows ) {
			return null;
		}
		$values = $make( $rows );
		wp_cache_set( $key, $values, self::GROUP, DAY_IN_SECONDS );

		return $values;
	}

	/**
	 * Returns a text that is another one after every change of a term, of its fields or of the objects it has.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function stamp(): string {
		return wp_cache_get_last_changed( 'terms' ) . ':' . wp_cache_get_last_changed( self::GROUP );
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
