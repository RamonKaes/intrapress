<?php
/**
 * Guards for the uninstall.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Upkeep;
use IntraPress\Audience\Term_Store;
use IntraPress\Audit\Retention;
use IntraPress\Database\Schema;
use IntraPress\Info_Pages\Post_Type as Info_Pages;
use IntraPress\Locations\Post_Type;
use IntraPress\News\Post_Type as News;
use IntraPress\Options;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use IntraPress\Tests\Support\Table_Audit;
use IntraPress\Uninstaller;
use IntraPress\User_Options;
use WP_UnitTestCase;
use const IntraPress\PLUGIN_FILE;

/**
 * Holds that every table, option, user meta, content, term and scheduled event of the plugin is gone after an
 * uninstall that was chosen, and that all but the events stay otherwise. `NetworkTest` has the same
 * for the sites of a network.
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
			// What belongs to users goes only if no site keeps its data.
			update_option( Options::DELETE_DATA, '1' );
			switch_to_blog( self::factory()->blog->create() );
			\IntraPress\Database\Network::add_site( get_current_blog_id() );
		} else {
			$wpdb->prefix = $this->prefix . 'gone_';
		}
		Schema::install();
		foreach ( Options::names() as $name ) {
			$value = Options::AUDIT_LOG_RETENTION_DAYS === $name ? 90 : '1';
			// WordPress does not store what is the default already, as the choices are in the tests.
			add_option( $name, $value ) || update_option( $name, $value );
		}
		foreach ( User_Options::names() as $name ) {
			update_user_meta( 1, $name, '1' );
		}
		Retention::schedule();
		Upkeep::schedule();
		Table_Audit::add_content();
		// Adding content has taken the lock. Here a request died that had it.
		update_option( Options::ORGANIZATION_LOCK, '1' );
	}

	public function tear_down(): void {
		if ( is_multisite() ) {
			restore_current_blog();
		}
		$GLOBALS['wpdb']->prefix = $this->prefix;
		parent::tear_down();
	}

	/**
	 * Returns the tables, options, user metas, scheduled events, and rows of contents and terms the site has.
	 *
	 * @return array{string[], array<string, string>, string[], string[], array<string, int>}
	 */
	private function data(): array {
		return array( Table_Audit::tables( $GLOBALS['wpdb']->prefix ), Table_Audit::options(), Table_Audit::user_meta(), Table_Audit::events(), Table_Audit::content() );
	}

	public function test_nothing_is_left_if_the_site_chose_it(): void {
		$data = $this->data();
		$this->assertSame( Schema::table_names( $GLOBALS['wpdb']->prefix ), $data[0] );
		$this->assertCount( count( Options::names() ), $data[1] );
		$this->assertCount( count( User_Options::names() ), $data[2] );
		$this->assertSame( array( Retention::CRON_HOOK, Upkeep::CRON_HOOK ), $data[3] );
		$this->assertSame( $data[4], array_filter( $data[4] ), 'A guard without content sees nothing.' );

		// WordPress does not load a plugin that is not active, so nobody has registered these.
		array_map( 'unregister_taxonomy', array( ...Term_Store::names(), Post_Type::REGION, Departments::NAME, Positions::NAME ) );
		unregister_post_type( Post_Type::NAME );
		unregister_post_type( News::NAME );
		unregister_post_type( Info_Pages::NAME );
		Uninstaller::run();
		$this->assertSame( array( array(), array(), array(), array(), Table_Audit::NO_CONTENT ), $this->data() );
	}

	public function test_the_guard_sees_what_is_left(): void {
		update_option( 'intrapress_forgotten', 'x' );
		update_user_meta( 1, 'managetoplevel_page_intrapresscolumnshidden', 'x' );
		Uninstaller::run();
		Schema::install();
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'intrapress_forgotten' );
		$GLOBALS['wpdb']->insert( $GLOBALS['wpdb']->posts, array( 'post_type' => 'intrapress_forgotten' ) );

		$this->assertSame(
			array(
				Schema::table_names( $GLOBALS['wpdb']->prefix ),
				array( 'intrapress_forgotten' => 'x' ),
				array( 'managetoplevel_page_intrapresscolumnshidden' ),
				array( 'intrapress_forgotten' ),
				array( 'posts' => 1 ) + Table_Audit::NO_CONTENT,
			),
			$this->data()
		);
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
		$this->assertSame( array( $data[0], $data[1], $data[2], array(), $data[4] ), $this->data(), 'An event does nothing without the plugin.' );
	}

	public function test_deleting_the_plugin_in_wordpress_runs_it(): void {
		$this->assertTrue( uninstall_plugin( plugin_basename( PLUGIN_FILE ) ) );
		$this->assertSame( array( array(), array(), array(), array(), Table_Audit::NO_CONTENT ), $this->data() );
	}
}
