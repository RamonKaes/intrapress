<?php
/**
 * Tests for the sites of a network.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Membership;
use IntraPress\Audience\Reach;
use IntraPress\Audience\Rule;
use IntraPress\Database\Installer;
use IntraPress\Database\Network;
use IntraPress\Database\Schema;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Table_Audit;
use IntraPress\Uninstaller;
use IntraPress\User_Options;
use WP_UnitTestCase;
use const IntraPress\PLUGIN_FILE;

/**
 * Covers new and deleted sites, activation for a network, audiences on two sites and the uninstall of one.
 *
 * @group ms-required
 * @covers \IntraPress\Database\Network
 * @covers \IntraPress\Audience\Membership
 * @covers \IntraPress\Uninstaller
 */
final class NetworkTest extends WP_UnitTestCase {

	private function activate_for_network(): void {
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( PLUGIN_FILE ) => time() ) );
	}

	/**
	 * Returns our tables of a site.
	 *
	 * @param int $site_id Site ID.
	 * @return string[]
	 */
	private function tables( int $site_id ): array {
		return Table_Audit::tables( $GLOBALS['wpdb']->get_blog_prefix( $site_id ) );
	}

	/**
	 * Creates a site on which the plugin alone is active, with its tables.
	 *
	 * @param bool $delete_data Whether it chose to delete its data with the plugin.
	 * @return int
	 */
	private function site_with_tables( bool $delete_data = false ): int {
		$site_id = self::factory()->blog->create();
		switch_to_blog( $site_id );
		Installer::maybe_upgrade();
		if ( $delete_data ) {
			update_option( Options::DELETE_DATA, '1' );
		}
		restore_current_blog();
		$this->assertNotEmpty( $this->tables( $site_id ) );

		return $site_id;
	}

	/**
	 * Deletes a site while the plugin is not loaded, as in the network admin if it is active on
	 * single sites only.
	 *
	 * @param int $site_id Site ID.
	 */
	private function delete_site_without_plugin( int $site_id ): void {
		remove_filter( 'wpmu_drop_tables', array( Network::class, 'add_tables_to_drop' ) );
		remove_action( 'wp_uninitialize_site', array( Network::class, 'uninitialize_site' ), 20 );
		wp_delete_site( $site_id );
		$this->assertNotEmpty( $this->tables( $site_id ), 'WordPress drops only what it knows.' );
	}

	public function test_a_new_site_gets_the_tables_if_the_plugin_is_active_for_the_network(): void {
		$this->activate_for_network();
		$site_id = self::factory()->blog->create();

		$this->assertSame( Schema::table_names( $GLOBALS['wpdb']->get_blog_prefix( $site_id ) ), $this->tables( $site_id ) );
		$this->assertEquals( Schema::VERSION, get_blog_option( $site_id, Options::DB_VERSION ) );
		$this->assertContains( $site_id, Network::sites() );
		$this->assertTrue( is_main_site(), 'Back on the site of the request.' );
	}

	/**
	 * The IDs in a rule are those of its site, and the same ones stand for something else on another one.
	 */
	public function test_an_audience_is_for_people_of_its_own_site(): void {
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$department = Departments::add();
		$location   = Locations::add();
		$region     = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
		wp_set_object_terms( $location, $region, Post_Type::REGION );
		$person = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Assignments::add(
			$person,
			array(
				'department' => $department,
				'location'   => $location,
			)
		);
		$rules = array( Rule::organization(), Rule::place( $department ), Rule::place( 0, $location ), Rule::place( $department, 0, $region ) );
		$ask   = static fn (): array => array_map( static fn ( Rule $rule ): array => array( Membership::has( $person, array( $rule ) ), Reach::count( array( $rule ) ) ), $rules );
		$this->assertSame( array_fill( 0, 4, array( true, 1 ) ), $ask() );

		$other = $this->site_with_tables();
		switch_to_blog( $other );
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$this->assertSame( array_fill( 0, 4, array( false, 0 ) ), $ask(), 'Whoever is not on the site.' );
		add_user_to_blog( $other, $person, 'subscriber' );
		$this->assertSame( array_fill( 0, 4, array( false, 0 ) ), $ask(), 'Whoever is there, but has no assignment.' );
		restore_current_blog();
		$this->assertSame( array_fill( 0, 4, array( true, 1 ) ), $ask() );
		remove_user_from_blog( $person, get_current_blog_id() );
		$this->assertSame( array_fill( 0, 4, array( false, 0 ) ), $ask(), 'Whoever has left the site.' );
	}

	public function test_a_new_site_gets_no_tables_otherwise(): void {
		$site_id = self::factory()->blog->create();

		$this->assertSame( array(), $this->tables( $site_id ) );
		$this->assertNotContains( $site_id, Network::sites() );
	}

	public function test_activation_for_a_network_leaves_the_other_sites_to_their_own_requests(): void {
		$site_id = self::factory()->blog->create();
		$this->activate_for_network();
		do_action( 'activate_' . plugin_basename( PLUGIN_FILE ), true );
		$this->assertSame( array(), $this->tables( $site_id ), 'However many there are.' );

		switch_to_blog( $site_id );
		Installer::maybe_upgrade();
		restore_current_blog();
		$this->assertSame( Schema::table_names( $GLOBALS['wpdb']->get_blog_prefix( $site_id ) ), $this->tables( $site_id ) );
	}

	/**
	 * A site that made its list of addresses while the plugin was off had none for the news.
	 */
	public function test_all_sites_make_their_addresses_again(): void {
		$this->activate_for_network();
		$site_id = self::factory()->blog->create();
		foreach ( array( 'activate_', 'deactivate_' ) as $hook ) {
			foreach ( array( true, false ) as $is_network ) {
				update_blog_option( $site_id, 'rewrite_rules', array( 'about/?$' => 'index.php' ) );
				update_option( 'rewrite_rules', array( 'about/?$' => 'index.php' ) );
				do_action( $hook . plugin_basename( PLUGIN_FILE ), $is_network );
				$this->assertSame( array( false, ! $is_network ), array( false !== get_option( 'rewrite_rules' ), false !== get_blog_option( $site_id, 'rewrite_rules' ) ), $hook );
			}
		}
	}

	public function test_a_deleted_site_takes_its_tables_with_it(): void {
		$site_id = $this->site_with_tables();
		wp_delete_site( $site_id );

		$this->assertSame( array(), $this->tables( $site_id ) );
		$this->assertNotContains( $site_id, Network::sites() );
	}

	public function test_another_plugin_may_break_the_list_of_tables(): void {
		$this->assertFalse( Network::add_tables_to_drop( false, 1 ) );
	}

	public function test_tables_of_a_site_deleted_without_the_plugin_go_with_the_daily_cleaning(): void {
		global $wpdb;
		$kept    = $this->site_with_tables();
		$deleted = $this->site_with_tables();
		$this->delete_site_without_plugin( $deleted );
		// Another installation in the same database, whose prefix looks like that of a deleted site.
		$foreign = $wpdb->base_prefix . '99999_intrapress_assignments';
		$wpdb->query( $wpdb->prepare( 'CREATE TABLE %i (id int(1))', $foreign ) );

		do_action( 'wp_scheduled_delete' );
		$this->assertSame( array(), $this->tables( $deleted ) );
		$this->assertNotContains( $deleted, Network::sites() );
		$this->assertNotEmpty( $this->tables( $kept ) );
		$this->assertTrue( Table_Audit::exists( $foreign ) );
	}

	public function test_an_uninstall_removes_the_data_of_the_sites_that_chose_it_only(): void {
		$chose   = $this->site_with_tables( true );
		$kept    = $this->site_with_tables();
		$deleted = $this->site_with_tables();
		$this->delete_site_without_plugin( $deleted );
		update_user_meta( 1, User_Options::AUDIT_LOG_PER_PAGE, 5 );

		Uninstaller::run();

		$this->assertSame( array(), $this->tables( $chose ) );
		$this->assertFalse( get_blog_option( $chose, Options::DB_VERSION ) );
		$this->assertNotEmpty( $this->tables( $kept ) );
		$this->assertEquals( Schema::VERSION, get_blog_option( $kept, Options::DB_VERSION ) );
		$this->assertSame( array(), $this->tables( $deleted ), 'Nobody can choose for a deleted site any more.' );
		$this->assertContains( $kept, Network::sites() );
		$this->assertSame( array( User_Options::AUDIT_LOG_PER_PAGE ), Table_Audit::user_meta(), 'The users of the site that is left still need it.' );
		$this->assertNotContains( $chose, Network::sites() );
		$this->assertNotContains( $deleted, Network::sites() );
		$this->assertTrue( is_main_site(), 'Back on the site of the request.' );
	}

	public function test_an_uninstall_leaves_no_network_option_if_every_site_chose_it(): void {
		global $wpdb;
		$this->site_with_tables( true );
		update_option( Options::DELETE_DATA, '1' );

		update_user_meta( 1, User_Options::AUDIT_LOG_PER_PAGE, 5 );

		Uninstaller::run();
		$this->assertSame( array(), Table_Audit::user_meta() );
		$this->assertSame( array(), $wpdb->get_col( "SELECT meta_key FROM {$wpdb->sitemeta} WHERE meta_key LIKE '%intrapress%'" ) );
	}

	public function test_an_uninstall_finds_the_main_site_of_a_site_that_became_a_network(): void {
		Network::remove_site( get_main_site_id() );
		update_option( Options::DELETE_DATA, '1' );

		Uninstaller::run();
		$this->assertSame( array(), Table_Audit::options() );
	}

	public function test_no_live_site_loses_its_tables_because_it_was_not_found(): void {
		global $wpdb;
		$site_id = $this->site_with_tables();

		// An object cache that still holds the answer from before the site existed.
		wp_cache_set( $site_id, -1, 'sites' );
		Network::drop_tables_of_deleted_sites();
		$this->assertNotEmpty( $this->tables( $site_id ) );

		// A database that does not answer for a moment.
		wp_cache_delete( $site_id, 'sites' );
		$break    = static fn ( string $query ): string => str_contains( $query, $wpdb->blogs ) ? 'SELECT NOTHING FROM' : $query;
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', $break );
		Network::drop_tables_of_deleted_sites();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		wp_cache_delete( $site_id, 'sites' );
		$this->assertNotEmpty( $this->tables( $site_id ) );
		$this->assertContains( $site_id, Network::sites() );
	}

	public function test_a_main_site_without_the_plugin_keeps_nothing(): void {
		foreach ( Options::names() as $name ) {
			delete_option( $name );
		}
		Network::remove_site( get_main_site_id() );
		$this->site_with_tables( true );
		update_user_meta( 1, User_Options::AUDIT_LOG_PER_PAGE, 5 );

		Uninstaller::run();
		$this->assertSame( array(), Table_Audit::user_meta() );
	}
}
