<?php
/**
 * Tests for the last administrator of the intranet.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Site_Health;
use IntraPress\Capabilities;
use IntraPress\Database\Installer;
use IntraPress\Database\Schema;
use IntraPress\Options;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Administrators;
use IntraPress\Permissions\Editor;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Grants as Reader;
use IntraPress\Permissions\Last_Administrator;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers who counts as administrator, that the last one stays on every way WordPress offers, and who becomes the first one.
 *
 * @covers \IntraPress\Permissions\Administrators
 * @covers \IntraPress\Permissions\Last_Administrator
 * @covers \IntraPress\Permissions\Editor
 * @covers \IntraPress\Database\Installer
 * @covers \IntraPress\Admin\Site_Health
 */
final class LastAdministratorTest extends WP_UnitTestCase {

	private const REASON = 'This is the last intranet administrator.';

	/**
	 * The only administrator of the intranet.
	 *
	 * @var int
	 */
	private int $last;

	/**
	 * Somebody who may delete users.
	 *
	 * @var int
	 */
	private int $deleter;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->last    = Grants::administrator();
		$this->deleter = self::factory()->user->create( array( 'role' => 'administrator' ) );
		if ( is_multisite() ) {
			grant_super_admin( $this->deleter );
		}
		foreach ( Administrators::ids() as $other ) {
			if ( $other !== $this->last ) {
				$this->assertNull( Editor::delete_all_of( $other ) );
			}
		}
		$this->assertSame( array( $this->last ), Administrators::ids() );
		wp_set_current_user( $this->deleter );
		Log_Data::clear();
	}

	/**
	 * Returns why something was stopped.
	 *
	 * @param callable(): mixed $change Change.
	 * @return string Empty if it was not.
	 */
	private static function stopped( callable $change ): string {
		try {
			$change();
		} catch ( WPDieException $error ) {
			return $error->getMessage();
		}

		return '';
	}

	/**
	 * Returns every way to get rid of an account.
	 *
	 * @return array<string, callable(int): mixed>
	 */
	private static function ways(): array {
		return array( 'code that asks for no rights, as WP-CLI' => 'wp_delete_user' ) + ( is_multisite() ? array(
			'off the site'        => static fn ( int $user_id ): mixed => remove_user_from_blog( $user_id, get_current_blog_id() ),
			'off the site, later' => static fn ( int $user_id ): mixed => remove_user_from_blog( $user_id ),
			'off the network'     => 'wpmu_delete_user',
		) : array() );
	}

	public function test_nobody_has_the_right_to_delete_the_last_administrator(): void {
		foreach ( array( 'delete_user', 'remove_user' ) as $capability ) {
			$this->assertFalse( current_user_can( $capability, $this->last ), $capability );
			$this->assertFalse( user_can( $this->last, $capability, $this->last ), $capability );
			$this->assertSame( array( 'do_not_allow' ), map_meta_cap( $capability, $this->deleter, $this->last ) );
			$this->assertSame( array( 'do_not_allow' ), map_meta_cap( $capability, $this->deleter, (string) $this->last ) );
		}
		$this->assertTrue( current_user_can( is_multisite() ? 'remove_user' : 'delete_user', self::factory()->user->create() ) );

		$response = rest_do_request( $this->deletion() );
		$this->assertSame( 403, $response->get_status() );
		$this->assertNotFalse( get_userdata( $this->last ) );
	}

	/**
	 * Returns the request to delete the last administrator.
	 *
	 * @return \WP_REST_Request
	 */
	private function deletion(): \WP_REST_Request {
		$request = new \WP_REST_Request( 'DELETE', "/wp/v2/users/$this->last" );
		$request->set_body_params(
			array(
				'force'    => true,
				'reassign' => $this->deleter,
			)
		);

		return $request;
	}

	public function test_code_that_asks_for_no_rights_is_stopped_before_anything_changes(): void {
		foreach ( self::ways() as $name => $way ) {
			$this->assertStringStartsWith( self::REASON, self::stopped( fn () => $way( $this->last ) ), $name );
			$this->assertTrue( is_user_member_of_blog( $this->last ), $name );
			$this->assertTrue( user_can( $this->last, 'manage_options' ), $name );
			$this->assertTrue( user_can( $this->last, Capabilities::READ_AUDIT_LOG ), $name );
		}
		$this->assertSame( array(), Log_Data::lines() );
		$this->assertSame( '', self::stopped( static fn () => wp_delete_user( self::factory()->user->create() ) ), 'Others go.' );
	}

	public function test_with_a_second_one_either_can_go_and_then_the_other_is_the_last(): void {
		foreach ( self::ways() as $name => $way ) {
			$second = Grants::administrator();
			$this->assertTrue( current_user_can( is_multisite() ? 'remove_user' : 'delete_user', $this->last ), $name );
			$this->assertSame( '', self::stopped( fn () => $way( $this->last ) ), $name );
			$this->assertSame( array( $second ), Administrators::ids( true ), $name );
			$this->assertStringStartsWith( self::REASON, self::stopped( static fn () => $way( $second ) ), $name );
			$this->last = $second;
		}
		$lock = $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $GLOBALS['wpdb']->options, Options::ORGANIZATION_LOCK ) );
		$this->assertSame( '0', $lock, 'The lock is free again.' );
	}

	public function test_the_role_of_the_last_administrator_cannot_be_withdrawn_or_ended(): void {
		$id = Reader::of( $this->last )[0]->id;
		foreach ( array(
			'withdrawn'     => static fn (): mixed => Editor::delete( $id ),
			'ended'         => static fn (): mixed => Editor::change( $id, '2020-01-01', '2020-12-31' ),
			'ends some day' => static fn (): mixed => Editor::change( $id, '2020-01-01', '2199-12-31' ),
			'begins later'  => static fn (): mixed => Editor::change( $id, '2199-01-01', '' ),
		) as $name => $change ) {
			$result = $change();
			$this->assertInstanceOf( WP_Error::class, $result, $name );
			$this->assertStringStartsWith( self::REASON, $result->get_error_message(), $name );
			$this->assertSame( 409, $result->get_error_data()['status'], $name );
		}
		$this->assertInstanceOf( Grant::class, Editor::change( $id, '2019-01-01', '' ), 'It still has an open end.' );

		$second = Grants::administrator();
		$this->assertInstanceOf( Grant::class, Editor::delete( $id ) );
		$this->assertSame( array( $second ), Administrators::ids() );
	}

	public function test_only_who_can_take_over_counts(): void {
		$ends = Grants::person();
		Grants::add( $ends, Roles::ADMINISTRATOR, null, '2020-01-01', '2199-12-31' );
		$later = Grants::person();
		Grants::add( $later, Roles::ADMINISTRATOR, null, '2199-01-01' );
		$over = Grants::person();
		Grants::add( $over, Roles::ADMINISTRATOR, null, '2020-01-01', '2020-12-31' );
		$out = Grants::person( Roles::ADMINISTRATOR );
		( new \WP_User( $out ) )->set_role( '' );
		$gone = Grants::person( Roles::ADMINISTRATOR );
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->users, array( 'ID' => $gone ) );
		clean_user_cache( $gone );
		Grants::person( 'human_resources' );

		$this->assertTrue( Administrators::is_last( $this->last ) );
		$this->assertTrue( Administrators::is_last( $this->last, true ) );
		foreach ( array( $ends, $later, $over ) as $user_id ) {
			$this->assertFalse( Administrators::is_last( $user_id ) );
		}
		$this->assertTrue( user_can( $ends, Capabilities::READ_AUDIT_LOG ), 'The rights are there until then.' );
		$this->assertStringStartsWith( self::REASON, self::stopped( fn () => wp_delete_user( $this->last ) ) );
		$this->assertInstanceOf( Grant::class, Editor::delete( Reader::of( $ends )[0]->id ) );
	}

	/**
	 * WordPress cannot refuse to take a role away, so the rights in the intranet do not depend on it here.
	 */
	public function test_the_last_administrator_keeps_the_rights_without_a_role_in_wordpress(): void {
		$auditor = Grants::add( $this->last, 'auditor' );
		$user    = new \WP_User( $this->last );
		$user->set_role( '' );
		$this->assertFalse( user_can( $this->last, 'read' ) );
		$this->assertSame( array( Roles::ADMINISTRATOR ), array_map( static fn ( $permission ): string => $permission->role->key, Access::permissions( $this->last ) ) );
		$this->assertTrue( user_can( $this->last, Capabilities::MANAGE_DEPARTMENTS ) );
		// On a network that would end the membership, and with it the grants.
		$user->remove_all_caps();
		$this->assertTrue( is_user_member_of_blog( $this->last ) );
		$this->assertTrue( user_can( $this->last, Capabilities::MANAGE_DEPARTMENTS ) );

		Grants::administrator();
		$this->assertFalse( user_can( $this->last, Capabilities::MANAGE_DEPARTMENTS ), 'Somebody else can do it now.' );
		$this->assertSame( 'auditor', $auditor->role );
	}

	public function test_nobody_is_deleted_if_the_database_does_not_answer(): void {
		$second   = Grants::administrator();
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		Reader::forget();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$may     = current_user_can( is_multisite() ? 'remove_user' : 'delete_user', $second );
		$stopped = array();
		foreach ( self::ways() as $way ) {
			$stopped[] = self::stopped( static fn () => $way( $second ) );
		}
		$is_last = Administrators::is_last( $second );
		$health  = Site_Health::run_administrators();
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$GLOBALS['wpdb']->suppress_errors( $suppress );

		$this->assertFalse( $may );
		$this->assertNull( $is_last );
		$this->assertSame( array( 'The granted roles could not be read. The log of the server says why.' ), array_values( array_unique( $stopped ) ) );
		$this->assertTrue( is_user_member_of_blog( $second ) );
		$this->assertSame( 'critical', $health['status'] );
		$this->assertStringContainsString( 'cannot be read', $health['description'] );
	}

	/**
	 * Without the plugin's table nobody can be the last one, and accounts can be deleted as ever.
	 */
	public function test_a_site_without_the_table_deletes_accounts_as_ever(): void {
		update_option( Options::DB_VERSION, Schema::SINCE_GRANTS - 1 );
		$this->assertTrue( current_user_can( is_multisite() ? 'remove_user' : 'delete_user', $this->last ) );
		$this->assertSame( '', self::stopped( fn () => wp_delete_user( $this->last ) ) );
	}

	/**
	 * Needs a network.
	 *
	 * @group ms-required
	 */
	public function test_the_last_one_of_any_site_stays_in_the_network(): void {
		$site_id = self::factory()->blog->create( array( 'user_id' => $this->last ) );
		$second  = Grants::administrator();
		switch_to_blog( $site_id );
		Installer::maybe_upgrade();
		$ids = Administrators::ids();
		restore_current_blog();
		$this->assertSame( array( $this->last ), $ids );
		$this->assertFalse( Administrators::is_last( $this->last ), 'Not here.' );
		foreach ( array( '0', '1' ) as $archived ) {
			update_blog_status( $site_id, 'archived', $archived );
			$this->assertFalse( current_user_can( 'delete_user', $this->last ) );
			$this->assertStringStartsWith( self::REASON, self::stopped( fn () => wpmu_delete_user( $this->last ) ) );
			$this->assertTrue( is_user_member_of_blog( $this->last ), 'Still on the first site as well.' );
			$this->assertCount( 1, Reader::of( $this->last ) );
		}
		$this->assertTrue( current_user_can( 'delete_user', $second ) );
		$this->assertSame( '', self::stopped( fn () => remove_user_from_blog( $this->last, get_current_blog_id() ) ), 'Off this site it is possible.' );
	}

	/**
	 * `WP_User::remove_all_caps()` fires no hook that could stop it, and on a network it ends the membership.
	 *
	 * @group ms-required
	 */
	public function test_the_membership_of_the_last_one_cannot_be_deleted_from_another_site(): void {
		$site_id = self::factory()->blog->create( array( 'user_id' => $this->last ) );
		$second  = self::factory()->user->create();
		add_user_to_blog( $site_id, $second, 'administrator' );
		switch_to_blog( $site_id );
		Installer::maybe_upgrade();
		Editor::delete_all_of( $second );
		restore_current_blog();

		( new \WP_User( $this->last, '', $site_id ) )->remove_all_caps();
		$this->assertTrue( is_user_member_of_blog( $this->last, $site_id ) );
		switch_to_blog( $site_id );
		Grants::add( $second );
		restore_current_blog();
		( new \WP_User( $this->last, '', $site_id ) )->remove_all_caps();
		$this->assertFalse( is_user_member_of_blog( $this->last, $site_id ) );
		foreach ( array( $site_id, get_current_blog_id() ) as $id ) {
			switch_to_blog( $id );
			$this->assertStringNotContainsString( ' ', (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $GLOBALS['wpdb']->options, Options::ORGANIZATION_LOCK ) ), 'The lock is free again.' );
			restore_current_blog();
		}
		$this->assertSame( 'x', Last_Administrator::keep_membership( 'x', 1, null ), 'Another plugin has decided.' );
	}

	/**
	 * WordPress removes every member from a site before it deletes the site. The one who is removed last is the last administrator.
	 *
	 * @group ms-required
	 */
	public function test_a_site_can_be_deleted_with_its_last_administrator(): void {
		$sites = array();
		for ( $i = 0; $i < 2; $i++ ) {
			$site_id = self::factory()->blog->create( array( 'user_id' => $this->last ) );
			add_user_to_blog( $site_id, self::factory()->user->create(), 'editor' );
			switch_to_blog( $site_id );
			Installer::maybe_upgrade();
			$this->assertSame( array( $this->last ), Administrators::ids() );
			restore_current_blog();
			$sites[] = $site_id;
		}
		$here      = get_current_blog_id();
		$meanwhile = array();
		$try       = function () use ( &$meanwhile, $sites, $here ): void {
			foreach ( array( $sites[1], $here ) as $site_id ) {
				$meanwhile[] = self::stopped( fn () => remove_user_from_blog( $this->last, $site_id ) );
			}
		};
		add_action( 'wp_uninitialize_site', $try );
		$this->assertSame( '', self::stopped( static fn () => wp_delete_site( $sites[0] ) ) );
		remove_action( 'wp_uninitialize_site', $try );
		$this->assertNull( get_site( $sites[0] ) );
		$this->assertCount( 2, $meanwhile );
		foreach ( $meanwhile as $reason ) {
			$this->assertStringStartsWith( self::REASON, $reason, 'Every other site keeps its own.' );
		}
	}

	/**
	 * What this request has read before is out of date once it has the lock.
	 */
	public function test_an_administrator_who_went_in_another_request_is_no_other_one(): void {
		$second = Grants::administrator();
		$this->assertFalse( Administrators::is_last( $this->last ) );
		// Past the cache of this request, as another process does it.
		$GLOBALS['wpdb']->delete( Schema::table( 'grants' ), array( 'user_id' => $second ) );
		$this->assertFalse( Administrators::is_last( $this->last ), 'It still thinks so.' );
		foreach ( self::ways() as $name => $way ) {
			$this->assertStringStartsWith( self::REASON, self::stopped( fn () => $way( $this->last ) ), $name );
		}
		$refused = Editor::delete( Reader::read( $this->last )[0]->id );
		$this->assertInstanceOf( WP_Error::class, $refused );
		$this->assertStringStartsWith( self::REASON, $refused->get_error_message() );
	}

	/**
	 * Whoever was removed from the site while the plugin was off is a stranger there and no last administrator.
	 *
	 * @group ms-required
	 */
	public function test_who_is_no_member_any_more_has_no_rights(): void {
		$GLOBALS['wpdb']->delete(
			$GLOBALS['wpdb']->usermeta,
			array(
				'user_id'  => $this->last,
				'meta_key' => $GLOBALS['wpdb']->get_blog_prefix() . 'capabilities', // phpcs:ignore WordPress.DB.SlowDBQuery -- A single row.
			)
		);
		clean_user_cache( $this->last );
		$this->assertFalse( is_user_member_of_blog( $this->last ) );
		$this->assertFalse( user_can( $this->last, Capabilities::READ_AUDIT_LOG ) );
	}

	public function test_the_list_of_users_says_why_there_is_no_link(): void {
		$rows = fn (): array => apply_filters( is_multisite() ? 'ms_user_row_actions' : 'user_row_actions', array(), get_userdata( $this->last ) ); // phpcs:ignore WordPress.NamingConventions -- Hooks of WordPress.
		$this->assertSame( array( 'intrapress_last_administrator' => 'Last intranet administrator' ), array_intersect_key( $rows(), array( 'intrapress_last_administrator' => 1 ) ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertArrayNotHasKey( 'intrapress_last_administrator', $rows() );
		wp_set_current_user( $this->deleter );
		Grants::administrator();
		$this->assertArrayNotHasKey( 'intrapress_last_administrator', $rows() );
		$this->assertNull( Last_Administrator::explain( null, get_userdata( $this->last ) ), 'Another plugin may break the list.' );
		$this->assertNull( Last_Administrator::refuse( null, 'edit_user', 1, null ) );
		$this->assertSame( array( 'x' ), Last_Administrator::refuse( array( 'x' ), 'delete_user', 1, array( 'x' ) ) );
	}

	/**
	 * Takes the site back to the version before the grants.
	 */
	private function forget_grants(): void {
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'DELETE FROM %i', Schema::table( 'grants' ) ) );
		Reader::forget();
		update_option( Options::DB_VERSION, Schema::SINCE_GRANTS - 1 );
		Log_Data::clear();
	}

	public function test_an_upgrade_makes_the_administrators_of_wordpress_those_of_the_intranet(): void {
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		$this->forget_grants();
		$this->assertFalse( user_can( $this->last, Capabilities::READ_AUDIT_LOG ) );

		Installer::maybe_upgrade();
		$expected = array_map(
			'intval',
			get_users(
				array(
					'role'   => 'administrator',
					'fields' => 'ID',
				)
			)
		);
		$found    = Administrators::ids();
		sort( $expected );
		sort( $found );
		$this->assertSame( $expected, $found );
		$this->assertContains( $this->last, $found );
		$this->assertTrue( user_can( $this->last, Capabilities::READ_AUDIT_LOG ), 'Nobody loses access.' );
		$this->assertFalse( user_can( $editor, Capabilities::READ_AUDIT_LOG ) );
		$this->assertCount( count( $expected ), preg_grep( '/^grant_added /', Log_Data::lines() ), 'Each is in the log.' );

		$later = self::factory()->user->create( array( 'role' => 'administrator' ) );
		delete_option( Options::DB_VERSION );
		Installer::maybe_upgrade();
		$this->assertNotContains( $later, Administrators::ids(), 'Who comes later has to be granted the role.' );
	}

	public function test_an_upgrade_without_an_administrator_is_not_done(): void {
		$this->forget_grants();
		$break    = static fn ( string $query ): string => str_starts_with( $query, 'INSERT' ) && str_contains( $query, 'intrapress_grants' ) ? 'BROKEN' : $query;
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		add_filter( 'query', $break );
		Installer::maybe_upgrade();
		remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		$this->assertSame( (string) ( Schema::SINCE_GRANTS - 1 ), Table_Audit::options()[ Options::DB_VERSION ] );
		$this->assertArrayHasKey( Options::DB_UPGRADE_FAILED, Table_Audit::options() );

		Installer::upgrade();
		$this->assertContains( $this->last, Administrators::ids() );
	}

	/**
	 * The request dies, or the database refuses the second one. Who comes first must not keep the others out.
	 */
	public function test_an_upgrade_that_stopped_halfway_appoints_the_others_as_well(): void {
		self::factory()->user->create_many( 2, array( 'role' => 'administrator' ) );
		$expected = count( get_users( array( 'capability' => 'manage_options' ) ) );
		$this->forget_grants();
		$stored   = 0;
		$break    = static function ( string $query ) use ( &$stored ): string {
			return str_starts_with( $query, 'INSERT' ) && str_contains( $query, 'intrapress_grants' ) && ++$stored > 1 ? 'BROKEN' : $query;
		};
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		add_filter( 'query', $break );
		Installer::maybe_upgrade();
		remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		$this->assertCount( 1, Administrators::ids( true ) );

		Installer::upgrade();
		$this->assertCount( $expected, Administrators::ids( true ) );
		$this->assertCount( $expected, preg_grep( '/^grant_added /', Log_Data::lines() ), 'Nobody gets it twice.' );
		$this->assertSame( (string) Schema::VERSION, Table_Audit::options()[ Options::DB_VERSION ] );
	}

	/**
	 * The time zone is among the first settings of a new site. A day that begins later there would leave it without an administrator.
	 */
	public function test_the_first_administrators_stay_if_the_site_gets_its_time_zone_later(): void {
		delete_option( 'timezone_string' );
		update_option( 'gmt_offset', 14 );
		$this->forget_grants();
		Installer::maybe_upgrade();
		$this->assertTrue( user_can( $this->last, Capabilities::READ_AUDIT_LOG ) );
		foreach ( array( 0, -12 ) as $offset ) {
			update_option( 'gmt_offset', $offset );
			$this->assertTrue( user_can( $this->last, Capabilities::READ_AUDIT_LOG ), "Offset $offset" );
			$this->assertContains( $this->last, Administrators::ids() );
		}
	}

	/**
	 * A role that ends some day must not stand in the way of the open one.
	 */
	public function test_an_activation_appoints_also_who_is_administrator_for_a_time(): void {
		$ends = Grants::add( $this->deleter, Roles::ADMINISTRATOR, null, '2020-01-01', '2199-12-31' );
		Grants::add( $this->deleter, 'auditor' );
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->users, array( 'ID' => $this->last ) );
		if ( is_multisite() ) {
			$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->usermeta, array( 'user_id' => $this->last ) );
		}
		clean_user_cache( $this->last );
		Installer::upgrade();
		$this->assertContains( $this->deleter, Administrators::ids( true ) );
		$this->assertNull( Reader::get( $ends->id ) );
		$this->assertCount( 2, Reader::of( $this->deleter ), 'The other role stays.' );
		$this->assertSame( 'good', Site_Health::run_administrators()['status'] );
	}

	/**
	 * There, activating it again reaches the main site only, and the administrator of a site cannot do it.
	 *
	 * @group ms-required
	 */
	public function test_site_health_names_the_way_that_works_on_a_network(): void {
		Editor::delete_all_of( $this->last );
		$this->assertStringContainsString( 'activate it again', Site_Health::problem_with_administrators() );
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( \IntraPress\PLUGIN_FILE ) => time() ) );
		$problem = Site_Health::problem_with_administrators();
		$this->assertStringNotContainsString( 'activate it again', $problem );
		$this->assertStringContainsString( 'super admin of the network', $problem );
	}

	public function test_an_activation_finds_an_administrator_if_the_last_one_was_deleted_meanwhile(): void {
		$this->assertSame( 'good', Site_Health::run_administrators()['status'] );
		// Past the hooks, as while the plugin is off.
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->users, array( 'ID' => $this->last ) );
		if ( is_multisite() ) {
			$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->usermeta, array( 'user_id' => $this->last ) );
		}
		clean_user_cache( $this->last );
		$health = Site_Health::run_administrators();
		$this->assertSame( 'critical', $health['status'] );
		$this->assertStringContainsString( 'Nobody is intranet administrator any more', $health['description'] );

		Installer::upgrade();
		$this->assertContains( $this->deleter, Administrators::ids() );
		$this->assertSame( 'good', Site_Health::run_administrators()['status'] );
	}

	public function test_an_activation_appoints_nobody_if_there_is_an_administrator(): void {
		Installer::upgrade();
		$this->assertSame( array( $this->last ), Administrators::ids( true ) );
		$this->assertSame( array(), Log_Data::lines() );
	}

	public function test_site_health_says_so_without_the_table(): void {
		$tests = apply_filters( 'site_status_tests', array( 'direct' => array() ) )['direct']; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertArrayHasKey( 'intrapress_administrators', $tests );
		update_option( Options::DB_VERSION, Schema::SINCE_GRANTS - 1 );
		$result = $tests['intrapress_administrators']['test']();
		$this->assertSame( array( 'critical', 'intrapress_administrators' ), array( $result['status'], $result['test'] ) );
		$this->assertStringContainsString( 'is missing or cannot be read', $result['description'] );
	}

	public function test_the_area_of_an_administrator_is_the_organization(): void {
		$this->assertEquals( Scope::organization(), Reader::of( $this->last )[0]->scope );
	}
}
