<?php
/**
 * Tests for the granted roles.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Audit_Log_Screen;
use IntraPress\Assignments\Upkeep;
use IntraPress\Capabilities;
use IntraPress\Database\Installer;
use IntraPress\Database\Schema;
use IntraPress\Locations\Field;
use IntraPress\Options;
use IntraPress\Organization\Departments as Type;
use IntraPress\Permissions\Editor;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Grants as Reader;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers how a role is granted, changed and withdrawn, what is recorded, and what happens when something else changes.
 *
 * @covers \IntraPress\Permissions\Editor
 * @covers \IntraPress\Permissions\Rules
 * @covers \IntraPress\Permissions\Grant
 * @covers \IntraPress\Permissions\Grants
 * @covers \IntraPress\Permissions\Privacy
 * @covers \IntraPress\Audit\Grant_Changes
 * @covers \IntraPress\Assignments\Upkeep
 */
final class GrantsTest extends WP_UnitTestCase {

	/**
	 * Person who gets the roles.
	 *
	 * @var int
	 */
	private int $person;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->person = Grants::person( '', null, array( 'user_email' => 'ann@example.org' ) );
		Log_Data::clear();
	}

	/**
	 * Checks a refusal.
	 *
	 * @param string $field  Field it is about, empty for none.
	 * @param int    $status Status.
	 * @param mixed  $result Result.
	 */
	private function assert_refused( string $field, int $status, mixed $result ): void {
		$this->assertInstanceOf( WP_Error::class, $result );
		$this->assertSame( $status, $result->get_error_data()['status'] );
		$this->assertSame( '' === $field ? array() : array( $field ), array_keys( $result->get_error_data()['params'] ?? array() ) );
		$this->assertNotSame( '', $result->get_error_message() );
	}

	public function test_what_is_impossible_is_refused(): void {
		$sales     = Departments::add();
		$hamburg   = Locations::add();
		$elsewhere = Departments::add( 'Elsewhere', 0, array( 'locations' => array( Locations::add() ) ) );
		$all       = Scope::organization();
		$add       = fn ( string $role, Scope $scope, string $first = '2020-01-01', string $last = '' ): mixed => Editor::add( $this->person, $role, $scope, $first, $last );

		foreach ( array( '', 'invented', 'ADMINISTRATOR', Roles::EMPLOYEE ) as $role ) {
			$this->assert_refused( 'role', 400, $add( $role, $all ) );
		}
		$this->assert_refused( 'scope', 400, $add( Roles::ADMINISTRATOR, Scope::department( $sales ) ) );
		$this->assert_refused( 'scope', 400, $add( 'team_lead', $all ) );
		$this->assert_refused( 'scope', 400, $add( 'editor', Scope::person( $this->person ) ) );
		$this->assert_refused( 'scope', 400, $add( 'committee_chair', Scope::committee( 1 ) ) );
		$this->assert_refused( 'department', 400, $add( 'editor', Scope::department( 987654 ) ) );
		$this->assert_refused( 'department', 400, $add( 'editor', Scope::department( Departments::add_position() ) ) );
		$this->assert_refused( 'department', 400, $add( 'editor', Scope::team( 987654, $hamburg ) ) );
		$this->assert_refused( 'location', 400, $add( 'editor', Scope::location( 987654 ) ) );
		$this->assert_refused( 'location', 400, $add( 'editor', Scope::location( self::factory()->post->create() ) ) );
		$this->assert_refused( 'location', 400, $add( 'editor', Scope::team( $sales, 987654 ) ) );
		$this->assert_refused( 'location', 400, $add( 'editor', Scope::team( $elsewhere, $hamburg ) ) );
		foreach ( array( '', 'x', '2020-02-30', '1899-12-31', '2200-01-01', '2020-1-1', "2020-01-01\n" ) as $day ) {
			$this->assert_refused( 'first_day', 400, $add( 'editor', $all, $day ) );
		}
		foreach ( array( 'x', '2020-02-30', '2019-12-31', "2021-01-01\xFF" ) as $day ) {
			$this->assert_refused( 'last_day', 400, $add( 'editor', $all, '2020-01-01', $day ) );
		}
		foreach ( array( 0, -1, 987654 ) as $user_id ) {
			$this->assert_refused( 'user', 400, Editor::add( $user_id, 'editor', $all, '2020-01-01' ) );
		}
		$this->assertSame( array(), Reader::read( $this->person ) );
		$this->assertSame( array(), preg_grep( '/^grant/', Log_Data::lines() ) );
	}

	/**
	 * Needs a network.
	 *
	 * @group ms-required
	 */
	public function test_somebody_of_another_site_gets_no_role(): void {
		$user_id = self::factory()->user->create();
		remove_user_from_blog( $user_id, get_current_blog_id() );
		$this->assert_refused( 'user', 400, Editor::add( $user_id, 'auditor', Scope::organization(), '2020-01-01' ) );
	}

	public function test_the_same_role_is_granted_once_for_a_day(): void {
		$sales = Departments::add();
		$place = Scope::department( $sales );
		$first = Grants::add( $this->person, 'editor', $place, '2020-01-01', '2020-06-30' );
		$next  = Grants::add( $this->person, 'editor', $place, '2020-07-01' );
		foreach ( array( array( '2020-06-30', '2020-06-30' ), array( '2019-01-01', '2020-01-01' ), array( '2025-01-01', '' ), array( '2019-01-01', '' ) ) as list( $from, $to ) ) {
			$this->assert_refused( 'first_day', 409, Editor::add( $this->person, 'editor', $place, $from, $to ) );
		}
		Grants::add( $this->person, 'team_lead', $place );
		Grants::add( $this->person, 'editor', Scope::team( $sales, Locations::add() ) );
		Grants::add( Grants::person(), 'editor', $place );
		$this->assert_refused( 'first_day', 409, Editor::change( $first->id, '2020-01-01', '2020-07-01' ) );
		$this->assertInstanceOf( Grant::class, Editor::change( $next->id, '2020-07-01', '2020-12-31' ), 'It is no double of itself.' );
	}

	public function test_a_grant_says_who_granted_it_and_a_change_is_seen_at_once(): void {
		$admin = Grants::administrator();
		wp_set_current_user( $admin );
		$this->assertFalse( user_can( $this->person, Capabilities::READ_AUDIT_LOG ), 'The empty list is in the cache.' );
		$grant = Grants::add( $this->person, 'auditor' );
		$this->assertTrue( user_can( $this->person, Capabilities::READ_AUDIT_LOG ) );
		$this->assertEquals( array( $grant ), Reader::read( $this->person ) );
		$this->assertSame( $admin, $grant->granted_by );

		wp_set_current_user( 0 );
		$ended = Editor::change( $grant->id, '2020-01-01', '2020-12-31' );
		$this->assertFalse( user_can( $this->person, Capabilities::READ_AUDIT_LOG ) );
		$this->assertEquals( array( $ended ), Reader::of( $this->person ) );
		$this->assertSame( $admin, $ended->granted_by, 'Whoever ends it has not granted it.' );

		$this->assertEquals( $ended, Editor::delete( $grant->id ) );
		$this->assertSame( array(), Reader::of( $this->person ) );
		$this->assert_refused( '', 404, Editor::delete( $grant->id ) );
		$this->assert_refused( '', 404, Editor::change( $grant->id, '2020-01-01', '' ) );
	}

	public function test_every_change_is_recorded(): void {
		$sales   = Departments::add();
		$hamburg = Locations::add();
		Log_Data::clear();
		$grant = Grants::add( $this->person, 'editor', Scope::team( $sales, $hamburg ) );
		Editor::change( $grant->id, '2020-01-01', '2020-12-31' );
		Editor::change( $grant->id, '2020-01-01', '2020-12-31' );
		Editor::delete( $grant->id );
		Grants::add( $this->person, 'auditor', null, '2199-01-01' );
		$area = "\"granted_role\":\"editor\",\"scope\":\"team\",\"department\":$sales,\"location\":$hamburg";
		$this->assertSame(
			array(
				"grant_added $this->person >{{$area},\"first_day\":\"2020-01-01\",\"last_day\":\"\"}",
				"grant_changed $this->person {\"last_day\":\"\"}>{\"last_day\":\"2020-12-31\"}",
				"grant_deleted $this->person {{$area},\"first_day\":\"2020-01-01\",\"last_day\":\"2020-12-31\"}>",
				"grant_added $this->person >{\"granted_role\":\"auditor\",\"scope\":\"organization\",\"first_day\":\"2199-01-01\",\"last_day\":\"\"}",
			),
			Log_Data::lines()
		);
		$this->assertSame( (string) $grant->id, Log_Data::rows()[0]['object_id'] );
	}

	public function test_the_log_tells_nothing_about_a_role_in_a_committee(): void {
		$GLOBALS['wpdb']->insert(
			Schema::table( 'grants' ),
			array(
				'user_id'   => $this->person,
				'role'      => 'committee_chair',
				'scope'     => 'committee',
				'scope_id'  => 5,
				'first_day' => '2020-01-01',
				'starts_at' => '2020-01-01 00:00:00',
			)
		);
		$id = $GLOBALS['wpdb']->insert_id;
		Reader::forget();
		$this->assertInstanceOf( Grant::class, Editor::change( $id, '2020-01-01', '2199-12-31' ) );
		$this->assertInstanceOf( Grant::class, Editor::delete( $id ) );
		$this->assertSame( array( "grant_changed $this->person >", "grant_deleted $this->person >" ), Log_Data::lines() );

		wp_set_current_user( Grants::administrator() );
		set_current_screen( 'tools_page_intrapress-audit-log' );
		$GLOBALS['hook_suffix'] = 'tools_page_intrapress-audit-log'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		$GLOBALS['title']       = 'Audit Log'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		Audit_Log_Screen::load();
		ob_start();
		Audit_Log_Screen::render();
		$html                   = (string) ob_get_clean();
		$GLOBALS['hook_suffix'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		set_current_screen( 'front' );
		$this->assertSame( 2, substr_count( $html, 'Not recorded, because this is a protected area.' ) );
	}

	public function test_a_database_that_does_not_answer_changes_nothing(): void {
		$grant = Grants::add( $this->person, 'auditor' );
		Reader::of( $this->person );
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$results = array(
			Editor::add( $this->person, 'human_resources', Scope::organization(), '2020-01-01' ),
			Editor::change( $grant->id, '2020-01-01', '2020-12-31' ),
			Editor::delete( $grant->id ),
			Editor::delete_all_of( $this->person ),
			Reader::get( $grant->id ),
			Reader::read( $this->person ),
			Reader::of_administrators( true ),
		);
		$answers = array( Reader::have_department( 1 ), Reader::have_location( 1 ), Reader::departments() );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );

		$break = static fn ( string $query ): string => 1 === preg_match( '/^\s*(INSERT|UPDATE|DELETE).*intrapress_grants/s', $query ) ? 'BROKEN' : $query;
		add_filter( 'query', $break );
		array_push( $results, Editor::add( $this->person, 'human_resources', Scope::organization(), '2020-01-01' ), Editor::change( $grant->id, '2020-01-01', '2020-12-31' ), Editor::delete( $grant->id ), Editor::delete_all_of( $this->person ) );
		remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( $suppress );

		foreach ( $results as $result ) {
			$this->assert_refused( '', 500, $result );
		}
		$this->assertSame( array( null, null, null ), $answers );
		$this->assertEquals( array( $grant ), Reader::read( $this->person ) );
	}

	/**
	 * If the connection is lost and cannot be made again, WordPress returns an empty list and no error. In a cache that outlives the request
	 * it would take the rights from people for a day.
	 */
	public function test_a_lost_connection_is_no_empty_list(): void {
		$grant   = Grants::add( $this->person, 'auditor' );
		$lose    = static fn ( string $query ): string => 1 === preg_match( '/^SELECT \* FROM \S+intrapress_/', $query ) ? '' : $query;
		$empty   = static fn (): mixed => $GLOBALS['wpdb']->get_var( 'SELECT 1 FROM DUAL WHERE 1 = 0' );
		add_filter( 'query', $lose );
		$answers = array();
		foreach ( array(
			fn (): mixed => Reader::of( $this->person ),
			fn (): mixed => Reader::read( $this->person ),
			static fn (): mixed => Reader::get( $grant->id ),
			static fn (): mixed => Reader::of_administrators(),
			static fn (): mixed => Reader::of_administrators( true ),
		) as $read ) {
			$empty();
			$answers[] = $read();
		}
		remove_filter( 'query', $lose );
		foreach ( $answers as $key => $answer ) {
			$this->assertInstanceOf( WP_Error::class, $answer, "Answer $key" );
		}
		$this->assertEquals( array( $grant ), Reader::of( $this->person ), 'Nothing wrong was kept.' );
	}

	public function test_a_grant_of_another_version_can_be_deleted_but_not_changed(): void {
		$GLOBALS['wpdb']->insert(
			Schema::table( 'grants' ),
			array(
				'user_id'   => $this->person,
				'role'      => 'editor',
				'scope'     => 'region',
				'scope_id'  => 5,
				'first_day' => '2020-01-01',
				'starts_at' => '2020-01-01 00:00:00',
			)
		);
		$id = $GLOBALS['wpdb']->insert_id;
		$this->assert_refused( 'scope', 400, Editor::change( $id, '2020-01-01', '2020-12-31' ) );
		$this->assertSame( $id, Editor::delete( $id )->id );
	}

	/**
	 * On a single site.
	 *
	 * @group ms-excluded
	 */
	public function test_grants_go_with_the_account_and_nobody_inherits_them(): void {
		$heir = Grants::person();
		Grants::add( $this->person, 'auditor' );
		Grants::add( $this->person, 'editor', null, '2010-01-01', '2010-12-31' );
		Log_Data::clear();
		wp_delete_user( $this->person, $heir );
		$this->assertSame( array(), Reader::of( $this->person ) );
		$this->assertSame( array(), Reader::of( $heir ) );
		$this->assertCount( 2, preg_grep( "/^grant_deleted $this->person /", Log_Data::lines() ) );
	}

	/**
	 * On a network.
	 *
	 * @group ms-required
	 */
	public function test_grants_go_with_the_membership_of_the_site_only(): void {
		$here  = Grants::add( $this->person, 'auditor' );
		$other = self::factory()->blog->create();
		add_user_to_blog( $other, $this->person, 'subscriber' );
		switch_to_blog( $other );
		Installer::maybe_upgrade();
		Grants::add( $this->person, 'human_resources' );
		restore_current_blog();

		remove_user_from_blog( $this->person, $other );
		$this->assertEquals( array( $here ), Reader::of( $this->person ) );
		switch_to_blog( $other );
		$this->assertSame( array(), Reader::of( $this->person ) );
		restore_current_blog();

		wpmu_delete_user( $this->person );
		$this->assertSame( array(), Reader::of( $this->person ) );
	}

	/**
	 * `WP_User::remove_all_caps()` for another site does not switch to it.
	 *
	 * @group ms-required
	 */
	public function test_grants_go_with_a_membership_that_is_deleted_from_another_site(): void {
		$here  = Grants::add( $this->person, 'auditor' );
		$other = self::factory()->blog->create();
		add_user_to_blog( $other, $this->person, 'subscriber' );
		switch_to_blog( $other );
		Installer::maybe_upgrade();
		Grants::add( $this->person, 'human_resources' );
		$work = Assignments::add( $this->person, array( 'department' => Departments::add() ) );
		restore_current_blog();

		( new \WP_User( $this->person, '', $other ) )->remove_all_caps();
		$this->assertFalse( is_user_member_of_blog( $this->person, $other ) );
		$this->assertEquals( array( $here ), Reader::of( $this->person ) );
		switch_to_blog( $other );
		$this->assertSame( array(), Reader::of( $this->person ) );
		$this->assertNull( \IntraPress\Assignments\Assignments::get( $work->id ) );
		restore_current_blog();
	}

	public function test_what_was_missed_is_made_up_for_once_a_day(): void {
		global $wpdb;
		Grants::add( $this->person, 'auditor' );
		$other = Grants::person( 'auditor' );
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
		do_action( Upkeep::CRON_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- The event.
		$this->assertSame( array(), Reader::of( $this->person ) );
		$this->assertCount( 1, Reader::of( $other ) );
	}

	/**
	 * More likely its tables have another prefix now than that everybody has left it.
	 *
	 * @group ms-required
	 */
	public function test_nothing_is_cleaned_up_on_a_site_without_a_single_member(): void {
		global $wpdb;
		$grant = Grants::add( $this->person, 'auditor' );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE meta_key = %s', $wpdb->usermeta, $wpdb->get_blog_prefix() . 'capabilities' ) );
		do_action( Upkeep::CRON_HOOK ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- The event.
		$this->assertEquals( array( $grant ), Reader::read( $this->person ) );
	}

	public function test_the_days_stay_if_a_time_zone_changes(): void {
		$place = Locations::add( array( Field::Time_Zone->value => 'Europe/Berlin' ) );
		Grants::add( $this->person, 'editor', Scope::location( $place ), '2027-01-01', '2027-06-30' );
		Grants::add( $this->person, 'auditor', null, '2027-01-01' );
		$moments = fn (): array => array_map( static fn ( Grant $grant ): string => "$grant->starts_at $grant->ends_at", Reader::of( $this->person ) );
		$this->assertSame( array( '2026-12-31 23:00:00 2027-06-30 22:00:00', '2026-12-31 23:00:00 ' ), $moments() );
		Log_Data::clear();
		update_post_meta( $place, Field::Time_Zone->key(), 'Asia/Tokyo' );
		$this->assertSame( array( '2026-12-31 15:00:00 2027-06-30 15:00:00', '2026-12-31 23:00:00 ' ), $moments() );
		update_option( 'timezone_string', 'America/New_York' );
		$this->assertSame( array( '2026-12-31 15:00:00 2027-06-30 15:00:00', '2027-01-01 05:00:00 ' ), $moments() );
		$this->assertSame( array(), preg_grep( '/^grant/', Log_Data::lines() ), 'Nobody has changed the role.' );
	}

	public function test_nothing_happens_before_the_table_is_there(): void {
		update_option( Options::DB_VERSION, Schema::SINCE_GRANTS - 1 );
		$queries = array();
		$log     = static function ( string $query ) use ( &$queries ): string {
			$queries[] = $query;
			return $query;
		};
		add_filter( 'query', $log );
		Upkeep::run();
		user_can( $this->person, Capabilities::READ_AUDIT_LOG );
		remove_filter( 'query', $log );
		$this->assertSame( array(), preg_grep( '/intrapress_grants/', $queries ) );
	}

	/**
	 * A place somebody has or had a role for stays, so that it can still be said for what.
	 */
	public function test_a_place_with_a_role_cannot_be_deleted(): void {
		$sales   = Departments::add();
		$service = Departments::add( 'Service' );
		$hamburg = Locations::add();
		$munich  = Locations::add();
		$free    = array( Departments::add( 'Free' ), Locations::add() );
		Grants::add( $this->person, 'editor', Scope::department( $sales ), '2010-01-01', '2010-12-31' );
		Grants::add( $this->person, 'editor', Scope::location( $hamburg ), '2010-01-01', '2010-12-31' );
		Grants::add( $this->person, 'editor', Scope::team( $service, $munich ) );
		$GLOBALS['wpdb']->insert(
			Schema::table( 'grants' ),
			array(
				'user_id'   => $this->person,
				'role'      => 'committee_chair',
				'scope'     => 'committee',
				'scope_id'  => $free[0],
				'first_day' => '2020-01-01',
				'starts_at' => '2020-01-01 00:00:00',
			)
		);
		$departments = Reader::departments();
		sort( $departments );
		$this->assertSame( array( $sales, $service ), $departments );

		$admin = Grants::administrator();
		foreach ( array( $sales, $service ) as $term_id ) {
			$this->assertFalse( user_can( $admin, 'delete_term', $term_id ) );
			try {
				wp_delete_term( $term_id, Type::NAME );
				$this->fail( 'Code that asks for no rights is stopped.' );
			} catch ( \WPDieException $error ) {
				$this->assertStringContainsString( 'somebody has or had a role for it', $error->getMessage() );
			}
			$this->assertNotNull( get_term( $term_id, Type::NAME ) );
		}
		foreach ( array( $hamburg, $munich ) as $post_id ) {
			$this->assertFalse( user_can( $admin, 'delete_post', $post_id ) && false !== wp_delete_post( $post_id, true ) && null === get_post( $post_id ) );
			$this->assertNotNull( get_post( $post_id ) );
		}
		$this->assertTrue( user_can( $admin, 'delete_term', $free[0] ), 'A committee with the same ID is no reason.' );
		$this->assertTrue( wp_delete_term( $free[0], Type::NAME ) );
		wp_delete_post( $free[1], true );
		$this->assertNull( get_post( $free[1] ) );
	}

	public function test_a_person_gets_all_of_their_roles_in_an_export(): void {
		$sales = Departments::add( 'Sales & Co' );
		Grants::add( $this->person, 'team_lead', Scope::team( $sales, Locations::add( array(), array( 'post_title' => 'Hamburg' ) ) ), '2020-01-01', '2020-12-31' );
		Grants::add( $this->person, 'auditor' );
		Grants::person( 'auditor' );
		$exporter = apply_filters( 'wp_privacy_personal_data_exporters', array() )['intrapress-grants']; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$export   = $exporter['callback']( 'ann@example.org', 1 );
		$this->assertTrue( $export['done'] );
		$this->assertSame(
			array(
				array(
					'Role'       => 'Team Lead',
					'Area'       => 'Department at one location',
					'Department' => 'Sales &amp; Co',
					'Location'   => 'Hamburg',
					'First day'  => 'January 1, 2020',
					'Last day'   => 'December 31, 2020',
				),
				array(
					'Role'      => 'Auditor',
					'Area'      => 'Whole organization',
					'First day' => 'January 1, 2020',
					'Last day'  => 'Open',
				),
			),
			array_map( static fn ( array $item ): array => array_column( $item['data'], 'value', 'name' ), $export['data'] )
		);
		$this->assertSame( array(), $exporter['callback']( 'nobody@example.org', 1 )['data'] );
	}

	public function test_an_erasure_takes_the_past_and_keeps_the_rights(): void {
		Grants::add( $this->person, 'editor', null, '2010-01-01', '2010-12-31' );
		$now    = Grants::add( $this->person, 'editor' );
		$later  = Grants::add( $this->person, 'auditor', null, '2199-01-01' );
		$eraser = apply_filters( 'wp_privacy_personal_data_erasers', array() )['intrapress-grants']; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$result = $eraser['callback']( 'ann@example.org', 1 );
		$this->assertSame( array( true, true, true ), array( $result['items_removed'], $result['items_retained'], $result['done'] ) );
		$this->assertStringContainsString( '2 roles', $result['messages'][0] );
		$this->assertSame( array( $now->id, $later->id ), array_column( Reader::read( $this->person ), 'id' ) );
		$this->assertFalse( $eraser['callback']( 'ann@example.org', 1 )['items_removed'] );

		$suppress = $GLOBALS['wpdb']->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$answers = array( $eraser['callback']( 'ann@example.org', 1 ), \IntraPress\Permissions\Privacy::export( 'ann@example.org' ) );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		$this->assertContainsOnlyInstancesOf( WP_Error::class, $answers );
		$this->assertNull( \IntraPress\Permissions\Privacy::add_exporter( null ), 'Another plugin may break the list.' );
		$this->assertNull( \IntraPress\Permissions\Privacy::add_eraser( null ) );
	}

	public function test_a_first_day_in_the_time_zone_of_the_site_is_today(): void {
		$grant = Grants::add( $this->person, 'auditor', null, Assignments::day( 1 ) );
		$this->assertFalse( user_can( $this->person, Capabilities::READ_AUDIT_LOG ) );
		Editor::change( $grant->id, Assignments::day( 0 ), '' );
		$this->assertTrue( user_can( $this->person, Capabilities::READ_AUDIT_LOG ) );
	}
}
