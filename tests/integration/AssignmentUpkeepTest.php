<?php
/**
 * Tests for what happens to assignments when something else changes.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments as Reader;
use IntraPress\Assignments\Editor;
use IntraPress\Assignments\Privacy;
use IntraPress\Assignments\Upkeep;
use IntraPress\Database\Schema;
use IntraPress\Locations\Field;
use IntraPress\Options;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Departments as Type;
use IntraPress\Organization\Positions;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_UnitTestCase;
use const IntraPress\PLUGIN_FILE;

/**
 * Covers deleted accounts, time zones, the daily event, the privacy tools, and archived departments and positions.
 *
 * @covers \IntraPress\Assignments\Upkeep
 * @covers \IntraPress\Assignments\Privacy
 * @covers \IntraPress\Assignments\Labels
 * @covers \IntraPress\Organization\Archive
 */
final class AssignmentUpkeepTest extends WP_UnitTestCase {

	/**
	 * Person who is assigned.
	 *
	 * @var int
	 */
	private int $person;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->person = self::factory()->user->create( array( 'user_email' => 'ann@example.org' ) );
	}

	/**
	 * Returns the moments of the only assignment of the person.
	 *
	 * @return array{string, ?string}
	 */
	private function moments(): array {
		$it = Reader::read( array( $this->person ) )[0];

		return array( $it->starts_at, $it->ends_at );
	}

	/**
	 * On a single site.
	 *
	 * @group ms-excluded
	 */
	public function test_assignments_go_with_the_account_whoever_inherits_the_contents(): void {
		$heir = self::factory()->user->create();
		$it   = Assignments::add( $this->person, array( 'department' => Departments::add() ) );
		$kept = Assignments::add( $heir, array( 'department' => $it->department_id ) );
		Log_Data::clear();
		wp_delete_user( $this->person, $heir );

		$this->assertSame( array(), Reader::of( $this->person ) );
		$this->assertSame( array( $kept->id ), array_column( Reader::of( $heir ), 'id' ) );
		$this->assertCount( 1, preg_grep( "/^assignment_deleted $this->person /", Log_Data::lines() ) );
	}

	/**
	 * On a network.
	 *
	 * @group ms-required
	 */
	public function test_assignments_go_with_the_membership_of_the_site_only(): void {
		$here  = Assignments::add( $this->person, array( 'department' => Departments::add() ) );
		$other = self::factory()->blog->create();
		switch_to_blog( $other );
		\IntraPress\Database\Installer::maybe_upgrade();
		add_user_to_blog( $other, $this->person, 'subscriber' );
		$there = Assignments::add( $this->person, array( 'department' => Departments::add() ) );
		restore_current_blog();

		remove_user_from_blog( $this->person, $other );
		$this->assertSame( array( $here->id ), array_column( Reader::of( $this->person ), 'id' ) );
		switch_to_blog( $other );
		$this->assertSame( array(), Reader::of( $this->person ) );
		$this->assertInstanceOf( WP_Error::class, Editor::add( array( 'user' => $this->person ) + $there->values() ), 'Who is no member cannot be assigned.' );
		restore_current_blog();

		wpmu_delete_user( $this->person );
		$this->assertSame( array(), Reader::of( $this->person ) );
	}

	public function test_what_was_missed_is_made_up_for_once_a_day(): void {
		global $wpdb;
		$it = Assignments::add( $this->person, array( 'department' => Departments::add() ) );
		// Past the hooks, as while the plugin is off.
		if ( is_multisite() ) {
			$wpdb->delete(
				$wpdb->usermeta,
				array(
					'user_id'  => $this->person,
					'meta_key' => $wpdb->get_blog_prefix() . 'capabilities', // phpcs:ignore WordPress.DB.SlowDBQuery -- A single row.
				)
			);
		} else {
			$wpdb->delete( $wpdb->users, array( 'ID' => $this->person ) );
		}
		$other = Assignments::add( self::factory()->user->create(), array( 'department' => $it->department_id ) );
		do_action( Upkeep::CRON_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- The event.
		$this->assertSame( array(), Reader::of( $this->person ) );
		$this->assertNotNull( Reader::get( $other->id ) );
	}

	public function test_the_event_is_there_once_and_ends_with_the_plugin(): void {
		wp_clear_scheduled_hook( Upkeep::CRON_HOOK );
		Upkeep::schedule();
		$next = wp_next_scheduled( Upkeep::CRON_HOOK );
		Upkeep::schedule();
		$this->assertSame( $next, wp_next_scheduled( Upkeep::CRON_HOOK ) );
		$this->assertSame( 'daily', wp_get_schedule( Upkeep::CRON_HOOK ) );
		do_action( 'deactivate_' . plugin_basename( PLUGIN_FILE ) );
		$this->assertFalse( wp_next_scheduled( Upkeep::CRON_HOOK ) );
	}

	public function test_the_days_stay_if_a_time_zone_changes(): void {
		$place = Locations::add( array( Field::Time_Zone->value => 'Europe/Berlin' ) );
		$it    = Assignments::add(
			$this->person,
			array(
				'department' => Departments::add(),
				'location'   => $place,
				'first_day'  => '2027-01-01',
				'last_day'   => '2027-06-30',
			)
		);
		Reader::of( $this->person );
		Log_Data::clear();
		update_post_meta( $place, Field::Time_Zone->key(), 'Asia/Tokyo' );
		$this->assertSame( array( '2026-12-31 15:00:00', '2027-06-30 15:00:00' ), $this->moments() );
		$this->assertSame( '2026-12-31 15:00:00', Reader::of( $this->person )[0]->starts_at, 'Also in the cache.' );
		delete_post_meta( $place, Field::Time_Zone->key() );
		$this->assertSame( array( '2026-12-31 23:00:00', '2027-06-30 22:00:00' ), $this->moments(), 'That of the site again.' );
		update_option( 'timezone_string', 'America/New_York' );
		$this->assertSame( array( '2027-01-01 05:00:00', '2027-07-01 04:00:00' ), $this->moments() );
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 3 );
		$this->assertSame( array( '2026-12-31 21:00:00', '2027-06-30 21:00:00' ), $this->moments() );
		$this->assertSame( array( '2027-01-01', '2027-06-30' ), array( $it->first_day, Reader::get( $it->id )?->last_day ) );
		$this->assertSame( array(), preg_grep( '/^assignment/', Log_Data::lines() ), 'Nobody has changed the assignment.' );
	}

	public function test_moments_are_worked_out_again_every_day(): void {
		global $wpdb;
		Assignments::add(
			$this->person,
			array(
				'department' => Departments::add(),
				'first_day'  => '2027-01-01',
			)
		);
		$right = $this->moments();
		// As a country that changes its clocks leaves it.
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET starts_at = %s', Schema::table( 'assignments' ), '2026-12-31 22:00:00' ) );
		do_action( Upkeep::CRON_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- The event.
		$this->assertSame( $right, $this->moments() );
		$queries = $wpdb->num_queries;
		Upkeep::refresh_moments();
		$this->assertLessThan( 8, $wpdb->num_queries - $queries, 'Nothing is written if all is right.' );
	}

	/**
	 * Returns two time zones that are 24 hours apart until one of them changes its clocks, and six days around that.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public function data_zones_a_day_apart(): array {
		return array(
			'the clocks of the later one change'   => array( 'America/Adak', 'Pacific/Kiritimati', '2027-03-12' ),
			'the clocks of the earlier one change' => array( 'Pacific/Pago_Pago', 'Pacific/Apia', '2021-04-02' ),
		);
	}

	/**
	 * The same work on one day after the other: with the new time zone the moment of one day is the old moment of the next,
	 * and the key allows it only once.
	 *
	 * @dataProvider data_zones_a_day_apart
	 *
	 * @param string $west  Time zone.
	 * @param string $east  Time zone a day ahead of it.
	 * @param string $first First of the days.
	 */
	public function test_days_that_follow_each_other_can_move_either_way( string $west, string $east, string $first ): void {
		$place = Locations::add( array( Field::Time_Zone->value => $east ) );
		$sales = Departments::add();
		for ( $day = 0; $day < 6; $day++ ) {
			$date = gmdate( 'Y-m-d', strtotime( "$first UTC" ) + $day * DAY_IN_SECONDS );
			Assignments::add(
				$this->person,
				array(
					'department' => $sales,
					'location'   => $place,
					'first_day'  => $date,
					'last_day'   => $date,
				)
			);
		}
		foreach ( array( $west, $east ) as $zone ) {
			update_post_meta( $place, Field::Time_Zone->key(), $zone );
			foreach ( Reader::read( array( $this->person ) ) as $it ) {
				$this->assertEquals( Assignment::make( $it->values(), $it->id ), $it, $zone );
			}
		}
	}

	public function test_many_days_take_few_statements(): void {
		global $wpdb;
		$sales = Departments::add();
		$place = Locations::add();
		for ( $day = 0; $day < 60; $day++ ) {
			$date = gmdate( 'Y-m-d', strtotime( '2027-01-01 UTC' ) + 6 * $day * DAY_IN_SECONDS );
			Assignments::add(
				$this->person,
				array(
					'department' => $sales,
					'location'   => 0 === $day % 2 ? 0 : $place,
					'first_day'  => $date,
					'last_day'   => $date,
				)
			);
		}
		$queries = $wpdb->num_queries;
		update_option( 'timezone_string', 'America/New_York' );
		$this->assertLessThan( 40, $wpdb->num_queries - $queries );
		foreach ( Reader::read( array( $this->person ) ) as $it ) {
			$this->assertEquals( Assignment::make( $it->values(), $it->id ), $it );
		}
	}

	public function test_nothing_happens_before_the_table_has_the_days(): void {
		update_option( Options::DB_VERSION, Schema::SINCE_DAYS - 1 );
		$queries = array();
		$log     = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $log );
		Upkeep::run();
		remove_filter( 'query', $log );
		$this->assertSame( array(), preg_grep( '/intrapress_assignments/', $queries ) );
	}

	public function test_a_person_gets_all_of_their_assignments_in_an_export(): void {
		$sales = Departments::add( 'Sales & Co' );
		Assignments::add(
			$this->person,
			array(
				'department' => Departments::add( 'Field Sales', $sales ),
				'position'   => Departments::add_position( 'Team Lead', 'editor' ),
				'main_task'  => true,
				'last_day'   => '2020-12-31',
			)
		);
		Assignments::add( $this->person, array( 'location' => Locations::add( array(), array( 'post_title' => 'Hamburg' ) ) ) );
		Assignments::add( 1, array( 'department' => $sales ) );

		$exporter = apply_filters( 'wp_privacy_personal_data_exporters', array() )['intrapress-assignments']; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$export   = $exporter['callback']( 'ann@example.org', 1 );
		$this->assertTrue( $export['done'] );
		$this->assertSame(
			array(
				array(
					'Department' => 'Field Sales (Sales &amp; Co)',
					'Location'   => 'All locations',
					'Position'   => 'Team Lead',
					'Role'       => 'Editor: Waiting',
					'Main task'  => 'Yes',
					'First day'  => 'January 1, 2020',
					'Last day'   => 'December 31, 2020',
				),
				array(
					'Department' => 'Main location',
					'Location'   => 'Hamburg',
					'First day'  => 'January 1, 2020',
					'Last day'   => 'Open',
				),
			),
			array_map( static fn ( array $item ): array => array_column( $item['data'], 'value', 'name' ), $export['data'] )
		);
		$this->assertSame( array(), $exporter['callback']( 'nobody@example.org', 1 )['data'] );
	}

	public function test_an_erasure_takes_the_past_and_keeps_the_access(): void {
		$sales  = Departments::add();
		$add    = fn ( string $first, string $last ): int => Assignments::add(
			$this->person,
			array(
				'department' => $sales,
				'first_day'  => $first,
				'last_day'   => $last,
			)
		)->id;
		$add( '2010-01-01', '2010-12-31' );
		$now    = $add( '2020-01-01', '2198-12-31' );
		$later  = $add( '2199-01-01', '' );
		$eraser = apply_filters( 'wp_privacy_personal_data_erasers', array() )['intrapress-assignments']; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$result = $eraser['callback']( 'ann@example.org', 1 );
		$this->assertSame( array( true, true, true ), array( $result['items_removed'], $result['items_retained'], $result['done'] ) );
		$this->assertStringContainsString( '2 assignments', $result['messages'][0] );
		$this->assertSame( array( $now, $later ), array_column( Reader::read( array( $this->person ) ), 'id' ) );
		$this->assertFalse( $eraser['callback']( 'ann@example.org', 1 )['items_removed'] );
	}

	public function test_the_privacy_tools_stop_if_the_database_does_not_answer(): void {
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$answers = array( Privacy::export( 'ann@example.org' ), Privacy::erase( 'ann@example.org' ) );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		$this->assertContainsOnlyInstancesOf( WP_Error::class, $answers );
	}

	public function test_a_department_or_position_is_archived_and_taken_back(): void {
		wp_set_current_user( Grants::administrator() );
		foreach ( array(
			Type::NAME      => array( Departments::add(), 'departments' ),
			Positions::NAME => array( Departments::add_position(), 'positions' ),
		) as $taxonomy => list( $term_id, $route ) ) {
			$this->assertFalse( Archive::has( $term_id ) );
			$request = new \WP_REST_Request( 'POST', "/intrapress/v1/$route/$term_id" );
			$request->set_body_params( array( 'meta' => array( 'archived' => true ) ) );
			$this->assertTrue( rest_do_request( $request )->get_data()['meta']['archived'], $taxonomy );
			$this->assertTrue( Archive::has( $term_id ) );
			$request->set_body_params( array( 'meta' => array( 'archived' => false ) ) );
			$this->assertFalse( rest_do_request( $request )->get_data()['meta']['archived'] );
			$this->assertFalse( Archive::has( $term_id ) );
		}
	}
}
