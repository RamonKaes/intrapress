<?php
/**
 * Tests for places where WordPress says what stands above a content.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Contents_List_Table;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Notice_Tree;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Visibility\Tree_Views;
use WP_Posts_List_Table;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;
use wp_xmlrpc_server;

/**
 * Holds what the ways of `LeakTest` do not show there: what a list costs, what other plugins do, and what a form or a program gets.
 *
 * @covers \IntraPress\Visibility\Tree_Views
 * @covers \IntraPress\Visibility\References
 * @covers \IntraPress\Admin\Contents_List_Table
 */
final class TreeViewsTest extends WP_UnitTestCase {

	use Notice_Tree;

	public function set_up(): void {
		parent::set_up();
		Notices::register( true, true );
		$this->plant();
		// Somebody who may edit all of them and still does not see what is for sales only.
		wp_set_current_user( $this->reader );
		wp_get_current_user()->set_role( 'editor' );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test does not know the type.
	}

	public function tear_down(): void {
		$_GET     = array();
		$_REQUEST = array();
		unset( $GLOBALS['current_screen'], $GLOBALS['per_page'], $GLOBALS['mode'] );
		Notices::unregister();
		parent::tear_down();
	}

	/**
	 * Returns the rows of the admin list.
	 *
	 * @param array<string, mixed> $request  What the address asks for.
	 * @param int                  $per_page Contents on a page.
	 * @return array<string, array{int, int, string}> For the name of each content the number in its class, the number of dashes, and the title of the one above in the text of the row.
	 */
	private function rows( array $request = array(), int $per_page = 100 ): array {
		$request  = $request + array( 'post_type' => Notices::TYPE );
		$_GET     = $request;
		$_REQUEST = $request; // phpcs:ignore WordPress.Security -- As in a request.
		set_current_screen( 'edit-' . Notices::TYPE );
		$GLOBALS['per_page'] = $per_page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As the screen does.
		$GLOBALS['mode']     = 'list'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As the screen does.
		$limit               = static fn (): int => $per_page;
		add_filter( 'edit_' . Notices::TYPE . '_per_page', $limit );
		$table               = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => 'edit-' . Notices::TYPE ) );
		$table->prepare_items();
		$html = get_echo( array( $table, 'display_rows' ) );
		remove_filter( 'edit_' . Notices::TYPE . '_per_page', $limit );
		$rows = array();
		foreach ( array_slice( explode( '<tr id="post-', $html ), 1 ) as $row ) {
			preg_match( '/ level-(\d+)/', $row, $level );
			preg_match( '/ \| Parent[^:]*: ([^<]*)/', $row, $above );
			$rows[ array_search( (int) $row, $this->ids, true ) ] = array( (int) $level[1], substr_count( explode( 'class="hidden"', $row )[0], '&#8212;' ), $above[1] ?? '' );
		}
		return $rows;
	}

	public function test_the_admin_list_has_the_levels_somebody_sees(): void {
		$tree = array( 'alpha' => array( 0, 0, '' ), 'child' => array( 1, 1, '' ), 'grandchild' => array( 2, 2, '' ), 'deep' => array( 1, 1, '' ), 'sibling' => array( 1, 1, '' ), 'echo' => array( 0, 0, '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$sort = static function ( array $rows ): array {
			ksort( $rows );
			return $rows;
		};
		$this->assertSame( $tree, $this->rows() );
		// WordPress shows those above the first one on a page once more. A hidden one is not among them, nor a trace of it.
		$pages = array();
		foreach ( range( 1, 6 ) as $page ) {
			$rows    = $this->rows( array( 'paged' => $page ), 1 );
			$pages[] = array_keys( $rows );
			foreach ( $rows as $name => $row ) {
				$this->assertSame( $tree[ $name ], $row );
			}
		}
		$this->assertContains( array( 'alpha', 'child', 'grandchild' ), $pages );
		$this->assertContains( array( 'alpha', 'deep' ), $pages );

		// In a search it does not know the level and finds it out from the database.
		$this->assertSame( $sort( array( 'child' => array( 1, 1, 'alpha' ), 'grandchild' => array( 2, 2, 'child' ) ) ), $sort( $this->rows( array( 's' => 'child' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 'deep' => array( 1, 1, 'alpha' ) ), $this->rows( array( 's' => 'deep' ) ) );
		$this->assertSame( array( 'echo' => array( 0, 0, '' ) ), $this->rows( array( 's' => 'echo' ) ) );
		$this->assertSame( array( 1, 1, 'alpha' ), $this->rows( array( 's' => 'l' ) )['child'], 'Also if the one above is found as well.' );

		// Sorted by something else it shows no level but in the class.
		$this->assertSame( array( 1, 0, '' ), $this->rows( array( 'orderby' => 'title', 'order' => 'asc' ) )['deep'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.

		wp_set_current_user( $this->insider );
		wp_get_current_user()->set_role( 'editor' );
		$this->assertSame( array( 4, 4, 'lowest' ), $this->rows( array( 's' => 'deep' ) )['deep'] );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_title' => 'A < B' ), array( 'ID' => $this->ids['lowest'] ) );
		clean_post_cache( $this->ids['lowest'] );
		add_filter( 'the_title', static fn ( string $title ): string => "$title!" );
		$this->assertSame( array( 4, 4, 'A &lt; B!' ), $this->rows( array( 's' => 'deep' ) )['deep'] );
	}

	/**
	 * The number of dashes is corrected in the HTML of WordPress, which counts from a visible one above on. A title can have some as well.
	 */
	public function test_a_dash_in_a_title_stays(): void {
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_title' => '-- -- -- -- Xylophone' ), array( 'ID' => $this->ids['grandchild'] ) );
		clean_post_cache( $this->ids['grandchild'] );
		$this->rows( array( 's' => 'Xylophone' ) );
		$this->assertSame( 2 + 4, $this->dashes() );
	}

	/**
	 * WordPress goes up from the first one on a page in the database: it counts hidden levels, never ends in a circle, and finds nothing where one is gone.
	 */
	public function test_a_page_that_begins_within_a_branch_goes_by_what_somebody_sees(): void {
		$this->add( 'gap', 'sibling', true );
		$this->add( 'under', 'gap' );
		$this->add( 'last', 'under' );
		$branch = array( 'alpha' => array( 0, 0, '' ), 'sibling' => array( 1, 1, '' ), 'under' => array( 2, 2, '' ), 'last' => array( 3, 3, '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$find   = function () use ( $branch ): array {
			foreach ( range( 1, 9 ) as $page ) {
				$rows = $this->rows( array( 'paged' => $page ), 1 );
				if ( 'last' === array_key_last( $rows ) ) {
					return $rows;
				}
			}
			return array();
		};
		$this->assertSame( $branch, $find() );
		$this->put( 'alpha', 999999999 );
		$this->assertSame( $branch, $find(), 'Above alpha one is gone.' );
		$this->put( 'alpha', $this->ids['top'] );
		$this->add( 'round', 'top', true );
		$this->put( 'top', $this->ids['round'] );
		$this->assertSame( $branch, $find(), 'Above alpha two hidden ones stand below each other.' );

		// What stands below something they see but that is not in the list, such as their own draft, has no level there. WordPress names the one above.
		wp_update_post( array( 'ID' => $this->ids['sibling'], 'post_status' => 'draft', 'post_author' => $this->reader ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$rows = $this->rows( array( 'post_status' => 'publish' ) );
		$this->assertSame( array( array( 2, 2, 'sibling' ), array( 3, 3, 'under' ) ), array( $rows['under'], $rows['last'] ) );

		// They stand together with those below the same one, as in WordPress.
		$this->add( 'draft', '' );
		wp_update_post( array( 'ID' => $this->ids['draft'], 'post_status' => 'draft', 'post_author' => $this->reader ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( array( 'a 1' => 'draft', 'a 2' => 'sibling', 'a 3' => 'draft', 'a 4' => 'sibling' ) as $name => $above ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->add( $name, $above );
		}
		$all = array_keys( $this->rows( array( 'post_status' => 'publish' ) ) );
		$this->assertSame( array( 'a 1', 'a 3', 'a 2', 'a 4' ), array_values( preg_grep( '/^a /', $all ) ) );
		foreach ( $all as $index => $name ) {
			$this->assertSame( $name, array_key_last( $this->rows( array( 'post_status' => 'publish', 'paged' => $index + 1 ), 1 ) ), 'Each of them has a page.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		}
	}

	/**
	 * A later WordPress can print the title in another way. Then no row may have the level of the database, and none may differ from the others.
	 */
	public function test_the_admin_list_tells_no_level_of_the_database_if_wordpress_prints_it_differently(): void {
		$name  = self::changed_table();
		$use   = static fn (): string => $name;
		add_filter( 'wp_list_table_class_name', $use, PHP_INT_MAX );
		$found = $this->rows( array( 's' => 'child' ) ) + $this->rows( array( 's' => 'deep' ) );
		$all   = $this->rows();
		wp_set_current_user( $this->insider );
		wp_get_current_user()->set_role( 'editor' );
		$inside = $this->rows( array( 's' => 'deep' ) );
		remove_filter( 'wp_list_table_class_name', $use, PHP_INT_MAX );
		ksort( $found );

		$this->assertSame( array( 'child' => array( 1, 1, '' ), 'deep' => array( 1, 1, '' ), 'grandchild' => array( 2, 2, '' ) ), $found ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 2, 2, '' ), $all['grandchild'] );
		$this->assertSame( array( 4, 4, '' ), $inside['deep'] );
	}

	/**
	 * Makes the table of the plugin once more, above one of WordPress that prints something else around each dash and behind the title.
	 *
	 * @return class-string
	 */
	private static function changed_table(): string {
		$name = 'IntraPress\\Admin\\Contents_List_Table_Of_Later';
		if ( ! class_exists( $name, false ) ) {
			require_once ABSPATH . 'wp-admin/includes/class-wp-posts-list-table.php';
			$core = (string) file_get_contents( ABSPATH . 'wp-admin/includes/class-wp-posts-list-table.php' );
			$ours = (string) file_get_contents( dirname( __DIR__, 2 ) . '/includes/admin/class-contents-list-table.php' );
			$code = array(
				str_replace( array( 'class WP_Posts_List_Table ', '&#8212;', 'echo "</strong>' ), array( 'class WP_Posts_List_Table_Of_Later ', '<i>&#8212;</i>', 'echo "</b>' ), $core, $changes ),
				str_replace( array( 'class Contents_List_Table extends WP_Posts_List_Table ', 'use WP_Posts_List_Table;' ), array( 'class Contents_List_Table_Of_Later extends WP_Posts_List_Table_Of_Later ', 'use WP_Posts_List_Table_Of_Later;' ), $ours, $names ),
			);
			self::assertGreaterThan( 2, $changes );
			self::assertSame( 2, $names );
			foreach ( $code as $text ) {
				$file = wp_tempnam();
				file_put_contents( $file, $text ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of the test.
				require $file;
				wp_delete_file( $file );
			}
		}

		return $name;
	}

	/**
	 * Counts the dashes before and in the title of the first row.
	 *
	 * @return int
	 */
	private function dashes(): int {
		$table = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => 'edit-' . Notices::TYPE ) );
		$table->prepare_items();
		preg_match( '~<strong>.*?</a>~s', get_echo( array( $table, 'display_rows' ) ), $title );

		return substr_count( (string) preg_replace( '/aria-label="[^"]*"/', '', $title[0] ), '&#8212;' );
	}

	/**
	 * WordPress reads the title and the audience of each content above by itself. The table asks once for each level.
	 */
	public function test_more_rows_need_no_more_statements(): void {
		// The column for the sender asks for each row, in every list.
		remove_all_actions( 'manage_pages_custom_column' );
		$measure = fn (): array => Query_Count::of( fn () => $this->rows( array( 's' => 'e' ) ) );
		$measure();
		$few     = $measure();
		foreach ( range( 1, 5 ) as $number ) {
			$this->add( "above $number", 'alpha' );
			$this->add( "hide $number", "above $number", true );
			$this->add( "below $number", "hide $number" );
		}
		// For the class of the row WordPress goes up in the database, one content after the other.
		$this->assertSame( array(), preg_grep( '/FROM \S+ WHERE ID = \? LIMIT/', Query_Count::grown( $few, $measure() ), PREG_GREP_INVERT ) );
	}

	public function test_a_row_can_be_shown_by_itself(): void {
		$this->rows( array( 'orderby' => 'title' ) );
		$table = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => 'edit-' . Notices::TYPE ) );
		$this->assertInstanceOf( Contents_List_Table::class, $table );
		// Quick Edit hands in the one it has saved.
		$html = get_echo( array( $table, 'display_rows' ), array( array( get_post( $this->ids['deep'] ) ), 4 ) );
		$this->assertSame( array( 1, 1 ), array( substr_count( $html, '<tr id=' ), substr_count( $html, ' level-1 ' ) ) );
		// And it can be asked for a single one after that.
		$this->assertStringContainsString( ' level-1 ', get_echo( array( $table, 'single_row' ), array( $this->ids['deep'], 4 ) ) );
		$this->assertStringContainsString( ' level-0 ', get_echo( array( $table, 'single_row' ), array( get_post( $this->ids['echo'] ) ) ) );
		foreach ( array( $this->ids['hidden'], 999999999 ) as $id ) {
			$this->assertSame( '', get_echo( array( $table, 'single_row' ), array( $id ) ) );
		}
		$this->assertContains( 'level-7', get_post_class( 'level-7', $this->ids['deep'] ), 'Only the classes of the row are corrected.' );
	}

	/**
	 * A table of another plugin stays, and one for something else.
	 */
	public function test_only_the_table_of_wordpress_is_replaced(): void {
		set_current_screen( 'edit-' . Notices::TYPE );
		$arguments = array( 'screen' => get_current_screen() );
		$this->assertSame( Contents_List_Table::class, Tree_Views::choose_table( WP_Posts_List_Table::class, $arguments ) );
		$this->assertSame( 'Other_Table', Tree_Views::choose_table( 'Other_Table', $arguments ) );
		$this->assertSame( WP_Posts_List_Table::class, Tree_Views::choose_table( WP_Posts_List_Table::class ) );
		set_current_screen( 'edit-page' );
		$this->assertSame( WP_Posts_List_Table::class, _get_list_table( 'WP_Posts_List_Table', array( 'screen' => 'edit-page' ) )::class );
	}

	/**
	 * If another plugin adds a link, the order would tell that one was replaced.
	 */
	public function test_the_rest_api_links_to_the_one_above_that_somebody_sees(): void {
		$add = static function ( WP_REST_Response $answer ): WP_REST_Response {
			$answer->add_link( 'other', 'https://example.org/' );
			return $answer;
		};
		add_filter( 'rest_prepare_' . Notices::TYPE, $add );
		$ask = static fn ( string $path ): array => rest_get_server()->response_to_data( rest_do_request( new WP_REST_Request( 'GET', $path ) ), array( 'up' ) );
		foreach ( array( 'deep' => 'alpha', 'grandchild' => 'child', 'echo' => '' ) as $name => $above ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$data  = $ask( "/wp/v2/notices/{$this->ids[ $name ]}" );
			$links = $data['_links'];
			$this->assertSame( $this->ids[ $above ] ?? 0, $data['parent'] );
			$usual = array_keys( $ask( "/wp/v2/notices/{$this->ids['grandchild']}" )['_links'] );
			$this->assertSame( '' === $above ? array_values( array_diff( $usual, array( 'up' ) ) ) : $usual, array_keys( $links ) );
			if ( '' !== $above ) {
				$this->assertSame( array( array( 'embeddable' => true, 'href' => rest_url( "/wp/v2/notices/{$this->ids[ $above ]}" ) ) ), $links['up'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
				$this->assertSame( $above, $data['_embedded']['up'][0]['title']['rendered'] );
			}
		}
		$this->assertArrayNotHasKey( 'parent', $ask( "/wp/v2/notices/{$this->ids['deep']}?_fields=id" ) );
	}

	/**
	 * The parent of an item is the item above it, and WordPress keeps that of the page beside it.
	 */
	public function test_the_items_of_a_menu_keep_their_order(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$menu  = wp_create_nav_menu( 'Menu' );
		$above = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$page  = self::factory()->post->create( array( 'post_type' => 'page', 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$group = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-title' => 'Group', 'menu-item-url' => '/', 'menu-item-status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$item  = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'post_type', 'menu-item-object' => 'page', 'menu-item-object-id' => $page, 'menu-item-parent-id' => $group, 'menu-item-status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		wp_delete_post( $above, true );
		$this->assertSame( $group, rest_do_request( new WP_REST_Request( 'GET', "/wp/v2/menu-items/$item" ) )->get_data()['parent'] );
	}

	/**
	 * A program can put a page below a content. Only what has the same type moves up in WordPress.
	 */
	public function test_xmlrpc_does_not_name_a_hidden_content_above_a_page(): void {
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		$user   = array( 'user_login' => 'editor-of-pages', 'user_pass' => 'intrapress-test' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$editor = self::factory()->user->create( $user + array( 'role' => 'editor' ) );
		$ask    = function ( string $above ) use ( $user ): array {
			$page              = self::factory()->post->create( array( 'post_type' => 'page' ) );
			$this->ids['page'] = $page;
			$this->put( 'page', $this->ids[ $above ] );
			$answer = ( new wp_xmlrpc_server() )->wp_getPage( array( 1, $page, ...array_values( $user ) ) );
			return array( $answer['wp_page_parent_id'], $answer['wp_page_parent_title'] );
		};
		$this->assertSame( array( 0, '' ), $ask( 'hidden' ) );
		Assignments::add( $editor, array( 'department' => Departments::add( 'HR' ) ) );
		$this->assertSame( array( $this->ids['alpha'], 'alpha' ), $ask( 'alpha' ) );
		$this->assertSame( array( 0, '' ), $ask( 'hidden' ) );
	}

	/**
	 * Other plugins ask the hooks of WordPress by themselves, some with fewer values.
	 */
	public function test_the_hooks_take_what_others_give_them(): void {
		$deep = get_post( $this->ids['deep'] );
		$this->assertSame( array( 'a' ), apply_filters( 'page_css_class', array( 'a' ) ) );
		$this->assertSame( array( 'a', 'current_page_parent' ), Tree_Views::mark_parent( array( 'a' ), get_post( $this->ids['alpha'] ), 0, array(), $deep->ID ) );
		$add = static fn ( array $classes ): array => array( ...$classes, 'b' );
		add_filter( 'page_css_class', $add );
		$this->assertSame( array( 'a', 'current_page_parent', 'b' ), apply_filters( 'page_css_class', array( 'a' ), get_post( $this->ids['alpha'] ), 0, array(), $deep->ID ), 'It stands where WordPress puts it.' );
		$this->assertSame( array( 'current_page_parent' ), Tree_Views::mark_parent( array( 'current_page_parent' ), get_post( $this->ids['alpha'] ), 0, array(), $deep->ID ) );
		$this->assertSame( array( 'a' ), Tree_Views::mark_parent( array( 'a' ), get_post( $this->ids['sibling'] ), 0, array(), $deep->ID ) );
		$this->assertSame( array( 'a' => 1 ), apply_filters( 'page_attributes_dropdown_pages_args', array( 'a' => 1 ) ) );
		$this->assertSame( $this->ids['alpha'], apply_filters( 'page_attributes_dropdown_pages_args', array( 'selected' => $deep->post_parent ), $deep )['selected'] );
		$page = self::factory()->post->create_and_get( array( 'post_type' => 'page' ) );
		$this->assertSame( 5, apply_filters( 'page_attributes_dropdown_pages_args', array( 'selected' => 5 ), $page )['selected'] );
		$this->assertSame( array( 'title' => 'Mine' ), apply_filters( 'xmlrpc_prepare_post', array( 'title' => 'Mine' ) ) );
		$this->assertSame( array( array( $this->ids['alpha'] ), array() ), array( get_ancestors( $deep->ID, Notices::TYPE, 'post_type' ), get_ancestors( $page->ID, 'page', 'post_type' ) ) );
		$this->assertSame( array( 9 ), apply_filters( 'get_ancestors', array( 9 ), $deep->ID, 'category', 'taxonomy' ) );
		foreach ( array( array(), array( 'name' => 'parent_id', 'post_type' => 'page' ), array( 'name' => 'other', 'post_type' => Notices::TYPE ) ) as $arguments ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( '<select>', apply_filters( 'wp_dropdown_pages', '<select>', $arguments ) );
		}
	}
}
