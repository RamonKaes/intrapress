<?php
/**
 * Measures ways to store who has which role where.
 *
 * Call: `npm run measure:grants -- 2000 20000`
 *
 * The numbers are the grants to measure with, 2000 if there are none. Method and results stand in docs/data-model.md. It works
 * in tables with a prefix of its own in the database of the development site, which it creates and drops; the site itself is
 * not touched.
 *
 * @package IntraPress
 */

use IntraPress\Tests\Measure\Bench;
use IntraPress\Tests\Measure\Grants;
use IntraPress\Tests\Measure\Rows;

require_once __DIR__ . '/class-bench.php';
require_once __DIR__ . '/class-rows.php';
require_once __DIR__ . '/class-grants.php';

( static function ( array $sizes ): void {
	global $wpdb;
	Bench::open();
	$bench = new Bench();
	$now   = gmdate( 'Y-m-d H:i:s' );
	$date  = static fn ( int $days ): string => gmdate( 'Y-m-d 00:00:00', time() + $days * DAY_IN_SECONDS );

	// 200 departments on three levels, 50 locations, 20 committees, 5,000 people with 15 other user metas.
	mt_srand( 8 );
	$parents = array();
	$below   = array();
	for ( $id = 1; $id <= 200; $id++ ) {
		$parents[ $id ] = $id <= 8 ? 0 : ( $id <= 40 ? ( $id - 9 ) % 8 + 1 : ( $id - 41 ) % 32 + 9 );
		for ( $above = $id; 0 !== $above; $above = $parents[ $above ] ) {
			$below[ $above ][] = $id;
		}
	}
	$people = array();
	$metas  = array();
	for ( $person = 1; $person <= 5000; $person++ ) {
		$people[] = array( $person, "person$person", "person$person", sprintf( '%s %05d', array( 'Ann', 'Ben', 'Cem', 'Dana', 'Eva' )[ $person % 5 ], mt_rand( 0, 99999 ) ), "person$person@example.org" );
		$metas[]  = array( $person, $wpdb->prefix . 'capabilities', 'a:1:{s:10:"subscriber";b:1;}' );
		for ( $meta = 1; $meta <= 14; $meta++ ) {
			$metas[] = array( $person, "other_$meta", str_repeat( 'x', 20 ) );
		}
	}
	Rows::insert( $wpdb->users, 'ID,user_login,user_nicename,display_name,user_email', $people );
	Rows::insert( $wpdb->usermeta, 'user_id,meta_key,meta_value', $metas );

	$ways = array();
	foreach ( array( 'table', 'meta', 'meta by place' ) as $way ) {
		$ways[ $way ] = new Grants( $way, $now );
	}

	foreach ( $sizes as $size ) {
		// Six in ten are for a department or a team, one in three is over, one in ten has not begun. Every tenth current one has an end.
		$all  = array();
		$seen = array();
		$made = 0;
		while ( $made < $size ) {
			$kind  = mt_rand( 1, 100 );
			$grant = match ( true ) {
				$kind <= 1  => array( 'administrator', 'organization', 0, 0 ),
				$kind <= 4  => array( 'hr', 'organization', 0, 0 ),
				$kind <= 10 => array( 'editor', 'organization', 0, 0 ),
				$kind <= 18 => array( 'head_of_location', 'location', mt_rand( 1, 50 ), 0 ),
				$kind <= 30 => array( 'editor', 'location', mt_rand( 1, 50 ), 0 ),
				$kind <= 45 => array( 'head_of_department', 'department', mt_rand( 1, 200 ), 0 ),
				$kind <= 60 => array( 'editor', 'department', mt_rand( 1, 200 ), 0 ),
				$kind <= 95 => array( 'team_lead', 'team', mt_rand( 1, 200 ), mt_rand( 1, 50 ) ),
				default     => array( 'committee_chair', 'committee', mt_rand( 1, 20 ), 0 ),
			};
			$time  = mt_rand( 1, 100 );
			$start = $time <= 33 ? -mt_rand( 400, 900 ) : ( $time <= 43 ? mt_rand( 1, 90 ) : -mt_rand( 1, 900 ) );
			$end   = $time <= 33 ? -mt_rand( 1, 390 ) : ( 0 === $time % 10 ? mt_rand( 91, 200 ) - ( $time > 43 ? 90 : 0 ) : null );
			$grant = array( mt_rand( 1, 5000 ), ...$grant, $date( $start ), null === $end ? null : $date( $end ) );
			$key   = implode( ' ', array_slice( $grant, 0, 6 ) );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$all[]        = $grant;
				++$made;
			}
		}
		$current = array_values( array_filter( $all, static fn ( array $grant ): bool => $grant[5] <= $now && ( null === $grant[6] || $grant[6] > $now ) ) );

		$approvers = array( 'administrator', 'head_of_location', 'head_of_department' );
		$rounds    = array();
		for ( $round = 0; $round <= 110; $round++ ) {
			$department = mt_rand( 41, 200 );
			$location   = mt_rand( 1, 50 );
			$places     = array( array( 'organization', 0, 0 ), array( 'location', $location, 0 ) );
			for ( $above = $department; 0 !== $above; $above = $parents[ $above ] ) {
				$places[] = array( 'department', $above, 0 );
				$places[] = array( 'team', $above, $location );
			}
			$rounds[] = array(
				'person'   => 0 === $round % 2 ? $current[ mt_rand( 0, count( $current ) - 1 ) ][0] : mt_rand( 1, 5000 ),
				'places'   => $places,
				'division' => array_map( static fn ( int $id ): array => array( 'department', $id, 0 ), $below[ mt_rand( 1, 8 ) ] ),
				'place'    => array( 'department', $department, 0 ),
				'page'     => mt_rand( 1, (int) ceil( $size / 20 ) ),
			);
		}

		// The answers in plain PHP, from all grants in memory.
		$names     = array_column( $people, 3, 0 );
		$answers   = static fn ( Closure $answer ): array => array_map( $answer, array_slice( $rounds, 0, 5 ) );
		$who       = static function ( array $roles, array $places ) use ( $current ): array {
			$ids = array();
			foreach ( $current as $grant ) {
				if ( in_array( $grant[1], $roles, true ) && in_array( array( $grant[2], $grant[3], $grant[4] ), $places, true ) ) {
					$ids[ $grant[0] ] = $grant[0];
				}
			}
			sort( $ids );
			return $ids;
		};
		$page      = static function ( int $page, array $roles, ?array $places ) use ( $all, $names ): array {
			$found = array_filter( $all, static fn ( array $grant ): bool => ( array() === $roles || in_array( $grant[1], $roles, true ) ) && ( null === $places || in_array( array( $grant[2], $grant[3], $grant[4] ), $places, true ) ) );
			usort( $found, static fn ( array $a, array $b ): int => array( $names[ $a[0] ], $a[0], $a[5] ) <=> array( $names[ $b[0] ], $b[0], $b[5] ) );
			return array( count( $found ), array_map( static fn ( array $grant ): string => "$grant[5] $grant[0]", array_slice( $found, ( $page - 1 ) * 20, 20 ) ) );
		};
		$questions = array(
			'Load a person and what they may do'       => array(
				static fn ( Grants $grants, array $asked ): array => $grants->own( $asked['person'] ),
				static function ( array $asked ) use ( $current ): array {
					$own = array();
					foreach ( $current as $grant ) {
						if ( $grant[0] === $asked['person'] ) {
							$own[] = "$grant[1] $grant[2]_$grant[3]_$grant[4]";
						}
					}
					sort( $own );
					return $own;
				},
			),
			'Who is administrator'                     => array(
				static fn ( Grants $grants ): array => $grants->people( array( 'administrator' ), array( array( 'organization', 0, 0 ) ) ),
				static fn (): array => $who( array( 'administrator' ), array( array( 'organization', 0, 0 ) ) ),
			),
			'Who may approve something of a team'      => array(
				static fn ( Grants $grants, array $asked ): array => $grants->people( $approvers, $asked['places'] ),
				static fn ( array $asked ): array => $who( $approvers, $asked['places'] ),
			),
			'Was anything granted for this department' => array(
				static fn ( Grants $grants, array $asked ): bool => $grants->is_used( $asked['place'] ),
				static fn ( array $asked ): bool => array() !== array_filter( $all, static fn ( array $grant ): bool => array( $grant[2], $grant[3], $grant[4] ) === $asked['place'] ),
			),
			'What ends within 14 days'                 => array(
				static fn ( Grants $grants ): int => $grants->ending( $date( 14 ) ),
				static fn (): int => count( array_filter( $all, static fn ( array $grant ): bool => null !== $grant[6] && $grant[6] > $now && $grant[6] <= $date( 14 ) ) ),
			),
			'List: a page of all by name'              => array(
				static fn ( Grants $grants, array $asked ): array => $grants->page( $asked['page'], array(), null ),
				static fn ( array $asked ): array => $page( $asked['page'], array(), null ),
			),
			'List: first page of a role'               => array(
				static fn ( Grants $grants ): array => $grants->page( 1, array( 'team_lead' ), null ),
				static fn (): array => $page( 1, array( 'team_lead' ), null ),
			),
			'List: first page of a division with all below it' => array(
				static fn ( Grants $grants, array $asked ): array => $grants->page( 1, array(), $asked['division'] ),
				static fn ( array $asked ): array => $page( 1, array(), $asked['division'] ),
			),
		);

		// One way at a time, as a site would have only one of them. Bench would ask them in turn, but the user metas of two ways
		// would lie in the same table.
		foreach ( $ways as $name => $grants ) {
			$grants->store( $all );
			Bench::analyze();
			foreach ( $questions as $question => list( $variant, $reference ) ) {
				$bench->compare( $question, array( $name => static fn ( int $round ): mixed => $variant( $grants, $rounds[ $round ] ) ), $answers( $reference ) );
			}
			$taken = array();
			for ( $count = 1; $count <= 100; $count++ ) {
				$grant = array( $count, 'editor', 'location', 51, 0, $date( -5 ), null );
				$start = hrtime( true );
				$added = $grants->add( $grant );
				$time  = ( hrtime( true ) - $start ) / 1e6;
				if ( ! $added ) {
					WP_CLI::error( "$name: a grant was not added." );
				}
				$taken[] = $time;
			}
			$bench->add( 'Add a grant, without lock and log', $name, $taken );
			$grants->clear();
		}
		$bench->report( number_format( $size ) . ' grants, ' . number_format( count( $current ) ) . ' of them current' );
	}
	$bench->finish();
} )( array() === $args ? array( 2000 ) : array_map( 'intval', $args ) );
