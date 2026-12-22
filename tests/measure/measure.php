<?php
/**
 * Measures the audience query with tables of the plugin against structures of WordPress.
 *
 * Call: `npm run measure -- 50000 100000`
 *
 * The numbers are the contents to measure with, 50000 if there are none. Method and results stand
 * in docs/data-model.md. It works in tables with a prefix of its own in the database of the
 * development site, which it creates and drops; the site itself is not touched.
 *
 * @package IntraPress
 */

use IntraPress\Database\Schema;
use IntraPress\Tests\Measure\People;
use IntraPress\Tests\Measure\Rows;
use IntraPress\Tests\Measure\Rules;
use IntraPress\Tests\Measure\Stock;

foreach ( array( 'stock', 'rows', 'people', 'rules' ) as $intrapress_file ) {
	require_once __DIR__ . "/class-$intrapress_file.php";
}

( static function ( array $sizes ): void {
	global $wpdb;
	// The reference holds the whole organization in memory.
	add_filter( 'admin_memory_limit', static fn (): string => '1G' );
	wp_raise_memory_limit();
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';

	$before = $wpdb->base_prefix;
	$prefix = 'intrapress_measure_';
	$drop   = static function () use ( $wpdb, $prefix ): void {
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ) as $table ) {
			$wpdb->query( "DROP TABLE $table" );
		}
	};
	$drop();
	$wpdb->set_prefix( $prefix );
	wp_cache_flush();
	register_shutdown_function(
		static function () use ( $drop, $wpdb, $before ): void {
			$drop();
			$wpdb->set_prefix( $before );
			wp_cache_flush();
		}
	);

	$charset = $wpdb->get_charset_collate();
	foreach ( array_filter( explode( ';', wp_get_db_schema( 'blog' ) . wp_get_db_schema( 'global' ) ), 'trim' ) as $statement ) {
		$wpdb->query( $statement );
	}
	// The definition the plugin has, and those of tables it does not have, or not yet.
	foreach ( Schema::definitions( $prefix, $charset ) as $statement ) {
		$wpdb->query( $statement );
	}
	foreach (
		array(
			'committee_members' => 'id bigint(20) unsigned NOT NULL auto_increment, committee_id bigint(20) unsigned NOT NULL, user_id bigint(20) unsigned NOT NULL, duty varchar(20) NOT NULL, starts_at datetime NOT NULL, ends_at datetime default NULL, PRIMARY KEY (id), UNIQUE KEY membership (committee_id,user_id,starts_at), KEY user_id (user_id)',
			'audience_rules'    => 'id bigint(20) unsigned NOT NULL auto_increment, post_id bigint(20) unsigned NOT NULL, department_id bigint(20) unsigned NOT NULL default 0, location_id bigint(20) unsigned NOT NULL default 0, position_id bigint(20) unsigned NOT NULL default 0, committee_id bigint(20) unsigned NOT NULL default 0, PRIMARY KEY (id), UNIQUE KEY rule (post_id,department_id,location_id,position_id,committee_id), KEY audience (committee_id,department_id,location_id,position_id,post_id)',
		) as $name => $columns
	) {
		$wpdb->query( "CREATE TABLE {$prefix}intrapress_$name ($columns) $charset" );
	}
	register_post_type( 'measure_news' );
	register_post_type( 'measure_document' );
	register_taxonomy( Rules::TAXONOMY, array( 'measure_news', 'measure_document' ), array( 'public' => false ) );
	register_taxonomy( People::TAXONOMY, 'user', array( 'public' => false ) );

	$stock  = new Stock();
	$people = array();
	foreach ( array( 'tables', 'meta', 'terms' ) as $way ) {
		$people[ $way ] = new People( $stock, $way );
	}
	// Where the rules of the contents are, and where the assignments of the person are.
	$pairs = array(
		'rules table, people tables'      => array( $people['tables'], new Rules( $stock, 'table' ) ),
		'taxonomy, people tables'         => array( $people['tables'], new Rules( $stock, 'terms' ) ),
		'taxonomy (tax_query), user meta' => array( $people['meta'], new Rules( $stock, 'terms', true ) ),
		'post meta, user meta'            => array( $people['meta'], new Rules( $stock, 'meta', true ) ),
	);

	// What a real site has besides: fields of the profile and of the editor.
	$users = array();
	$extra = array();
	for ( $person = 1; $person <= Stock::PEOPLE; $person++ ) {
		$users[] = array( $person, "person$person", "person$person@example.org", sprintf( 'Name %05d', $person * 7919 % 10007 ), '2020-01-01 00:00:00' );
		for ( $field = 1; $field <= 15; $field++ ) {
			$extra[] = array( $person, "field_$field", 'value' );
		}
	}
	Rows::insert( $wpdb->users, 'ID,user_login,user_email,display_name,user_registered', $users );
	Rows::insert( $wpdb->usermeta, 'user_id,meta_key,meta_value', $extra );
	foreach ( $people as $store ) {
		$store->store();
	}

	mt_srand( 7 );
	$persons = array_map( static fn (): int => mt_rand( 1, Stock::PEOPLE ), range( 1, 100 ) );
	$failed  = false;
	WP_CLI::log( 'Server: ' . $wpdb->get_var( 'SELECT VERSION()' ) . ', WordPress ' . get_bloginfo( 'version' ) . ', PHP ' . PHP_VERSION . ', buffer pool ' . size_format( $wpdb->get_var( 'SELECT @@innodb_buffer_pool_size' ) ) );

	foreach ( $sizes as $size ) {
		$new  = $stock->grow( $size );
		$text = str_repeat( 'A sentence of an article on the intranet. ', 75 );
		$rows = array();
		$meta = array();
		foreach ( $new as $content ) {
			list( $type, $status ) = Stock::kind( $content );

			$date   = gmdate( 'Y-m-d H:i:s', 1500000000 + $content * 600 );
			$rows[] = array( $content, 1, $date, $date, $text, "Title $content", $status, "title-$content", $type, $date, $date, '', '', '', '' );
			array_push( $meta, array( $content, '_edit_lock', '1' ), array( $content, '_edit_last', '1' ), array( $content, '_thumbnail_id', '1' ) );
		}
		foreach ( array_chunk( $rows, 1000 ) as $part ) {
			Rows::insert( $wpdb->posts, 'ID,post_author,post_date,post_date_gmt,post_content,post_title,post_status,post_name,post_type,post_modified,post_modified_gmt,post_excerpt,to_ping,pinged,post_content_filtered', $part );
		}
		Rows::insert( $wpdb->postmeta, 'post_id,meta_key,meta_value', $meta );
		foreach ( array( 'rules table, people tables', 'taxonomy, people tables', 'post meta, user meta' ) as $name ) {
			$pairs[ $name ][1]->store( $new );
		}
		$wpdb->query( 'ANALYZE TABLE ' . implode( ',', $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $prefix ) . '%' ) ) ) );

		// Contents whose reach is asked for: none that addresses everyone, since that needs no query.
		$contents = array();
		for ( $count = 0; $count < 100; $count++ ) {
			do {
				$content = mt_rand( 1, $size );
			} while ( in_array( array( 0, 0, 0, 0 ), $stock->rules[ $content ], true ) );
			$contents[] = $content;
		}

		// A department and a location in which people work, for the directory.
		$units = array();
		foreach ( $persons as $person ) {
			$units[] = array_slice( $stock->assignments[ $person ][1], 0, 2 );
		}

		$list      = static fn ( array $arguments ): array => array_map(
			static fn ( array $pair ): Closure => static fn ( int $index ): array => $pair[1]->contents( $pair[0]->own( $persons[ $index ] ), $arguments ),
			$pairs
		);
		$questions = array(
			'newest 10 news'              => $list( array( 'no_found_rows' => true ) ),
			'page 1 of the news, counted' => $list( array() ),
			'documents, counted'          => $list( array( 'post_type' => 'measure_document' ) ),
			'one content'                 => $list(
				array(
					// Not `p`: WP_Query leaves out the `tax_query` when it asks for a single post.
					'post__in'      => array( $contents[0] ),
					'post_type'     => array( 'measure_news', 'measure_document' ),
					'no_found_rows' => true,
				)
			),
			'reach of a content'          => array_map( static fn ( People $store ): Closure => static fn ( int $index ): int => $store->reach( $stock->rules[ $contents[ $index ] ] ), $people ),
			'people of a department'      => array_map( static fn ( People $store ): Closure => static fn ( int $index ): array => $store->directory( ...$units[ $index ] ), $people ),
		);

		// The reference answers of plain PHP, for the first ten people and contents.
		$reference = array();
		for ( $index = 0; $index < 10; $index++ ) {
			$visible = array(
				'measure_news'     => array(),
				'measure_document' => array(),
			);
			for ( $content = $size; $content > 0; $content-- ) {
				list( $type, $status ) = Stock::kind( $content );
				if ( 'publish' === $status && $stock->addresses( $persons[ $index ], $stock->rules[ $content ] ) ) {
					$visible[ $type ][] = $content;
				}
			}
			$news = $visible['measure_news'];

			$reference['newest 10 news'][]              = array( array_slice( $news, 0, 10 ), 0 );
			$reference['page 1 of the news, counted'][] = array( array_slice( $news, 0, 10 ), count( $news ) );
			$reference['documents, counted'][]          = array( array_slice( $visible['measure_document'], 0, 10 ), count( $visible['measure_document'] ) );
			$reference['one content'][]                 = array( in_array( $contents[0], array_merge( ...array_values( $visible ) ), true ) ? array( $contents[0] ) : array(), 0 );
			$reference['reach of a content'][]          = count( array_filter( range( 1, Stock::PEOPLE ), static fn ( int $person ): bool => $stock->addresses( $person, $stock->rules[ $contents[ $index ] ] ) ) );

			$unit = array_filter( range( 1, Stock::PEOPLE ), static fn ( int $person ): bool => $stock->addresses( $person, array( array( ...$units[ $index ], 0, 0 ) ) ) );
			usort( $unit, static fn ( int $a, int $b ): int => $a * 7919 % 10007 <=> $b * 7919 % 10007 );
			$reference['people of a department'][] = array( array_slice( $unit, 0, 20 ), count( $unit ) );
		}

		$table = array();
		foreach ( $questions as $question => $variants ) {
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
				$expected = $reference[ $question ][ $round ] ?? reset( $given );
				foreach ( $given as $name => $answer ) {
					if ( $answer !== $expected ) {
						$failed = true;
						WP_CLI::warning( "$question, round $round: $name gives another answer." );
					}
				}
			}
			foreach ( array_keys( $variants ) as $name ) {
				$values = $times[ $name ];
				sort( $values );
				sort( $read[ $name ] );
				$half    = (int) ceil( count( $values ) * 0.5 ) - 1;
				$most    = (int) ceil( count( $values ) * 0.95 ) - 1;
				$table[] = array(
					'question' => $question,
					'variant'  => $name,
					'p50 ms'   => number_format( $values[ $half ], 1 ),
					'p95 ms'   => number_format( $values[ $most ], 1 ),
					'max ms'   => number_format( end( $values ), 1 ),
					'rows p50' => $read[ $name ][ $half ],
					'rows p95' => $read[ $name ][ $most ],
				);
			}
		}
		WP_CLI::log( "\n$size contents, " . array_sum( array_map( 'count', $stock->rules ) ) . ' rules' );
		WP_CLI\Utils\format_items( 'table', $table, array_keys( $table[0] ) );
	}

	if ( $failed ) {
		WP_CLI::error( 'The variants do not agree.' );
	}
	WP_CLI::success( 'All variants gave the same answers, and those of the reference.' );
} )( array() === $args ? array( 50000 ) : array_map( 'intval', $args ) );
