<?php
/**
 * Measures what later steps ask about audiences, with the classes of the plugin.
 *
 * Call: `npm run measure:audiences -- 50000`
 *
 * The number is that of the contents, 50000 if there is none. It takes about a minute. Method and results stand in
 * docs/data-model.md. It works in tables with a prefix of its own in the database of the development site, which it creates and
 * drops; the site itself is not touched.
 *
 * @package IntraPress
 */

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Contents;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Membership;
use IntraPress\Audience\Reach;
use IntraPress\Audience\Rule;
use IntraPress\Database\Schema;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use IntraPress\Tests\Measure\Bench;
use IntraPress\Tests\Measure\Rows;
use IntraPress\Tests\Measure\Stock;

foreach ( array( 'bench', 'stock', 'rows' ) as $intrapress_file ) {
	require_once __DIR__ . "/class-$intrapress_file.php";
}

( static function ( int $size ): void {
	global $wpdb;
	// The reference holds the whole organization in memory.
	add_filter( 'admin_memory_limit', static fn (): string => '1G' );
	wp_raise_memory_limit();
	Bench::open();
	update_option( Options::DB_VERSION, Schema::VERSION );
	update_option( Options::AUDIENCE_REGIONS, '1' );
	foreach ( array( 'measure_news', 'measure_document' ) as $type ) {
		register_post_type( $type, array( 'taxonomies' => array( Audiences::TAXONOMY ) ) );
	}

	$stock = new Stock();
	$now   = strtotime( Stock::NOW . ' UTC' );

	// The departments keep their numbers as terms. Positions and locations get others, since a term and a post can have the same ID as well.
	$slugs = static fn ( string $name, int $count ): array => array_map( static fn ( int $id ): array => array( 0, "$name-$id" ), range( 1, $count ) );
	Rows::relate( Departments::NAME, $slugs( 'department', Stock::DEPARTMENTS ) );
	Rows::relate( Positions::NAME, $slugs( 'position', Stock::POSITIONS ) );
	foreach ( $stock->parents as $id => $parent ) {
		$wpdb->update( $wpdb->term_taxonomy, array( 'parent' => $parent ), array( 'term_id' => $id ) );
	}
	$position = static fn ( int $id ): int => 0 === $id ? 0 : Stock::DEPARTMENTS + $id;
	$place    = static fn ( int $id ): int => 0 === $id ? 0 : 1000000 + $id;
	// Five regions with ten locations each.
	$region    = static fn ( int $location ): int => intdiv( $location - 1, 10 );
	Rows::relate( Post_Type::REGION, array_map( static fn ( int $id ): array => array( $place( $id ), "region-{$region( $id )}" ), range( 1, Stock::LOCATIONS ) ) );
	$region_id = static fn ( int $location ): int => Stock::DEPARTMENTS + Stock::POSITIONS + 1 + $region( $location );

	$users = array();
	$extra = array();
	$rows  = array();
	for ( $person = 1; $person <= Stock::PEOPLE; $person++ ) {
		$users[] = array( $person, "person$person", "person$person@example.org", "person$person", "Name $person", '2020-01-01 00:00:00' );
		$extra[] = array( $person, $wpdb->get_blog_prefix() . 'capabilities', 'a:1:{s:10:"subscriber";b:1;}' );
		for ( $field = 1; $field <= 15; $field++ ) {
			$extra[] = array( $person, "field_$field", 'value' );
		}
		foreach ( $stock->assignments[ $person ] as list( $department, $location, $task, $start, $end ) ) {
			$rows[] = array( $person, $department, $place( $location ), $position( $task ), substr( $start, 0, 10 ), null === $end ? null : gmdate( 'Y-m-d', strtotime( "$end UTC" ) - 1 ), $start, $end );
		}
	}
	Rows::insert( $wpdb->users, 'ID,user_login,user_email,user_nicename,display_name,user_registered', $users );
	Rows::insert( $wpdb->usermeta, 'user_id,meta_key,meta_value', $extra );
	Rows::insert( Schema::table( 'assignments' ), 'user_id,department_id,location_id,position_id,first_day,last_day,starts_at,ends_at', $rows );

	// Of the rules one in five leaves the sub-departments out, and one in five with a location has its region instead. Nobody is in a committee yet.
	$rules = array();
	$pairs = array();
	foreach ( $stock->grow( $size ) as $content ) {
		foreach ( $stock->rules[ $content ] as $index => list( $department, $location, $task, $committee ) ) {
			$case = ( $content + $index ) % 5;
			$rule = match ( true ) {
				$committee > 0                          => Rule::committee( $committee ),
				0 === $department + $location + $task   => Rule::organization(),
				default                                 => Rule::place( $department, 1 === $case ? 0 : $place( $location ), 1 === $case && $location > 0 ? $region_id( $location ) : 0, $position( $task ), 2 !== $case ),
			};
			$rules[ $content ][ $rule->key() ]  = array( $rule, $department, 2 !== $case, $location, 1 === $case, $task, $committee );
			$pairs[ "$content {$rule->key()}" ] = array( $content, $rule->key() );
		}
	}
	$text  = str_repeat( 'A sentence of an article on the intranet. ', 75 );
	$posts = static function () use ( $rules, $text ): Generator {
		foreach ( array_keys( $rules ) as $content ) {
			list( $type, $status ) = Stock::kind( $content );
			$date                  = gmdate( 'Y-m-d H:i:s', 1500000000 + $content * 600 );
			yield array( $content, 1, $date, $date, $text, "Title $content", $status, "title-$content", $type, $date, $date, '', '', '', '' );
		}
	};
	Rows::insert( $wpdb->posts, 'ID,post_author,post_date,post_date_gmt,post_content,post_title,post_status,post_name,post_type,post_modified,post_modified_gmt,post_excerpt,to_ping,pinged,post_content_filtered', $posts() );
	foreach ( array_chunk( $pairs, 20000 ) as $part ) {
		Rows::relate( Audiences::TAXONOMY, $part );
	}
	Bench::analyze();

	// The answer in plain PHP, without a class of the plugin.
	$belongs = static function ( int $person, array $rules ) use ( $stock, $region ): bool {
		foreach ( $rules as list( , $department, $with_sub_departments, $location, $is_region, $task, $committee ) ) {
			if ( $committee > 0 ) {
				continue;
			}
			foreach ( $stock->assignments[ $person ] as list( $own_department, $own_location, $own_task, $start, $end ) ) {
				if ( Stock::holds( $start, $end )
					&& ( 0 === $department || $department === $own_department || ( $with_sub_departments && in_array( $department, $stock->with_ancestors( $own_department ), true ) ) )
					&& ( 0 === $location || ( 0 === $own_location ? 0 !== $department : ( $is_region ? $region( $own_location ) === $region( $location ) : $own_location === $location ) ) )
					&& ( 0 === $task || $task === $own_task ) ) {
					return true;
				}
			}
		}
		return false;
	};

	mt_srand( 7 );
	$persons  = array_map( static fn (): int => mt_rand( 1, Stock::PEOPLE ), range( 1, 110 ) );
	$contents = array_map( static fn (): int => mt_rand( 1, $size ), range( 1, 110 ) );
	$visible  = array();
	foreach ( array_slice( $persons, 0, 10 ) as $index => $person ) {
		$visible[ $index ] = array(
			'measure_news'     => array(),
			'measure_document' => array(),
		);
		for ( $content = $size; $content > 0; $content-- ) {
			list( $type, $status ) = Stock::kind( $content );
			if ( 'publish' === $status && $belongs( $person, $rules[ $content ] ) ) {
				$visible[ $index ][ $type ][] = $content;
			}
		}
	}

	// As step 11 will ask: the condition in `posts_where`, and STRAIGHT_JOIN in `posts_distinct`.
	$query = static function ( string $where, array $arguments ): array {
		$add_where = static fn ( string $sql ): string => "$sql AND $where";
		$add_order = static fn (): string => 'STRAIGHT_JOIN';
		add_filter( 'posts_where', $add_where );
		add_filter( 'posts_distinct', $add_order );
		$found = new WP_Query(
			$arguments + array(
				'post_type'              => 'measure_news',
				'post_status'            => 'publish',
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		remove_filter( 'posts_where', $add_where );
		remove_filter( 'posts_distinct', $add_order );
		return array( $found->posts, (int) $found->found_posts );
	};
	// The same without the choice of rules by their beginning: every rule is read and asked.
	$read_all = static function ( int $person ) use ( $wpdb, $now ): string {
		$assignments = Assignments::current( $person, $now );
		$fitting     = array( 0 );
		foreach ( $wpdb->get_results( $wpdb->prepare( 'SELECT kind.term_taxonomy_id AS id, term.slug FROM %i AS term INNER JOIN %i AS kind ON kind.term_id = term.term_id WHERE kind.taxonomy = %s', $wpdb->terms, $wpdb->term_taxonomy, Audiences::TAXONOMY ) ) as $row ) {
			$unit = Rule::from_key( $row->slug )->unit();
			if ( array() !== array_filter( $assignments, static fn ( Assignment $it ): bool => $unit->has( $it ) ) ) {
				$fitting[] = (int) $row->id;
			}
		}
		return "{$wpdb->posts}.ID IN ( SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id IN ( " . implode( ',', $fitting ) . ' ) )';
	};

	$bench     = new Bench();
	$reference = static fn ( Closure $answer ): array => array_map( $answer, array_keys( $visible ) );
	$ask       = static function ( string $question, array $arguments, array $right, bool $is_all = false ) use ( $bench, $query, $persons, $now, $read_all ): void {
		$variants = array( 'plugin' => static fn ( int $round ): array => $query( Contents::where( $persons[ $round ], $now ), $arguments ) );
		if ( $is_all ) {
			$variants['every rule read'] = static fn ( int $round ): array => $query( $read_all( $persons[ $round ] ), $arguments );
		}
		$bench->compare( $question, $variants, $right );
	};
	$ask( 'Newest 10 news', array( 'no_found_rows' => true ), $reference( static fn ( int $index ): array => array( array_slice( $visible[ $index ]['measure_news'], 0, 10 ), 0 ) ), true );
	$ask( 'Page 1 of the news, counted', array(), $reference( static fn ( int $index ): array => array( array_slice( $visible[ $index ]['measure_news'], 0, 10 ), count( $visible[ $index ]['measure_news'] ) ) ) );
	$ask( 'Documents, counted', array( 'post_type' => 'measure_document' ), $reference( static fn ( int $index ): array => array( array_slice( $visible[ $index ]['measure_document'], 0, 10 ), count( $visible[ $index ]['measure_document'] ) ) ) );
	$ask(
		'One content',
		array(
			'p'             => $contents[0],
			'post_type'     => array( 'measure_news', 'measure_document' ),
			'no_found_rows' => true,
		),
		$reference( static fn ( int $index ): array => array( in_array( $contents[0], array_merge( ...array_values( $visible[ $index ] ) ), true ) ? array( $contents[0] ) : array(), 0 ) )
	);
	$bench->compare( 'The condition alone', array( 'plugin' => static fn ( int $round ): int => strlen( Contents::where( $persons[ $round ], $now ) ) ), array() );
	$bench->compare(
		'Does somebody belong to a content, and why',
		array( 'plugin' => static fn ( int $round ): bool => array() !== Membership::reasons( $persons[ $round ], Audiences::of( $contents[ $round ] ), $now ) ),
		array_map( static fn ( int $index ): bool => $belongs( $persons[ $index ], $rules[ $contents[ $index ] ] ), range( 0, 109 ) )
	);
	$bench->compare(
		'How many people a content reaches',
		array( 'plugin' => static fn ( int $round ): int => Reach::count( Audiences::of( $contents[ $round ] ), $now ) ),
		array_map( static fn ( int $index ): int => count( array_filter( range( 1, Stock::PEOPLE ), static fn ( int $person ): bool => $belongs( $person, $rules[ $contents[ $index ] ] ) ) ), range( 0, 9 ) )
	);

	$times = array();
	for ( $count = 0; $count < 100; $count++ ) {
		wp_cache_flush();
		$start  = hrtime( true );
		$result = Editor::set( $contents[ $count ], array( Rule::organization() ) );
		if ( $result instanceof WP_Error ) {
			WP_CLI::error( $result->get_error_message() );
		}
		$times[] = ( hrtime( true ) - $start ) / 1e6;
	}
	$bench->add( 'Change the audience of a content, with lock and log', 'plugin', $times );

	$bench->report( number_format( $size ) . ' contents, ' . number_format( count( $pairs ) ) . ' rules, ' . number_format( count( array_unique( array_column( $pairs, 1 ) ) ) ) . ' of them different' );
	$bench->finish();
} )( array() === $args ? 50000 : (int) $args[0] );
