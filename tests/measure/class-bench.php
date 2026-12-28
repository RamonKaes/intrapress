<?php
/**
 * Place and clock of the measurements.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Measure;

use Closure;
use IntraPress\Database\Schema;
use WP_CLI;

/**
 * Creates tables to measure in, asks the variants and compares their answers.
 */
final class Bench {

	/**
	 * Prefix of the tables.
	 */
	private const PREFIX = 'intrapress_measure_';

	/**
	 * Results since the last report.
	 *
	 * @var array<int, array<string, int|string>>
	 */
	private array $table = array();

	/**
	 * Whether variants gave different answers.
	 *
	 * @var bool
	 */
	private bool $failed = false;

	/**
	 * Names the environment.
	 */
	public function __construct() {
		global $wpdb;
		WP_CLI::log( 'Server: ' . $wpdb->get_var( 'SELECT VERSION()' ) . ', WordPress ' . get_bloginfo( 'version' ) . ', PHP ' . PHP_VERSION . ', buffer pool ' . size_format( $wpdb->get_var( 'SELECT @@innodb_buffer_pool_size' ) ) );
	}

	/**
	 * Creates the tables of WordPress and those of the plugin with a prefix of their own, and drops
	 * them at the end.
	 *
	 * @return string Prefix.
	 */
	public static function open(): string {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$before = $wpdb->base_prefix;
		$drop   = static function () use ( $wpdb ): void {
			foreach ( self::tables() as $table ) {
				$wpdb->query( "DROP TABLE $table" );
			}
		};
		$drop();
		$wpdb->set_prefix( self::PREFIX );
		wp_cache_flush();
		register_shutdown_function(
			static function () use ( $drop, $wpdb, $before ): void {
				$drop();
				$wpdb->set_prefix( $before );
				wp_cache_flush();
			}
		);

		foreach ( array_filter( explode( ';', wp_get_db_schema( 'blog' ) . wp_get_db_schema( 'global' ) ), 'trim' ) as $statement ) {
			$wpdb->query( $statement );
		}
		foreach ( Schema::definitions( self::PREFIX, $wpdb->get_charset_collate() ) as $statement ) {
			$wpdb->query( $statement );
		}

		return self::PREFIX;
	}

	/**
	 * Gives the database fresh statistics.
	 */
	public static function analyze(): void {
		global $wpdb;
		$wpdb->query( 'ANALYZE TABLE ' . implode( ',', self::tables() ) );
	}

	/**
	 * Asks each variant the same question for 100 rounds and checks the answers.
	 *
	 * @param string                               $question  Question.
	 * @param array<string, Closure( int ): mixed> $variants  Variants, which get the round.
	 * @param array<int, mixed>                    $reference Right answers of the first rounds.
	 */
	public function compare( string $question, array $variants, array $reference ): void {
		global $wpdb;
		$times   = array();
		$read    = array();
		$answers = array();
		// Each variant has the database to itself for ten rounds that warm up and 50 that count, as
		// a site would have only one of them, and later once more in the opposite order. A variant
		// that still takes more than 100 ms after three rounds is asked 10 times instead of 50.
		foreach ( array( array_keys( $variants ), array_reverse( array_keys( $variants ) ) ) as $half => $order ) {
			foreach ( $order as $name ) {
				$rounds = 50;
				for ( $step = -10; $step < $rounds; $step++ ) {
					$round = $half * 50 + $step;
					$index = $step < 0 ? $half * 50 - $step : $round;
					wp_cache_flush();
					wp_load_alloptions();
					$wpdb->query( 'FLUSH STATUS' );
					$start  = hrtime( true );
					$answer = $variants[ $name ]( $index );
					$time   = ( hrtime( true ) - $start ) / 1e6;
					$rows   = array_sum( array_column( $wpdb->get_results( "SHOW SESSION STATUS WHERE Variable_name LIKE 'Handler_read%'", ARRAY_A ), 'Value' ) );
					if ( -8 === $step && $time > 100 ) {
						$step   = -1;
						$rounds = 10;
					} elseif ( $step >= 0 ) {
						$times[ $name ][]           = $time;
						$read[ $name ][]            = $rows;
						$answers[ $round ][ $name ] = $answer;
					}
				}
			}
		}

		foreach ( $answers as $round => $given ) {
			$expected = $reference[ $round ] ?? reset( $given );
			foreach ( $given as $name => $answer ) {
				if ( $answer !== $expected ) {
					$this->failed = true;
					WP_CLI::warning( "$question, round $round: $name gives another answer." );
				}
			}
		}
		foreach ( array_keys( $variants ) as $name ) {
			$this->add( $question, $name, $times[ $name ], $read[ $name ] );
		}
	}

	/**
	 * Notes the times of a variant.
	 *
	 * @param string  $question Question.
	 * @param string  $name     Variant.
	 * @param float[] $times    Milliseconds.
	 * @param int[]   $read     Rows read, if they were counted.
	 */
	public function add( string $question, string $name, array $times, array $read = array() ): void {
		sort( $times );
		sort( $read );
		$half          = (int) ceil( count( $times ) * 0.5 ) - 1;
		$most          = (int) ceil( count( $times ) * 0.95 ) - 1;
		$this->table[] = array(
			'question' => $question,
			'variant'  => $name,
			'p50 ms'   => number_format( $times[ $half ], 1 ),
			'p95 ms'   => number_format( $times[ $most ], 1 ),
			'max ms'   => number_format( end( $times ), 1 ),
			'rows p50' => $read[ $half ] ?? '',
			'rows p95' => $read[ $most ] ?? '',
		);
	}

	/**
	 * Prints the results since the last report.
	 *
	 * @param string $title Title.
	 */
	public function report( string $title ): void {
		WP_CLI::log( "\n$title" );
		WP_CLI\Utils\format_items( 'table', $this->table, array_keys( $this->table[0] ) );
		$this->table = array();
	}

	/**
	 * Ends the measurement, with an error if the answers were not the same.
	 */
	public function finish(): void {
		if ( $this->failed ) {
			WP_CLI::error( 'The variants do not agree.' );
		}
		WP_CLI::success( 'All variants gave the same answers, and those of the reference.' );
	}

	/**
	 * Returns the tables with the prefix.
	 *
	 * @return string[]
	 */
	private static function tables(): array {
		global $wpdb;

		return $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( self::PREFIX ) . '%' ) );
	}
}
