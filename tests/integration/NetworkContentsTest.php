<?php
/**
 * Tests for contents on two sites of a network.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignments as Assigned;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Term_Store;
use IntraPress\Database\Installer;
use IntraPress\Database\Term_Map;
use IntraPress\Info_Pages\Page_Areas;
use IntraPress\Info_Pages\Post_Type as Info_Page;
use IntraPress\Options;
use IntraPress\Permissions\Grants;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Notices;
use WP_Error;
use WP_REST_Request;
use WP_UnitTest_Factory;
use WP_UnitTestCase;

/**
 * Covers who sees contents on each of two sites.
 *
 * @group ms-required
 * @covers \IntraPress\Audience\Term_Store
 * @covers \IntraPress\Visibility\Reader
 * @covers \IntraPress\Visibility\Counts
 */
final class NetworkContentsTest extends WP_UnitTestCase {

	/**
	 * ID of the second site.
	 *
	 * @var int
	 */
	private static int $other;

	/**
	 * Creates the second site before the first test. Within a test its tables would be temporary ones, which MySQL and MariaDB before 10.2 cannot read twice in one statement.
	 *
	 * @param WP_UnitTest_Factory $factory Factory.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName -- Name of WordPress.
		self::$other = $factory->blog->create();
		switch_to_blog( self::$other );
		Installer::maybe_upgrade();
		restore_current_blog();
	}

	/**
	 * Deletes it with its tables.
	 */
	public static function wpTearDownAfterClass(): void { // phpcs:ignore WordPress.NamingConventions.ValidFunctionName -- Name of WordPress.
		wp_delete_site( self::$other );
	}

	/**
	 * Two sites with contents of the same IDs and the same rules. What a site knows about somebody must not be used on the other one.
	 */
	public function test_contents_are_shown_to_people_of_their_own_site(): void {
		Notices::register();
		$other      = self::$other;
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

	/**
	 * Two sites with info pages of the same IDs in the same area, of which another one is hidden on each. A program can ask both in one request.
	 */
	public function test_the_lists_of_info_pages_are_those_of_the_site(): void {
		$person = self::factory()->user->create();
		$author = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$add    = static function ( string $site, int $hidden ) use ( $author ): void {
			// Whoever is logged in would be asked for the right, and would get a draft of their own.
			wp_set_current_user( 0 );
			foreach ( array( 710001, 710002, 710003, 710004 ) as $level => $id ) {
				wp_insert_post( array( 'import_id' => $id, 'post_type' => Info_Page::NAME, 'post_title' => "$site " . ( $level + 1 ), 'post_status' => 'publish', 'post_author' => $author, 'post_parent' => 0 === $level ? 0 : $id - 1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
				Notices::send_as( $id, 'organization' );
				wp_set_object_terms( $id, $id === $hidden ? 'committee-4' : 'organization', Audiences::TAXONOMY );
			}
		};
		$show   = static function () use ( $person ): array {
			wp_set_current_user( $person );
			$GLOBALS['post'] = get_post( 710004 ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
			$shown           = array();
			foreach ( array( 'info-pages {"hasAllLevels":true}', 'breadcrumbs', 'info-pages {"area":"organization"}' ) as $block ) {
				$shown[] = trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_replace( '<', ' <', do_blocks( "<!-- wp:intrapress/$block /-->" ) ) ) ) );
			}
			unset( $GLOBALS['post'] );

			return array( ...$shown, array_keys( Page_Areas::names() ), array_column( rest_do_request( new WP_REST_Request( 'GET', '/intrapress/v1/info-page-areas' ) )->get_data(), 'key' ) );
		};
		Assignments::add( $person, array( 'location' => Locations::add() ) );
		$add( 'Own', 710002 );
		$own = array( 'Own 1 Own 3 Own 4', 'Info Pages › Organization › Own 1 › Own 3 › Own 4', 'Own 1 Own 3 Own 4', array( 'organization' ), array( 'organization' ) );
		$this->assertSame( $own, $show() );
		switch_to_blog( self::$other );
		update_option( Options::MODULE_INFO_PAGES, '1' );
		$add( 'Other', 710003 );
		add_user_to_blog( self::$other, $person, 'subscriber' );
		$this->assertSame( array( '', '', '', array(), array() ), $show(), 'Without an assignment there.' );
		Assignments::add( $person, array( 'location' => Locations::add() ) );
		$this->assertSame( array( 'Other 1 Other 2 Other 4', 'Info Pages › Organization › Other 1 › Other 2 › Other 4', 'Other 1 Other 2 Other 4', array( 'organization' ), array( 'organization' ) ), $show() );
		update_option( Options::MODULE_INFO_PAGES, '0' );
		$this->assertSame( array( '', '', '', array() ), array_slice( $show(), 0, 4 ), 'The module is off there.' );
		restore_current_blog();
		$this->assertSame( $own, $show() );
		wp_set_current_user( 0 );
	}

	/**
	 * A content of another site can have the same ID, and one request can move both of them.
	 */
	public function test_a_move_on_one_site_says_nothing_about_the_other_one(): void {
		Notices::register( true );
		$add  = static fn (): array => array_map( static fn ( int $id ): int => wp_insert_post( array( 'import_id' => $id, 'post_type' => Notices::TYPE, 'post_title' => 'Notice', 'post_status' => 'publish' ) ), array( 700005, 700006 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$move = static function ( int $id, int $above ): int {
			wp_update_post( array( 'ID' => $id, 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			return get_post( $id )->post_parent;
		};
		$add();
		switch_to_blog( self::$other );
		$add();
		restore_current_blog();
		$there = 0;
		$once  = static function () use ( &$once, &$there, $move ): void {
			remove_action( 'pre_post_update', $once );
			switch_to_blog( self::$other );
			$there = $move( 700006, 700005 );
			restore_current_blog();
		};
		add_action( 'pre_post_update', $once );
		$this->assertSame( array( 700006, 700005 ), array( $move( 700005, 700006 ), &$there ) );
		Notices::unregister();
	}

	/**
	 * What is known about somebody is kept for as long as nothing has changed. That a site notices a change by stamps of its own must not be all that keeps the two apart.
	 */
	public function test_what_is_kept_for_one_site_is_not_used_on_the_other_one(): void {
		Notices::register();
		$person = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Assignments::add( $person, array( 'department' => Departments::add() ) );
		$add  = static function (): void {
			$content = wp_insert_post( array( 'import_id' => 700004, 'post_type' => Notices::TYPE, 'post_title' => 'Notice', 'post_status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			Notices::force( $content, 'organization' );
			// A rule has the same number on both sites by chance.
			$wpdb = $GLOBALS['wpdb'];
			$rule = $wpdb->get_var( $wpdb->prepare( 'SELECT term_taxonomy_id FROM %i WHERE object_id = %d', $wpdb->term_relationships, $content ) );
			$wpdb->update( $wpdb->term_relationships, array( 'term_taxonomy_id' => 900001 ), array( 'term_taxonomy_id' => $rule ) );
			$wpdb->update( $wpdb->term_taxonomy, array( 'term_taxonomy_id' => 900001 ), array( 'term_taxonomy_id' => $rule ) );
		};
		$same = function (): void {
			foreach ( array( 'posts', 'terms', 'intrapress_terms', 'intrapress_assignments', 'intrapress_grants' ) as $group ) {
				wp_cache_set( 'last_changed', 'x', $group );
			}
			$this->assertSame( array( 'x', 'x', 'x:x', 'x' ), array( Assigned::stamp(), Grants::stamp(), Term_Map::stamp(), wp_cache_get_last_changed( 'posts' ) ) );
		};
		$add();
		switch_to_blog( self::$other );
		add_user_to_blog( self::$other, $person, 'subscriber' );
		$add();
		wp_cache_flush();
		$same();
		restore_current_blog();
		$same();

		$this->assertTrue( user_can( $person, 'read_post', 700004 ), 'They have an assignment here.' );
		switch_to_blog( self::$other );
		$this->assertFalse( user_can( $person, 'read_post', 700004 ), 'They have none there.' );
		grant_super_admin( $person );
		$this->assertTrue( user_can( $person, 'read_post', 700004 ), 'They manage the network now.' );
		revoke_super_admin( $person );
		$this->assertFalse( user_can( $person, 'read_post', 700004 ) );
		restore_current_blog();
		$this->assertTrue( user_can( $person, 'read_post', 700004 ) );

		// The areas of a right have the same name on both sites, and their rules other numbers.
		$choose = static fn ( array $keys ): array => array_keys( $keys );
		$ask    = static fn (): array|WP_Error => Term_Store::within( Audiences::TAXONOMY, 'all', static fn (): string => '1 = 1', $choose );
		$here   = $ask();
		switch_to_blog( self::$other );
		Notices::force( wp_insert_post( array( 'post_type' => Notices::TYPE, 'post_title' => 'Another' ) ), 'location-7' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		wp_cache_flush();
		$same();
		restore_current_blog();
		$same();
		$this->assertSame( $here, $ask() );
		switch_to_blog( self::$other );
		$this->assertNotSame( $here, $ask() );
		restore_current_blog();
		Notices::unregister();
	}
}
