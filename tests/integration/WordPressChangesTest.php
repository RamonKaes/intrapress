<?php
/**
 * Tests for the changes WordPress makes.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Capabilities;
use IntraPress\Database\Installer;
use IntraPress\Options;
use IntraPress\Tests\Support\Log_Data;
use WP_UnitTestCase;

/**
 * Covers that each change of roles and settings gets into the log once.
 *
 * @covers \IntraPress\Audit\WordPress_Changes
 */
final class WordPressChangesTest extends WP_UnitTestCase {

	public function tear_down(): void {
		parent::tear_down();
		// WordPress keeps the roles in memory as well.
		unset( $GLOBALS['wp_roles'] );
	}

	public function test_a_new_user_gets_a_role(): void {
		Log_Data::clear();
		$id = self::factory()->user->create( array( 'role' => 'author' ) );

		$this->assertContains( "user_role_added $id >{\"role\":\"author\"}", Log_Data::lines() );
	}

	public function test_another_role_is_one_entry_for_each_role(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		Log_Data::clear();

		$user->set_role( 'editor' );
		$user->set_role( 'editor' );
		$this->assertSame( array( "user_role_removed {$user->ID} {\"role\":\"author\"}>", "user_role_added {$user->ID} >{\"role\":\"editor\"}" ), Log_Data::lines() );

		Log_Data::clear();
		$user->add_role( 'author' );
		$user->remove_role( 'editor' );
		$user->remove_role( 'editor' );
		$this->assertSame( array( "user_role_added {$user->ID} >{\"role\":\"author\"}", "user_role_removed {$user->ID} {\"role\":\"editor\"}>" ), Log_Data::lines() );
	}

	public function test_a_deleted_user_loses_every_role_once(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$user->add_role( 'editor' );
		Log_Data::clear();

		if ( is_multisite() ) {
			wpmu_delete_user( $user->ID );
		} else {
			wp_delete_user( $user->ID );
		}
		$this->assertSame( array( "user_role_removed {$user->ID} {\"role\":\"author\"}>", "user_role_removed {$user->ID} {\"role\":\"editor\"}>" ), Log_Data::lines() );
	}

	/**
	 * On a network the change is in the log of the site it is made on.
	 *
	 * @group ms-required
	 */
	public function test_each_site_has_its_own_log(): void {
		$user_id = self::factory()->user->create();
		$site_id = self::factory()->blog->create();
		$without = self::factory()->blog->create();
		switch_to_blog( $site_id );
		Installer::maybe_upgrade();
		restore_current_blog();
		Log_Data::clear();

		add_user_to_blog( $site_id, $user_id, 'editor' );
		remove_user_from_blog( $user_id, $site_id );
		add_user_to_blog( $without, $user_id, 'editor' );
		$this->assertSame( array(), Log_Data::rows() );

		switch_to_blog( $site_id );
		$lines = Log_Data::lines();
		restore_current_blog();
		$this->assertSame( array( "user_role_added $user_id >{\"role\":\"editor\"}", "user_role_removed $user_id {\"role\":\"editor\"}>" ), array_slice( $lines, -2 ) );
	}

	/**
	 * Super admins have every right on every site.
	 *
	 * @group ms-required
	 */
	public function test_super_admins_are_in_the_log_of_the_main_site(): void {
		$user_id = self::factory()->user->create();
		$site_id = self::factory()->blog->create();
		Log_Data::clear();

		switch_to_blog( $site_id );
		grant_super_admin( $user_id );
		grant_super_admin( $user_id );
		restore_current_blog();
		revoke_super_admin( $user_id );
		$this->assertSame( array( "super_admin_granted $user_id {\"super_admin\":false}>{\"super_admin\":true}", "super_admin_revoked $user_id {\"super_admin\":true}>{\"super_admin\":false}" ), Log_Data::lines() );
	}

	public function test_a_setting_is_recorded_if_its_effect_changes(): void {
		Log_Data::clear();

		update_option( Options::AUDIT_LOG_RETENTION_DAYS, 365 );
		update_option( Options::DELETE_DATA, '0' );
		$this->assertSame( array(), Log_Data::rows(), 'What holds anyway is no change.' );

		update_option( Options::AUDIT_LOG_RETENTION_DAYS, 90 );
		update_option( Options::DELETE_DATA, '1' );
		delete_option( Options::AUDIT_LOG_RETENTION_DAYS );
		delete_option( Options::DELETE_DATA );
		update_option( 'blogname', 'Another name' );
		$this->assertSame(
			array(
				'setting_changed 0 {"audit_log_retention_days":365}>{"audit_log_retention_days":90}',
				'setting_changed 0 {"delete_data_on_uninstall":false}>{"delete_data_on_uninstall":true}',
				'setting_changed 0 {"audit_log_retention_days":90}>{"audit_log_retention_days":365}',
				'setting_changed 0 {"delete_data_on_uninstall":true}>{"delete_data_on_uninstall":false}',
			),
			Log_Data::lines()
		);
	}

	public function test_roles_that_go_all_at_once_are_recorded(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$user->add_role( 'editor' );
		Log_Data::clear();

		// As `wp user remove-role` without a role does; WordPress fires no hook for roles here.
		$user->remove_all_caps();
		$this->assertSame( array( "user_role_removed {$user->ID} {\"role\":\"author\"}>", "user_role_removed {$user->ID} {\"role\":\"editor\"}>" ), Log_Data::lines() );
	}

	public function test_a_single_capability_is_recorded_as_such(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		Log_Data::clear();

		// As `wp user add-cap` does.
		$user->add_cap( 'read_private_posts' );
		$user->add_cap( 'read_private_posts' );
		$user->add_cap( 'edit_posts', false );
		$user->add_cap( 'read_private_posts', false );
		$user->remove_cap( 'edit_posts' );
		$user->add_role( 'editor' );
		$user->remove_all_caps();
		update_user_meta( $user->ID, 'other_capabilities', array( 'editor' => true ) );
		$this->assertSame(
			array(
				"user_capabilities_added {$user->ID} >{\"capabilities\":\"read_private_posts\"}",
				"user_capabilities_added {$user->ID} >{\"denied_capabilities\":\"edit_posts\"}",
				"user_capabilities_removed {$user->ID} {\"capabilities\":\"read_private_posts\"}>",
				"user_capabilities_added {$user->ID} >{\"denied_capabilities\":\"read_private_posts\"}",
				"user_capabilities_removed {$user->ID} {\"denied_capabilities\":\"edit_posts\"}>",
				"user_role_added {$user->ID} >{\"role\":\"editor\"}",
				"user_role_removed {$user->ID} {\"role\":\"author\"}>",
				"user_role_removed {$user->ID} {\"role\":\"editor\"}>",
				"user_capabilities_removed {$user->ID} {\"denied_capabilities\":\"read_private_posts\"}>",
			),
			Log_Data::lines()
		);
	}

	public function test_a_capability_of_the_plugin_gives_no_right_but_is_recorded(): void {
		$user = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		Log_Data::clear();
		$user->add_cap( Capabilities::READ_AUDIT_LOG );
		$this->assertFalse( user_can( $user->ID, Capabilities::READ_AUDIT_LOG ), 'Only a granted role does.' );
		$this->assertCount( 1, Log_Data::lines() );
	}

	public function test_what_a_role_of_wordpress_may_do_is_recorded(): void {
		$count = count( get_role( 'editor' )->capabilities );
		Log_Data::clear();

		// As `wp cap add` does.
		get_role( 'editor' )->add_cap( 'manage_options' );
		get_role( 'editor' )->add_cap( 'read', false );
		add_role( 'guest', 'Guest', array( 'read' => true ) );
		add_role( 'empty', 'Empty' );
		get_role( 'editor' )->remove_cap( 'manage_options' );
		remove_role( 'guest' );
		$this->assertSame(
			array(
				'role_capabilities_added 0 >{"role":"editor","capabilities":"manage_options"}',
				'role_capabilities_removed 0 {"role":"editor","capabilities":"read"}>',
				'role_capabilities_added 0 >{"role":"editor","denied_capabilities":"read"}',
				'role_capabilities_added 0 >{"role":"guest","capabilities":"read"}',
				'role_capabilities_removed 0 {"role":"editor","capabilities":"manage_options"}>',
				'role_capabilities_removed 0 {"role":"guest","capabilities":"read"}>',
			),
			Log_Data::lines()
		);

		Log_Data::clear();
		delete_option( wp_roles()->role_key );
		$removed = implode( ' ', preg_grep( '/"role":"editor"/', Log_Data::lines() ) );
		$this->assertSame( $count, substr_count( $removed, ', ' ) + substr_count( $removed, 'capabilities":' ), 'All that went at once.' );
	}

	public function test_many_capabilities_at_once_are_all_recorded(): void {
		$names = array_map( static fn ( int $number ): string => "cap_$number" . str_repeat( "\u{1F600}", 187 - strlen( (string) $number ) ), range( 1, 120 ) );
		Log_Data::clear();
		add_role( 'giant', 'Giant', array_fill_keys( $names, true ) );
		$found = array();
		foreach ( Log_Data::rows() as $row ) {
			$found = array_merge( $found, explode( ', ', json_decode( $row['new_values'], true )['capabilities'] ) );
		}
		sort( $names );
		sort( $found );
		$this->assertSame( $names, $found );
		$this->assertCount( 5, Log_Data::rows() );
	}

	/**
	 * Needs several sites.
	 *
	 * @group ms-required
	 */
	public function test_a_role_on_another_site_goes_to_the_log_of_that_site(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'author' ) );
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		Installer::maybe_upgrade();
		Log_Data::clear();
		restore_current_blog();
		Log_Data::clear();

		( new \WP_User( $user_id, '', $site_id ) )->set_role( 'editor' );
		$this->assertSame( array(), Log_Data::lines() );
		$this->assertTrue( is_main_site(), 'Back on the site of the request.' );

		// WordPress does not take a deleted user from an archived site, but deletes the role there.
		update_blog_status( $site_id, 'archived', '1' );
		wpmu_delete_user( $user_id );
		$this->assertSame( array( "user_role_removed $user_id {\"role\":\"author\"}>" ), Log_Data::lines() );

		switch_to_blog( $site_id );
		$lines = Log_Data::lines();
		restore_current_blog();
		$this->assertSame( array( "user_role_added $user_id >{\"role\":\"editor\"}", "user_role_removed $user_id {\"role\":\"editor\"}>" ), $lines );
	}
}
