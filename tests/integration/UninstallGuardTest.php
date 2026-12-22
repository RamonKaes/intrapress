<?php
/**
 * Guards for the uninstall.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Database\Schema;
use IntraPress\Options;
use IntraPress\Tests\Support\Table_Audit;
use IntraPress\Uninstaller;
use WP_UnitTestCase;
use const IntraPress\PLUGIN_FILE;

/**
 * Holds that every table and option of the plugin is gone after an uninstall that was chosen, and
 * that all of them stay otherwise. `NetworkTest` has the same for the sites of a network.
 *
 * Not seen: data in the tables of WordPress, such as contents, terms and user meta. The plugin has
 * none yet; the step that brings the first adds it here.
 *
 * @covers \IntraPress\Uninstaller
 */
final class UninstallGuardTest extends WP_UnitTestCase {

	/**
	 * Table prefix of the site that is uninstalled.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Fills a site with everything the plugin stores.
	 *
	 * On a network it is a new site. On a single site only the prefix of our tables changes, since
	 * the real ones cannot be dropped in a test.
	 */
	public function set_up(): void {
		global $wpdb;
		parent::set_up();
		$this->prefix = $wpdb->prefix;
		if ( is_multisite() ) {
			switch_to_blog( self::factory()->blog->create() );
			\IntraPress\Database\Network::add_site( get_current_blog_id() );
		} else {
			$wpdb->prefix = $this->prefix . 'gone_';
		}
		Schema::install();
		foreach ( Options::names() as $name ) {
			update_option( $name, '1' );
		}
	}

	public function tear_down(): void {
		if ( is_multisite() ) {
			restore_current_blog();
		}
		$GLOBALS['wpdb']->prefix = $this->prefix;
		parent::tear_down();
	}

	/**
	 * Returns the tables and options the site has.
	 *
	 * @return array{string[], array<string, string>}
	 */
	private function data(): array {
		return array( Table_Audit::tables( $GLOBALS['wpdb']->prefix ), Table_Audit::options() );
	}

	public function test_nothing_is_left_if_the_site_chose_it(): void {
		$data = $this->data();
		$this->assertSame( Schema::table_names( $GLOBALS['wpdb']->prefix ), $data[0] );
		$this->assertCount( count( Options::names() ), $data[1] );

		Uninstaller::run();
		$this->assertSame( array( array(), array() ), $this->data() );
	}

	public function test_the_guard_sees_what_is_left(): void {
		update_option( 'intrapress_forgotten', 'x' );
		Uninstaller::run();
		Schema::install();

		$this->assertSame( array( Schema::table_names( $GLOBALS['wpdb']->prefix ), array( 'intrapress_forgotten' => 'x' ) ), $this->data() );
	}

	/**
	 * Returns what may be stored and is no choice.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function data_no_choice(): array {
		return array(
			'never asked' => array( null ),
			'no'          => array( '0' ),
			'empty'       => array( '' ),
			'false'       => array( false ),
			'a word'      => array( 'false' ),
			'a number'    => array( 2 ),
			'a list'      => array( array( '1' ) ),
		);
	}

	/**
	 * Without a clear choice everything stays.
	 *
	 * @dataProvider data_no_choice
	 *
	 * @param mixed $value Stored value, null for none.
	 */
	public function test_everything_stays_without_the_choice( mixed $value ): void {
		delete_option( Options::DELETE_DATA );
		if ( null !== $value ) {
			update_option( Options::DELETE_DATA, $value );
		}
		$data = $this->data();

		Uninstaller::run();
		$this->assertSame( Schema::table_names( $GLOBALS['wpdb']->prefix ), $data[0] );
		$this->assertSame( $data, $this->data() );
	}

	public function test_deleting_the_plugin_in_wordpress_runs_it(): void {
		$this->assertTrue( uninstall_plugin( plugin_basename( PLUGIN_FILE ) ) );
		$this->assertSame( array( array(), array() ), $this->data() );
	}
}
