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
use IntraPress\Tests\Support\Notices;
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
 * @covers \IntraPress\Visibility\Reader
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

	/**
	 * Two sites with contents of the same IDs and the same rules. What a site knows about somebody must not be used on the other one.
	 */
	public function test_contents_are_shown_to_people_of_their_own_site(): void {
		Notices::register();
		$other      = $this->site_with_tables();
		$department = Departments::add();
		$person     = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$author     = self::factory()->user->create( array( 'role' => 'editor' ) );
		$super      = self::factory()->user->create( array( 'role' => 'administrator' ) );
		grant_super_admin( $super );
		Assignments::add( $person, array( 'department' => $department ) );
		$add      = static fn (): array => array_map(
			static function ( int $id, string $rule ) use ( $author ): int {
				$content = wp_insert_post( array( 'import_id' => $id, 'post_type' => Notices::TYPE, 'post_title' => "Notice $id", 'post_status' => 'publish', 'post_author' => $author ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
				Notices::force( $content, $rule );
				return $content;
			},
			array( 700001, 700002, 700003 ),
			array( 'organization', "departments-$department", 'committee-4' )
		);
		$contents = $add();
		$this->assertSame( array( 700001, 700002, 700003 ), $contents );
		$ask = function ( int $user_id ) use ( $contents ): array {
			wp_set_current_user( $user_id );
			$found = get_posts( array( 'post_type' => Notices::TYPE, 'fields' => 'ids', 'orderby' => 'ID', 'order' => 'ASC' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( $found, array_values( array_filter( $contents, static fn ( int $id ): bool => current_user_can( 'read_post', $id ) ) ) );
			$this->assertSame( count( $found ), (int) wp_count_posts( Notices::TYPE )->publish );

			return array_map( static fn ( int $id ): int => $id - 700000, $found );
		};
		$all = static fn (): array => array(
			'person' => $ask( $person ),
			'author' => $ask( $author ),
			'super'  => $ask( $super ),
			'nobody' => $ask( 0 ),
		);
		$own = array(
			'person' => array( 1, 2 ),
			'author' => array( 1, 2 ),
			'super'  => array( 1, 2 ),
			'nobody' => array(),
		);
		$this->assertSame( $own, $all(), 'A committee is closed to the super admin, and to the author who is not in it.' );

		switch_to_blog( $other );
		// The terms have IDs of their own there, and the department is another one or none.
		$add();
		$none = array(
			'person' => array(),
			'author' => array(),
			'super'  => array( 1, 2 ),
			'nobody' => array(),
		);
		$this->assertSame( $none, $all(), 'Whoever is not on the site sees nothing, even of what they wrote.' );
		add_user_to_blog( $other, $person, 'subscriber' );
		add_user_to_blog( $other, $author, 'editor' );
		$this->assertSame( array_replace( $none, array( 'author' => array( 1, 2 ) ) ), $all(), 'Whoever is there, but has no assignment.' );

		restore_current_blog();
		$authors = static function ( int $user_id, mixed $site ): array {
			wp_set_current_user( $user_id );
			return array_map( 'intval', get_users( array( 'blog_id' => $site, 'has_published_posts' => array( Notices::TYPE ), 'fields' => 'ID' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		};
		$here    = get_current_blog_id();
		$this->assertSame( array( array( $author ), array(), array(), array( $author ) ), array( $authors( $person, $here ), $authors( $person, $other ), $authors( $person, -$other ), $authors( $super, $other ) ), 'Who wrote something, asked from the first site.' );
		$this->assertSame( $here, get_current_blog_id() );
		switch_to_blog( $other );
		Assignments::add( $person, array( 'location' => Locations::add() ) );
		$this->assertSame( array( 1 ), $ask( $person ) );
		restore_current_blog();
		$this->assertSame( $own, $all() );
		wp_set_current_user( 0 );
		Notices::unregister();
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
