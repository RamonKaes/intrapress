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

use IntraPress\Tests\Measure\Bench;
use IntraPress\Tests\Measure\People;
use IntraPress\Tests\Measure\Rows;
use IntraPress\Tests\Measure\Rules;
use IntraPress\Tests\Measure\Stock;

foreach ( array( 'bench', 'stock', 'rows', 'people', 'rules' ) as $intrapress_file ) {
	require_once __DIR__ . "/class-$intrapress_file.php";
}

( static function ( array $sizes ): void {
	global $wpdb;
	// The reference holds the whole organization in memory.
	add_filter( 'admin_memory_limit', static fn (): string => '1G' );
	wp_raise_memory_limit();

	$prefix  = Bench::open();
	$charset = $wpdb->get_charset_collate();
	// Tables the plugin does not have, or not yet.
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
	$bench   = new Bench();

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
		Bench::analyze();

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

		foreach ( $questions as $question => $variants ) {
			$bench->compare( $question, $variants, $reference[ $question ] );
		}
		$bench->report( "$size contents, " . array_sum( array_map( 'count', $stock->rules ) ) . ' rules' );
	}

	$bench->finish();
} )( array() === $args ? array( 50000 ) : array_map( 'intval', $args ) );
