<?php
/**
 * Tests for the changes WordPress makes.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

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
}
