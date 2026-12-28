<?php
/**
 * Measures the audit log in the table of the plugin against posts with post metas.
 *
 * Call: `npm run measure:audit-log -- 100000 1000000`
 *
 * The numbers are the entries to measure with, 100000 if there are none. Posts are measured up to
 * 100,000 only. Method and results stand in docs/data-model.md. It works in tables with a prefix of
 * its own in the database of the development site, which it creates and drops; the site itself is not
 * touched.
 *
 * @package IntraPress
 */

use IntraPress\Audit\Action;
use IntraPress\Audit\Log;
use IntraPress\Audit\Query;
use IntraPress\Audit\Retention;
use IntraPress\Database\Schema;
use IntraPress\Options;
use IntraPress\Tests\Measure\Bench;
use IntraPress\Tests\Measure\Rows;

require_once __DIR__ . '/class-bench.php';
require_once __DIR__ . '/class-rows.php';

( static function ( array $sizes ): void {
	global $wpdb;
	// The reference holds all entries in memory.
	add_filter( 'admin_memory_limit', static fn (): string => '1G' );
	wp_raise_memory_limit();

	Bench::open();
	update_option( Options::DB_VERSION, Schema::VERSION );
	register_post_type( 'measure_entry' );
	$bench = new Bench();
	$table = Schema::table( 'audit_log' );
	$now   = time();
	$date  = static fn ( int $time ): string => gmdate( 'Y-m-d H:i:s', $time );

	foreach ( $sizes as $size ) {
		$with_posts = $size <= 100000;
		$wpdb->query( "TRUNCATE $table" );

		// 5,000 people, of whom ten make most of the changes. The entries fill 360 days, three at a time
		// in the same second. One in ten is about a setting, which has no person.
		mt_srand( 7 );
		$actors  = new SplFixedArray( $size + 1 );
		$people  = new SplFixedArray( $size + 1 );
		$actions = new SplFixedArray( $size + 1 );
		$names   = array( 'user_role_added', 'user_role_removed', 'setting_changed' );
		$time    = static fn ( int $id ): int => $now - (int) ( ( $size - intdiv( $id, 3 ) * 3 ) * 360 * DAY_IN_SECONDS / $size ) - HOUR_IN_SECONDS;
		$rows    = array();
		$posts   = array();
		$meta    = array();
		for ( $id = 1; $id <= $size; $id++ ) {
			$actors[ $id ]  = mt_rand( 1, 100 ) <= 80 ? mt_rand( 1, 10 ) : mt_rand( 1, 5000 );
			$actions[ $id ] = max( 0, mt_rand( 0, 9 ) - 7 );
			$people[ $id ]  = 2 === $actions[ $id ] ? 0 : mt_rand( 1, 5000 );

			$created = $date( $time( $id ) );
			$object  = 2 === $actions[ $id ] ? 'setting' : 'user';
			$rows[]  = array( $id, $created, $actors[ $id ], 'web', $names[ $actions[ $id ] ], $object, $people[ $id ], $people[ $id ], '{"role":"author"}', '{"role":"editor"}' );
			if ( $with_posts ) {
				$posts[] = array( $id, $actors[ $id ], $created, $created, '', '', 'publish', "entry-$id", 'measure_entry', $created, $created, '', '', '', '' );
				array_push( $meta, array( $id, '_actor', $actors[ $id ] ), array( $id, '_user', $people[ $id ] ), array( $id, '_action', $names[ $actions[ $id ] ] ), array( $id, '_object', "$object {$people[ $id ]}" ), array( $id, '_old', '{"role":"author"}' ), array( $id, '_new', '{"role":"editor"}' ) );
			}
			if ( 10000 === count( $rows ) || $id === $size ) {
				Rows::insert( $table, 'id,created_at,actor_id,origin,action,object_type,object_id,user_id,old_values,new_values', $rows );
				Rows::insert( $wpdb->posts, 'ID,post_author,post_date,post_date_gmt,post_content,post_title,post_status,post_name,post_type,post_modified,post_modified_gmt,post_excerpt,to_ping,pinged,post_content_filtered', $posts );
				Rows::insert( $wpdb->postmeta, 'post_id,meta_key,meta_value', $meta );
				$rows  = array();
				$posts = array();
				$meta  = array();
			}
		}
		Bench::analyze();

		$bytes = $wpdb->get_results( "SELECT TABLE_NAME AS name, DATA_LENGTH + INDEX_LENGTH AS bytes FROM information_schema.TABLES WHERE TABLE_NAME IN ( '$table', '$wpdb->posts', '$wpdb->postmeta' )", OBJECT_K );

		// Whom and what each round asks for.
		$rounds = array();
		for ( $round = 0; $round <= 110; $round++ ) {
			$from     = $now - mt_rand( 10, 350 ) * DAY_IN_SECONDS;
			$rounds[] = array(
				'admin'  => mt_rand( 1, 10 ),
				'person' => mt_rand( 1, 5000 ),
				'people' => array_map( static fn (): int => mt_rand( 11, 5000 ), range( 1, 100 ) ),
				'from'   => $from,
				'until'  => $from + WEEK_IN_SECONDS,
			);
		}
		$meta_is = static fn ( string $key, $value, string $compare = '=' ): array => array(
			'key'     => $key,
			'value'   => $value,
			'compare' => $compare,
		);
		$last    = (int) ceil( $size / 20 );

		// For each question: the filters of the plugin, the arguments of WP_Query, what plain PHP checks, and the page.
		$questions = array(
			'all entries'              => array(
				static fn (): array => array(),
				static fn (): array => array(),
				static fn (): bool => true,
				1,
			),
			'all entries, last page'   => array(
				static fn (): array => array(),
				static fn (): array => array(),
				static fn (): bool => true,
				$last,
			),
			'one week'                 => array(
				static fn ( array $asked ): array => array(
					'from'  => $date( $asked['from'] ),
					'until' => $date( $asked['until'] ),
				),
				static fn ( array $asked ): array => array(
					'date_query' => array(
						'column'    => 'post_date',
						'after'     => $date( $asked['from'] ),
						'before'    => $date( $asked['until'] - 1 ),
						'inclusive' => true,
					),
				),
				static fn ( int $id, array $asked ): bool => $time( $id ) >= $asked['from'] && $time( $id ) < $asked['until'],
				1,
			),
			'made by an administrator' => array(
				static fn ( array $asked ): array => array( 'actor_id' => $asked['admin'] ),
				static fn ( array $asked ): array => array( 'author' => $asked['admin'] ),
				static fn ( int $id, array $asked ): bool => $actors[ $id ] === $asked['admin'],
				1,
			),
			'about a person'           => array(
				static fn ( array $asked ): array => array( 'user_id' => $asked['person'] ),
				static fn ( array $asked ): array => array( 'meta_query' => array( $meta_is( '_user', $asked['person'] ) ) ),
				static fn ( int $id, array $asked ): bool => $people[ $id ] === $asked['person'],
				1,
			),
			'by or about 100 people'   => array(
				static fn ( array $asked ): array => array( 'people' => $asked['people'] ),
				static fn ( array $asked ): array => array(
					'meta_query' => array(
						'relation' => 'OR',
						$meta_is( '_actor', $asked['people'], 'IN' ),
						$meta_is( '_user', $asked['people'], 'IN' ),
					),
				),
				static fn ( int $id, array $asked ): bool => in_array( $actors[ $id ], $asked['people'], true ) || in_array( $people[ $id ], $asked['people'], true ),
				1,
			),
			'one object'               => array(
				static fn ( array $asked ): array => array(
					'object_type' => 'user',
					'object_id'   => $asked['person'],
				),
				static fn ( array $asked ): array => array( 'meta_query' => array( $meta_is( '_object', 'user ' . $asked['person'] ) ) ),
				static fn ( int $id, array $asked ): bool => $people[ $id ] === $asked['person'],
				1,
			),
			'most frequent action'     => array(
				static fn (): array => array( 'action' => 'user_role_added' ),
				static fn (): array => array( 'meta_query' => array( $meta_is( '_action', 'user_role_added' ) ) ),
				static fn ( int $id ): bool => 0 === $actions[ $id ],
				1,
			),
		);

		foreach ( $questions as $question => list( $filters, $arguments, $matches, $page ) ) {
			$reference = array();
			// With a million entries three rounds are enough to see that the answers are right.
			for ( $round = 0; $round < ( $with_posts ? 10 : 3 ); $round++ ) {
				$found = array();
				for ( $id = $size; $id > 0; $id-- ) {
					if ( $matches( $id, $rounds[ $round ] ) ) {
						$found[] = $id;
					}
				}
				$reference[] = array( array_slice( $found, ( $page - 1 ) * 20, 20 ), count( $found ) );
			}

			$variants = array(
				'table' => static function ( int $round ) use ( $filters, $rounds, $page ): array {
					$found = Query::find( $filters( $rounds[ $round ] ), $page, 20 );
					return array( array_column( $found['entries'], 'id' ), $found['total'] );
				},
			);
			if ( $with_posts ) {
				$variants['posts, post metas'] = static function ( int $round ) use ( $arguments, $rounds, $page ): array {
					$query = new WP_Query(
						$arguments( $rounds[ $round ] ) + array(
							'post_type'              => 'measure_entry',
							'post_status'            => 'publish',
							'posts_per_page'         => 20,
							'paged'                  => $page,
							'orderby'                => array(
								'date' => 'DESC',
								'ID'   => 'DESC',
							),
							'update_post_term_cache' => false,
						)
					);
					return array( array_column( $query->posts, 'ID' ), $query->found_posts );
				};
			}
			$bench->compare( $question, $variants, $reference );
		}

		// What a change costs, and what the daily deletion of 1,000 entries costs.
		$clock = static function ( Closure $work, int $times ): array {
			$taken = array();
			for ( $count = 0; $count < $times; $count++ ) {
				$start = hrtime( true );
				$work();
				$taken[] = ( hrtime( true ) - $start ) / 1e6;
			}
			return $taken;
		};
		$bench->add( 'write an entry', 'table', $clock( static fn (): bool => Log::record( Action::User_Role_Added, 7, array( 'role' => 'author' ), array( 'role' => 'editor' ) ), 200 ) );
		if ( $with_posts ) {
			$values = array(
				'_actor'  => 1,
				'_user'   => 7,
				'_action' => 'user_role_added',
				'_object' => 'user 7',
				'_old'    => '{"role":"author"}',
				'_new'    => '{"role":"editor"}',
			);
			$bench->add(
				'write an entry',
				'posts, post metas',
				$clock(
					static fn (): int => wp_insert_post(
						array(
							'post_type'   => 'measure_entry',
							'post_status' => 'publish',
							// Or WordPress would look for a free name among those of all entries.
							'post_name'   => uniqid( 'new-' ),
							'post_title'  => 'Entry',
							'post_author' => 1,
							'meta_input'  => $values,
						)
					),
					200
				)
			);
		}
		update_option( Options::AUDIT_LOG_RETENTION_DAYS, Retention::MIN_DAYS );
		$bench->add( 'delete 1,000 entries', 'table', $clock( static fn (): bool => Retention::delete_expired( 1000, 0 ), 20 ) );
		delete_option( Options::AUDIT_LOG_RETENTION_DAYS );
		if ( $with_posts ) {
			$id = 0;
			// A tenth of them, and the time times ten.
			$taken = $clock(
				static function () use ( &$id ): void {
					for ( $count = 0; $count < 100; $count++ ) {
						wp_delete_post( ++$id, true );
					}
				},
				10
			);
			$bench->add( 'delete 1,000 entries', 'posts, post metas', array_map( static fn ( float $time ): float => $time * 10, $taken ) );
		}

		$bench->report( number_format( $size ) . ' entries, table ' . size_format( $bytes[ $table ]->bytes ) . ( $with_posts ? ', posts and post metas ' . size_format( $bytes[ $wpdb->posts ]->bytes + $bytes[ $wpdb->postmeta ]->bytes ) : '' ) );
	}

	$bench->finish();
} )( array() === $args ? array( 100000 ) : array_map( 'intval', $args ) );
