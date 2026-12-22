<?php
/**
 * Writes rows and SQL for the measurement.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Measure;

/**
 * Helpers of the ways to store the test data.
 */
final class Rows {

	/**
	 * Slug of a term with its taxonomy, to its ID.
	 *
	 * @var array<string, int>
	 */
	private static array $terms = array();

	/**
	 * Inserts many rows with few statements.
	 *
	 * @param string                                $table   Table.
	 * @param string                                $columns Columns.
	 * @param iterable<array<int, int|string|null>> $rows    Rows.
	 */
	public static function insert( string $table, string $columns, iterable $rows ): void {
		$values = array();
		foreach ( $rows as $row ) {
			$values[] = '(' . implode( ',', array_map( static fn ( $value ): string => null === $value ? 'NULL' : ( is_int( $value ) ? (string) $value : "'" . esc_sql( $value ) . "'" ), $row ) ) . ')';
			if ( 1000 === count( $values ) ) {
				self::write( $table, $columns, $values );
				$values = array();
			}
		}
		if ( array() !== $values ) {
			self::write( $table, $columns, $values );
		}
	}

	/**
	 * Sends one statement.
	 *
	 * @param string   $table   Table.
	 * @param string   $columns Columns.
	 * @param string[] $values  Rows as SQL.
	 */
	private static function write( string $table, string $columns, array $values ): void {
		global $wpdb;
		if ( false === $wpdb->query( "INSERT INTO $table ($columns) VALUES " . implode( ',', $values ) ) ) {
			exit( 1 );
		}
	}

	/**
	 * Gives objects their terms and creates the terms that are missing.
	 *
	 * @param string                            $taxonomy Taxonomy.
	 * @param array<string, array{int, string}> $pairs    Object and slug, each pair once.
	 */
	public static function relate( string $taxonomy, array $pairs ): void {
		global $wpdb;
		$terms     = array();
		$relations = array();
		foreach ( $pairs as list( $item, $slug ) ) {
			if ( ! isset( self::$terms[ "$taxonomy $slug" ] ) ) {
				self::$terms[ "$taxonomy $slug" ] = count( self::$terms ) + 1;
				$terms[]                          = array( self::$terms[ "$taxonomy $slug" ], $slug, $slug );
			}
			$relations[] = array( $item, self::$terms[ "$taxonomy $slug" ] );
		}
		self::insert( $wpdb->terms, 'term_id,name,slug', $terms );
		self::insert( $wpdb->term_taxonomy, 'term_taxonomy_id,term_id,taxonomy,description', array_map( static fn ( array $term ): array => array( $term[0], $term[0], $taxonomy, '' ), $terms ) );
		self::insert( $wpdb->term_relationships, 'object_id,term_taxonomy_id', $relations );
	}

	/**
	 * Makes a list for SQL.
	 *
	 * @param array<int, int|string> $values Values without special signs, at least one.
	 * @return string
	 */
	public static function in( array $values ): string {
		return "IN ('" . implode( "','", $values ) . "')";
	}
}
