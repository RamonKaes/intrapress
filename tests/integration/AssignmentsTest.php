<?php
/**
 * Tests for assignments.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments as Reader;
use IntraPress\Assignments\Days;
use IntraPress\Assignments\Editor;
use IntraPress\Assignments\Rules;
use IntraPress\Assignments\Status;
use IntraPress\Database\Schema;
use IntraPress\Locations\Field;
use IntraPress\Options;
use IntraPress\Organization\Archive;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers which assignments are possible, when they hold, and what changes do.
 *
 * @covers \IntraPress\Assignments\Assignment
 * @covers \IntraPress\Assignments\Assignments
 * @covers \IntraPress\Assignments\Days
 * @covers \IntraPress\Assignments\Editor
 * @covers \IntraPress\Assignments\Rules
 * @covers \IntraPress\Assignments\Status
 * @covers \IntraPress\Audit\Assignment_Changes
 * @covers \IntraPress\Database\Lock
 */
final class AssignmentsTest extends WP_UnitTestCase {

	/**
	 * Person who is assigned.
	 *
	 * @var int
	 */
	private int $person;

	/**
	 * Department.
	 *
	 * @var int
	 */
	private int $sales;

	/**
	 * Location.
	 *
	 * @var int
	 */
	private int $hamburg;

	public function set_up(): void {
		parent::set_up();
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->person  = self::factory()->user->create();
		$this->sales   = Departments::add( 'Sales' );
		$this->hamburg = Locations::add( array( Field::Time_Zone->value => 'Europe/Berlin' ) );
	}

	/**
	 * Holds that something was refused, and why.
	 *
	 * @param string $field  Field it is about.
	 * @param int    $status Status.
	 * @param mixed  $result Result.
	 * @param string $says   Text for a failure.
	 */
	private function assert_refused( string $field, int $status, mixed $result, string $says = '' ): void {
		$this->assertInstanceOf( WP_Error::class, $result, $says );
		$this->assertSame( array( $status, array( $field ) ), array( $result->get_error_data()['status'], array_keys( $result->get_error_data()['params'] ) ), $says . $result->get_error_message() );
	}

	/**
	 * Adds an assignment to Sales in Hamburg, or tries to.
	 *
	 * @param array<string, mixed> $values Other values.
	 * @return Assignment|WP_Error
	 */
	private function add( array $values = array() ): Assignment|WP_Error {
		return Editor::add(
			$values + array(
				'user'       => $this->person,
				'department' => $this->sales,
				'location'   => $this->hamburg,
				'first_day'  => '2020-01-01',
			)
		);
	}

	public function test_values_have_one_form(): void {
		$good = array(
			'user'      => '7',
			'first_day' => '2024-02-29',
		);
		$this->assertSame(
			array(
				'user'       => 7,
				'department' => 0,
				'location'   => 0,
				'position'   => 0,
				'main_task'  => false,
				'first_day'  => '2024-02-29',
				'last_day'   => '',
			),
			Rules::values( $good )
		);
		$wrong = array(
			'user'       => array( -1, '1.0', 'x', '', array(), 1.5, true, '99999999999999999999' ),
			'department' => array( -1, 'x', array( 1 ) ),
			'location'   => array( '-1', 'all' ),
			'position'   => array( false ),
			'main_task'  => array( 1, '1', 'yes', array() ),
			'first_day'  => array( '', '2023-02-29', '2024-2-29', '29.02.2024', '2024-02-29 00:00:00', "2024-02-29\n", '1899-12-31', '2200-01-01', '0000-00-00', 20240229, array(), "\xff" ),
			'last_day'   => array( '2024-02-28', '2024-13-01', 'open', 0, false, array(), '2200-01-01' ),
		);
		foreach ( $wrong as $field => $values ) {
			foreach ( $values as $value ) {
				$this->assert_refused( $field, 400, Rules::values( array( $field => $value ) + $good ), $field . ' ' . wp_json_encode( $value, JSON_PARTIAL_OUTPUT_ON_ERROR ) . ': ' );
			}
		}
	}

	public function test_only_two_kinds_are_possible(): void {
		$position = Departments::add_position();
		$this->assertInstanceOf( Assignment::class, $this->add() );
		$this->assertInstanceOf(
			Assignment::class,
			$this->add(
				array(
					'location' => 0,
					'position' => $position,
				)
			),
			'All locations, and the same department at one of them.'
		);
		$this->assertInstanceOf( Assignment::class, $this->add( array( 'position' => $position ) ), 'Two positions at one place.' );
		$this->assertInstanceOf( Assignment::class, $this->add( array( 'department' => 0 ) ) );

		$main = array(
			'department' => 0,
			'first_day'  => '2010-01-01',
			'last_day'   => '2010-12-31',
		);
		$this->assert_refused( 'location', 400, $this->add( array( 'location' => 0 ) + $main ) );
		$this->assert_refused( 'position', 400, $this->add( array( 'position' => $position ) + $main ) );
		$this->assert_refused( 'main_task', 400, $this->add( array( 'main_task' => true ) + $main ) );
		$this->assert_refused( 'user', 400, $this->add( array( 'user' => 0 ) ) );
		$this->assert_refused( 'user', 400, $this->add( array( 'user' => 999999 ) ) );
		// A term and a post, but of another kind.
		$this->assert_refused( 'department', 400, $this->add( array( 'department' => $position ) ) );
		$this->assert_refused( 'position', 400, $this->add( array( 'position' => $this->sales ) ) );
		$this->assert_refused( 'location', 400, $this->add( array( 'location' => self::factory()->post->create() ) ) );
	}

	public function test_days_of_the_same_work_do_not_overlap(): void {
		$dates = static fn ( string $first, string $last ): array => array(
			'first_day' => $first,
			'last_day'  => $last,
		);
		foreach ( array( $this->sales, 0 ) as $department ) {
			$kind = array( 'department' => $department );
			$this->assertInstanceOf( Assignment::class, $this->add( $kind + $dates( '2020-03-01', '2020-03-31' ) ) );
			foreach ( array(
				array( '2020-03-01', '2020-03-31' ),
				array( '2020-03-31', '2020-04-30' ),
				array( '2020-02-01', '2020-03-01' ),
				array( '2020-01-01', '' ),
				array( '2020-03-10', '2020-03-10' ),
			) as list( $first, $last ) ) {
				$this->assert_refused( 'first_day', 409, $this->add( $kind + $dates( $first, $last ) ), "$first to $last: " );
			}
			$this->assertInstanceOf( Assignment::class, $this->add( $kind + $dates( '2020-04-01', '' ) ), 'The day after.' );
			$this->assertInstanceOf( Assignment::class, $this->add( $kind + $dates( '2020-02-29', '2020-02-29' ) ), 'The day before.' );
		}
		$munich = Locations::add();
		$this->assert_refused(
			'first_day',
			409,
			$this->add(
				array(
					'department' => 0,
					'location'   => $munich,
				) + $dates( '2030-01-01', '' )
			),
			'Another main location: '
		);
		$this->assertInstanceOf( Assignment::class, $this->add( array( 'location' => $munich ) + $dates( '2030-01-01', '' ) ), 'Another task.' );
		$this->assertInstanceOf( Assignment::class, $this->add( array( 'user' => 1 ) + $dates( '2020-03-01', '' ) ), 'Another person.' );
	}

	public function test_only_what_is_active_can_be_chosen_and_what_is_kept_is_not_asked_again(): void {
		$position = Departments::add_position();
		$it       = $this->add( array( 'position' => $position ) );
		wp_trash_post( $this->hamburg );
		update_term_meta( $this->sales, Archive::KEY, true );
		update_term_meta( $position, Archive::KEY, true );

		$other = array(
			'user'       => 1,
			'location'   => 0,
			'position'   => 0,
			'department' => Departments::add( 'IT' ),
		);
		$this->assert_refused( 'location', 400, $this->add( array( 'location' => $this->hamburg ) + $other ) );
		$this->assert_refused( 'location', 400, $this->add( array( 'location' => Locations::add( array(), array( 'post_status' => 'draft' ) ) ) + $other ) );
		$this->assert_refused( 'department', 400, $this->add( array( 'department' => $this->sales ) + $other ) );
		$this->assert_refused( 'position', 400, $this->add( array( 'position' => $position ) + $other ) );

		$this->assertInstanceOf( Assignment::class, Editor::change( $it->id, array( 'last_day' => '2020-06-30' ) ), 'It can still be ended.' );
		update_term_meta( $this->sales, Archive::KEY, false );
		$this->assertInstanceOf( Assignment::class, $this->add( array( 'department' => $this->sales ) + $other ), 'And be taken back.' );
	}

	public function test_a_department_has_to_exist_at_the_location(): void {
		$munich = Locations::add();
		$here   = Departments::add( 'Warehouse', 0, array( 'locations' => array( $this->hamburg ) ) );
		$all    = Departments::add( 'IT', 0, array( 'locations' => array( 0 ) ) );

		$this->assert_refused(
			'location',
			400,
			$this->add(
				array(
					'department' => $here,
					'location'   => $munich,
				)
			)
		);
		foreach ( array( array( $here, $this->hamburg ), array( $here, 0 ), array( $all, $munich ), array( $this->sales, $munich ) ) as list( $department, $location ) ) {
			$added = $this->add(
				array(
					'department' => $department,
					'location'   => $location,
				)
			);
			$this->assertInstanceOf( Assignment::class, $added );
		}
		// The department leaves the location of somebody who works there.
		update_term_meta( $this->sales, \IntraPress\Organization\Department_Field::Locations->key(), array( $this->hamburg ) );
		$this->assertInstanceOf( Assignment::class, Editor::change( $added->id, array( 'main_task' => true ) ) );
		$this->assert_refused( 'location', 400, $this->add( array( 'location' => $munich ) ) );
	}

	/**
	 * Returns days with the moments they begin and end at.
	 *
	 * @return array<string, array{string, string, string, string}>
	 */
	public function data_days(): array {
		return array(
			'winter'                       => array( 'Europe/Berlin', '2027-01-01', '2026-12-31 23:00:00', '2027-01-01 23:00:00' ),
			'summer'                       => array( 'Europe/Berlin', '2027-07-01', '2027-06-30 22:00:00', '2027-07-01 22:00:00' ),
			'the clock goes forward'       => array( 'Europe/Berlin', '2027-03-28', '2027-03-27 23:00:00', '2027-03-28 22:00:00' ),
			'the clock goes back'          => array( 'Europe/Berlin', '2027-10-31', '2027-10-30 22:00:00', '2027-10-31 23:00:00' ),
			'without midnight'             => array( 'Africa/Cairo', '2026-04-24', '2026-04-23 22:00:00', '2026-04-24 21:00:00' ),
			'with two midnights'           => array( 'America/Havana', '2024-11-03', '2024-11-03 04:00:00', '2024-11-04 05:00:00' ),
			'the day before two midnights' => array( 'America/Havana', '2024-11-02', '2024-11-02 04:00:00', '2024-11-03 04:00:00' ),
			'far ahead'                    => array( 'Pacific/Kiritimati', '2027-01-01', '2026-12-31 10:00:00', '2027-01-01 10:00:00' ),
			'a day that was left out'      => array( 'Pacific/Apia', '2011-12-30', '2011-12-30 10:00:00', '2011-12-30 10:00:00' ),
		);
	}

	/**
	 * Both days count, whatever the clock does.
	 *
	 * @dataProvider data_days
	 *
	 * @param string $zone  Time zone of the location.
	 * @param string $day   First and last day.
	 * @param string $start First moment.
	 * @param string $end   Moment after the last one.
	 */
	public function test_a_day_begins_and_ends_at_the_location( string $zone, string $day, string $start, string $end ): void {
		$it = $this->add(
			array(
				'location'  => Locations::add( array( Field::Time_Zone->value => $zone ) ),
				'first_day' => $day,
				'last_day'  => $day,
			)
		);
		$this->assertSame( array( $start, $end ), array( $it->starts_at, $it->ends_at ) );
		$begins = strtotime( "$start UTC" );
		$ends   = strtotime( "$end UTC" );
		$this->assertSame( Status::Future, $it->status( $begins - 1 ) );
		$this->assertSame( Status::Ended, $it->status( $ends ) );
		if ( $begins < $ends ) {
			$this->assertSame( array( Status::Current, Status::Current ), array( $it->status( $begins ), $it->status( $ends - 1 ) ) );
		}
	}

	public function test_without_a_location_the_time_zone_of_the_site_counts(): void {
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->assertSame( '2026-12-31 15:00:00', $this->add( array( 'location' => 0 ) + array( 'first_day' => '2027-01-01' ) )->starts_at );
		$this->assertSame( '2026-12-31 15:00:00', $this->add( array( 'location' => Locations::add() ) + array( 'first_day' => '2027-01-01' ) )->starts_at, 'A location without one.' );
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', '5.75' );
		$this->assertSame( '05:45', substr( Days::zone( 0 )->getName(), 1 ) );
		$this->assertSame( '2026-12-31 18:15:00', $this->add( array( 'location' => 0 ) + array( 'first_day' => '2027-01-01' ) + array( 'user' => 1 ) )->starts_at );
	}

	public function test_it_begins_and_ends_without_a_write(): void {
		$old    = $this->add( array( 'last_day' => '2026-12-31' ) );
		$new    = $this->add(
			array(
				'location'  => 0,
				'first_day' => '2027-01-01',
			)
		);
		$before = strtotime( '2026-12-31 22:59:59 UTC' );
		$ids    = fn ( int $time ): array => array_column( Reader::current( $this->person, $time ), 'id' );
		$this->assertSame( array( $old->id ), $ids( $before ) );
		$this->assertSame( array( $new->id ), $ids( $before + 1 ) );
		$this->assertSame(
			array(),
			Query_Count::of( static fn (): null => null )
		);
		Reader::of( $this->person );
		$queries = $GLOBALS['wpdb']->num_queries;
		$ids( $before );
		$ids( $before + 1 );
		$this->assertSame( $queries, $GLOBALS['wpdb']->num_queries, 'Both answers come from the cache.' );
	}

	public function test_there_is_exactly_one_main_task_and_one_main_location(): void {
		$at   = static fn ( string $day ): int => strtotime( "$day 12:00 UTC" );
		$main = fn ( string $day ): ?int => Reader::main_task( Reader::read( array( $this->person ) ), $at( $day ) )?->id;
		$this->assertNull( $main( '2020-01-01' ) );

		$place = $this->add( array( 'department' => 0 ) );
		$this->assertNull( $main( '2020-01-01' ), 'The main location is no task.' );
		$first  = $this->add( array( 'first_day' => '2020-01-01' ) );
		$second = $this->add(
			array(
				'location'  => 0,
				'first_day' => '2020-02-01',
			)
		);
		$this->assertSame( $first->id, $main( '2020-03-01' ), 'Without a mark the one that began first.' );
		$third = $this->add(
			array(
				'department' => Departments::add( 'IT' ),
				'first_day'  => '2020-03-01',
				'main_task'  => true,
			)
		);
		$this->assertSame( array( $first->id, $third->id ), array( $main( '2020-02-15' ), $main( '2020-03-01' ) ) );

		Editor::change( $second->id, array( 'main_task' => true ) );
		$this->assertSame( array( $second->id ), array_column( array_filter( Reader::read( array( $this->person ) ), static fn ( Assignment $it ): bool => $it->is_primary ), 'id' ), 'The mark moves.' );

		$next = $this->add(
			array(
				'department' => Departments::add( 'HR' ),
				'first_day'  => '2199-01-01',
				'main_task'  => true,
			)
		);
		$this->assertSame( array( $second->id, $next->id ), array( $main( '2198-12-30' ), $main( '2199-01-02' ) ), 'From its first day on.' );
		Editor::delete( $second->id );
		$this->assertSame( $first->id, $main( '2020-03-01' ) );

		$this->assertSame( $place->id, Reader::main_location( Reader::read( array( $this->person ) ), $at( '2020-01-01' ) )?->id );
		$this->assertNull( Reader::main_location( Reader::read( array( $this->person ) ), $at( '2019-01-01' ) ) );
	}

	public function test_after_a_move_to_the_east_the_new_main_location_counts(): void {
		$old  = $this->add( array( 'department' => 0 ) );
		$new  = Editor::transfer(
			$old->id,
			array(
				'location'  => Locations::add( array( Field::Time_Zone->value => 'Asia/Tokyo' ) ),
				'first_day' => '2027-01-01',
			)
		);
		$list = Reader::read( array( $this->person ) );
		$this->assertCount( 2, array_filter( $list, static fn ( Assignment $it ): bool => $it->holds_at( strtotime( '2026-12-31 16:00 UTC' ) ) ), 'It is January in Tokyo and December in Hamburg.' );
		$this->assertSame( $new->id, Reader::main_location( $list, strtotime( '2026-12-31 16:00 UTC' ) )?->id );
	}

	public function test_a_transfer_keeps_the_past(): void {
		$munich = Locations::add();
		$old    = $this->add( array( 'main_task' => true ) );
		$new    = Editor::transfer(
			$old->id,
			array(
				'location'  => $munich,
				'first_day' => '2021-01-01',
			)
		);
		$this->assertSame( array( "$this->sales at $this->hamburg as 0: 2020-01-01 to 2020-12-31 main", "$this->sales at $munich as 0: 2021-01-01 to open main" ), Assignments::of( $this->person ) );
		$this->assertSame( $new->id, Reader::main_task( Reader::of( $this->person ), time() )?->id );

		// One with an end that comes later than the transfer ends earlier, one that ended before keeps its end.
		$ends = $this->add(
			array(
				'department' => Departments::add( 'IT' ),
				'last_day'   => '2199-06-30',
			)
		);
		Editor::transfer(
			$ends->id,
			array(
				'location'  => $munich,
				'first_day' => '2199-12-01',
			)
		);
		$this->assertSame( '2199-06-30', Reader::get( $ends->id )?->last_day );

		$this->assert_refused( 'department', 400, Editor::transfer( $new->id, array( 'first_day' => '2022-01-01' ) ), 'The same work: ' );
		$this->assert_refused(
			'first_day',
			400,
			Editor::transfer(
				$new->id,
				array(
					'location'  => 0,
					'first_day' => '2021-01-01',
				)
			),
			'It would have ended before it began: '
		);
		$this->assert_refused(
			'department',
			400,
			Editor::transfer(
				$new->id,
				array(
					'department' => 0,
					'first_day'  => '2022-01-01',
				)
			)
		);
		$this->assert_refused(
			'',
			409,
			Editor::transfer(
				$old->id,
				array(
					'location'  => 0,
					'first_day' => '2022-01-01',
				)
			),
			'It is over: '
		);
	}

	public function test_a_refused_transfer_changes_nothing(): void {
		$old = $this->add();
		$this->add( array( 'location' => 0 ) );
		$before = Assignments::of( $this->person );
		Log_Data::clear();
		$values = array(
			'location'  => 0,
			'first_day' => '2021-01-01',
		);
		$this->assert_refused( 'first_day', 409, Editor::transfer( $old->id, $values ) );
		$this->assertSame( $before, Assignments::of( $this->person ) );

		// The new one is stored, but the old one cannot be ended.
		$values['location'] = Locations::add();
		$break              = static fn ( string $query ): string => 1 === preg_match( '/^UPDATE .*intrapress_assignments/', $query ) ? 'UPDATE NOTHING' : $query;
		$suppress           = $GLOBALS['wpdb']->suppress_errors();
		add_filter( 'query', $break );
		$result = Editor::transfer( $old->id, $values );
		remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		$this->assertSame( 'intrapress_assignment_not_written', $result->get_error_code() );
		$this->assertSame( $before, Assignments::of( $this->person ) );
		$this->assertSame( array(), preg_grep( '/^assignment/', Log_Data::lines() ) );
	}

	public function test_a_change_of_somebody_else_is_noticed(): void {
		$it    = $this->add();
		$state = $it->state();
		$this->assertInstanceOf( Assignment::class, Editor::change( $it->id, array( 'last_day' => '2030-01-01' ), $state ) );
		foreach ( array(
			Editor::change( $it->id, array( 'last_day' => '2031-01-01' ), $state ),
			Editor::delete( $it->id, $state ),
			Editor::transfer(
				$it->id,
				array(
					'location'  => 0,
					'first_day' => '2021-01-01',
				),
				$state
			),
		) as $late ) {
			$this->assertSame( array( 'intrapress_assignment_changed', 409 ), array( $late->get_error_code(), $late->get_error_data()['status'] ) );
		}
		$this->assertSame( '2030-01-01', Reader::get( $it->id )?->last_day );
		Editor::delete( $it->id );
		$this->assertSame( 404, Editor::change( $it->id, array() )->get_error_data()['status'] );
		$this->assertSame( 404, Editor::delete( $it->id )->get_error_data()['status'] );
	}

	public function test_person_and_kind_stay(): void {
		$it = $this->add();
		$this->assertSame( $this->person, Editor::change( $it->id, array( 'user' => 1 ) )->user_id );
		$this->assert_refused( 'department', 400, Editor::change( $it->id, array( 'department' => 0 ) ) );
		$main = $this->add( array( 'department' => 0 ) );
		$this->assert_refused( 'department', 400, Editor::change( $main->id, array( 'department' => $this->sales ) ) );
	}

	public function test_every_change_is_recorded_and_a_beginning_is_not(): void {
		$munich = Locations::add();
		Log_Data::clear();
		$it = $this->add( array( 'main_task' => true ) );
		Editor::change( $it->id, array() );
		Editor::transfer(
			$it->id,
			array(
				'location'  => $munich,
				'first_day' => '2021-01-01',
			)
		);
		$main = $this->add(
			array(
				'department' => 0,
				'first_day'  => '2199-01-01',
			)
		);
		Editor::delete( $main->id );

		$place = '"department":%d,"location":%d';
		$here  = sprintf( $place, $this->sales, $this->hamburg );
		$there = sprintf( $place, $this->sales, $munich );
		$home  = sprintf( $place, 0, $this->hamburg );
		$this->assertSame(
			array(
				"assignment_added $this->person >{{$here},\"position\":0,\"main_task\":true,\"first_day\":\"2020-01-01\",\"last_day\":\"\"}",
				"assignment_changed $this->person {\"last_day\":\"\"}>{\"last_day\":\"2020-12-31\"}",
				"assignment_added $this->person >{{$there},\"position\":0,\"main_task\":true,\"first_day\":\"2021-01-01\",\"last_day\":\"\"}",
				"assignment_added $this->person >{{$home},\"first_day\":\"2199-01-01\",\"last_day\":\"\"}",
				"assignment_deleted $this->person {{$home},\"first_day\":\"2199-01-01\",\"last_day\":\"\"}>",
			),
			Log_Data::lines(),
			'Saving without a change is none.'
		);
	}

	public function test_a_database_that_does_not_answer_is_no_empty_list(): void {
		$it       = $this->add();
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		wp_cache_flush();
		$answers = array( Reader::of( $this->person ), Reader::current( $this->person ), Reader::prime( array( $this->person ) ), Reader::get( $it->id ), Reader::with_ids( array( $it->id ) ), $this->add( array( 'location' => 0 ) ), Editor::change( $it->id, array() ), Editor::delete( $it->id ), Editor::delete_all_of( $this->person ) );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		foreach ( $answers as $key => $answer ) {
			$this->assertInstanceOf( WP_Error::class, $answer, "Answer $key" );
			$this->assertSame( 500, $answer->get_error_data()['status'] );
		}
		// What exists cannot be found out either.
		foreach ( array( 'term_taxonomy', 'posts', is_multisite() ? 'usermeta' : 'users' ) as $table ) {
			$break = static fn ( string $query ): string => 1 === preg_match( '/^SELECT (COUNT\(\*\)|post_status) FROM `\w*' . $table . '`/', $query ) ? 'SELECT NOTHING FROM' : $query;
			add_filter( 'query', $break );
			$this->assertSame( 'intrapress_assignment_unknown', $this->add( array( 'first_day' => '2010-01-01' ) + array( 'last_day' => '2010-01-01' ) )->get_error_code(), $table );
			remove_filter( 'query', $break );
		}
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		$this->assertCount( 1, Reader::of( $this->person ), 'And no error was kept in the cache.' );
	}

	public function test_no_change_goes_past_the_lock_of_somebody_else(): void {
		global $wpdb;
		$it   = $this->add();
		$lock = array( 'option_name' => Options::ORGANIZATION_LOCK );
		$wpdb->update( $wpdb->options, array( 'option_value' => ( time() + 60 ) . ' other' ), $lock );
		$this->assertSame( 503, Editor::delete( $it->id )->get_error_data()['status'] );
		$this->assertNotNull( Reader::get( $it->id ) );

		// The one that had it died.
		$wpdb->update( $wpdb->options, array( 'option_value' => ( time() - 1 ) . ' other' ), $lock );
		$this->assertInstanceOf( Assignment::class, Editor::delete( $it->id ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, Options::ORGANIZATION_LOCK ) ) );
	}

	public function test_many_people_cost_one_query_and_the_next_time_none(): void {
		$people = self::factory()->user->create_many( 5 );
		foreach ( $people as $person ) {
			$this->add( array( 'user' => $person ) );
		}
		$read = static function () use ( $people ): void {
			Reader::prime( $people );
			array_map( array( Reader::class, 'of' ), $people );
			Reader::prime( $people );
		};
		$this->assertSame( 1, array_sum( Query_Count::of( $read ) ) );
		$this->add(
			array(
				'user'     => $people[0],
				'location' => 0,
			)
		);
		$this->assertCount( 2, Reader::of( $people[0] ), 'A change is seen at once.' );
	}

	public function test_what_is_in_use_stays_and_only_once_can_it_be_stored(): void {
		$it = $this->add( array( 'last_day' => '2020-01-31' ) );
		$this->assertFalse( wp_delete_post( $this->hamburg, true ) );
		$this->assertSame( \IntraPress\Organization\Obstacle::Assignments, \IntraPress\Organization\Term_Deletion::obstacle( $this->sales, 'intrapress_department' ) );
		Editor::delete( $it->id );
		$this->assertNotFalse( wp_delete_post( $this->hamburg, true ) );
		$this->assertTrue( wp_delete_term( $this->sales, 'intrapress_department' ) );
		$this->assertSame( '0', $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i', Schema::table( 'assignments' ) ) ) );
	}
}
