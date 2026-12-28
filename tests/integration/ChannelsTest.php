<?php
/**
 * Tests of the channels of the news.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Channels_Screen;
use IntraPress\Admin\Settings_Screen;
use IntraPress\Capabilities;
use IntraPress\News\Channels;
use IntraPress\News\Post_Type;
use IntraPress\Options;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\News;
use IntraPress\Tests\Support\Term_Screen;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification -- The tests fill in what a browser sends.

/**
 * Covers who reads the name of a channel, who adds one and who chooses it, and what is left of them while they are off.
 *
 * @covers \IntraPress\News\Channels
 * @covers \IntraPress\Admin\Channels_Screen
 * @covers \IntraPress\REST\Channels_Controller
 */
final class ChannelsTest extends WP_UnitTestCase {

	private const NAME = 'Hallway Gossip';

	/**
	 * ID of a channel.
	 *
	 * @var int
	 */
	private int $channel;

	/**
	 * ID of an item in it, for everybody.
	 *
	 * @var int
	 */
	private int $item;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$GLOBALS['wp_rest_server'] = null;
		$this->channel             = self::factory()->term->create( array( 'taxonomy' => Channels::NAME, 'name' => self::NAME, 'description' => 'What it is for' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One channel.
		$this->item                = News::add();
		wp_set_object_terms( $this->item, array( $this->channel ), Channels::NAME );
	}

	public function tear_down(): void {
		$_POST                     = array();
		$_GET                      = array();
		$GLOBALS['wp_rest_server'] = null;
		$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		parent::tear_down();
		// With the settings as they were, which are not in the cache.
		wp_cache_flush();
		Post_Type::register_type();
	}

	/**
	 * Switches the channels or the module, as the next request finds it.
	 *
	 * @param string $option Option.
	 * @param string $value  Value.
	 */
	private function choose( string $option, string $value ): void {
		update_option( $option, $value );
		Post_Type::register_type();
		$GLOBALS['wp_rest_server'] = null;
	}

	/**
	 * Asks the REST API.
	 *
	 * @param string  $method Method.
	 * @param string  $route  Route after `/intrapress/v1`.
	 * @param mixed[] $values Values.
	 * @return WP_REST_Response
	 */
	private function ask( string $method, string $route, array $values = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, "/intrapress/v1$route" );
		'GET' === $method ? $request->set_query_params( $values ) : $request->set_body_params( $values );

		return rest_do_request( $request );
	}

	public function test_channels_are_off_until_somebody_switches_them_on(): void {
		remove_all_filters( 'default_option_' . Options::NEWS_CHANNELS );
		$this->assertFalse( Channels::is_on() );
		foreach ( array( '1' => true, '0' => false, 'yes' => false ) as $value => $is_on ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			update_option( Options::NEWS_CHANNELS, $value );
			$this->assertSame( $is_on, Channels::is_on(), (string) $value );
		}
	}

	/**
	 * The taxonomy stays, or WordPress would leave the rows of the items behind when one is deleted.
	 */
	public function test_while_they_are_off_everything_is_kept_and_nothing_is_shown(): void {
		foreach ( array( Options::NEWS_CHANNELS, Options::MODULE_NEWS ) as $option ) {
			wp_set_current_user( Grants::administrator() );
			$this->assertSame( array( self::NAME ), Channels::names_of( $this->item ) );
			$this->assertTrue( current_user_can( 'edit_term', $this->channel ) );
			$this->assertArrayHasKey( 'channels', $this->ask( 'GET', "/news/$this->item" )->get_data() );

			$this->choose( $option, '0' );
			$this->assertTrue( is_object_in_taxonomy( Post_Type::NAME, Channels::NAME ) );
			$this->assertSame( array( self::NAME ), wp_get_object_terms( $this->item, Channels::NAME, array( 'fields' => 'names' ) ) );
			$this->assertSame( array(), Channels::names_of( $this->item ) );
			$taxonomy = get_taxonomy( Channels::NAME );
			$this->assertSame( array( false, false, false, false, false ), array( $taxonomy->public, $taxonomy->show_ui, $taxonomy->show_in_menu, $taxonomy->show_admin_column, $taxonomy->show_in_rest ) );
			$this->assertSame( 404, $this->ask( 'GET', '/channels' )->get_status() );
			$this->assertArrayNotHasKey( 'channels', (array) $this->ask( 'GET', "/news/$this->item" )->get_data() );
			$this->assertSame( '', $this->filter() );

			$this->choose( $option, '1' );
			$this->assertSame( array( self::NAME ), Channels::names_of( $this->item ) );
		}
	}

	/**
	 * Returns the filter of the list.
	 *
	 * @return string
	 */
	private function filter(): string {
		ob_start();
		Channels_Screen::show_filter( Post_Type::NAME, 'top' );

		return (string) ob_get_clean();
	}

	public function test_everybody_in_the_intranet_reads_the_names_and_no_visitor(): void {
		$routes = array( '/channels', "/channels/$this->channel" );
		foreach ( $routes as $route ) {
			$response = $this->ask( 'GET', $route );
			$this->assertSame( array( 401, false ), array( $response->get_status(), str_contains( (string) wp_json_encode( $response->get_data() ), 'Gossip' ) ) );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		foreach ( $routes as $route ) {
			$this->assertStringContainsString( self::NAME, (string) wp_json_encode( $this->ask( 'GET', $route )->get_data() ) );
		}
		if ( is_multisite() ) {
			// They have an account on the network, and none here.
			$user_id = self::factory()->user->create();
			remove_user_from_blog( $user_id, get_current_blog_id() );
			wp_set_current_user( $user_id );
			$this->assertSame( 403, $this->ask( 'GET', '/channels' )->get_status() );
		}
	}

	/**
	 * A page looks the same for everybody who may see it, and a cache can keep it. So no block and no menu of WordPress shows a name, whoever is logged in.
	 */
	public function test_nothing_of_wordpress_shows_a_name_on_a_page(): void {
		$name   = Channels::NAME;
		$blocks = array(
			'tag cloud'  => "<!-- wp:tag-cloud {\"taxonomy\":\"$name\"} /-->",
			'categories' => "<!-- wp:categories {\"taxonomy\":\"$name\",\"showEmpty\":true} /-->",
			'terms'      => "<!-- wp:terms-query {\"termQuery\":{\"taxonomy\":\"$name\",\"perPage\":9,\"hideEmpty\":false}} --><!-- wp:term-template --><!-- wp:term-name /--><!-- /wp:term-template --><!-- /wp:terms-query -->",
			'all terms'  => '<!-- wp:terms-query {"termQuery":{"taxonomy":null,"perPage":9,"order":"asc","orderBy":"name","hideEmpty":false}} --><!-- wp:term-template --><!-- wp:term-name /--><!-- /wp:term-template --><!-- /wp:terms-query -->',
			'of an item' => "<!-- wp:post-terms {\"term\":\"$name\"} /-->",
			'link'       => "<!-- wp:navigation --><!-- wp:navigation-link {\"label\":\"Channel\",\"kind\":\"taxonomy\",\"type\":\"$name\",\"id\":$this->channel} /--><!-- /wp:navigation -->",
		);
		$menu   = wp_create_nav_menu( 'Main' );
		wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => 'taxonomy', 'menu-item-object' => $name, 'menu-item-object-id' => $this->channel, 'menu-item-status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		foreach ( array( 0, Grants::administrator() ) as $user_id ) {
			wp_set_current_user( $user_id );
			$GLOBALS['post'] = get_post( $this->item ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
			setup_postdata( $GLOBALS['post'] );
			foreach ( $blocks as $way => $block ) {
				$this->assertStringNotContainsStringIgnoringCase( 'gossip', do_blocks( $block ), $way );
			}
			$this->assertStringNotContainsStringIgnoringCase( 'gossip', (string) wp_nav_menu( array( 'menu' => $menu, 'echo' => false, 'fallback_cb' => '__return_empty_string' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One menu.
			$this->assertStringNotContainsStringIgnoringCase( 'gossip', implode( ' ', get_post_class( '', $this->item ) ) );
			wp_reset_postdata();
		}
		// An address says nothing about whether there is such a channel.
		foreach ( array( get_term( $this->channel )->slug, 'nothing' ) as $slug ) {
			$this->go_to( home_url( "/?taxonomy=$name&term=$slug" ) );
			$this->assertFalse( is_tax() );
			$this->assertSame( '', get_query_var( 'term' ) );
		}
		$this->assertNotContains( $name, array_keys( wp_sitemaps_get_server()->registry->get_provider( 'taxonomies' )->get_object_subtypes() ) );
	}

	/**
	 * The names are for everybody, so whoever writes news for the whole organization does not add any.
	 */
	public function test_only_who_manages_news_for_the_whole_organization_adds_channels(): void {
		$people = array(
			'administrator'      => Grants::administrator(),
			'editor of all'      => Grants::person( 'editor', Scope::organization() ),
			'human resources'    => Grants::person( 'human_resources', Scope::organization() ),
			'head'               => Grants::person( 'head_of_department', Scope::department( Departments::add() ) ),
			'admin of WordPress' => self::factory()->user->create( array( 'role' => 'administrator' ) ),
		);
		$may    = array();
		foreach ( $people as $who => $user_id ) {
			wp_set_current_user( $user_id );
			$answers     = array( current_user_can( Capabilities::MANAGE_CHANNELS ), current_user_can( 'delete_term', $this->channel ), current_user_can( 'assign_term', $this->channel ) );
			$answers[]   = 201 === $this->ask( 'POST', '/channels', array( 'name' => "Of $who" ) )->get_status();
			$answers[]   = Term_Screen::LIST === Term_Screen::ask( 'edit-tags.php', array( 'taxonomy' => Channels::NAME, 'post_type' => Post_Type::NAME ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
			$may[ $who ] = implode( ' ', array_map( 'intval', $answers ) );
		}
		$this->assertSame(
			array(
				'administrator'      => '1 1 1 1 1',
				'editor of all'      => '0 0 1 0 0',
				'human resources'    => '0 0 1 0 0',
				'head'               => '0 0 1 0 0',
				'admin of WordPress' => '0 0 0 0 0',
			),
			$may
		);
	}

	public function test_an_author_chooses_channels_with_the_rest_api_and_cannot_add_one(): void {
		$sales = Departments::add( 'Sales' );
		wp_set_current_user( Grants::person( 'editor', Scope::department( $sales ) ) );
		$fields   = array(
			'title'    => 'Party',
			'status'   => 'publish',
			'sender'   => "department-$sales",
			'audience' => array( array( 'type' => 'place', 'department' => $sales ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
			'channels' => array( $this->channel ),
		);
		$response = $this->ask( 'POST', '/news', $fields );
		$this->assertSame( array( 201, array( $this->channel ) ), array( $response->get_status(), $response->get_data()['channels'] ) );
		$this->assertSame( array( self::NAME ), Channels::names_of( $response->get_data()['id'] ) );
		$this->assertSame( 400, $this->ask( 'POST', '/news', array( 'channels' => array( 'Rumors' ) ) + $fields )->get_status() );
		$this->assertNull( get_term_by( 'name', 'Rumors', Channels::NAME ) ?: null ); // phpcs:ignore Universal.Operators.DisallowShortTernary -- One value.

		// They see the items of the channel that are meant for them, and no number of them.
		$other = News::add( 'organization', array( 'department-' . Departments::add( 'IT' ) ) );
		wp_set_object_terms( $other, array( $this->channel ), Channels::NAME );
		$found = $this->ask( 'GET', '/news', array( 'channels' => array( $this->channel ) ) );
		$this->assertSame( array( $response->get_data()['id'] ), wp_list_pluck( $found->get_data(), 'id' ) );
		$this->assertSame( 0, $this->ask( 'GET', "/channels/$this->channel" )->get_data()['count'] );
	}

	/**
	 * Sends the form of the classic editor.
	 *
	 * @param string   $status   Status.
	 * @param string[] $channels Channels as they are sent.
	 */
	private function send( string $status, array $channels ): void {
		$_POST = array(
			'action'                => 'editpost',
			'post_ID'               => $this->item,
			'post_type'             => Post_Type::NAME,
			'post_title'            => 'News item',
			'content'               => 'New',
			'original_post_status'  => get_post_status( $this->item ),
			'post_status'           => $status,
			'intrapress_news_nonce' => wp_create_nonce( "intrapress_news_$this->item" ),
			'tax_input'             => array( Channels::NAME => $channels ),
		);
		edit_post();
		$_POST = array();
	}

	public function test_the_classic_editor_offers_all_channels_and_no_new_one(): void {
		$second = self::factory()->term->create( array( 'taxonomy' => Channels::NAME, 'name' => 'IT Notices', 'parent' => $this->channel ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One channel.
		wp_set_current_user( Grants::person( 'editor', Scope::organization() ) );
		$taxonomy = get_taxonomy( Channels::NAME );
		ob_start();
		( $taxonomy->meta_box_cb )( get_post( $this->item ), array( 'args' => array( 'taxonomy' => Channels::NAME ) ) );
		$box = (string) ob_get_clean();
		$this->assertStringContainsString( self::NAME, $box );
		$this->assertStringContainsString( 'IT Notices', $box );
		$this->assertStringNotContainsString( 'Most Used', $box );
		$this->assertSame( 1, substr_count( $box, "checked='checked'" ) );

		$this->send( 'publish', array( '0', (string) $second ) );
		$this->assertSame( array( 'IT Notices' ), Channels::names_of( $this->item ) );
		$this->send( 'publish', array( '0' ) );
		$this->assertSame( array(), Channels::names_of( $this->item ) );
		// The form sends numbers of channels. A name can be a number as well, here that of another channel.
		self::factory()->term->create( array( 'taxonomy' => Channels::NAME, 'name' => (string) $second ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One channel.
		$this->send( 'publish', array( '0', (string) $second ) );
		$this->assertSame( array( 'IT Notices' ), Channels::names_of( $this->item ) );
		$this->send( 'publish', array( '0', 'Rumors' ) );
		$this->assertFalse( get_term_by( 'name', 'Rumors', Channels::NAME ) );
	}

	public function test_the_quick_edit_has_the_channels_as_well(): void {
		$taxonomy = get_taxonomy( Channels::NAME );
		$this->assertTrue( $taxonomy->show_in_quick_edit );
		$this->choose( Options::NEWS_CHANNELS, '0' );
		$this->assertFalse( get_taxonomy( Channels::NAME )->show_in_quick_edit );
	}

	public function test_the_box_says_that_there_are_no_channels(): void {
		wp_delete_term( $this->channel, Channels::NAME );
		foreach ( array( Grants::person( 'editor', Scope::organization() ), Grants::administrator() ) as $may_add => $user_id ) {
			wp_set_current_user( $user_id );
			ob_start();
			Channels_Screen::show_box( get_post( $this->item ) );
			$box = (string) ob_get_clean();
			$this->assertStringContainsString( 'There are no channels yet.', $box );
			$this->assertSame( 1 === $may_add, str_contains( $box, 'edit-tags.php?taxonomy=intrapress_channel' ) );
			$this->assertSame( '', $this->filter() );
		}
	}

	/**
	 * WordPress stores one number for everybody, and shows it in its list.
	 */
	public function test_no_number_tells_how_many_items_a_channel_has(): void {
		$this->assertSame( 0, get_term( $this->channel )->count );
		wp_set_current_user( Grants::administrator() );
		$GLOBALS['taxonomy'] = Channels::NAME; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		set_current_screen( 'edit-' . Channels::NAME );
		get_current_screen()->post_type = Post_Type::NAME;
		// The list adds its columns when it is made.
		_get_list_table( 'WP_Terms_List_Table', array( 'screen' => get_current_screen() ) );
		$columns = get_column_headers( get_current_screen() );
		$this->assertArrayHasKey( 'name', $columns );
		$this->assertArrayNotHasKey( 'posts', $columns );
		Channels_Screen::add_help();
		$this->assertStringContainsString( 'news.md', get_current_screen()->get_help_sidebar() );
		// They are there all the same.
		$this->assertStringContainsString( self::NAME, $this->filter() );
	}

	public function test_the_list_is_filtered_by_a_channel(): void {
		$second = self::factory()->term->create( array( 'taxonomy' => Channels::NAME, 'parent' => $this->channel ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One channel.
		$below  = News::add();
		wp_set_object_terms( $below, array( $second ), Channels::NAME );
		News::add();
		wp_set_current_user( Grants::administrator() );
		set_current_screen( 'edit-' . Post_Type::NAME );
		$_GET = array(
			'post_type' => Post_Type::NAME,
			'taxonomy'  => Channels::NAME,
			'term'      => get_term( $this->channel )->slug,
		);
		wp_edit_posts_query();
		$this->assertEqualSets( array( $this->item, $below ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), 'With those of the channels below it.' );
		$this->assertStringContainsString( 'selected="selected"', $this->filter() );
		$_GET['term'] = '0';
		wp_edit_posts_query();
		$this->assertCount( 3, $GLOBALS['wp_query']->posts );
	}

	public function test_a_channel_that_is_deleted_leaves_its_items(): void {
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( 200, $this->ask( 'DELETE', "/channels/$this->channel", array( 'force' => true ) )->get_status() );
		$this->assertSame( array( 'publish', array( 'organization' ), array( 'organization' ) ), News::stored( $this->item ) );
		$this->assertSame( array(), Channels::names_of( $this->item ) );
		$this->assertInstanceOf( WP_Error::class, $this->ask( 'GET', "/channels/$this->channel" )->as_error() );
	}

	public function test_the_messages_speak_of_channels(): void {
		$messages = apply_filters( 'term_updated_messages', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertSame( range( 0, 6 ), array_keys( $messages[ Channels::NAME ] ) );
		foreach ( array_slice( $messages[ Channels::NAME ], 1 ) as $message ) {
			$this->assertStringStartsWith( 'Channel', $message );
		}
	}

	public function test_the_settings_have_the_choice(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( array( '1' => true, '0' => false ) as $value => $is_on ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			update_option( Options::NEWS_CHANNELS, (string) $value );
			ob_start();
			Settings_Screen::render_channels();
			$this->assertSame( $is_on, str_contains( (string) ob_get_clean(), "checked='checked'" ) );
		}
	}
}
