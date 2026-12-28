<?php
/**
 * Tests for the setting that deletes the data.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Settings_Screen;
use IntraPress\Options;
use IntraPress\Tests\Support\Log_Data;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Covers who may choose, what is stored and what the screen says. What the uninstall does with it is held by
 * `UninstallGuardTest`.
 *
 * @covers \IntraPress\Admin\Settings_Screen
 */
final class SettingsScreenTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		// The test suite of WordPress 6.7 forgets settings after each test.
		Settings_Screen::register_settings();
	}

	/**
	 * Logs in an administrator.
	 *
	 * @param bool $may_delete Whether they may delete plugins. On a network only its administrators do.
	 */
	private function log_in( bool $may_delete ): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $user_id );
		if ( $may_delete && is_multisite() ) {
			grant_super_admin( $user_id );
		}
		if ( ! $may_delete ) {
			add_filter( 'map_meta_cap', static fn ( array $caps, string $cap ): array => 'delete_plugins' === $cap ? array( 'do_not_allow' ) : $caps, 10, 2 );
		}
	}

	/**
	 * Returns the settings the form may save, as `wp-admin/options.php` asks for them.
	 *
	 * @return string[]
	 */
	private function saved(): array {
		return array_values( apply_filters( 'allowed_options', array() )[ Settings_Screen::PAGE ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
	}

	/**
	 * Returns the field.
	 *
	 * @return string HTML.
	 */
	private function field(): string {
		ob_start();
		Settings_Screen::render_choice();

		return (string) ob_get_clean();
	}

	public function test_the_data_is_kept_until_somebody_chooses_otherwise(): void {
		$this->log_in( true );
		$this->assertFalse( Options::is_chosen( get_option( Options::DELETE_DATA ) ) );
		$this->assertStringNotContainsString( 'checked', $this->field() );
		$this->assertStringNotContainsString( 'disabled', $this->field() );
		$this->assertStringContainsString( 'It cannot be undone.', $this->field() );
		$this->assertSame( array( Options::MODULE_NEWS, Options::NEWS_CHANNELS, Options::AUDIENCE_REGIONS, Options::AUDIT_LOG_RETENTION_DAYS, Options::DELETE_DATA ), $this->saved() );

		Log_Data::clear();
		update_option( Options::DELETE_DATA, '1' );
		$this->assertTrue( Options::is_chosen( get_option( Options::DELETE_DATA ) ) );
		$this->assertStringContainsString( "checked='checked'", $this->field() );
		// An empty box is sent as nothing.
		update_option( Options::DELETE_DATA, null );
		$this->assertFalse( Options::is_chosen( get_option( Options::DELETE_DATA ) ) );
		$this->assertCount( 2, Log_Data::lines() );
	}

	public function test_only_who_may_delete_plugins_decides(): void {
		$this->log_in( false );
		$this->assertTrue( current_user_can( 'manage_options' ) );
		$this->assertSame( array( Options::MODULE_NEWS, Options::NEWS_CHANNELS, Options::AUDIENCE_REGIONS, Options::AUDIT_LOG_RETENTION_DAYS ), $this->saved() );
		$this->assertStringContainsString( "disabled='disabled'", $this->field() );
		$this->assertStringContainsString( 'Only users who may delete plugins can change this.', $this->field() );
	}

	public function test_on_a_network_the_administrator_of_a_site_does_not_decide(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$this->assertSame( is_multisite() ? 4 : 5, count( $this->saved() ) );
		$this->assertSame( is_multisite(), str_contains( $this->field(), 'for this site only' ) );
	}

	/**
	 * That route asks for `manage_options` only.
	 */
	public function test_the_settings_of_the_rest_api_leave_it_out(): void {
		$this->log_in( false );
		$request = new WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_body_params( array( Options::DELETE_DATA => true ) );
		$response = rest_do_request( $request );
		$this->assertArrayNotHasKey( Options::DELETE_DATA, $response->get_data() );
		$this->assertFalse( Options::is_chosen( get_option( Options::DELETE_DATA ) ) );
	}

	public function test_only_a_clear_yes_is_stored_as_one(): void {
		foreach ( array( '1', 1, true ) as $value ) {
			$this->assertSame( '1', Settings_Screen::sanitize_choice( $value ) );
		}
		foreach ( array( null, '', '0', 'on', 'false', 2, array( '1' ) ) as $value ) {
			$this->assertSame( '0', Settings_Screen::sanitize_choice( $value ) );
		}
		$this->log_in( false );
		$this->assertNull( Settings_Screen::keep_choice( null ), 'Another plugin may break the list.' );
	}
}
