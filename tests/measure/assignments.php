<?php
/**
 * Measures the questions later steps ask about assignments, with the classes of the plugin.
 *
 * Call: `npm run measure:assignments`
 *
 * The number is that of the people, 5000 if there is none. It takes less than a minute. Method and results stand in
 * docs/data-model.md. It works in tables with a prefix of its own in the database of the development site, which it creates and
 * drops; the site itself is not touched.
 *
 * @package IntraPress
 */

use IntraPress\Admin\Assignments_Screen;
use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Assignments\Decision;
use IntraPress\Assignments\Editor;
use IntraPress\Assignments\People;
use IntraPress\Assignments\Query;
use IntraPress\Assignments\Status;
use IntraPress\Assignments\Unit;
use IntraPress\Assignments\Upkeep;
use IntraPress\Database\Schema;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Position_Role;
use IntraPress\Organization\Positions;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Editor as Grants_Editor;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Position_Role_Query;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Role_Status;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Measure\Bench;
use IntraPress\Tests\Measure\Rows;
use IntraPress\User_Options;

require_once __DIR__ . '/class-bench.php';
require_once __DIR__ . '/class-rows.php';

( static function ( int $size ): void {
	global $wpdb;
	Bench::open();
	update_option( Options::DB_VERSION, Schema::VERSION );
	$bench = new Bench();
	$table = Schema::table( 'assignments' );

	// 200 departments on three levels, 50 locations.
	mt_srand( 6 );
	$date  = static fn ( int $days ): string => gmdate( 'Y-m-d', time() + $days * DAY_IN_SECONDS );
	$terms = array();
	$below = array();
	for ( $id = 1; $id <= 200; $id++ ) {
		$parent  = $id <= 8 ? 0 : ( $id <= 40 ? ( $id - 9 ) % 8 + 1 : ( $id - 41 ) % 32 + 9 );
		$terms[] = array( $id, $id, Departments::NAME, $parent, '' );
		for ( $above = $id; 0 !== $above; $above = $terms[ $above - 1 ][3] ) {
			$below[ $above ][] = $id;
		}
	}
	// 15 positions, of which five come with a role.
	$positions = array();
	foreach ( array( 'head_of_department', 'team_lead', 'team_lead', 'editor', 'head_of_location' ) as $index => $role ) {
		$positions[ 301 + $index ] = $role;
	}
	Rows::insert( $wpdb->termmeta, 'term_id,meta_key,meta_value', array_map( static fn ( int $id, string $role ): array => array( $id, Position_Role::KEY, $role ), array_keys( $positions ), $positions ) );
	Rows::insert( $wpdb->term_taxonomy, 'term_taxonomy_id,term_id,taxonomy,parent,description', array_map( static fn ( int $id ): array => array( $id, $id, Positions::NAME, 0, '' ), range( 301, 315 ) ) );
	Rows::insert( $wpdb->terms, 'term_id,name,slug', array_map( static fn ( array $term ): array => array( $term[0], "Department $term[0]", "department-$term[0]" ), $terms ) );
	Rows::insert( $wpdb->terms, 'term_id,name,slug', array_map( static fn ( int $id ): array => array( $id, "Position $id", "position-$id" ), range( 301, 315 ) ) );
	Rows::insert( $wpdb->term_taxonomy, 'term_taxonomy_id,term_id,taxonomy,parent,description', $terms );
	$now = gmdate( 'Y-m-d H:i:s' );
	Rows::insert( $wpdb->posts, 'ID,post_author,post_date,post_date_gmt,post_content,post_title,post_status,post_name,post_type,post_modified,post_modified_gmt,post_excerpt,to_ping,pinged,post_content_filtered', array_map( static fn ( int $id ): array => array( $id, 1, $now, $now, '', "Location $id", 'publish', "location-$id", Post_Type::NAME, $now, $now, '', '', '', '' ), range( 1, 50 ) ) );

	// 50,000 contents, which no list of assignments may read.
	$text     = str_repeat( 'A sentence of an article on the intranet. ', 75 );
	$contents = static function () use ( $now, $text ): Generator {
		for ( $id = 1001; $id <= 51000; $id++ ) {
			yield array( $id, 1, $now, $now, $text, "Title $id", 'publish', "title-$id", 'post', $now, $now, '', '', '', '' );
		}
	};
	Rows::insert( $wpdb->posts, 'ID,post_author,post_date,post_date_gmt,post_content,post_title,post_status,post_name,post_type,post_modified,post_modified_gmt,post_excerpt,to_ping,pinged,post_content_filtered', $contents() );

	// Everybody has a main location and a task, half of them had another one before, one in five has a second one, one
	// in ten is transferred soon. One in a hundred works for a department at all locations. A role that comes with the position waits for one in twenty.
	$people = array();
	$rows   = array();
	$all    = array();
	$add    = static function ( int $person, int $department, int $location, int $first, ?int $last ) use ( &$rows, &$all, $date, $positions ): void {
		$values = array(
			'user'       => $person,
			'department' => $department,
			'location'   => $location,
			'position'   => 0 === $department ? 0 : array( 0, ...range( 301, 315 ) )[ mt_rand( 0, 15 ) ],
			'main_task'  => false,
			'first_day'  => $date( $first ),
			'last_day'   => null === $last ? '' : $date( $last ),
		);
		$it     = Assignment::make( $values, count( $rows ) + 1 );
		if ( isset( $positions[ $it->position_id ] ) && 0 !== mt_rand( 0, 19 ) ) {
			$it = $it->with_decision( new Decision( $positions[ $it->position_id ], $it->first_day, $it->last_day ) );
		}
		$rows[] = array( $it->id, ...array_values( $it->to_row() ) );
		$all[]  = $it;
	};
	for ( $person = 1; $person <= $size; $person++ ) {
		$name     = sprintf( '%s %05d', array( 'Ann', 'Ben', 'Cem', 'Dana', 'Eva' )[ $person % 5 ], mt_rand( 0, 99999 ) );
		$people[] = array( $person, "person$person", $name, "person$person@example.org", "person$person" );
		$location = mt_rand( 1, 50 );
		$add( $person, 0, $location, -900, null );
		$start = -mt_rand( 10, 800 );
		if ( 0 === $person % 2 ) {
			$add( $person, mt_rand( 1, 200 ), $location, -1500, $start - 1 );
		}
		$leaves = 0 === $person % 10 ? mt_rand( 10, 60 ) : null;
		$add( $person, mt_rand( 1, 200 ), 0 === $person % 100 ? 0 : $location, $start, $leaves );
		if ( null !== $leaves ) {
			$add( $person, mt_rand( 1, 200 ), mt_rand( 1, 50 ), $leaves + 1, null );
		}
		if ( 0 === $person % 5 ) {
			$add( $person, mt_rand( 1, 200 ), mt_rand( 1, 50 ), -mt_rand( 1, 400 ), null );
		}
	}
	foreach ( array(
		1 => 'Head',
		2 => 'Lead',
	) as $index => $name ) {
		$person   = $size + $index;
		$people[] = array( $person, "person$person", $name, "person$person@example.org", "person$person" );
	}
	Rows::insert( $wpdb->users, 'ID,user_login,display_name,user_email,user_nicename', $people );
	Rows::insert( $table, 'id,' . implode( ',', array_keys( $all[0]->to_row() ) ), $rows );
	Bench::analyze();

	// The answers in plain PHP, from all assignments in memory.
	$time    = time();
	$current = array_values( array_filter( $all, static fn ( Assignment $it ): bool => $it->holds_at( $time ) ) );
	$of      = array();
	foreach ( $current as $it ) {
		$of[ $it->user_id ][] = $it->id;
	}
	$reach  = static function ( array $units ) use ( $current ): int {
		$found = array();
		foreach ( $current as $it ) {
			foreach ( $units as $unit ) {
				if ( $unit->has( $it ) ) {
					$found[ $it->user_id ] = true;
				}
			}
		}
		return count( $found );
	};
	$rounds = array();
	for ( $round = 0; $round <= 110; $round++ ) {
		$top      = mt_rand( 1, 8 );
		$rounds[] = array(
			'person' => mt_rand( 1, $size ),
			'team'   => array( new Unit( $below[ mt_rand( 9, 40 ) ], array( mt_rand( 1, 50 ) ) ) ),
			'top'    => array( new Unit( $below[ $top ] ) ),
			'place'  => array( new Unit( null, array( mt_rand( 1, 50 ) ) ) ),
			// "Two divisions, a team and three locations."
			'rule'   => array( new Unit( $below[ $top ] ), new Unit( $below[ $top % 8 + 1 ] ), new Unit( $below[ mt_rand( 9, 40 ) ], array( mt_rand( 1, 50 ) ) ), new Unit( null, array( mt_rand( 1, 50 ) ) ), new Unit( null, array( mt_rand( 1, 50 ) ) ), new Unit( null, array( mt_rand( 1, 50 ) ) ) ),
			'page'   => mt_rand( 1, 100 ),
			'number' => (string) mt_rand( 100, 999 ),
		);
	}
	$answers = static fn ( Closure $answer ): array => array_map( $answer, array_slice( $rounds, 0, 5 ) );
	$ask     = static function ( string $question, Closure $variant, array $reference ) use ( $bench, $rounds ): void {
		$bench->compare( $question, array( 'plugin' => static fn ( int $round ): mixed => $variant( $rounds[ $round ] ) ), $reference );
	};

	$ask(
		'What a person has now',
		static function ( array $asked ): array {
			$ids = array_column( Assignments::current( $asked['person'] ), 'id' );
			sort( $ids );
			return $ids;
		},
		$answers( static fn ( array $asked ): array => $of[ $asked['person'] ] ?? array() )
	);
	foreach ( array(
		'team'  => 'a local team',
		'top'   => 'a division with all below it',
		'place' => 'a location',
		'rule'  => 'six units at once',
	) as $key => $label ) {
		$right = $answers( static fn ( array $asked ): int => $reach( $asked[ $key ] ) );
		$ask( "How many people: $label", static fn ( array $asked ): int => People::count( $asked[ $key ] ), $right );
		$ask( "First 20 people by name, with the total: $label", static fn ( array $asked ): int => People::find( $asked[ $key ] )['total'], $right );
	}
	$pages      = (int) ceil( count( $all ) / 20 );
	$everything = array( Scope::organization() );
	$ask( 'List: a page of all by name', static fn ( array $asked ): int => Query::find( $everything, array(), $asked['page'], 20 )['total'], $answers( static fn (): int => count( $all ) ) );
	$ask( 'List: the last page', static fn (): int => Query::find( $everything, array(), $pages, 20 )['total'], $answers( static fn (): int => count( $all ) ) );
	$ask(
		'List: a division, current',
		static fn ( array $asked ): int => Query::find(
			$everything,
			array(
				'departments' => $asked['top'][0]->department_ids,
				'status'      => Status::Current,
			),
			1,
			20
		)['total'],
		$answers( static fn ( array $asked ): int => count( array_filter( $current, array( $asked['top'][0], 'has' ) ) ) )
	);
	$ask( 'List: a search by name', static fn ( array $asked ): int => Query::find( $everything, array( 'search' => $asked['number'] ), 1, 20 )['total'], $answers( static fn ( array $asked ): int => count( array_filter( $all, static fn ( Assignment $it ): bool => str_contains( $people[ $it->user_id - 1 ][2], $asked['number'] ) ) ) ) );
	// An administrator, and the head of a division. The number in the menu is asked on every screen of theirs.
	foreach ( array( 1, 2, $size + 1, $size + 2 ) as $person ) {
		update_user_meta( $person, $wpdb->get_blog_prefix() . 'capabilities', array( 'subscriber' => true ) );
	}
	Grants_Editor::add( 1, 'administrator', Scope::organization(), '2020-01-01' );
	Grants_Editor::add( 2, 'head_of_department', Scope::department( 1 ), '2020-01-01' );
	// These two have no assignment, so that no other role comes with a position.
	Grants_Editor::add( $size + 1, 'head_of_department', Scope::department( 1 ), '2020-01-01' );
	Grants_Editor::add( $size + 2, 'team_lead', Scope::team( 9, 1 ), '2020-01-01' );
	foreach ( array(
		'an administrator'       => 1,
		'the head of a division' => 2,
	) as $who => $person ) {
		$waiting = count( array_filter( array_map( array( Role_By_Position::class, 'of' ), array_filter( $all, static fn ( Assignment $it ): bool => Status::Ended !== $it->status( $time ) ) ), static fn ( ?Role_By_Position $role ): bool => null !== $role && Role_Status::Waiting === $role->status() && Access::may_give( $person, $role->wanted() ) ) );
		$ask( "How many roles wait for $who", static fn (): int => Position_Role_Query::count_for( $person ), array_fill( 0, 5, $waiting ) );
	}
	// What somebody gets who may see some areas only: the rights are asked each time, as in every request.
	foreach ( array(
		'the head of a division' => array( $size + 1, static fn ( Assignment $it ): bool => in_array( $it->department_id, $below[1], true ) ),
		'the lead of a team'     => array( $size + 2, static fn ( Assignment $it ): bool => 1 === $it->location_id && in_array( $it->department_id, $below[9], true ) ),
	) as $who => list( $person, $is_theirs ) ) {
		$theirs = array_values( array_filter( $all, $is_theirs ) );
		WP_CLI::log( ucfirst( $who ) . ' has ' . count( $theirs ) . ' assignments.' );
		$areas = static function () use ( $person ): array|WP_Error {
			Access::forget();
			return Access::areas( $person, Module::Assignments, Right::Read );
		};
		$ask( "List of $who: a page by name", static fn ( array $asked ): int => Query::find( $areas(), array(), min( 2, $asked['page'] ), 20 )['total'], array_fill( 0, 5, count( $theirs ) ) );
		$ask( "List of $who: the number of each status", static fn (): int => array_sum( Query::count_by_status( $areas(), array() ) ), array_fill( 0, 5, count( $theirs ) ) );
		$ask( "List of $who: a search by name", static fn ( array $asked ): int => Query::find( $areas(), array( 'search' => $asked['number'] ), 1, 20 )['total'], $answers( static fn ( array $asked ): int => count( array_filter( $theirs, static fn ( Assignment $it ): bool => str_contains( $people[ $it->user_id - 1 ][2], $asked['number'] ) ) ) ) );
	}
	// The whole answers, with everything they show and with the rights, and how many queries they take for 20 and for 100 rows.
	require_once ABSPATH . 'wp-admin/includes/admin.php';
	$_SERVER['HTTP_HOST'] = 'localhost';
	$hook                 = Post_Type::NAME . '_page_' . Assignments_Screen::PAGE;
	$answers_of           = array(
		'REST API' => static function ( int $per_page ): int {
			$request = new WP_REST_Request( 'GET', '/intrapress/v1/assignments' );
			$request->set_query_params( array( 'per_page' => $per_page ) );
			$answer = rest_do_request( $request );
			return min( count( rest_get_server()->response_to_data( $answer, false ) ), 200 === $answer->get_status() ? $per_page : 0 );
		},
		'Screen'   => static function ( int $per_page ) use ( $hook ): int {
			update_user_option( get_current_user_id(), User_Options::ASSIGNMENTS_PER_PAGE, $per_page );
			$GLOBALS['hook_suffix'] = $hook; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
			$GLOBALS['title']       = 'Assignments'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
			set_current_screen( $hook );
			Assignments_Screen::load();
			ob_start();
			Assignments_Screen::render();
			return (int) preg_match_all( '/<tr>\s*<t[dh][^>]* data-colname=/', (string) ob_get_clean() );
		},
	);
	foreach ( array(
		'an administrator'       => 1,
		'the head of a division' => $size + 1,
		'the lead of a team'     => $size + 2,
	) as $who => $person ) {
		wp_set_current_user( $person );
		foreach ( $answers_of as $where => $answer ) {
			$numbers = array();
			foreach ( array( 20, 100 ) as $per_page ) {
				wp_cache_flush();
				$before            = $wpdb->num_queries;
				$found             = $answer( $per_page );
				$numbers[ $found ] = $wpdb->num_queries - $before;
			}
			WP_CLI::log( "$where of $who, rows to queries: " . wp_json_encode( $numbers ) );
			if ( max( $numbers ) > reset( $numbers ) ) {
				WP_CLI::error( 'More rows take more queries.' );
			}
			$ask( "$where, 20 rows: $who", static fn (): int => $answer( 20 ), array_fill( 0, 5, array_key_first( $numbers ) ) );
		}
	}
	wp_set_current_user( 0 );
	$ask( 'List: the number of each status', static fn (): int => array_sum( Query::count_by_status( $everything, array() ) ), $answers( static fn (): int => count( $all ) ) );

	$clock = static function ( Closure $work, int $times ): array {
		$taken = array();
		for ( $count = 1; $count <= $times; $count++ ) {
			$start  = hrtime( true );
			$result = $work( $count );
			if ( $result instanceof WP_Error ) {
				WP_CLI::error( $result->get_error_message() );
			}
			$taken[] = ( hrtime( true ) - $start ) / 1e6;
		}
		return $taken;
	};
	$bench->add(
		'Add an assignment, with lock and log',
		'plugin',
		$clock(
			static fn ( int $person ): mixed => Editor::add(
				array(
					'user'       => $person,
					'department' => 1,
					'location'   => 1,
					'first_day'  => '2010-01-01',
					'last_day'   => '2010-12-31',
				)
			),
			100
		)
	);
	$bench->add( 'Daily check of all moments', 'plugin', $clock( static fn (): mixed => Upkeep::refresh_moments(), 10 ) );
	$zones = array( 'Asia/Tokyo', 'America/New_York' );
	$bench->add( 'The site gets another time zone', 'plugin', $clock( static fn ( int $count ): mixed => update_option( 'timezone_string', $zones[ $count % 2 ] ), 2 ) );

	$bench->report( number_format( $size ) . ' people, ' . number_format( count( $all ) ) . ' assignments, ' . number_format( count( $current ) ) . ' of them current' );
	$bench->finish();
} )( array() === $args ? 5000 : (int) $args[0] );
