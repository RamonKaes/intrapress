<?php
/**
 * Counts queries for the tests of volume.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

/**
 * Compares the statements of two runs, so that a query per row is seen and named.
 */
final class Query_Count {

	/**
	 * Statements of the current run.
	 *
	 * @var string[]
	 */
	private static array $log = array();

	/**
	 * Remembers a query.
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public static function remember( string $query ): string {
		self::$log[] = $query;

		return $query;
	}

	/**
	 * Runs something with an empty object cache and counts its statements, without their values.
	 *
	 * @param callable(): mixed $run What to run.
	 * @return array<string, int> Statement to its number.
	 */
	public static function of( callable $run ): array {
		wp_cache_flush();
		self::$log = array();
		add_filter( 'query', array( self::class, 'remember' ) );
		ob_start();
		$run();
		ob_end_clean();
		remove_filter( 'query', array( self::class, 'remember' ) );

		return array_count_values( (array) preg_replace( array( "/'[^']*'/", '/\b\d+\b/', '/\s+/', '/(\?,\s*)+\?/' ), array( '?', '?', ' ', '?' ), self::$log ) );
	}

	/**
	 * Returns the statements that ran more often the second time.
	 *
	 * @param array<string, int> $few  Statements with few rows.
	 * @param array<string, int> $many Statements with many rows.
	 * @return string[]
	 */
	public static function grown( array $few, array $many ): array {
		$grown = array();
		foreach ( $many as $statement => $count ) {
			$before = $few[ $statement ] ?? 0;
			if ( $count > $before ) {
				$grown[] = "$before to $count: $statement";
			}
		}

		return $grown;
	}
}
