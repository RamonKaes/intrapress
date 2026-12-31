<?php
/**
 * Tests for people of units and lists of assignments.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments as Reader;
use IntraPress\Assignments\People;
use IntraPress\Assignments\Query;
use IntraPress\Assignments\Status;
use IntraPress\Assignments\Unit;
use IntraPress\Database\Schema;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers who belongs to a unit, asked for one person and for all, and what a list finds.
 *
 * @covers \IntraPress\Assignments\Unit
 * @covers \IntraPress\Assignments\People
 * @covers \IntraPress\Assignments\Query
 */
final class AssignmentPeopleTest extends WP_UnitTestCase {

	public function test_department_and_location_have_to_stand_in_the_same_assignment(): void {
		list( $ann, $ben, $cem, $dana ) = self::factory()->user->create_many( 4 );
		$sales                          = Departments::add( 'Sales' );
		$it                             = Departments::add( 'IT' );
		$hamburg                        = Locations::add();
		$munich                         = Locations::add();
		foreach ( array(
			array( $ann, $sales, $hamburg ),
			// In Sales and in Hamburg, but not in Sales in Hamburg.
			array( $ben, $sales, $munich ),
			array( $ben, $it, $hamburg ),
			array( $cem, $sales, 0 ),
			array( $dana, 0, $hamburg ),
		) as list( $person, $department, $location ) ) {
			Assignments::add(
				$person,
				array(
					'department' => $department,
					'location'   => $location,
				)
			);
		}
		$ids = static function ( Unit ...$units ): array {
			$ids = People::find( $units )['ids'];
			sort( $ids );

			return $ids;
		};
		$this->assertSame( array( $ann, $cem ), $ids( new Unit( array( $sales ), array( $hamburg ) ) ) );
		$this->assertSame( array( $ann, $ben, $cem ), $ids( new Unit( array( $sales ) ) ) );
		$this->assertSame( array( $ann, $ben, $dana ), $ids( new Unit( null, array( $hamburg ) ) ), 'Who works for Sales everywhere is not in Hamburg.' );
		$this->assertSame( array( $ann, $ben, $cem ), $ids( new Unit( array( $sales, $it ) ) ), 'Each person once.' );
		$this->assertSame( array( $ann, $ben, $cem, $dana ), $ids( new Unit( array( $sales ), array( $munich ) ), new Unit( null, array( $hamburg ) ) ) );
		$this->assertSame( array( $ann, $ben, $dana ), $ids( new Unit( null, array( $hamburg, $munich ) ) ) );
		$this->assertSame( array( $ann, $ben, $cem, $dana ), $ids( Unit::everybody() ) );
		foreach ( array( new Unit( null ), new Unit( array() ), new Unit( null, array() ), new Unit( null, array( 0 ) ), new Unit( array( $sales ), array() ), new Unit( array( 0 ) ), new Unit( array( 0 ), array( $hamburg ) ), new Unit( array( 999999 ) ) ) as $nobody ) {
			$this->assertSame( 0, People::count( array( $nobody ) ), 'Nothing means nobody, and never everybody.' );
		}
		$this->assertSame( 0, People::count( array() ) );
	}

	/**
	 * Random data with a fixed seed: the answer for one person in PHP and the answer for all in SQL have to be the same.
	 */
	public function test_both_ways_to_ask_give_the_same_answer(): void {
		global $wpdb;
		mt_srand( 6 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- The same data in each run.
		$pick   = static fn ( int $min, int $max ): int => mt_rand( $min, $max ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- See above.
		$people = self::factory()->user->create_many( 30 );
		$day    = static fn ( int $number ): string => gmdate( 'Y-m-d', strtotime( '2026-01-01 UTC' ) + $number * DAY_IN_SECONDS );
		foreach ( $people as $person ) {
			for ( $i = 0; $i < 4; $i++ ) {
				$department = $pick( 0, 4 );
				$first      = $pick( 0, 20 );
				$values     = array(
					'user'       => $person,
					'department' => $department,
					'location'   => 0 === $department ? $pick( 1, 3 ) : $pick( 0, 3 ),
					'position'   => 0 === $department ? 0 : $i,
					'main_task'  => false,
					'first_day'  => $day( $first ),
					'last_day'   => 0 === $pick( 0, 2 ) ? '' : $day( $first + $pick( 0, 10 ) ),
				);
				$wpdb->insert( Schema::table( 'assignments' ), Assignment::make( $values )->to_row() );
			}
		}
		$units = array( Unit::everybody() );
		foreach ( array( null, array(), array( 1 ), array( 2, 3 ), array( 4, 1, 2 ), array( 0, 4 ) ) as $departments ) {
			foreach ( array( null, array(), array( 1 ), array( 2, 3 ), array( 0, 1 ) ) as $locations ) {
				foreach ( array( 0, 1, 3 ) as $position ) {
					$units[] = new Unit( $departments, $locations, $position );
				}
			}
		}
		$seen = array();
		foreach ( $units as $unit ) {
			foreach ( array( 0, 3, 11, 25, 60 ) as $number ) {
				$time     = strtotime( $day( $number ) . ' 12:00 UTC' );
				$expected = array_values( array_filter( $people, static fn ( int $person ): bool => array() !== array_filter( Reader::current( $person, $time ), array( $unit, 'has' ) ) ) );
				$found    = People::find( array( $unit ), 1, 100, $time );
				sort( $found['ids'] );
				$this->assertSame( $expected, $found['ids'], wp_json_encode( $unit ) . " on day $number" );
				$this->assertSame( count( $expected ), People::count( array( $unit ), $time ) );
				$seen[] = count( $expected );
			}
		}
		$this->assertGreaterThan( 10, count( array_unique( $seen ) ), 'Data that is always the same shows nothing.' );
	}

	/**
	 * Goes through all assignments there can be, except those for all locations: they belong to a department at Hamburg, and not to Hamburg.
	 */
	public function test_a_unit_contains_another_one_if_it_has_all_its_assignments(): void {
		$assignments = array();
		foreach ( range( 1, 5 ) as $department ) {
			foreach ( range( 1, 4 ) as $location ) {
				foreach ( range( 0, 3 ) as $position ) {
					$assignments[] = Assignment::make( compact( 'department', 'location', 'position' ) + array( 'user' => 1, 'main_task' => false, 'first_day' => '2026-01-01', 'last_day' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One assignment.
				}
			}
		}
		$units = array( Unit::everybody() );
		foreach ( array( null, array(), array( 1 ), array( 2, 3 ), array( 4, 1, 2 ), array( 0, 4 ) ) as $departments ) {
			foreach ( array( null, array(), array( 1 ), array( 2, 3 ), array( 0, 1 ) ) as $locations ) {
				foreach ( array( 0, 1, 3 ) as $position ) {
					$units[] = new Unit( $departments, $locations, $position );
				}
			}
		}
		$has   = array_map( static fn ( Unit $unit ): array => array_filter( $assignments, array( $unit, 'has' ) ), $units );
		$wrong = array();
		$found = 0;
		foreach ( $units as $index => $unit ) {
			foreach ( $units as $other => $part ) {
				$expected = array() === array_diff_key( $has[ $other ], $has[ $index ] );
				$found   += (int) $expected;
				if ( $expected !== $unit->contains( $part ) ) {
					$wrong[] = wp_json_encode( array( $unit, $part, $expected ) );
				}
			}
		}
		$this->assertSame( array(), $wrong );
		$this->assertGreaterThan( 1000, $found );
	}

	public function test_people_come_by_name_and_in_pages(): void {
		$sales = Departments::add();
		$ids   = array();
		foreach ( array( 'Cem', 'Ann', 'Ben' ) as $name ) {
			$ids[ $name ] = self::factory()->user->create( array( 'display_name' => $name ) );
			Assignments::add( $ids[ $name ], array( 'department' => $sales ) );
		}
		$find = static fn ( int $page ): array => People::find( array( new Unit( array( $sales ) ) ), $page, 2 );
		$this->assertSame(
			array(
				'ids'   => array( $ids['Ann'], $ids['Ben'] ),
				'total' => 3,
			),
			$find( 1 )
		);
		$this->assertSame( array( $ids['Cem'] ), $find( 2 )['ids'] );
		$this->assertSame(
			array(
				'ids'   => array(),
				'total' => 3,
			),
			$find( PHP_INT_MAX >> 2 )
		);
	}

	public function test_a_list_is_filtered_counted_and_sorted(): void {
		$ann   = self::factory()->user->create(
			array(
				'display_name' => 'Ann 100%',
				'user_email'   => 'secret@example.org',
			)
		);
		$ben   = self::factory()->user->create( array( 'display_name' => 'Ben' ) );
		$sales = Departments::add();
		$place = Locations::add();
		$lead  = Departments::add_position();
		$ended = Assignments::add(
			$ben,
			array(
				'department' => $sales,
				'last_day'   => '2020-12-31',
			)
		)->id;
		$now   = Assignments::add(
			$ann,
			array(
				'department' => $sales,
				'location'   => $place,
				'position'   => $lead,
				'first_day'  => '2021-01-01',
			)
		)->id;
		$later = Assignments::add(
			$ben,
			array(
				'location'  => $place,
				'first_day' => '2199-01-01',
			)
		)->id;
		$ids   = static fn ( array $filters, string $by = 'person', bool $is_up = true ): array => array_column( Query::find( array( Scope::organization() ), $filters, 1, 20, $by, $is_up )['items'], 'id' );
		$this->assertSame( array( $now, $ended, $later ), $ids( array() ) );
		$this->assertSame( array( $ended, $later, $now ), $ids( array(), 'person', false ) );
		$this->assertSame( array( $later, $now, $ended ), $ids( array(), 'first_day', false ) );
		$this->assertSame( array( $ended, $later ), $ids( array( 'user' => $ben ) ) );
		$this->assertSame( array( $now, $ended ), $ids( array( 'departments' => array( $sales ) ) ) );
		$this->assertSame( array( $later ), $ids( array( 'departments' => array( 0 ) ) ) );
		$this->assertSame( array(), $ids( array( 'departments' => array() ) ) );
		$this->assertSame( array( $now, $later ), $ids( array( 'location' => $place ) ) );
		$this->assertSame( array( $ended ), $ids( array( 'location' => 0 ) ) );
		$this->assertSame( array( $now ), $ids( array( 'position' => $lead ) ) );
		$this->assertSame( array( array( $now ), array( $later ), array( $ended ) ), array_map( static fn ( Status $status ): array => $ids( array( 'status' => $status ) ), Status::cases() ) );
		$this->assertSame(
			array(
				'current' => 0,
				'future'  => 1,
				'ended'   => 1,
			),
			Query::count_by_status(
				array( Scope::organization() ),
				array(
					'user'   => $ben,
					'status' => Status::Ended,
				)
			)
		);

		$this->assertSame( array( $now ), $ids( array( 'search' => '100%' ) ) );
		$this->assertSame( array(), $ids( array( 'search' => '1%0' ) ), 'A percent sign is no wildcard.' );
		$this->assertSame( array(), $ids( array( 'search' => 'secret@' ) ), 'Addresses only for those who may see them.' );
		wp_set_current_user( Grants::administrator() );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		$this->assertSame( array( $now ), $ids( array( 'search' => 'secret@' ) ) );
	}

	public function test_the_status_in_a_list_is_that_of_the_assignment(): void {
		$person = self::factory()->user->create();
		foreach ( array( -400, -1, 0, 1, 400 ) as $key => $first ) {
			foreach ( array( 0, 1, null ) as $length ) {
				Assignments::add(
					$person,
					array(
						'department' => Departments::add( "Department $key $length" . (int) is_null( $length ) ),
						'first_day'  => Assignments::day( $first ),
						'last_day'   => null === $length ? '' : Assignments::day( $first + $length ),
					)
				);
			}
		}
		$time = time();
		foreach ( Status::cases() as $status ) {
			$expected = array_column( array_filter( Reader::read( array( $person ) ), static fn ( Assignment $it ): bool => $status === $it->status( $time ) ), 'id' );
			$found    = array_column( Query::find( array( Scope::organization() ), array( 'status' => $status ), 1, 100 )['items'], 'id' );
			$this->assertNotEmpty( $expected );
			$this->assertEqualsCanonicalizing( $expected, $found );
		}
	}

	public function test_a_database_that_does_not_answer_is_no_nobody(): void {
		$units    = array( new Unit( array( 1 ) ) );
		$all      = array( Scope::organization() );
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$answers = array( People::find( $units ), People::count( $units ), Query::find( $all, array(), 1, 20 ), Query::count_by_status( $all, array() ) );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		foreach ( $answers as $key => $answer ) {
			$this->assertInstanceOf( WP_Error::class, $answer, "Answer $key" );
		}
	}

	public function test_the_number_of_queries_does_not_grow(): void {
		$sales = Departments::add();
		$units = array( new Unit( array( $sales ) ), new Unit( array( $sales ), array( 1 ) ) );
		$ask   = static function () use ( $units ): void {
			People::find( $units );
			People::count( $units );
			Query::find( array( Scope::organization() ), array(), 1, 20 );
		};
		Departments::assign( $sales, 0, 3 );
		$few = Query_Count::of( $ask );
		Departments::assign( $sales, 1, 300 );
		$this->assertSame( array(), Query_Count::grown( $few, Query_Count::of( $ask ) ) );
	}
}
