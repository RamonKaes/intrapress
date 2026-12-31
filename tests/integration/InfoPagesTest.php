<?php
/**
 * Tests for the type of the info pages.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Audience_Panel;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Publication;
use IntraPress\Audience\Senders;
use IntraPress\Capabilities;
use IntraPress\Database\Schema;
use IntraPress\Info_Pages\Page_View;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\News\Post_Type as News_Type;
use IntraPress\Options;
use IntraPress\Permissions\Grants as Stored_Grants;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use IntraPress\Rewrite_Rules;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\News;
use IntraPress\Visibility\Reader;
use WP_HTTP_Response;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Holds what is special about info pages: they are like `page` where that is right for an intranet, and nothing leads to them while the module is off. Who sees a page and what it tells of others is held by `LeakTest`.
 *
 * @covers \IntraPress\Info_Pages\Post_Type
 * @covers \IntraPress\Info_Pages\Page_View
 * @covers \IntraPress\REST\Info_Pages_Controller
 * @covers \IntraPress\Visibility\Reader
 */
final class InfoPagesTest extends WP_UnitTestCase {

	public function tear_down(): void {
		foreach ( array( Options::MODULE_INFO_PAGES, Options::MODULE_NEWS ) as $option ) {
			delete_option( $option );
		}
		Post_Type::register_type();
		News_Type::register_type();
		$this->set_permalink_structure( '' );
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Switches on addresses with names, as at the beginning of a request.
	 */
	private function use_addresses(): void {
		$this->set_permalink_structure( '/%postname%/' );
		Post_Type::register_type();
		Rewrite_Rules::renew();
	}

	/**
	 * Whatever differs from `page` is a decision. A new argument of WordPress turns up here as well.
	 */
	public function test_the_type_is_a_page_but_for_what_was_decided(): void {
		$ours  = get_object_vars( get_post_type_object( Post_Type::NAME ) );
		$pages = get_object_vars( get_post_type_object( 'page' ) );
		$other = array_keys( array_filter( $ours, static fn ( mixed $value, string $name ): bool => array_key_exists( $name, $pages ) && $value !== $pages[ $name ], ARRAY_FILTER_USE_BOTH ) );
		sort( $other );
		$expected = array( '_builtin', 'cap', 'capability_type', 'delete_with_user', 'description', 'has_archive', 'label', 'labels', 'menu_icon', 'name', 'publicly_queryable', 'query_var', 'rest_base', 'rest_controller_class', 'rest_namespace', 'rewrite', 'taxonomies' );
		if ( is_wp_version_compatible( '7.2' ) ) {
			// Nothing of the intranet is offered to other programs or shown by chance.
			array_push( $expected, 'show_in_abilities' );
		}
		$this->assertSame( array(), array_diff( $other, $expected, array( 'autosave_rest_controller', 'autosave_rest_controller_class', 'randomable', 'rest_controller', 'revisions_rest_controller', 'revisions_rest_controller_class' ) ), 'It has something else than a page.' );
		$this->assertSame( array(), array_diff( $expected, $other ), 'It has the same as a page.' );
		$this->assertTrue( $ours['hierarchical'] );
		// `autosave` came with version 6.6 for every type with an editor.
		$supports = static fn ( string $type ): array => array_keys( get_all_post_type_supports( $type ) );
		$less     = array_values( array_diff( $supports( 'page' ), $supports( Post_Type::NAME ) ) );
		sort( $less );
		$this->assertSame( array( 'author', 'comments', 'page-attributes' ), $less );
		$this->assertSame( array( 'excerpt' ), array_values( array_diff( $supports( Post_Type::NAME ), $supports( 'page' ) ) ) );
	}

	public function test_a_page_has_an_area_where_a_news_item_has_a_sender(): void {
		foreach ( array( 'sender', 'sender_and_audience', 'sender_field', 'sender_is', 'sender_help', 'sender_missing', 'sender_kept' ) as $name ) {
			$this->assertNotSame( Senders::label( News_Type::NAME, $name ), Senders::label( Post_Type::NAME, $name ), $name );
		}
		wp_set_current_user( Grants::person( 'editor' ) );
		$page  = get_post( Info_Pages::add( '', array(), array( 'post_status' => 'draft' ) ) );
		$panel = static function ( string $type ): string {
			$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh list.
			set_current_screen( $type );
			Audience_Panel::enqueue();
			return implode( '', array_filter( (array) wp_scripts()->registered[ Audience_Panel::SCRIPT ]->extra['before'] ) );
		};
		do_action( 'add_meta_boxes', Post_Type::NAME, $page );
		$box = $GLOBALS['wp_meta_boxes'][ Post_Type::NAME ]['side']['core']['intrapress-audience'];
		ob_start();
		$box['callback']( $page );
		$seen = array(
			'title'   => $box['title'],
			'form'    => wp_strip_all_tags( (string) ob_get_clean() ),
			'list'    => implode( ' ', apply_filters( 'manage_posts_columns', array( 'title' => 'Title' ), Post_Type::NAME ) ),
			'panel'   => $panel( Post_Type::NAME ),
			'refusal' => (string) Publication::refusal( Post_Type::NAME, 'Work clothes', null, array() )?->get_error_message(),
		);
		foreach ( $seen as $place => $text ) {
			$this->assertMatchesRegularExpression( '/\barea\b/i', $text, $place );
			$this->assertDoesNotMatchRegularExpression( '/\bSender\b|in the name of|whose name/', $text, $place );
		}
		$this->assertStringContainsString( 'Written in the name of', $panel( News_Type::NAME ) );
	}

	public function test_the_switch_takes_away_what_leads_to_it_but_not_the_type(): void {
		$state = static function (): array {
			$type = get_post_type_object( Post_Type::NAME );
			return array( $type->public, $type->show_ui, $type->show_in_rest, $type->has_archive, false !== $type->rewrite, false !== $type->query_var, $type->show_in_nav_menus );
		};
		$this->assertSame( array_fill( 0, 7, true ), $state() );
		update_option( Options::MODULE_INFO_PAGES, '0' );
		Post_Type::register_type();
		$this->assertSame( array_fill( 0, 7, false ), $state() );
		$this->assertContains( Post_Type::NAME, Audiences::types(), 'Without the type its files and comments would belong to nothing.' );
		$this->assertTrue( is_post_type_hierarchical( Post_Type::NAME ) );
		$this->assertFalse( user_can( Grants::administrator(), Capabilities::EDIT_SOME_INFO_PAGES ) );
		$this->assertTrue( user_can( Grants::administrator(), Capabilities::EDIT_SOME_NEWS ) );
	}

	public function test_the_address_has_the_id_and_nothing_of_the_pages_above(): void {
		$this->use_addresses();
		wp_set_current_user( Grants::administrator() );
		$above = Info_Pages::add( post: array( 'post_title' => 'Canteen' ) );
		$below = Info_Pages::add( post: array( 'post_title' => 'Canteen', 'post_name' => 'canteen', 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		foreach ( array( $above, $below ) as $post_id ) {
			$this->assertSame( home_url( "/info/$post_id/" ), get_permalink( $post_id ) );
			$this->assertSame( (string) $post_id, get_post( $post_id )->post_name );
			$this->go_to( get_permalink( $post_id ) );
			$this->assertTrue( is_singular( Post_Type::NAME ) );
			$this->assertSame( $post_id, get_queried_object_id() );
		}
		$deeper = Info_Pages::add( post: array( 'post_parent' => $below ) );
		foreach ( array( "$above/$below", "$above/$below/$deeper", "$below/$deeper", "$above/$deeper" ) as $path ) {
			$this->go_to( home_url( "/info/$path/" ) );
			$this->assertTrue( is_404(), 'A path would say what stands above.' );
			$this->assertFalse( strpos( (string) redirect_canonical( null, false ), "/$deeper/" ), $path );
		}
		$this->go_to( home_url( '/info/' ) );
		$this->assertTrue( is_post_type_archive( Post_Type::NAME ) );
	}

	public function test_there_are_no_feeds(): void {
		$this->use_addresses();
		$rules = array_filter( $GLOBALS['wp_rewrite']->wp_rewrite_rules(), static fn ( string $rule ): bool => str_starts_with( $rule, 'info/' ), ARRAY_FILTER_USE_KEY );
		$this->assertArrayHasKey( 'info/?$', $rules );
		$this->assertSame( array(), array_filter( $rules, static fn ( string $query ): bool => str_contains( $query, 'post_type=' . Post_Type::NAME . '&feed=' ) ) );
	}

	/**
	 * The same people may do the same as with news, for each sender, audience and status.
	 */
	public function test_who_may_change_a_page_is_who_may_change_a_news_item(): void {
		$sales  = Departments::add( 'Sales' );
		$it     = Departments::add( 'IT' );
		$author = Grants::person( 'editor', Scope::department( $sales ) );
		$people = array( $author, Grants::person( 'editor', Scope::department( $sales ) ), Grants::person( 'head_of_department', Scope::department( $sales ) ), Grants::person( 'team_lead', Scope::department( $it ) ), Grants::person( 'human_resources' ), Grants::person( 'editor' ), Grants::administrator(), Grants::person( '', null, array( 'role' => 'administrator' ) ), Grants::person() );
		$cases  = 0;
		foreach ( array( "department-$sales", 'human_resources', 'organization', '' ) as $sender ) {
			foreach ( array( array( "departments-$sales" ), array( 'organization' ), array() ) as $rules ) {
				foreach ( array( 'draft', 'publish', 'trash' ) as $status ) {
					$post = array(
						'post_status' => $status,
						'post_author' => $author,
					);
					$ids  = array( News::add( $sender, $rules, $post ), Info_Pages::add( $sender, $rules, $post ) );
					foreach ( array( 'read_post', 'edit_post', 'publish_post', 'delete_post' ) as $cap ) {
						$may    = array_map( static fn ( int $id ): array => array_filter( $people, static fn ( int $user_id ): bool => user_can( $user_id, $cap, $id ) ), $ids );
						$cases += count( $may[0] );
						$this->assertSame( $may[0], $may[1], "$cap, $sender, " . implode( ' ', $rules ) . ", $status" );
					}
				}
			}
		}
		$this->assertGreaterThan( 300, $cases, 'Not everything is refused.' );
	}

	/**
	 * WordPress asks for these before there is a page. Each module answers for itself.
	 */
	public function test_a_right_for_news_is_none_for_info_pages(): void {
		$roles = new \ReflectionProperty( Roles::class, 'roles' );
		$roles->setValue( null, array( 'reporter' => new Role( 'reporter', array( Scope_Type::Organization ), array( Module::News->value => Right::cases() ) ) ) + Roles::all() );
		$reporter = Grants::person( 'reporter' );
		$page     = Info_Pages::add( rules: array( 'departments-' . Departments::add( 'Sales' ) ) );
		$item     = News::add( rules: array( 'departments-' . Departments::add( 'IT' ) ) );
		$type     = get_post_type_object( Post_Type::NAME );
		$may      = array_filter( array( 'create_posts', 'edit_posts', 'edit_others_posts', 'publish_posts', 'delete_posts', 'delete_others_posts', 'read_private_posts' ), static fn ( string $name ): bool => user_can( $reporter, $type->cap->$name ) );
		$sees     = array_map( static fn ( int $id ): bool => user_can( $reporter, 'read_post', $id ), array( $page, $item ) );
		$found    = self::found( $reporter );
		$roles->setValue( null, null );
		$this->assertSame( array(), $may );
		$this->assertSame( array( false, true ), $sees );
		$this->assertSame( array( $item ), $found );
	}

	/**
	 * Returns the news and info pages a list has for somebody.
	 *
	 * @param int $user_id ID of the person.
	 * @return int[]
	 */
	private static function found( int $user_id ): array {
		wp_set_current_user( $user_id );
		$query = new WP_Query(
			array(
				'post_type'      => array( News_Type::NAME, Post_Type::NAME ),
				'post_status'    => array( 'publish', 'draft' ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		return $query->posts;
	}

	/**
	 * Who has the same rights in both gets one condition for both, and nobody sees another content because of that.
	 */
	public function test_the_list_of_two_modules_has_what_somebody_may_read(): void {
		$sales  = Departments::add( 'Sales' );
		$it     = Departments::add( 'IT' );
		$author = Grants::person( 'editor', Scope::department( $it ) );
		$member = Grants::person();
		$other  = Grants::person();
		$chair  = Grants::person();
		// There are no committees yet, so nobody can grant a role there or write for one.
		$GLOBALS['wpdb']->insert(
			Schema::table( 'grants' ),
			array(
				'user_id'   => $chair,
				'role'      => 'committee_chair',
				'scope'     => 'committee',
				'scope_id'  => 5,
				'first_day' => '2020-01-01',
				'starts_at' => '2020-01-01 00:00:00',
			)
		);
		Stored_Grants::forget();
		Assignments::add( $member, array( 'department' => $sales ) );
		Assignments::add( $other, array( 'department' => $it ) );
		$people = array(
			'author'        => $author,
			'member'        => $member,
			'head'          => Grants::person( 'head_of_department', Scope::department( $sales ) ),
			'resources'     => Grants::person( 'human_resources' ),
			'administrator' => Grants::administrator(),
			'employee'      => $other,
			// Whoever wrote something for a committee sees it only with a right there, so what they wrote has a condition for each module.
			'chair'         => $chair,
		);
		$ids    = array();
		foreach ( array( "departments-$sales", "departments-$it", 'organization' ) as $rule ) {
			foreach ( array( 'organization', "department-$sales", 'human_resources' ) as $sender ) {
				foreach ( array( 'publish', 'draft' ) as $status ) {
					$post  = array( 'post_status' => $status, 'post_author' => $author ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
					$ids[] = News::add( $sender, array( $rule ), $post );
					$ids[] = Info_Pages::add( $sender, array( $rule ), $post );
				}
			}
		}
		foreach ( array( News::add( post: array( 'post_author' => $chair ) ), Info_Pages::add( post: array( 'post_author' => $chair ) ) ) as $post_id ) {
			wp_set_object_terms( $post_id, 'committee-5', Audiences::TAXONOMY );
			$ids[] = $post_id;
		}
		foreach ( array( array( '1', '1' ), array( '1', '0' ), array( '0', '1' ), array( '0', '0' ) ) as list( $news, $pages ) ) {
			update_option( Options::MODULE_NEWS, $news );
			update_option( Options::MODULE_INFO_PAGES, $pages );
			foreach ( $people as $name => $user_id ) {
				$found = self::found( $user_id );
				$this->assertSame( array_values( array_filter( $ids, static fn ( int $id ): bool => user_can( $user_id, 'read_post', $id ) ) ), $found, "$name, news $news, info pages $pages" );
				$types = array_count_values( array_map( 'get_post_type', $found ) );
				$this->assertSame( '1' === $news, isset( $types[ News_Type::NAME ] ) );
				$this->assertSame( '1' === $pages, isset( $types[ Post_Type::NAME ] ) );
				$where = Reader::of( $user_id )->where( 'p', array( News_Type::NAME, Post_Type::NAME ) );
				$this->assertSame( array( '1' === $news, '1' === $pages ), array( str_contains( $where, News_Type::NAME ), str_contains( $where, Post_Type::NAME ) ), 'What is switched off is not asked for.' );
				if ( '1' === $news && '1' === $pages ) {
					$this->assertSame( $types[ News_Type::NAME ], $types[ Post_Type::NAME ], "$name sees as many of both." );
					$this->assertStringNotContainsString( "IN ( '" . News_Type::NAME . "' )", $where, 'One condition is for both.' );
				}
			}
		}
	}

	public function test_a_theme_shows_it_as_a_page(): void {
		$this->assertSame( array( 'single-intrapress_page-5.php', 'single-intrapress_page.php', 'page.php', 'single.php' ), Page_View::prefer_page( array( 'single-intrapress_page-5.php', 'single-intrapress_page.php', 'single.php' ) ) );
		$this->assertSame(
			array( 'chosen.php', 'single-intrapress_page.php', 'page.php', 'single.php' ),
			Page_View::prefer_page(
				array(
					3 => 'chosen.php',
					5 => 'single-intrapress_page.php',
					7 => 'single.php',
				)
			)
		);
		foreach ( array( array( 'single-post.php', 'single.php' ), array( 'single-intrapress_news', 'single', 'singular', 'index' ), array( 'single-intrapress_page' ), array(), null, 'single.php' ) as $others ) {
			$this->assertSame( $others, Page_View::prefer_page( $others ) );
		}
		// The block editor asks for the template with this.
		$this->assertSame( array( 'single-intrapress_page', 'page', 'single', 'singular', 'index' ), get_template_hierarchy( 'single-intrapress_page' ) );
		$this->assertSame( array( 'single-intrapress_news', 'single', 'singular', 'index' ), get_template_hierarchy( 'single-intrapress_news' ) );

		wp_set_current_user( Grants::administrator() );
		$this->go_to( get_permalink( Info_Pages::add() ) );
		$names = array();
		add_filter(
			'single_template_hierarchy',
			static function ( array $templates ) use ( &$names ): array {
				$names = $templates;
				return $templates;
			},
			99
		);
		get_single_template();
		$this->assertSame( array( 'single-intrapress_page.php', 'page.php', 'single.php' ), array_slice( $names, -3 ) );
	}

	/**
	 * WordPress would take the page that was written before, of any area.
	 */
	public function test_there_is_no_page_before_or_after(): void {
		wp_set_current_user( Grants::administrator() );
		$dates = array( '2024-01-01 12:00:00', '2024-01-02 12:00:00', '2024-01-03 12:00:00' );
		$pages = array_map( static fn ( string $date ): int => Info_Pages::add( post: array( 'post_date' => $date ) ), $dates );
		$news  = array_map( static fn ( string $date ): int => News::add( post: array( 'post_date' => $date ) ), $dates );
		$next  = static function ( int $post_id ): array {
			$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
			return array( get_previous_post()->ID ?? 0, get_next_post()->ID ?? 0 );
		};
		$this->assertSame( array( 0, 0 ), $next( $pages[1] ) );
		$this->assertSame( array( $news[0], $news[2] ), $next( $news[1] ) );
		$this->assertSame( ' x', Page_View::leave_out_neighbours( ' x' ), 'Old themes ask without a post.' );
		unset( $GLOBALS['post'] );
	}

	public function test_comments_stay_closed_and_a_page_stays_when_its_author_goes(): void {
		$author = Grants::person( 'editor' );
		$page   = Info_Pages::add( post: array( 'post_author' => $author, 'comment_status' => 'open', 'ping_status' => 'open' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( 'closed', 'closed' ), array( get_post( $page )->comment_status, get_post( $page )->ping_status ) );
		$this->assertSame( 'x', Post_Type::close_comments( 'x' ) );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		if ( is_multisite() ) {
			// As the screen of the network does.
			remove_user_from_blog( $author, get_current_blog_id() );
			wpmu_delete_user( $author );
		} else {
			wp_delete_user( $author );
		}
		$this->assertFalse( get_userdata( $author ) );
		$this->assertSame( 'publish', get_post( $page )->post_status );
	}

	/**
	 * As for news, nothing goes live without what makes it one, and the slug is the ID from the beginning.
	 */
	public function test_the_rest_api_stores_it_before_it_goes_live(): void {
		$editor = Grants::person( 'editor' );
		wp_set_current_user( $editor );
		$send    = static function ( array $values, string $route = '' ): array {
			$request = new WP_REST_Request( 'POST', "/intrapress/v1/info-pages$route" );
			$request->set_body_params( $values );
			$response = rest_do_request( $request );
			return array( $response->get_status(), $response->get_data() );
		};
		$whole   = array(
			'title'    => 'Canteen',
			'status'   => 'publish',
			'sender'   => 'organization',
			'audience' => array( array( 'type' => 'organization' ) ),
		);
		$count   = static fn (): int => count( get_posts( array( 'post_type' => Post_Type::NAME, 'post_status' => 'any', 'fields' => 'ids' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$missing = array( 'title' => '', 'sender' => null, 'audience' => array() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( $missing as $name => $nothing ) {
			$answer = $send( array( $name => $nothing ) + $whole );
			$this->assertSame( array( 400, 'intrapress_cannot_publish' ), array( $answer[0], $answer[1]['code'] ), $name );
		}
		$this->assertSame( 0, $count() );
		list( $status, $page ) = $send( $whole );
		$this->assertSame( array( 201, 'publish', (string) $page['id'], 0 ), array( $status, $page['status'], $page['slug'], $page['parent'] ) );
		list( $status, $draft ) = $send( array( 'title' => 'Opening hours', 'slug' => 'hours' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( 201, 'draft', (string) $draft['id'], 0 ), array( $status, $draft['status'], $draft['slug'], $draft['parent'] ) );
		$this->assertSame( 400, $send( array( 'status' => 'publish' ), "/{$draft['id']}" )[0], 'It has no area yet.' );
		wp_update_post( array( 'ID' => $draft['id'], 'post_status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( 'draft', get_post_status( $draft['id'] ), 'No other way leads past that.' );
	}

	/**
	 * WordPress takes whatever another plugin makes of an answer: an array, with or without the links in it, or a simpler object.
	 */
	public function test_an_answer_another_plugin_has_made_new_says_no_more(): void {
		$sales  = array( 'departments-' . Departments::add( 'Sales' ) );
		$hidden = Info_Pages::add( rules: $sales );
		$below  = Info_Pages::add( post: array( 'post_parent' => $hidden ) );
		$top    = Info_Pages::add();
		$next   = Info_Pages::add( post: array( 'post_parent' => $top ) );
		$deeper = Info_Pages::add( post: array( 'post_parent' => Info_Pages::add( rules: $sales, post: array( 'post_parent' => $top ) ) ) );
		$reader = Grants::person();
		$editor = Grants::person( 'editor' );
		Assignments::add( $reader, array( 'department' => Departments::add( 'IT' ) ) );
		$whole = array(
			'title'    => 'Canteen',
			'status'   => 'publish',
			'sender'   => 'organization',
			'audience' => array( array( 'type' => 'organization' ) ),
		);
		$ask   = static function ( string $method, string $route, array $values = array() ): array {
			$request = new WP_REST_Request( $method, "/intrapress/v1/$route" );
			'GET' === $method ? $request->set_query_params( $values ) : $request->set_body_params( $values );
			$response = rest_do_request( $request );
			return array( $response->get_status(), rest_get_server()->response_to_data( $response, false ) );
		};
		$ways  = array(
			'as it is'   => static fn ( WP_REST_Response $answer ): WP_REST_Response => $answer,
			'array'      => static fn ( WP_REST_Response $answer ): array => $answer->get_data(),
			'with links' => static fn ( WP_REST_Response $answer ): array => rest_get_server()->response_to_data( $answer, false ),
			'object'     => static fn ( WP_REST_Response $answer ): WP_HTTP_Response => new WP_HTTP_Response( $answer->get_data() ),
		);
		foreach ( $ways as $name => $way ) {
			add_filter( 'rest_prepare_' . Post_Type::NAME, $way );
			add_filter( 'rest_prepare_' . News_Type::NAME, $way );
			wp_set_current_user( $editor );
			$one = $ask( 'GET', "info-pages/$below" )[1];
			$this->assertSame( array( $below, $hidden ), array( $one['id'], $one['parent'] ), $name );
			foreach ( array( 'info-pages', 'news' ) as $route ) {
				list( $status, $new ) = $ask( 'POST', $route, $whole );
				$this->assertSame( array( 201, 'publish' ), array( $status, $new['status'] ), "$name, $route" );
			}
			wp_set_current_user( $reader );
			$one  = $ask( 'GET', "info-pages/$below" )[1];
			$list = $ask( 'GET', 'info-pages', array( 'include' => array( $below ) ) )[1];
			foreach ( array( $one, $list[0] ) as $answer ) {
				$answer = $answer instanceof WP_HTTP_Response ? $answer->get_data() : $answer;
				$this->assertSame( array( $below, 0 ), array( $answer['id'], $answer['parent'] ), $name );
				$this->assertArrayNotHasKey( 'up', $answer['_links'] ?? array(), $name );
			}
			// One that has moved up looks like one that always stood there, down to the order.
			$moved = $ask( 'GET', "info-pages/$deeper" )[1];
			$there = $ask( 'GET', "info-pages/$next" )[1];
			$this->assertSame( array( $top, $top ), array( $moved['parent'], $there['parent'] ), $name );
			$this->assertSame( wp_json_encode( $there['_links']['up'] ?? null ), wp_json_encode( $moved['_links']['up'] ?? null ), $name );
			remove_filter( 'rest_prepare_' . Post_Type::NAME, $way );
			remove_filter( 'rest_prepare_' . News_Type::NAME, $way );
		}
	}
}
