<?php
/**
 * Tests for what WordPress does with a content somebody does not see, where no query is asked.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Term_Store;
use IntraPress\Locations\Post_Type;
use IntraPress\News\Channels;
use IntraPress\Organization\Departments as Department_Terms;
use IntraPress\Organization\Positions;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Ways;
use IntraPress\Visibility\Addresses;
use IntraPress\Visibility\Export;
use IntraPress\Visibility\Fields;
use IntraPress\Visibility\Id_Kind;
use IntraPress\Visibility\Known_Ids;
use IntraPress\Visibility\Single;
use IntraPress\Visibility\Requests;
use IntraPress\Visibility\XMLRPC_Requests;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use WP_Block;
use WP_Block_Type_Registry;
use WP_Customize_Manager;
use WP_Customize_Nav_Menu_Item_Setting;
use WP_Query;
use WP_REST_Request;
use WP_Sitemaps_Posts;
use WP_Sitemaps_Users;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers what the leak test does not ask: the screens of the admin, forms, tasks without a person, mails, the tools for personal data, menus that are saved, and numbers that are stored.
 *
 * @covers \IntraPress\Visibility\Known_Ids
 * @covers \IntraPress\Visibility\Requests
 * @covers \IntraPress\Visibility\Addresses
 * @covers \IntraPress\Visibility\Comments
 * @covers \IntraPress\Visibility\Counts
 * @covers \IntraPress\Visibility\Export
 * @covers \IntraPress\Visibility\Queries
 * @covers \IntraPress\Visibility\References
 * @covers \IntraPress\Visibility\Term_Counts
 * @covers \IntraPress\Visibility\XMLRPC_Requests
 */
final class HiddenContentTest extends WP_UnitTestCase {

	/**
	 * ID that no post has.
	 */
	private const MISSING = 987654321;

	/**
	 * Somebody of the audience.
	 *
	 * @var int
	 */
	private int $member = 0;

	/**
	 * Administrator of WordPress who does not belong to it.
	 *
	 * @var int
	 */
	private int $other = 0;

	/**
	 * Author of the content.
	 *
	 * @var int
	 */
	private int $author = 0;

	/**
	 * Key of the rule of the audience.
	 *
	 * @var string
	 */
	private string $rule = '';

	/**
	 * A content for one department.
	 *
	 * @var int
	 */
	private int $content = 0;

	/**
	 * A comment on it.
	 *
	 * @var int
	 */
	private int $comment = 0;

	public function set_up(): void {
		parent::set_up();
		Notices::register();
		$sales        = Departments::add( 'Sales' );
		$this->rule   = "departments-$sales";
		$this->member = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->other  = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->author = self::factory()->user->create( array( 'role' => 'editor' ) );
		Assignments::add( $this->member, array( 'department' => $sales ) );
		$this->content = $this->notice();
		$this->comment = self::factory()->comment->create(
			array(
				'comment_post_ID'      => $this->content,
				'comment_content'      => 'Mine',
				'comment_author_email' => 'writer@example.org',
			)
		);
		wp_set_current_user( $this->other );
	}

	public function tear_down(): void {
		unset( $GLOBALS['pagenow'] );
		Notices::unregister();
		parent::tear_down();
	}

	/**
	 * Adds a content for the department.
	 *
	 * @param array<string, mixed> $post Values of the post.
	 * @return int ID.
	 */
	private function notice( array $post = array() ): int {
		return Notices::add( array( $this->rule ), $post + array( 'post_author' => $this->author ) );
	}

	/**
	 * Has the plugin look at a request.
	 *
	 * @param string               $screen File of the screen.
	 * @param array<string, mixed> $values Values that were sent.
	 * @param string               $hook   Hook that comes first.
	 * @return array<string, mixed> The values as WordPress gets them.
	 */
	private function request( string $screen, array $values, string $hook = 'admin_init' ): array {
		$GLOBALS['pagenow'] = $screen; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As WordPress sets it.
		$_GET               = $values;
		$_POST              = $values;
		$_REQUEST           = $values;
		if ( 'admin_init' === $hook ) {
			Requests::replace();
		} else {
			do_action( $hook );
		}
		// phpcs:disable WordPress.Security -- Read by the test.
		$this->assertSame( array( $_GET, $_POST ), array( $_POST, $_GET ) );
		$new                  = array( $_POST, $_REQUEST );
		list( $_GET, $_POST ) = array( array(), array() );
		$_REQUEST             = array();
		// phpcs:enable
		$this->assertSame( $new[0], $new[1] );

		return $new[1];
	}

	public function test_the_hooks_are_there_before_anybody_reads_the_request(): void {
		$this->assertSame( PHP_INT_MIN, has_action( 'admin_init', array( Requests::class, 'replace' ) ) );
		$this->assertSame( PHP_INT_MIN, has_action( 'wp_loaded', array( Requests::class, 'replace_in_form' ) ) );
	}

	/**
	 * WordPress takes much for an ID: a text that begins with one, a negative number, a list.
	 */
	public function test_an_id_is_known_in_every_form(): void {
		$id      = $this->content;
		$free    = self::factory()->post->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $free ) );
		foreach ( array( $id, self::MISSING ) as $hidden ) {
			foreach ( array( $hidden, (string) $hidden, "{$hidden}x", - $hidden, "-$hidden", " $hidden", (float) $hidden ) as $value ) {
				$this->assertSame( Known_Ids::NONE, Known_Ids::in( $value, Id_Kind::Post ), wp_json_encode( $value ) );
			}
			$this->assertSame( array( $free, Known_Ids::NONE ), Known_Ids::in( array( $free, $hidden ), Id_Kind::Post ) );
			$this->assertSame( $free . ',' . Known_Ids::NONE, Known_Ids::in( "$free, $hidden", Id_Kind::Post ) );
			$this->assertSame( $free . ',' . Known_Ids::NONE, Known_Ids::in( "$free $hidden", Id_Kind::Post ) );
		}
		foreach ( array( $this->comment, self::MISSING ) as $hidden ) {
			$this->assertSame( Known_Ids::NONE, Known_Ids::in( "$hidden", Id_Kind::Comment ) );
		}
		$this->assertSame( $comment, Known_Ids::in( $comment, Id_Kind::Comment ) );
		$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress takes it for the ID 0.
		$nowhere         = self::factory()->comment->create( array( 'comment_post_ID' => 0 ) );
		$this->assertSame( $nowhere, Known_Ids::in( $nowhere, Id_Kind::Comment ) );
		foreach ( array( 0, '0', '', 'word', null, false, "$free", "{$free}x", 'two words', "$free, $free" ) as $value ) {
			$this->assertSame( $value, Known_Ids::in( $value, Id_Kind::Post ), 'What is no hidden ID stays as it is.' );
		}
		wp_set_current_user( $this->member );
		foreach ( array( $id, "$id", "{$id}x", array( $id, $free ) ) as $value ) {
			$this->assertSame( $value, Known_Ids::in( $value, Id_Kind::Post ) );
		}
		$this->assertSame( $this->comment, Known_Ids::in( $this->comment, Id_Kind::Comment ) );
	}

	/**
	 * For a picture above a post -1 means that there is none. As an ID it would be that of the first post, which is deleted on most sites.
	 */
	public function test_a_picture_is_taken_away_where_the_first_post_was_deleted(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->assertNull( get_post( 1 ) );
		$post = self::factory()->post->create();
		update_post_meta( $post, '_thumbnail_id', self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' ) );
		foreach ( array( -1, '-1' ) as $none ) {
			$this->assertSame( $none, $this->request( 'post.php', array( '_thumbnail_id' => $none ) )['_thumbnail_id'] );
			$this->assertSame( Known_Ids::NONE, $this->request( 'post.php', array( 'post_ID' => $none ) )['post_ID'], 'Elsewhere WordPress takes it for the ID 1.' );
		}
		add_filter( 'wp_doing_ajax', '__return_true' );
		foreach ( array( 'set-post-thumbnail', 'get-post-thumbnail-html' ) as $action ) {
			$this->assertSame( '-1', $this->request( 'admin-ajax.php', array( 'action' => $action, 'thumbnail_id' => '-1' ) )['thumbnail_id'], $action ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
		remove_filter( 'wp_doing_ajax', '__return_true' );
		wp_update_post( array( 'ID' => $post ) + $this->request( 'post.php', array( '_thumbnail_id' => '-1' ) ) );
		$this->assertFalse( has_post_thumbnail( $post ) );
	}

	/**
	 * Returns the parameters in which the screens of WordPress take the ID of a post or comment.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public function screens(): array {
		$all = array();
		foreach ( array(
			'post.php'             => array( 'post' => 'post', 'post_ID' => 'post', '_thumbnail_id' => 'post' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per screen.
			'edit.php'             => array( 'post' => 'posts' ),
			'upload.php'           => array( 'item' => 'post', 'media' => 'posts', 'found_post_id' => 'post' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per screen.
			'media.php'            => array( 'attachment_id' => 'post' ),
			'media-upload.php'     => array( 'post_id' => 'post' ),
			'async-upload.php'     => array( 'attachment_id' => 'post', 'post_id' => 'post' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per screen.
			'revision.php'         => array( 'revision' => 'post', 'from' => 'post', 'to' => 'post' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per screen.
			'comment.php'          => array( 'c' => 'comment', 'comment_ID' => 'comment', 'comment_post_ID' => 'post' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per screen.
			'edit-comments.php'    => array( 'p' => 'post', 'delete_comments' => 'comments' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per screen.
			'wp-comments-post.php' => array( 'comment_post_ID' => 'post', 'comment_parent' => 'comment' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per screen.
		) as $screen => $parameters ) {
			foreach ( $parameters as $name => $kind ) {
				$all[ "$screen?$name" ] = array( $screen, $name, $kind );
			}
		}

		return $all;
	}

	/**
	 * WordPress says something else for a post that is not there and for one somebody may not edit.
	 *
	 * @dataProvider screens
	 *
	 * @param string $screen File of the screen.
	 * @param string $name   Name of the parameter.
	 * @param string $kind   What the ID is of, in the plural for a list.
	 */
	public function test_a_screen_gets_the_same_id_for_a_hidden_content_as_for_a_missing_one( string $screen, string $name, string $kind ): void {
		$id    = str_starts_with( $kind, 'comment' ) ? $this->comment : $this->content;
		$value = static fn ( int $id ): int|array => str_ends_with( $kind, 's' ) ? array( $id ) : $id;
		$ask   = fn ( int $id ): array => $this->request( $screen, array( $name => $value( $id ), 'action' => 'edit', 'word' => $id ), 'wp-comments-post.php' === $screen ? 'wp_loaded' : 'admin_init' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( array( $id, self::MISSING ) as $hidden ) {
			$this->assertSame( array( $name => $value( Known_Ids::NONE ), 'action' => 'edit', 'word' => $hidden ), $ask( $hidden ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		}
		wp_set_current_user( $this->member );
		$this->assertSame( $value( $id ), $ask( $id )[ $name ] );
	}

	/**
	 * WordPress names the parameters in the function of each action, so a new action or parameter is noticed here.
	 */
	public function test_every_id_wordpress_reads_in_an_ajax_action_is_looked_at(): void {
		// What is no post and no comment.
		$others = array( 'delete-tag tag_ID', 'delete-link id', 'delete-meta id', 'inline-save-tax tax_ID', 'autocomplete-user site_id', 'heartbeat screen_id', 'destroy-sessions user_id', 'send-password-reset user_id', 'wp-privacy-export-personal-data id', 'wp-privacy-erase-personal-data id' );
		$source = static function ( string $name ): string {
			$about = new ReflectionFunction( $name );
			return implode( '', array_slice( (array) file( (string) $about->getFileName() ), (int) $about->getStartLine(), (int) $about->getEndLine() - (int) $about->getStartLine() ) );
		};
		$known  = array();
		$asked  = 0;
		add_filter( 'wp_doing_ajax', '__return_true' );
		foreach ( Ways::ajax_actions() as $action => $function ) {
			$code = $source( $function );
			// Some only hand over to another one.
			preg_match_all( '/\bwp_ajax_\w+(?=\()/', $code, $next );
			$code .= implode( '', array_map( $source, $next[0] ) );
			preg_match_all( "/\\\$_(?:GET|POST|REQUEST)\[\s*'(\w+)'\s*\]/", $code, $names );
			foreach ( preg_grep( '/(^|_)(id|ids|post|parent|p|postid)$/i', array_unique( $names[1] ) ) as $name ) {
				if ( in_array( "$action $name", $others, true ) ) {
					$known[] = "$action $name";
					continue;
				}
				$is_comment = in_array( $name, array( 'comment_ID', 'approve_parent' ), true ) || in_array( $action, array( 'delete-comment', 'dim-comment' ), true );
				$values     = $this->request( 'admin-ajax.php', array( 'action' => $action, $name => $is_comment ? $this->comment : $this->content ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
				$this->assertSame( Known_Ids::NONE, $values[ $name ], "$action $name" );
				++$asked;
			}
		}
		$this->assertSame( array(), array_diff( $others, $known ), 'WordPress does not ask for these any more.' );
		$this->assertGreaterThan( 30, $asked );

		// Two have the ID further inside.
		$ask  = static function ( string $action, string $name, mixed $value ): mixed {
			$_REQUEST = array( 'action' => $action );
			$_POST    = array( $name => $value );
			Requests::replace();
			$new      = $_POST[ $name ]; // phpcs:ignore WordPress.Security -- Read by the test.
			$_REQUEST = array();
			$_POST    = array();
			return $new;
		};
		$item = static fn ( string $type, int $id ): array => array( 'menu-item-type' => $type, 'menu-item-object-id' => $id ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame(
			array( $item( 'post_type', Known_Ids::NONE ), $item( 'taxonomy', $this->content ), array( 'menu-item-type' => 'post_type' ), 'nothing' ),
			$ask( 'add-menu-item', 'menu-item', array( $item( 'post_type', $this->content ), $item( 'taxonomy', $this->content ), array( 'menu-item-type' => 'post_type' ), 'nothing' ) ),
			'A term can have the same ID.'
		);
		$this->assertSame( array( 'id' => Known_Ids::NONE ), $ask( 'send-attachment-to-editor', 'attachment', array( 'id' => $this->content ) ) );
		$this->assertSame( array( 'url' => '' ), $ask( 'send-attachment-to-editor', 'attachment', array( 'url' => '' ) ) );
		foreach ( array( 'menu-item' => array( $item( 'post_type', $this->content ) ), 'attachment' => array( 'id' => $this->content ) ) as $name => $value ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( $value, $ask( 'of_another_plugin', $name, $value ) );
		}
		foreach ( array( Notices::TYPE => Known_Ids::NONE, 'category' => $this->content ) as $of => $expected ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$_REQUEST = array( 'action' => 'menu-quick-search' );
			$_POST    = array( 'type' => 'get-post-item', 'object_type' => $of, 'ID' => $this->content ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			Requests::replace();
			$this->assertSame( $expected, $_POST['ID'], $of ); // phpcs:ignore WordPress.Security -- Read by the test.
		}
		$_REQUEST = array();
		$_POST    = array();
	}

	/**
	 * WordPress says in the comment of each method which argument is an ID and which one the username.
	 */
	public function test_every_id_in_a_method_of_xmlrpc_is_looked_at(): void {
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		$login = get_userdata( $this->member )->user_login;
		$asked = 0;
		foreach ( ( new ReflectionClass( 'wp_xmlrpc_server' ) )->getMethods( ReflectionMethod::IS_PUBLIC ) as $method ) {
			$comment = (string) $method->getDocComment();
			preg_match_all( '/@type\s+\S+\s+\$(\d+)\s+(Post|Page|Attachment|Revision|Comment) ID/', $comment, $found, PREG_SET_ORDER );
			preg_match( '/@type\s+\S+\s+\$(\d+)\s+Username/', $comment, $user );
			foreach ( $found as list( , $index, $kind ) ) {
				$id     = 'Comment' === $kind ? $this->comment : $this->content;
				$given  = array( $index => $id ) + array_fill( 0, 5, '' );
				$hidden = array( $index => Known_Ids::NONE ) + $given;
				$this->assertSame( $hidden, XMLRPC_Requests::replace( $method->name, $given ), "$method->name without a login" );
				$given[ $user[1] ] = $login;
				$this->assertSame( $given, XMLRPC_Requests::replace( $method->name, $given ), "$method->name for whoever sees it" );
				++$asked;
			}
		}
		$this->assertGreaterThan( 20, $asked );
		$this->assertSame( Known_Ids::NONE, XMLRPC_Requests::replace( 'mt_getTrackbackPings', $this->content ) );

		foreach ( array(
			array( 'wp_newPost', 3, 'post_parent' ),
			array( 'wp_newPost', 3, 'post_thumbnail' ),
			array( 'wp_editPost', 4, 'post_parent' ),
			array( 'wp_editPost', 4, 'post_thumbnail' ),
			array( 'wp_newPage', 3, 'wp_page_parent_id' ),
			array( 'wp_editPage', 4, 'wp_page_parent_id' ),
			array( 'mw_newPost', 3, 'wp_page_parent_id' ),
			array( 'mw_newPost', 3, 'wp_post_thumbnail' ),
			array( 'mw_editPost', 3, 'wp_page_parent_id' ),
			array( 'mw_editPost', 3, 'wp_post_thumbnail' ),
			array( 'wp_getMediaLibrary', 3, 'parent_id' ),
			array( 'wp_getComments', 3, 'post_id' ),
			array( 'wp_newComment', 4, 'comment_parent' ),
		) as list( $method, $index, $name ) ) {
			$id     = 'comment_parent' === $name ? $this->comment : $this->content;
			$given  = array( $index => array( $name => $id, 'number' => $id ) ) + array_fill( 0, 5, '' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$hidden = array( $index => array( $name => Known_Ids::NONE, 'number' => $id ) ) + $given; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertSame( $hidden, XMLRPC_Requests::replace( $method, $given ), "$method $name" );
		}
		$twin = self::factory()->user->create( array( 'user_login' => 'one@example.org' ) );
		self::factory()->user->create( array( 'user_email' => 'one@example.org' ) );
		Assignments::add( $twin, array( 'department' => (int) substr( $this->rule, strlen( 'departments-' ) ) ) );
		$given = array( 0, 'one@example.org', '', $this->content );
		$this->assertSame( $given, XMLRPC_Requests::replace( 'wp_getPost', $given ), 'WordPress looks for a username first.' );

		$given = array( 0, get_userdata( $this->member )->user_email, '', $this->content );
		$this->assertSame( $given, XMLRPC_Requests::replace( 'wp_getPost', $given ), 'An address is a login as well.' );

		$others = array( 'one' => 'mine_wp_getPost', 'two' => 'this:wp_getUser' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( $others, XMLRPC_Requests::wrap( $others ), 'A function of another plugin, and a method without a post.' );
	}

	/**
	 * A post and a comment, or a term, can have the same ID. So the route decides what an ID is of.
	 */
	public function test_the_rest_api_gets_no_hidden_id(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test has lost its hooks.

		$post    = self::factory()->post->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $post ) );
		$item    = wp_update_nav_menu_item( wp_create_nav_menu( 'Main' ), 0, array( 'menu-item-type' => 'post_type', 'menu-item-object' => 'post', 'menu-item-object-id' => $post, 'menu-item-status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$none    = Known_Ids::NONE;
		$hidden  = $this->content;
		$all     = array( 'id' => $hidden, 'parent' => $hidden, 'post' => $hidden, 'featured_media' => $hidden, 'post_id' => $hidden, 'object_id' => $hidden, 'number' => $hidden ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$as_post = array( 'id' => $none, 'parent' => $none, 'post' => $none, 'featured_media' => $none ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$as_term = array( 'post' => $none, 'post_id' => $none ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$ask     = static function ( string $route, array $given ): array {
			$request = new WP_REST_Request( 'POST', $route );
			$request->set_body_params( $given );
			apply_filters( 'rest_pre_dispatch', null, rest_get_server(), $request );
			$single = array( $request->get_route(), array_replace( $given, array_intersect_key( $request->get_params(), $given ) ) );

			$many = new WP_REST_Request( 'POST', '/batch/v1' );
			$many->set_body_params( array( 'requests' => array( array( 'path' => $route, 'body' => $given ), array( 'path' => "$route?" . http_build_query( $given ) ), 'nothing' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			apply_filters( 'rest_pre_dispatch', null, rest_get_server(), $many );
			list( $with_body, $with_query, $last ) = $many->get_param( 'requests' );
			list( $path, $query )                  = array( ...explode( '?', $with_query['path'] ), '' );
			parse_str( $query, $values );
			return array( $single, array( $with_body['path'], $with_body['body'] ), array( $path, array_map( 'intval', $values ) ), $last, isset( $with_query['body'] ) );
		};
		foreach ( array(
			array( "/wp/v2/notices/$hidden", "/wp/v2/notices/$none", $as_post ),
			array( "/WP/v2/Notices/$hidden", "/WP/v2/Notices/$none", $as_post ),
			array( "/wp/v2/posts/$post", "/wp/v2/posts/$post", $as_post ),
			array( "/wp/v2/posts/$post/revisions/$hidden", "/wp/v2/posts/$post/revisions/$none", $as_post ),
			array( "/wp/v2/posts/$post/Autosaves/$hidden", "/wp/v2/posts/$post/Autosaves/$none", $as_post ),
			array( "/wp/v2/posts/$post/other/$hidden", "/wp/v2/posts/$post/other/$hidden", $as_post ),
			array( "/wp/v2/notices-of-another-plugin/$hidden", "/wp/v2/notices-of-another-plugin/$hidden", array() ),
			array( "/wp/v2/users/$hidden", "/wp/v2/users/$hidden", array() ),
			array( "/wp/v2/categories/$hidden", "/wp/v2/categories/$hidden", $as_term ),
			array( '/wp/v2/block-renderer/core/post-title', '/wp/v2/block-renderer/core/post-title', $as_term ),
			array( "/wp/v2/menu-items/$item", "/wp/v2/menu-items/$item", array( 'object_id' => $none ) + $as_post ),
			array( '/wp/v2/menu-items', '/wp/v2/menu-items', $as_post ),
			array( '/wp/v2/templates/2021//index', '/wp/v2/templates/2021//index', array() ),
			array( "/wp/v2/template-parts/2021theme//header/revisions/$hidden", "/wp/v2/template-parts/2021theme//header/revisions/$none", array( 'id' => $none ) ),
			array( "/wp/v2/templates/2021theme//index/Autosaves/$post/", "/wp/v2/templates/2021theme//index/Autosaves/$post/", array( 'id' => $none ) ),
			array( '/wp/v2/templates/2021theme//index/revisions', '/wp/v2/templates/2021theme//index/revisions', array() ),
		) as list( $route, $path, $changed ) ) {
			$expected = array( $path, array_replace( $all, $changed ) );
			$this->assertSame( array( $expected, $expected, $expected, 'nothing', false ), $ask( $route, $all ), $route );
		}
		foreach ( array( 'post_type' => $none, 'taxonomy' => $hidden ) as $type => $expected ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertSame( $expected, $ask( '/wp/v2/menu-items', array( 'type' => $type, 'object_id' => $hidden ) )[0][1]['object_id'], $type ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
		$given = array( 'type' => 'post_type', 'object_id' => $hidden ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( $given, $ask( '/wp/v2/posts', $given )[0][1], 'Only a menu item leads to something.' );
		$given = array( 'id' => '2021theme//index' );
		$this->assertSame( $given, $ask( '/wp/v2/templates/2021theme//index', $given )[0][1], 'The editor sends the name of a template along.' );
		$given = array( 'id' => $this->comment );
		$this->assertSame( array( 'id' => $none ), $ask( "/wp/v2/comments/$comment", $given )[0][1] );
		// Another plugin takes the route of the terms away.
		add_filter( 'rest_route_for_taxonomy_items', '__return_empty_string' );
		$given = array( 'id' => $comment, 'parent' => $this->comment, 'post' => $hidden ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( "/wp/v2/comments/$none", array( 'id' => $comment, 'parent' => $none, 'post' => $none ) ), $ask( "/wp/v2/comments/$this->comment", $given )[0] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( '/batch/v1', array( 'requests' => 'nothing' ) ), $ask( '/batch/v1', array( 'requests' => 'nothing' ) )[0] );
	}

	public function test_other_requests_are_left_alone(): void {
		$values = array( 'post' => $this->content, 'comment_post_ID' => $this->content ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( $values, $this->request( 'index.php', $values, 'wp_loaded' ), 'Not the form for comments.' );
		$this->assertSame( $values, $this->request( 'options.php', $values ) );
		foreach ( array(
			array( 'delete_all' => '1', 'post_type' => Notices::TYPE, 'post_status' => 'trash' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			array( 'action' => 'menu-quick-search', 'type' => 'quick-search-posttype-' . Post_Type::NAME ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			array( 'action' => 'send-attachment-to-editor', 'attachment' => array( 'id' => $this->content ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			array( 'action' => 'add-menu-item', 'menu-item' => array( array( 'menu-item-type' => 'post_type', 'menu-item-object-id' => $this->content ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		) as $of_ajax ) {
			$this->assertSame( $of_ajax, $this->request( 'options.php', $of_ajax ), 'Another screen has an action of that name.' );
		}
		add_filter( 'wp_doing_ajax', '__return_true' );
		$values += array( 'action' => 'of_another_plugin', 'type' => 'quick-search-posttype-' . Post_Type::NAME ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( $values, $this->request( 'admin-ajax.php', $values ) );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		Notices::unregister();
		$this->assertSame( $values, $this->request( 'post.php', $values ) );
	}

	/**
	 * WordPress would stop at the first one somebody may not delete, and say so.
	 */
	public function test_empty_trash_takes_only_what_somebody_sees(): void {
		$own = $this->notice( array( 'post_author' => $this->other ) );
		foreach ( array( $own, $this->content ) as $id ) {
			wp_trash_post( $id );
		}
		foreach ( array( 'delete_all', 'delete_all2' ) as $button ) {
			$values = $this->empty_trash( 'edit.php', array( $button => 'Empty Trash', 'post_type' => Notices::TYPE, 'post_status' => 'trash' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( array( 'delete', array( $own ) ), array( $values['action'], $values['post'] ) );
			$this->assertArrayNotHasKey( $button, $values );
		}
		$files = array();
		wp_set_current_user( 0 );
		foreach ( array( $own, $this->content, 0 ) as $above ) {
			$files[] = self::factory()->attachment->create( array( 'post_parent' => $above, 'post_status' => 'trash' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
		wp_set_current_user( $this->other );
		$this->assertSame( array( $files[0], $files[2] ), $this->empty_trash( 'upload.php', array( 'delete_all' => 'Empty Trash' ) )['media'] );
		// Posts of WordPress, and a status that is none.
		foreach ( array( array( 'post_type' => 'post', 'post_status' => 'trash' ), array( 'post_type' => Notices::TYPE, 'post_status' => 'nothing' ) ) as $values ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$values += array( 'delete_all' => 'Empty Trash' );
			$this->assertSame( $values, $this->empty_trash( 'edit.php', $values ) );
		}
	}

	/**
	 * Has the plugin look at a click on "Empty Trash".
	 *
	 * @param string                $screen File of the screen.
	 * @param array<string, string> $values Values that were sent.
	 * @return array<string, mixed>
	 */
	private function empty_trash( string $screen, array $values ): array {
		$GLOBALS['pagenow'] = $screen; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As WordPress sets it.
		$_REQUEST           = $values;
		Requests::replace();
		$new      = $_REQUEST; // phpcs:ignore WordPress.Security.NonceVerification -- Read by the test.
		$_REQUEST = array();

		return $new;
	}

	/**
	 * `wp-trackback.php` takes the number at the end of the address by itself, and tells in its answer whether there is a post.
	 */
	public function test_a_trackback_does_not_tell_whether_there_is_a_content(): void {
		$free = self::factory()->post->create();
		foreach ( array( $this->content, self::MISSING, $free ) as $id ) {
			$_GET['tb_id']                     = (string) $id;
			$_SERVER['REQUEST_URI']            = "/wp-trackback.php/$id";
			$GLOBALS['wp_query']               = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As for a new request.
			$GLOBALS['wp_query']->is_trackback = true;
			// Also for a member: the program that sends it has no login.
			foreach ( array( $this->other, $this->member ) as $person ) {
				wp_set_current_user( $person );
				do_action( 'wp', $GLOBALS['wp'] );
			}
			$known = $free === $id ? $id : Known_Ids::NONE;
			$this->assertSame( array( "/wp-trackback.php/$known", (string) $known ), array( $_SERVER['REQUEST_URI'], (string) $_GET['tb_id'] ) ); // phpcs:ignore WordPress.Security -- Read by the test.
			unset( $_GET['tb_id'] );
		}
		$address = "/wp-trackback.php/$this->content";
		do_action( 'wp', $GLOBALS['wp'] );
		$this->assertArrayNotHasKey( 'tb_id', $_GET ); // phpcs:ignore WordPress.Security -- Read by the test.
		$GLOBALS['wp_query']->is_trackback = false;
		$_SERVER['REQUEST_URI']            = $address;
		do_action( 'wp', $GLOBALS['wp'] );
		$this->assertSame( $address, $_SERVER['REQUEST_URI'], 'Any other request keeps its address.' ); // phpcs:ignore WordPress.Security -- Read by the test.
		$_SERVER['REQUEST_URI'] = '';
	}

	/**
	 * Somebody who opens `?author=1` learns that the author exists and has published something.
	 */
	public function test_the_page_of_an_author_is_offered_only_if_there_is_something_to_see(): void {
		global $wpdb;
		$login = get_userdata( $this->author )->user_nicename;
		$ask   = function ( string $asked ): mixed {
			$this->go_to( "/?$asked" );
			parse_str( $asked, $_GET ); // phpcs:ignore WordPress.Security -- As a browser asks.
			return apply_filters( 'redirect_canonical', 'https://example.org/there/', "https://example.org/?$asked" );
		};
		$this->assertFalse( $ask( "author=$this->author" ) );
		$this->assertSame( 'https://example.org/there/', $ask( "author_name=$login" ), 'Whoever asks knows the name.' );
		$this->assertSame( 'https://example.org/there/', $ask( 'p=1' ), 'Every other address goes on.' );
		$this->assertSame( 'https://example.org/there/', $ask( "author=$this->author&p=1" ), 'It is no page of an author.' );
		wp_set_current_user( $this->member );
		$this->assertSame( 'https://example.org/there/', $ask( "author=$this->author" ) );
		$break = static fn ( string $query ): string => str_contains( $query, 'post_author = ' ) && str_contains( $query, 'LIMIT 1' ) ? 'SELECT NOTHING FROM' : $query;
		add_filter( 'query', $break );
		$wpdb->suppress_errors( true );
		$this->assertFalse( $ask( "author=$this->author" ), 'The database failed.' );
		$wpdb->suppress_errors( false );
	}

	/**
	 * What is given out for others to embed is kept there, for everybody.
	 */
	public function test_a_content_has_no_embed_for_anybody(): void {
		$free = self::factory()->post->create();
		foreach ( array( $this->other, $this->member ) as $person ) {
			wp_set_current_user( $person );
			$this->assertFalse( get_oembed_response_data_for_url( home_url( "/?p=$this->content&post_type=" . Notices::TYPE ), array() ) );
			$this->assertSame( 404, $this->embed( $this->content )->get_status() );
		}
		$this->assertSame( 200, $this->embed( $free )->get_status() );
		$GLOBALS['post'] = get_post( $this->content ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress takes it for the ID 0.
		$this->assertSame( Known_Ids::NONE, apply_filters( 'oembed_request_post_id', 0, '' ) );
		wp_set_current_user( $this->member );
		$this->go_to( "/?p=$this->content&post_type=" . Notices::TYPE );
		$this->assertTrue( is_single() );
		$this->assertStringNotContainsString( 'oembed', get_echo( 'wp_oembed_add_discovery_links' ) );
		$this->go_to( "/?p=$free" );
		$this->assertStringContainsString( 'oembed', get_echo( 'wp_oembed_add_discovery_links' ) );
	}

	/**
	 * Asks for the data of an embed.
	 *
	 * @param int $id ID of the post.
	 * @return \WP_REST_Response
	 */
	private function embed( int $id ): \WP_REST_Response {
		$request = new \WP_REST_Request( 'GET', '/oembed/1.0/embed' );
		$request->set_param( 'url', home_url( "/?p=$id" ) );

		return rest_do_request( $request );
	}

	/**
	 * The mails hold the title and the comment.
	 */
	public function test_mails_about_a_comment_go_only_to_those_who_see_the_content(): void {
		update_option( 'admin_email', get_userdata( $this->other )->user_email );
		$to   = array();
		$note = static function ( mixed $is_sent, array $mail ) use ( &$to ): bool {
			$to[] = $mail['to'];
			return true;
		};
		add_filter( 'pre_wp_mail', $note, 10, 2 );
		$add_member = fn ( array $addresses ): array => array( ...$addresses, get_userdata( $this->member )->user_email, 'nobody@example.org' );
		add_filter( 'comment_moderation_recipients', $add_member );
		wp_set_current_user( 0 );
		wp_notify_postauthor( $this->comment );
		$this->assertSame( array( get_userdata( $this->author )->user_email ), $to, 'The author of the content sees it.' );
		$this->assertSame( array( get_userdata( $this->member )->user_email ), apply_filters( 'comment_notification_recipients', $add_member( array() ), $this->comment ) );
		$to = array();
		wp_set_comment_status( $this->comment, 'hold' );
		$to = array();
		wp_notify_moderator( $this->comment );
		$this->assertEqualsCanonicalizing( array( get_userdata( $this->author )->user_email, get_userdata( $this->member )->user_email ), $to );

		$to      = array();
		$free    = self::factory()->post->create();
		$comment = self::factory()->comment->create( array( 'comment_post_ID' => $free, 'comment_approved' => '0' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		wp_notify_moderator( $comment );
		$this->assertContains( get_userdata( $this->other )->user_email, $to, 'Mails about other posts go as before.' );
		$this->assertContains( 'nobody@example.org', $to, 'An address without an account as well.' );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->comments, array( 'comment_post_ID' => 0 ), array( 'comment_ID' => $comment ) );
		clean_comment_cache( $comment );
		$GLOBALS['post'] = get_post( $this->content ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress takes it for the ID 0.
		$this->assertSame( array( 'nobody@example.org' ), apply_filters( 'comment_notification_recipients', array( 'nobody@example.org' ), $comment ), 'A comment on nothing.' );
	}

	/**
	 * Whoever runs the tools may not see the content, but the person has a right to what they wrote.
	 */
	public function test_the_tools_for_personal_data_find_every_comment(): void {
		$exporters = apply_filters( 'wp_privacy_personal_data_exporters', array() );
		$export    = call_user_func( $exporters['wordpress-comments']['callback'], 'writer@example.org', 1 );
		$text      = (string) wp_json_encode( $export );
		$this->assertStringContainsString( 'Mine', $text );
		$this->assertStringNotContainsString( 'Notice', $text );
		$this->assertStringNotContainsString( 'notice', str_replace( Notices::TYPE . '=', '', $text ) );
		$this->assertTrue( $export['done'] );
		$this->assertSame( array(), get_comments(), 'Only the tool finds them.' );
		$asked = array();
		$note  = static function ( \WP_Comment_Query $query ) use ( &$asked ): void {
			$asked[] = $query->query_vars;
		};
		add_action( 'pre_get_comments', $note, 1 );
		call_user_func( $exporters['wordpress-comments']['callback'], 'writer@example.org', 1 );
		remove_action( 'pre_get_comments', $note, 1 );
		$this->assertSame( array(), get_comments( $asked[0] ), 'What the tool found is not kept for others.' );

		$erasers = apply_filters( 'wp_privacy_personal_data_erasers', array() );
		$erased  = call_user_func( $erasers['wordpress-comments']['callback'], 'writer@example.org', 1 );
		$this->assertTrue( $erased['items_removed'] );
		$this->assertTrue( $erased['done'] );
		$this->assertSame( array(), get_comments() );
		wp_set_current_user( $this->member );
		clean_comment_cache( $this->comment );
		$this->assertSame( '', get_comment( $this->comment )->comment_author_email );
	}

	/**
	 * A task without a person sees nothing. WordPress must still find the revisions of the post it saves, or it writes one more each time and never deletes the old ones.
	 */
	public function test_saving_without_a_person_keeps_the_revisions_in_order(): void {
		add_filter( 'wp_revisions_to_keep', static fn (): int => 2 );
		wp_set_current_user( 0 );
		foreach ( array( 'One', 'Two', 'Three', 'Three', 'Four' ) as $text ) {
			wp_update_post( array( 'ID' => $this->content, 'post_content' => $text ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
		$this->assertSame( array(), wp_get_post_revisions( $this->content ), 'Afterwards nobody sees them again.' );
		wp_set_current_user( $this->member );
		$this->assertSame( array( 'Four', 'Three' ), array_values( wp_list_pluck( wp_get_post_revisions( $this->content ), 'post_content' ) ) );

		// Plugins for languages have WordPress ask the filters for every query.
		add_action( 'pre_get_posts', static fn ( WP_Query $query ) => $query->set( 'suppress_filters', false ) );
		wp_set_current_user( 0 );
		foreach ( array( 'Four', 'Five' ) as $text ) {
			wp_update_post( array( 'ID' => $this->content, 'post_content' => $text ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
		wp_set_current_user( $this->member );
		$this->assertSame( array( 'Five', 'Four' ), array_values( wp_list_pluck( wp_get_post_revisions( $this->content ), 'post_content' ) ) );
	}

	/**
	 * Another plugin can save a content while somebody is there who does not see it. A revision without its content would be a post of its own that nothing hides.
	 */
	public function test_a_revision_belongs_to_its_content_whoever_is_logged_in(): void {
		wp_set_current_user( $this->other );
		wp_update_post( array( 'ID' => $this->content, 'post_content' => 'We move in May.' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$revisions = get_posts( array( 'post_type' => 'revision', 'post_status' => 'any', 'author' => $this->other, 'numberposts' => -1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array(), $revisions, 'The person does not see it.' );
		wp_set_current_user( $this->member );
		$revisions = wp_get_post_revisions( $this->content );
		$this->assertSame( 'We move in May.', reset( $revisions )->post_content );
		$this->assertSame( $this->content, reset( $revisions )->post_parent );
		wp_delete_post( $this->content, true );
		$this->assertNull( get_post( reset( $revisions )->ID ), 'It goes with its content.' );
	}

	/**
	 * Term counts are stored once for everybody.
	 */
	public function test_the_number_of_a_term_holds_no_contents(): void {
		register_taxonomy( 'test_topic', array( Notices::TYPE, 'post', 'attachment' ), array( 'hierarchical' => true ) );
		$above = self::factory()->term->create( array( 'taxonomy' => 'test_topic' ) );
		$term  = self::factory()->term->create( array( 'taxonomy' => 'test_topic', 'parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$post  = self::factory()->post->create();
		$files = array_map( static fn ( int $id ): int => self::factory()->attachment->create( array( 'post_parent' => $id ) ), array( $post, $this->content ) );
		foreach ( array( $this->content, $post, self::factory()->post->create( array( 'post_status' => 'draft' ) ), ...$files ) as $id ) {
			wp_set_object_terms( $id, $term, 'test_topic' );
		}
		$count = static function () use ( &$term ): int {
			return get_term( $term, 'test_topic' )->count;
		};
		$this->assertSame( 2, $count(), 'The post and its file.' );
		wp_update_term_count_now( array( get_term( $term )->term_taxonomy_id ), 'test_topic' );
		$this->assertSame( 2, $count() );
		wp_trash_post( $post );
		$this->assertSame( 0, $count() );
		$terms = get_terms( array( 'taxonomy' => 'test_topic', 'pad_counts' => true, 'hide_empty' => false, 'hierarchical' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 0, 0 ), wp_list_pluck( $terms, 'count' ), 'WordPress would count those below it itself.' );
		$this->assertTrue( apply_filters( 'get_terms_args', array( 'pad_counts' => true ), array( 'category' ) )['pad_counts'], 'No content has a category.' );
		$this->assertSame( '', (string) get_taxonomy( 'category' )->update_count_callback );
		unregister_taxonomy( 'test_topic' );

		register_taxonomy( 'test_topic', Notices::TYPE, array( 'update_count_callback' => '_update_generic_term_count' ) );
		$this->assertSame( '_update_generic_term_count', get_taxonomy( 'test_topic' )->update_count_callback, 'Whoever counts in their own way goes on.' );
		unregister_taxonomy( 'test_topic' );

		register_taxonomy( 'test_topic', 'post' );
		register_taxonomy_for_object_type( 'test_topic', Notices::TYPE );
		$term = self::factory()->term->create( array( 'taxonomy' => 'test_topic' ) );
		wp_set_object_terms( $this->content, $term, 'test_topic' );
		$this->assertSame( 0, $count(), 'Contents got the taxonomy later.' );
		wp_set_object_terms( self::factory()->post->create(), $term, 'test_topic' );
		$this->assertSame( 1, $count() );
		$break = static fn ( string $query ): string => str_contains( $query, 'relation.term_taxonomy_id' ) ? 'SELECT NOTHING FROM' : $query;
		add_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( true );
		wp_update_term_count_now( array( get_term( $term )->term_taxonomy_id ), 'test_topic' );
		$GLOBALS['wpdb']->suppress_errors( false );
		remove_filter( 'query', $break );
		$this->assertSame( 1, $count(), 'The database failed.' );
		add_filter( 'update_post_term_count_statuses', '__return_empty_array' );
		wp_update_term_count_now( array( get_term( $term )->term_taxonomy_id ), 'test_topic' );
		$this->assertSame( 0, $count(), 'Another plugin has none of them counted.' );
		remove_filter( 'update_post_term_count_statuses', '__return_empty_array' );
		unregister_taxonomy( 'test_topic' );

		Notices::unregister();
		register_taxonomy( 'test_topic', array( Notices::TYPE, 'post' ) );
		Notices::register();
		$term = self::factory()->term->create( array( 'taxonomy' => 'test_topic' ) );
		wp_set_object_terms( $this->content, $term, 'test_topic' );
		$this->assertSame( 0, $count(), 'The type came after its taxonomy.' );
		unregister_taxonomy( 'test_topic' );

		register_taxonomy( 'test_topic', Notices::TYPE );
		$term = self::factory()->term->create( array( 'taxonomy' => 'test_topic' ) );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->term_taxonomy, array( 'count' => 5 ), array( 'term_id' => $term ) );
		wp_set_object_terms( $this->content, $term, 'test_topic' );
		$this->assertSame( 0, $count(), 'Only contents have it, and it had a number before.' );
		unregister_taxonomy( 'test_topic' );
	}

	/**
	 * The form of the menus sends back the label it showed, and that would stay for everybody.
	 */
	public function test_saving_a_menu_changes_no_item_with_a_hidden_content(): void {
		$menu = wp_create_nav_menu( 'Main' );
		// The form sends the place of each item. Without one, WordPress puts an item behind those that whoever is logged in sees, so both would stand at the same place.
		$add   = fn ( string $title, int $place, int $id = 0 ): int => wp_update_nav_menu_item( $menu, $id, array( 'menu-item-type' => 'post_type', 'menu-item-object' => Notices::TYPE, 'menu-item-object-id' => $this->content, 'menu-item-title' => $title, 'menu-item-position' => $place, 'menu-item-status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		wp_set_current_user( $this->member );
		$item  = $add( '', 1 );
		$named = $add( 'Own label', 2 );
		wp_set_current_user( $this->other );
		$shown = wp_get_nav_menu_items( $menu, array( 'post_status' => 'any' ) );
		$this->assertSame( array(), $shown, 'It is left out of the menu.' );
		$as_edited = wp_setup_nav_menu_item( get_post( $item ) );
		$this->assertSame( "#$this->content (no title)", $as_edited->title );
		$this->assertTrue( $as_edited->_invalid );
		$this->assertSame( 'Own label', wp_setup_nav_menu_item( get_post( $named ) )->title );
		$add( $as_edited->title, 1, $item );
		$add( 'New label', 2, $named );
		wp_set_current_user( $this->member );
		$titles = static fn (): array => wp_list_pluck( wp_get_nav_menu_items( $menu ), 'title' );
		$this->assertSame( array( 'Notice', 'New label' ), $titles() );
		$add( $as_edited->title, 2, $named );
		$this->assertSame( array( 'Notice', $as_edited->title ), $titles(), 'Whoever sees the content can call it what they want.' );
	}

	/**
	 * An item can be there from a time when somebody saw the content, or because a program added it.
	 */
	public function test_an_item_of_a_menu_does_not_say_where_it_leads(): void {
		global $wpdb;
		$menu       = wp_create_nav_menu( 'Main' );
		$item       = static function ( string $type, string $name, int $id ) use ( $menu ): object {
			$item = wp_update_nav_menu_item( $menu, 0, array( 'menu-item-type' => $type, 'menu-item-object' => $name, 'menu-item-object-id' => $id, 'menu-item-status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			return wp_setup_nav_menu_item( get_post( $item ) );
		};
		$location   = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$department = Departments::add( 'Research' );
		wp_update_post( array( 'ID' => $this->content, 'post_title' => 'Layoffs' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		foreach ( array(
			array( 'post_type', Notices::TYPE, $this->content, 'Notice' ),
			array( 'post_type', Post_Type::NAME, $location, 'Location' ),
			array( 'taxonomy', Department_Terms::NAME, $department, 'Department' ),
		) as list( $type, $name, $id, $label ) ) {
			$found = $item( $type, $name, $id );
			$this->assertSame( array( "#$id (no title)", '', true, $label ), array( $found->title, $found->url, $found->_invalid, $found->type_label ) );
		}
		$found = wp_setup_nav_menu_item( get_post( $this->content ) );
		$this->assertSame( array( "#$this->content (no title)", '' ), array( $found->title, $found->url ), 'A content that could become an item.' );
		require_once ABSPATH . 'wp-admin/includes/template.php';
		$draft = $this->notice( array( 'post_status' => 'draft' ) );
		$this->assertSame( 'Notice', $item( 'post_type', Notices::TYPE, $draft )->type_label, 'WordPress says "Draft" there.' );

		// Another kind of thing with the same ID. It is below the IDs of all terms, see bootstrap.php: otherwise new terms would get those of posts in the tests that follow.
		$id = 99999;
		$this->assertSame( $id, $this->notice( array( 'import_id' => $id ) ) );
		$this->assertTrue( Single::is_hidden( $id ) );
		$wpdb->insert( $wpdb->terms, array( 'term_id' => $id, 'name' => 'News', 'slug' => 'news' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$wpdb->insert( $wpdb->term_taxonomy, array( 'term_id' => $id, 'taxonomy' => 'category', 'description' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( 'News', $item( 'taxonomy', 'category', $id )->title );
	}

	/**
	 * The address of a page below another one has the slug of that in it.
	 */
	public function test_nobody_puts_a_post_below_a_hidden_content(): void {
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$put   = static fn ( int $above ): int => get_post( wp_update_post( array( 'ID' => $page, 'post_parent' => $above ) ) )->post_parent; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( 0, $put( $this->content ) );
		$above = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertSame( $above, $put( $above ) );
		$this->assertSame( $above, $put( $this->content ), 'The one before stays.' );
		wp_set_current_user( $this->member );
		$this->assertSame( $this->content, $put( $this->content ) );
		wp_set_current_user( $this->other );
		$this->assertSame( $this->content, $put( $this->content ), 'Saving a post does not move it.' );
		wp_set_current_user( 0 );
		$this->assertSame( $this->content, get_post( wp_insert_attachment( array( 'post_parent' => $this->content ) ) )->post_parent, 'A task without a person goes on.' );
	}

	/**
	 * `export_wp()` reads the posts by itself. If a later version does it in a way this one does not know, the file must not be written.
	 */
	public function test_the_export_stops_at_a_hidden_content(): void {
		Export::start();
		$message = '';
		try {
			setup_postdata( get_post( self::factory()->post->create() ) );
			setup_postdata( get_post( $this->content ) );
		} catch ( WPDieException $stop ) {
			$message = $stop->getMessage();
		} finally {
			Export::stop();
		}
		$this->assertSame( 'The export stopped, because it would have contained something you may not see.', $message );
		setup_postdata( get_post( $this->content ) );
		wp_reset_postdata();
		$this->assertFalse( has_filter( 'query', array( Export::class, 'limit' ) ) );
	}

	/**
	 * With and without a type of content that has an audience: the organization is there from the first day on.
	 *
	 * @testWith [true]
	 *           [false]
	 *
	 * @param bool $has_contents Whether there is such a type.
	 */
	public function test_the_search_for_menus_finds_nothing_of_the_organization( bool $has_contents ): void {
		require_once ABSPATH . 'wp-admin/includes/nav-menu.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$page     = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Hamburg, a page' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$location = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$names    = array(
			'posttype-' . Post_Type::NAME        => $location,
			'taxonomy-' . Post_Type::REGION      => self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION, 'name' => 'Hamburg' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'taxonomy-' . Department_Terms::NAME => Departments::add( 'Hamburg' ),
			'taxonomy-' . Positions::NAME        => Departments::add_position( 'Hamburg' ),
		);
		if ( ! $has_contents ) {
			Notices::unregister();
		}
		add_filter( 'wp_doing_ajax', '__return_true' );
		$ask = static function ( array $request ): string {
			$_POST    = $request + array( 'action' => 'menu-quick-search', 'q' => 'Hamburg' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$_REQUEST = $_POST; // phpcs:ignore WordPress.Security -- As in a request.
			Requests::replace();
			ob_start();
			_wp_ajax_menu_quick_search( $_POST ); // phpcs:ignore WordPress.Security -- As in a request.
			return (string) ob_get_clean();
		};
		$this->assertStringContainsString( "\"ID\":$page", $ask( array( 'type' => 'quick-search-posttype-page' ) ) );
		foreach ( $names as $name => $id ) {
			$this->assertSame( '', $ask( array( 'type' => "quick-search-$name" ) ) );
			$this->assertSame( '', $ask( array( 'type' => 'get-post-item', 'object_type' => explode( '-', $name )[1], 'ID' => $id ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		}
		$this->assertSame( '', $ask( array( 'type' => 'get-post-item', 'object_type' => 'page' ) ), 'Somebody named no page.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$_POST    = array();
		$_REQUEST = array();
		Notices::register();
	}

	/**
	 * WordPress names no taxonomy when it searches there, so it takes all of them, and it lists any type a request has.
	 */
	public function test_the_customizer_names_nothing_of_the_organization(): void {
		require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$names    = array(
			array( 'post_type', Post_Type::NAME, Locations::add( array(), array( 'post_title' => 'Hamburg' ) ) ),
			array( 'taxonomy', Post_Type::REGION, self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION, 'name' => 'Hamburg' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			array( 'taxonomy', Department_Terms::NAME, Departments::add( 'Hamburg' ) ),
			array( 'taxonomy', Positions::NAME, Departments::add_position( 'Hamburg' ) ),
			array( 'taxonomy', Channels::NAME, self::factory()->term->create( array( 'taxonomy' => Channels::NAME, 'name' => 'Hamburg' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		);
		$category = self::factory()->category->create( array( 'name' => 'Hamburg, a category' ) );
		$manager  = new WP_Customize_Manager();
		$found    = $manager->nav_menus->search_available_items_query( array( 's' => 'Hamburg' ) );
		$this->assertSame( array( "term-$category" ), array_column( $found, 'id' ) );
		$this->assertContains( "term-$category", array_column( $manager->nav_menus->load_available_items_query( 'taxonomy', 'category' ), 'id' ) );
		$item = static fn ( string $type, string $name, int $id, string $label ): array => ( new WP_Customize_Nav_Menu_Item_Setting( $manager, 'nav_menu_item[-1]', array( 'default' => array( 'type' => $type, 'object' => $name, 'object_id' => $id, 'title' => $label ) + ( new WP_Customize_Nav_Menu_Item_Setting( $manager, 'nav_menu_item[-1]' ) )->default ) ) )->value_as_wp_post_nav_menu_item()->to_array(); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( $names as list( $type, $name, $id ) ) {
			$this->assertSame( array(), $manager->nav_menus->load_available_items_query( $type, $name ), $name );
			$this->assertStringNotContainsString( 'Hamburg', (string) wp_json_encode( $item( $type, $name, $id, '' ) ), $name );
			$this->assertSame( 'Office', $item( $type, $name, $id, 'Office' )['title'], 'A label somebody wrote stays.' );
		}
		$this->assertSame( 'Hamburg, a category', $item( 'taxonomy', 'category', $category, '' )['title'] );
	}

	/**
	 * The address of a page has those of all above it in it. The audience of a content does not come from the one above it, so a visible one can stand below a hidden one.
	 */
	public function test_a_content_below_a_hidden_one_does_not_name_it(): void {
		Notices::register( true );
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();
		Notices::register( true );
		flush_rewrite_rules();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test does not know the parent.
		wp_set_current_user( $this->member );
		$above  = $this->notice( array( 'post_name' => 'layoffs', 'post_title' => 'Layoffs' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$below  = Notices::add( array( 'organization' ), array( 'post_name' => 'canteen', 'post_parent' => $above, 'post_author' => $this->author ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$last   = Notices::add( array( 'organization' ), array( 'post_name' => 'menu', 'post_parent' => $below, 'post_author' => $this->author ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$reader = self::factory()->user->create( array( 'role' => 'administrator' ) );
		Assignments::add( $reader, array( 'department' => Departments::add( 'IT' ) ) );
		$post   = self::factory()->post->create();
		$usual  = array( $below => 'layoffs/canteen', $last => 'layoffs/canteen/menu' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$crumbs = static fn (): array => array_column( apply_filters( 'block_core_breadcrumbs_items', array( array( 'label' => 'Layoffs', 'url' => get_permalink( $above ) ), array( 'label' => '(no title)', 'url' => get_permalink( self::MISSING ) ), array( 'label' => 'Canteen', 'url' => get_permalink( $below ) ), array( 'label' => 'Post', 'url' => home_url( "/?p=$post" ) ), array( 'label' => 'Other', 'url' => home_url( "/abc$above" ) ), array( 'label' => 'Menu' ) ) ), 'label' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.

		wp_set_current_user( $reader );
		$this->assertSame( '', get_page_uri( $above ) );
		foreach ( $usual as $id => $path ) {
			$this->assertSame( home_url( '/?post_type=' . Notices::TYPE . "&p=$id" ), get_permalink( $id ) );
			$this->assertSame( basename( $path ), get_page_uri( $id ) );
			$answer = rest_do_request( "/wp/v2/notices/$id" );
			$this->assertSame( $id === $below ? 0 : $below, $answer->get_data()['parent'] );
			$this->assertSame( $id === $last, isset( $answer->get_links()['up'] ) );
			// The other address leads there as well, such as in a mail of somebody who sees both.
			foreach ( array( get_permalink( $id ), home_url( "/test_notice/$path/" ) ) as $address ) {
				$this->go_to( $address );
				$this->assertTrue( is_singular( Notices::TYPE ) && get_queried_object_id() === $id, $address );
				$this->assertNull( redirect_canonical( $address, false ), 'WordPress sends nobody on.' );
			}
		}
		$this->assertSame( array( 'Canteen', 'Post', 'Other', 'Menu' ), $crumbs() );
		$this->assertSame( array( '0', (string) $below ), array_map( static fn ( int $id ): string => apply_filters( 'xmlrpc_prepare_post', array( 'post_parent' => (string) get_post( $id )->post_parent ) )['post_parent'], array( $below, $last ) ) );
		$list = array( 'items' => array( array( 'parent' => $above ), array( 'parent' => $below ), array( 'id' => $last ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 'items' => array( array( 'parent' => 0 ), array( 'parent' => $below ), array( 'id' => $last ) ) ), apply_filters( 'wp_ability_execute_result', $list, 'core/content-query', null, null ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 'wp_page_parent_id' => 0 ), apply_filters( 'xmlrpc_prepare_page', array( 'wp_page_parent_id' => $above ) ) );
		$this->assertSame( array( 'title' => 'Mine' ), apply_filters( 'xmlrpc_prepare_post', array( 'title' => 'Mine' ) ), 'Somebody asked for some fields.' );
		$this->assertSame( $list, apply_filters( 'wp_ability_execute_result', $list, 'other/ability', null, null ), 'A parent can be something else there.' );

		wp_set_current_user( $this->member );
		foreach ( $usual as $id => $path ) {
			$this->assertSame( home_url( "/test_notice/$path/" ), get_permalink( $id ) );
			$this->assertSame( $path, get_page_uri( $id ) );
			$answer = rest_do_request( "/wp/v2/notices/$id" );
			$this->assertSame( get_post( $id )->post_parent, $answer->get_data()['parent'] );
			$this->assertTrue( isset( $answer->get_links()['up'] ) );
		}
		$this->assertSame( array( 'Layoffs', 'Canteen', 'Post', 'Other', 'Menu' ), $crumbs() );
	}

	/**
	 * No screen of WordPress offers a page a content to stand below, but the REST API takes any ID.
	 */
	public function test_a_page_below_a_hidden_content_does_not_name_it(): void {
		$this->set_permalink_structure( '/%postname%/' );
		create_initial_taxonomies();
		Notices::register( true );
		flush_rewrite_rules();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test does not know the type.
		wp_update_post( array( 'ID' => $this->content, 'post_name' => 'layoffs' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		wp_set_current_user( $this->member );
		$page    = static fn ( string $name, int $post_parent ): int => self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => $name, 'post_parent' => $post_parent ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$below   = $page( 'canteen', $this->content );
		$last    = $page( 'menu', $below );
		$orphan  = $page( 'orphan', self::MISSING );
		$answers = static function ( int $id ): array {
			$answer = rest_do_request( "/wp/v2/pages/$id" );
			return array( get_permalink( $id ), get_page_uri( $id ), $answer->get_data()['link'], $answer->get_data()['parent'], isset( $answer->get_links()['up'] ) );
		};
		$usual   = home_url( '/layoffs/canteen/' );
		$this->assertSame( array( $usual, 'layoffs/canteen', $usual, $this->content, true ), $answers( $below ) );
		$this->assertSame( array( "{$usual}menu/", 'layoffs/canteen/menu', "{$usual}menu/", $below, true ), $answers( $last ) );

		wp_set_current_user( $this->other );
		$plain = home_url( "/?page_id=$below" );
		$this->assertSame( array( $plain, 'canteen', $plain, 0, false ), $answers( $below ) );
		$plain = home_url( "/?page_id=$last" );
		$this->assertSame( array( $plain, 'menu', $plain, $below, true ), $answers( $last ) );
		foreach ( array( $below, $last ) as $id ) {
			$this->go_to( get_permalink( $id ) );
			$this->assertTrue( is_page( $id ) );
			$this->assertNull( redirect_canonical( get_permalink( $id ), false ), 'WordPress sends nobody on.' );
		}
		$this->assertSame( home_url( '/orphan/' ), get_permalink( $orphan ), 'Without a content nothing changes for a page.' );
		$this->assertSame( 'https://example.org/', apply_filters( 'page_link', 'https://example.org/', self::MISSING ), 'Another plugin gives an address to what is no post.' );
	}

	/**
	 * What is flat names nothing above it.
	 */
	public function test_a_flat_post_below_a_hidden_content_stays_as_it_is(): void {
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test has lost its hooks.

		$post   = self::factory()->post->create();
		$notice = Notices::add( array( 'organization' ), array( 'post_name' => 'canteen' ) );
		foreach ( array( $post, $notice ) as $id ) {
			$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $this->content ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
		Assignments::add( $this->other, array( 'department' => Departments::add( 'IT' ) ) );
		wp_set_current_user( $this->other );
		$this->assertSame( home_url( '/?' . Notices::TYPE . '=canteen' ), get_permalink( $notice ) );
		$this->assertArrayNotHasKey( 'parent', rest_do_request( "/wp/v2/posts/$post" )->get_data() );
	}

	/**
	 * A form shows whoever does not see the content above that there is none, and sends that back.
	 */
	public function test_saving_leaves_a_content_below_a_hidden_one(): void {
		Notices::register( true );
		wp_set_current_user( $this->member );
		$below = Notices::add( array( 'organization' ), array( 'post_parent' => $this->content ) );
		$free  = Notices::add( array( 'organization' ) );
		$save  = static function ( int $post_parent ) use ( $below ): int {
			wp_update_post( array( 'ID' => $below, 'post_parent' => $post_parent ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			return get_post( $below )->post_parent;
		};
		Assignments::add( $this->other, array( 'department' => Departments::add( 'IT' ) ) );
		wp_set_current_user( $this->other );
		$this->assertSame( $this->content, $save( 0 ) );
		$this->assertSame( $free, $save( $free ), 'Another place that they see.' );
		$this->assertSame( 0, $save( 0 ) );
		wp_set_current_user( $this->member );
		$this->assertSame( $this->content, $save( $this->content ) );
		$GLOBALS['post'] = get_post( $below ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress takes it for the ID 0.
		wp_set_current_user( $this->other );
		$this->assertSame( 0, get_post( Notices::add( array( 'organization' ) ) )->post_parent, 'A new one stands where it was put.' );
		wp_set_current_user( $this->member );
		$this->assertSame( 0, $save( 0 ) );
	}

	/**
	 * WordPress reads the picture as a plain field in some places, and a form sends back that there is none.
	 */
	public function test_nobody_reads_or_takes_away_a_picture_they_do_not_see(): void {
		require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
		wp_set_current_user( $this->member );
		$picture = self::factory()->attachment->create( array( 'post_parent' => $this->content ) );
		$another = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg' );
		$post    = self::factory()->post->create();
		$empty   = self::factory()->post->create();
		update_post_meta( $post, '_thumbnail_id', $picture );
		$read = static fn ( int $id ): array => array( get_post_meta( $id, '_thumbnail_id', true ), get_post_meta( $id, '_thumbnail_id', false ), metadata_exists( 'post', $id, '_thumbnail_id' ), str_replace( "post_id=$id&", '', get_echo( 'post_thumbnail_meta_box', array( get_post( $id ) ) ) ) );
		$this->assertSame( array( (string) $picture, array( (string) $picture ), true ), array_slice( $read( $post ), 0, 3 ) );
		$this->assertStringContainsString( "value=\"$picture\"", $read( $post )[3] );
		$may = static fn ( int $user_id, int $id, string $key, string $cap = 'edit_post_meta' ): bool => ! in_array( 'do_not_allow', map_meta_cap( $cap, $user_id, $id, $key ), true );
		$this->assertTrue( $may( $this->member, $post, '_thumbnail_id' ) );
		$this->assertFalse( $may( $this->other, $post, '_thumbnail_id' ) );
		$this->assertFalse( $may( $this->other, $post, '_thumbnail_id', 'delete_post_meta' ) );
		$this->assertTrue( $may( $this->other, $post, '_thumbnail_id', 'add_post_meta' ), 'A refusal would tell that there is one.' );
		$this->assertTrue( $may( $this->other, $post, 'mine' ) );
		$this->assertTrue( $may( $this->other, $empty, '_thumbnail_id' ) );
		foreach ( array( 'post_type' => false, 'taxonomy' => true ) as $type => $expected ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$item = self::factory()->post->create( array( 'post_type' => 'nav_menu_item', 'meta_input' => array( '_menu_item_type' => $type, '_menu_item_object_id' => $this->content, 'mine' => $this->content ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( $expected, $may( $this->other, $item, '_menu_item_object_id' ), "A $type can have the same ID." );
			$this->assertTrue( $may( $this->other, $item, 'mine' ), 'It says nothing about a field of another plugin.' );
		}

		wp_set_current_user( $this->other );
		$this->assertSame( array( '', array(), false ), array_slice( $read( $post ), 0, 3 ) );
		$this->assertSame( $read( $empty ), $read( $post ) );
		update_post_meta( $post, 'mine', $picture );
		$this->assertSame( (string) $picture, get_post_meta( $post, 'mine', true ), 'Other fields are left alone.' );
		foreach ( array( array( '_thumbnail_id', $picture, true ), array( '_thumbnail_id', $another, false ), array( 'mine', $picture, false ) ) as list( $key, $value, $is_left_out ) ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( $is_left_out, Fields::limit_export( false, $key, (object) array( 'meta_value' => $value ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- A row, no query.
		}
		$this->assertTrue( delete_post_meta( $post, 'mine' ) );
		update_post_meta( $empty, '_thumbnail_id', '0' );
		$GLOBALS['post'] = get_post( $this->content ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress takes it for the ID 0.
		$this->assertSame( '0', get_post_meta( $empty, '_thumbnail_id', true ) );
		$this->assertTrue( delete_post_thumbnail( $empty ) );
		$this->assertFalse( delete_post_thumbnail( $post ) );
		wp_update_post( array( 'ID' => $post, '_thumbnail_id' => -1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		wp_set_current_user( $this->member );
		$this->assertSame( $picture, get_post_thumbnail_id( $post ), 'It is still there.' );
		wp_set_current_user( $this->other );
		$this->assertNotFalse( set_post_thumbnail( $post, $another ), 'They choose another one.' );
		$this->assertSame( $another, get_post_thumbnail_id( $post ) );
		$this->assertTrue( delete_post_thumbnail( $post ), 'They see this one.' );

		update_post_meta( $post, '_thumbnail_id', $picture );
		$given = static fn ( mixed $value, int $id, string $key ): mixed => '_thumbnail_id' === $key ? $picture : $value;
		add_filter( 'get_post_metadata', $given, 10, 3 );
		$this->assertSame( array( '', '' ), array( get_post_meta( $post, '_thumbnail_id', true ), get_post_meta( $empty, '_thumbnail_id', true ) ), 'Another plugin has a picture for posts without one.' );
		remove_filter( 'get_post_metadata', $given );
		wp_set_current_user( 0 );
		$this->assertTrue( delete_post_thumbnail( $post ), 'A task in the background.' );
		update_post_meta( $post, '_thumbnail_id', $picture );
		wp_set_current_user( $this->other );
		wp_delete_attachment( $picture, true );
		$this->assertSame( '0', $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE post_id = %d AND meta_key = %s', $GLOBALS['wpdb']->postmeta, $post, '_thumbnail_id' ) ), 'The picture itself is gone.' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Past the hook.
	}

	public function test_a_picture_of_a_hidden_content_stands_above_no_other_one(): void {
		wp_set_current_user( $this->member );
		$post    = self::factory()->post->create();
		$picture = self::factory()->attachment->create( array( 'post_parent' => $this->content, 'post_title' => 'Layoffs' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		update_post_meta( $post, '_thumbnail_id', $picture );
		$this->assertSame( $picture, get_post_thumbnail_id( $post ) );
		$this->assertTrue( has_post_thumbnail( $post ) );
		wp_set_current_user( $this->other );
		$this->assertSame( 0, get_post_thumbnail_id( $post ) );
		$this->assertFalse( has_post_thumbnail( $post ) );
		add_filter( 'post_thumbnail_id', static fn (): int => $picture );
		$this->assertSame( 0, get_post_thumbnail_id( $post ), 'Another plugin has a picture for posts without one.' );
		$this->assertFalse( has_post_thumbnail( $post ) );
	}

	public function test_a_file_of_a_hidden_content_has_no_icon(): void {
		$icon = static fn ( int $id ): array|bool => wp_get_attachment_image_src( $id, 'thumbnail', true );
		wp_set_current_user( $this->member );
		$file = self::factory()->attachment->create( array( 'post_parent' => $this->content, 'post_mime_type' => 'audio/mpeg' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertStringContainsString( 'audio', implode( ' ', (array) $icon( $file ) ) );
		wp_set_current_user( $this->other );
		$this->assertStringContainsString( 'default', implode( ' ', (array) $icon( $file ) ), 'It says what kind of file it is.' );
		$this->assertSame( $icon( self::MISSING ), $icon( $file ), 'Nor does it say that there is one.' );
		$this->assertFalse( wp_get_attachment_image_src( $file ) );
	}

	/**
	 * WordPress shows neither the widget nor its title if the file was deleted.
	 */
	public function test_a_widget_with_a_file_of_a_hidden_content_is_left_out(): void {
		wp_set_current_user( $this->member );
		$picture = self::factory()->attachment->create_upload_object( DIR_TESTDATA . '/images/canola.jpg', $this->content );
		$show    = static fn (): string => implode( '', array_map( static fn ( string $name, array $instance ): string => get_echo( 'the_widget', array( "WP_Widget_$name", $instance + array( 'title' => "A $name" ) ) ), array( 'Media_Image', 'Media_Gallery', 'Text' ), array( array( 'attachment_id' => $picture ), array( 'ids' => array( $picture ) ), array( 'text' => 'Hello' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( array( 'A Media_Image', 'A Media_Gallery', 'A Text' ) as $title ) {
			$this->assertStringContainsString( $title, $show() );
		}
		wp_set_current_user( $this->other );
		$GLOBALS['post'] = get_post( $this->content ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress takes it for the ID 0.
		$this->assertStringNotContainsString( 'A Media', $show() );
		$this->assertStringContainsString( 'A Text', $show(), 'A widget without a file has nothing to do with it.' );
		$this->assertSame( 'Hello', apply_filters( 'the_title', 'Hello', 0 ) );
	}

	/**
	 * WordPress works out the address of a new content before it says that there is another one.
	 */
	public function test_the_first_content_of_somebody_is_theirs_at_once(): void {
		$first = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $first );
		$this->assertFalse( current_user_can( 'read_post', $this->content ) );
		foreach ( array( 'one', 'two' ) as $name ) {
			$id = wp_insert_post( array( 'post_type' => Notices::TYPE, 'post_status' => 'publish', 'post_title' => $name ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( home_url( "/?test_notice=$name" ), get_post( $id )->guid );
		}
	}

	public function test_the_export_leaves_out_what_somebody_may_not_read(): void {
		$location = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$terms    = array( get_term( Departments::add( 'IT' ) ), ...array_map( static fn ( string $name ): \WP_Term => get_term( Term_Store::term( 'organization', $name ) ), Term_Store::names() ) );
		foreach ( array(
			array( $this->other, false ),
			array( Grants::administrator(), true ),
		) as list( $person, $may ) ) {
			wp_set_current_user( $person );
			$type             = get_post_type_object( get_post_type( $location ) );
			$type->can_export = true;
			Export::start();
			$left = apply_filters( 'get_terms', $terms, array(), array(), new \WP_Term_Query() );
			Export::stop();
			$this->assertFalse( has_filter( 'wxr_export_skip_postmeta', array( Fields::class, 'limit_export' ) ), 'Whoever exports and goes on has the rest as before.' );
			$this->assertSame( $may, $type->can_export );
			$type->can_export = true;
			do_action( 'load-export.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName -- A hook of WordPress.
			$this->assertSame( $may, $type->can_export, 'The choice on the screen.' );
			$this->assertSame( $may ? array( 'IT' ) : array(), wp_list_pluck( $left, 'name' ), 'The rules of an audience are for this site only.' );
		}
		$type->can_export = true;
	}

	/**
	 * A page that a proxy or a plugin keeps would be shown to the next one.
	 */
	public function test_pages_after_a_login_are_not_for_caches(): void {
		$this->assertSame( PHP_INT_MIN, has_action( 'template_redirect', array( Addresses::class, 'keep_out_of_page_caches' ) ) );
		// The second time it is there already.
		Addresses::keep_out_of_page_caches();
		Addresses::keep_out_of_page_caches();
		$this->assertTrue( DONOTCACHEPAGE );
		$this->assertTrue( Addresses::is_for_one_person() );
		$headers = wp_get_nocache_headers();
		$this->assertStringContainsString( 'private', $headers['Cache-Control'] );
		wp_set_current_user( 0 );
		$this->assertFalse( Addresses::is_for_one_person(), 'A visitor sees what every other one does.' );
		wp_set_current_user( $this->member );
		Notices::unregister();
		$this->assertFalse( Notices::without_types( array( Addresses::class, 'is_for_one_person' ) ), 'Without contents the plugin has no say in it.' );
	}

	/**
	 * WordPress takes the first post with an old address, whoever may see it.
	 */
	public function test_an_old_address_leads_to_the_content_somebody_sees(): void {
		$first = Notices::add( array(), array( 'post_author' => $this->other ) );
		$own   = Notices::add( array(), array( 'post_author' => $this->other, 'post_date' => '2024-01-01 12:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$later = Notices::add( array(), array( 'post_author' => $this->other, 'post_date' => '2023-02-03 12:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		wp_update_post( array( 'ID' => $this->content, 'post_date' => '2023-02-03 12:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		add_post_meta( $first, 'other_field', 'before' );
		add_post_meta( $first, '_wp_old_slug', 'long-before' );
		foreach ( array( $this->content, $own, $later ) as $id ) {
			add_post_meta( $id, '_wp_old_slug', 'before' );
		}
		$ask = function ( string $date = '' ): mixed {
			$this->go_to( "/?name=before$date&post_type=" . Notices::TYPE );
			return apply_filters( 'old_slug_redirect_post_id', _find_post_by_old_slug( Notices::TYPE ) );
		};
		$this->assertSame( $own, $ask() );
		foreach ( array( '&year=2023', '&monthnum=2', '&day=3' ) as $date ) {
			$this->assertSame( $later, $ask( $date ), $date );
		}
		$this->go_to( '/?name=another&post_type=' . Notices::TYPE );
		$this->assertSame( $own, apply_filters( 'old_slug_redirect_post_id', $own ), 'WordPress can have found it by an old date.' );
		wp_update_post( array( 'ID' => $own, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( $own, $ask(), 'WordPress asks for no status either.' );
		wp_set_current_user( $this->member );
		$this->assertSame( $this->content, $ask() );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( 0, $ask() );
	}

	/**
	 * WordPress takes the first post whose slug begins like the address somebody asked for.
	 */
	public function test_an_address_is_guessed_among_what_somebody_sees(): void {
		wp_update_post( array( 'ID' => $this->content, 'post_name' => 'canteen-closes' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$post = self::factory()->post->create( array( 'post_name' => 'canteen-opens', 'post_date' => '2024-03-15 12:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$ask  = function ( string $asked ) use ( $post ): mixed {
			$this->go_to( "/?$asked" );
			$GLOBALS['post'] = get_post( $post ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress takes it for the ID 0.
			return redirect_guess_404_permalink();
		};
		$this->assertSame( get_permalink( $post ), $ask( 'name=canteen' ) );
		$this->assertSame( get_permalink( $post ), $ask( 'name=canteen&page=1' ) );
		$this->assertSame( get_permalink( $post ) . user_trailingslashit( '/2', 'single_paged' ), $ask( 'name=canteen&page=2' ) );
		$this->assertSame( get_post_comments_feed_link( $post, 'atom' ), $ask( 'name=canteen&feed=atom' ) );
		$this->assertFalse( $ask( 'name=canteen-closes' ) );
		$this->assertSame( get_permalink( $post ), $ask( 'name=canteen&year=2024&monthnum=3&day=15' ) );
		foreach ( array( 'year=2023', 'monthnum=4', 'day=14' ) as $date ) {
			$this->assertFalse( $ask( "name=canteen&$date" ), $date );
		}
		foreach ( array( 'name=', 'name=canteen&post_type=nothing' ) as $asked ) {
			$this->go_to( "/?$asked" );
			$this->assertNull( apply_filters( 'pre_redirect_guess_404_permalink', null ), $asked );
			$this->assertSame( '', $GLOBALS['wpdb']->last_error, $asked );
		}
		$own = static fn (): string => 'https://example.org/elsewhere';
		add_filter( 'pre_redirect_guess_404_permalink', $own, 1 );
		$this->assertSame( $own(), $ask( 'name=canteen' ), 'Another plugin was asked first.' );
		remove_filter( 'pre_redirect_guess_404_permalink', $own, 1 );
		wp_set_current_user( $this->member );
		$this->assertSame( get_permalink( $this->content ), $ask( 'name=canteen' ) );
	}

	/**
	 * The label and the address of a link stand in the block itself.
	 */
	public function test_a_link_in_the_navigation_to_a_hidden_content_is_left_out(): void {
		$show = static fn ( array $attributes ): bool => str_contains( do_blocks( '<!-- wp:navigation -->' . get_comment_delimited_block_content( 'core/navigation-link', $attributes + array( 'label' => 'Shown', 'url' => 'https://example.org/' ), '' ) . '<!-- /wp:navigation -->' ), 'Shown' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$link = array( 'id' => $this->content, 'kind' => 'post-type', 'type' => Notices::TYPE ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertFalse( $show( $link ) );
		$this->assertFalse( $show( array( 'kind' => '' ) + $link ) );
		$this->assertTrue( $show( array( 'kind' => 'taxonomy', 'type' => 'category' ) + $link ), 'A category with the same ID.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertTrue( $show( array( 'kind' => 'taxonomy', 'type' => 'topic' ) + $link ), 'A term of another plugin.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertTrue( $show( array( 'id' => $this->content, 'type' => 'tag' ) ), 'Older blocks have only the type.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertTrue( $show( array( 'kind' => 'custom' ) ), 'An address of its own.' );
		wp_set_current_user( $this->member );
		$this->assertTrue( $show( $link ) );
	}

	/**
	 * Whoever may preview blocks can write any link. WordPress itself leaves out one that leads nowhere if it knows from the kind or the type that the ID is that of a post.
	 */
	public function test_a_link_in_the_navigation_does_not_tell_a_hidden_content_from_none(): void {
		$show = static fn ( string $block, int $id, array $attributes ): string => (string) preg_replace( '/\d+/', 'N', do_blocks( '<!-- wp:navigation -->' . get_comment_delimited_block_content( $block, array( 'id' => $id, 'label' => 'Shown', 'url' => 'https://example.org/' ) + $attributes, '' ) . '<!-- /wp:navigation -->' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$none = (int) $GLOBALS['wpdb']->get_var( "SELECT MAX( ID ) FROM {$GLOBALS['wpdb']->posts}" ) + 1000; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Not in the cache.
		// WordPress gives a number to each menu of a page but the first.
		$show( 'core/navigation-link', $none, array() );
		foreach ( array( 'core/navigation-link', 'core/navigation-submenu' ) as $block ) {
			foreach ( array( null, '', 'post-type', 'taxonomy', 'custom', 'media', 'post-type-archive', 'something' ) as $kind ) {
				foreach ( array( null, '', 'post', 'page', 'attachment', Notices::TYPE, 'category', 'tag', 'post_tag', 'custom', 'something' ) as $type ) {
					$link = array_filter( array( 'kind' => $kind, 'type' => $type ), 'is_string' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
					$this->assertSame( $show( $block, $none, $link ), $show( $block, $this->content, $link ), $block . wp_json_encode( $link ) );
				}
			}
			foreach ( array( array(), array( 'type' => Notices::TYPE ), array( 'kind' => 'media', 'type' => 'attachment' ), array( 'kind' => 'custom', 'type' => Notices::TYPE ) ) as $link ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per link.
				$this->assertStringNotContainsString( 'Shown', $show( $block, $this->content, $link ), $block . wp_json_encode( $link ) );
			}
			// These have an ID of something else, or one that means nothing.
			foreach ( array( array( 'kind' => 'taxonomy', 'type' => 'topic' ), array( 'kind' => 'taxonomy', 'type' => Notices::TYPE ), array( 'type' => 'category' ), array( 'kind' => 'custom', 'type' => 'custom' ), array( 'kind' => 'something', 'type' => 'something' ) ) as $link ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per link.
				$this->assertStringContainsString( 'Shown', $show( $block, $none, $link ), $block . wp_json_encode( $link ) );
			}
			$this->assertStringContainsString( 'Shown', $show( $block, -14, array( 'kind' => 'post-type-archive', 'type' => Notices::TYPE ) ), 'An archive has a number below 0 there.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
	}

	/**
	 * Somebody who writes posts sees on the own page what became of a link by hand. WordPress renders what stands in a link, and counts it, also if the link itself is left out by a hook afterwards. No other post may differ from none either, where the plugin and not WordPress decides about the link.
	 */
	public function test_a_link_with_blocks_in_it_does_not_tell_that_an_id_is_taken(): void {
		wp_set_current_user( $this->member );
		$file = self::factory()->attachment->create_object( 'plan.pdf', $this->content, array( 'post_mime_type' => 'application/pdf' ) );
		$this->assertSame( $this->content, wp_get_post_parent_id( $file ) );
		$ids  = array(
			'content'  => $this->content,
			'file'     => $file,
			'location' => Locations::add(),
			'draft'    => self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $this->author ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per post.
			'page'     => self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'private', 'post_author' => $this->author ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per post.
		);
		$show = static function ( string $block, int $id, array $link ): string {
			$start = (int) wp_unique_id();
			$html  = do_blocks( get_comment_delimited_block_content( $block, $link + array( 'id' => $id, 'label' => 'Shown', 'url' => '#' ), '<!-- wp:search {"label":"Search"} /-->' ) . '<!-- wp:search {"label":"Search"} /-->' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.

			return (string) preg_replace_callback( '/(?<=input-)\d+/', static fn ( array $number ): string => (string) ( (int) $number[0] - $start ), $html );
		};
		// WordPress takes the post of the loop where it is asked for the ID 0.
		$GLOBALS['post'] = get_post( self::factory()->post->create() ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'contributor' ) ) );
		// The editor of WordPress 6.7 gives a link to an archive the ID its menu item has, without the sign that says it is none, and turns only the first underscore of the kind into a dash.
		$others = array( array( 'kind' => 'taxonomy' ), array( 'kind' => 'custom' ), array( 'type' => 'custom' ), array( 'type' => 'tag' ), array( 'kind' => 'post-type-archive', 'type' => Notices::TYPE ), array( 'kind' => 'post-type_archive', 'type' => Notices::TYPE ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per link.
		foreach ( array( 'core/navigation-link', 'core/navigation-submenu' ) as $block ) {
			foreach ( array( array(), array( 'kind' => 'post-type', 'type' => 'page' ), array( 'kind' => 'post-type', 'type' => 'category' ), array( 'type' => 'page' ), array( 'type' => Notices::TYPE ), array( 'kind' => 'custom', 'type' => Notices::TYPE ), array( 'kind' => 'media', 'type' => 'attachment' ), ...$others ) as $link ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per link.
				$none = $show( $block, self::MISSING, $link );
				$this->assertSame( in_array( $link, $others, true ), str_contains( $none, 'Shown' ), "$block to nothing " . wp_json_encode( $link ) );
				foreach ( $ids as $what => $id ) {
					$this->assertSame( $none, $show( $block, $id, $link ), "$block to the $what " . wp_json_encode( $link ) );
				}
			}
		}
	}

	/**
	 * A plugin that is gone leaves its posts behind. WordPress has a notice for whoever asks about the right to read one, and none for an ID that leads nowhere.
	 */
	public function test_a_link_to_what_has_no_page_is_left_out_without_a_notice(): void {
		global $wpdb;
		$post = self::factory()->post->create( array( 'post_author' => $this->author ) );
		$ids  = array( 'revision' => (int) _wp_put_post_revision( $post ) );
		foreach ( array( 'post_type', 'post_status' ) as $field ) {
			$ids[ $field ] = self::factory()->post->create( array( 'post_author' => $this->author ) );
			$wpdb->update( $wpdb->posts, array( $field => 'gone' ), array( 'ID' => $ids[ $field ] ) );
			clean_post_cache( $ids[ $field ] );
		}
		$show = static fn ( int $id ): string => do_blocks( get_comment_delimited_block_content( 'core/navigation-link', array( 'id' => $id, 'label' => 'Shown', 'url' => '#' ), '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( array( 'subscriber', 'contributor' ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertStringContainsString( 'Shown', $show( $post ) );
			foreach ( $ids as $what => $id ) {
				$this->assertSame( '', $show( $id ), "$what, $role" );
			}
		}
	}

	/**
	 * WordPress reads the post with the ID of a link for a bound address, whatever the link says its ID is of. For an ID that leads nowhere it asks about the post of the loop instead.
	 */
	public function test_the_bound_address_of_a_link_does_not_tell_that_an_id_is_taken(): void {
		if ( ! is_wp_version_compatible( '6.9' ) ) {
			$this->markTestSkipped( 'WordPress has no such source there.' );
		}
		$ids = array( $this->content, Locations::add(), self::factory()->post->create( array( 'post_status' => 'draft', 'post_author' => $this->author ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$own = self::factory()->post->create();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'author' ) ) );
		foreach ( array( null, get_post( $own ) ) as $post ) {
			$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
			foreach ( array( 'core/navigation-link', 'core/navigation-submenu' ) as $block ) {
				foreach ( array( 'date', 'modified', 'link' ) as $field ) {
					foreach ( array( array( 'kind' => 'custom' ), array( 'kind' => 'taxonomy', 'type' => 'category' ), array( 'type' => 'tag' ) ) as $link ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per link.
						$show = static fn ( int $id ): string => do_blocks( get_comment_delimited_block_content( $block, $link + array( 'id' => $id, 'label' => 'Shown', 'url' => '#own', 'metadata' => array( 'bindings' => array( 'url' => array( 'source' => 'core/post-data', 'args' => array( 'field' => $field ) ) ) ) ), '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
						$this->assertStringContainsString( '#own', $show( self::MISSING ) );
						foreach ( $ids as $id ) {
							$this->assertSame( $show( self::MISSING ), $show( $id ), "$block, $field of $id" );
						}
						$this->assertStringNotContainsString( '#own', $show( $own ), 'The address of a post they see.' );
					}
				}
			}
		}
	}

	/**
	 * A site can have links to things not everybody may read, and WordPress shows them.
	 */
	public function test_a_link_in_the_navigation_that_is_no_matter_of_the_plugin_stays(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_status' => 'private', 'post_author' => $this->author ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$file = self::factory()->attachment->create_object( 'form.pdf', $page, array( 'post_mime_type' => 'application/pdf' ) );
		$show = static fn ( int $id, array $link ): bool => str_contains( do_blocks( get_comment_delimited_block_content( 'core/navigation-link', $link + array( 'id' => $id, 'label' => 'Shown', 'url' => '#' ), '' ) ), 'Shown' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		wp_set_current_user( $this->author );
		$this->assertTrue( $show( $page, array() ), 'Whoever may read it.' );
		wp_set_current_user( 0 );
		$this->assertFalse( $show( $page, array() ), 'As WordPress does for a link of today.' );
		$this->assertTrue( $show( self::factory()->post->create(), array() ) );
		$this->assertTrue( $show( $file, array( 'kind' => 'media', 'type' => 'attachment' ) ), 'The address of a file is open, whatever it belongs to.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		if ( is_wp_version_compatible( '6.8' ) ) {
			add_filter( 'render_block_core_navigation_link_allowed_post_status', static fn (): array => array( 'publish', 'private' ) );
			$this->assertTrue( $show( $page, array( 'kind' => 'post-type', 'type' => 'page' ) ), 'The site wants it so.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
	}

	/**
	 * Only the post of a link is asked about, not a term and not the post around another block.
	 */
	public function test_other_bound_values_stay(): void {
		if ( ! is_wp_version_compatible( '6.9' ) ) {
			$this->markTestSkipped( 'WordPress has no such sources there.' );
		}
		$bound = static fn ( string $name, string $source, string $field ): array => array( 'metadata' => array( 'bindings' => array( $name => array( 'source' => $source, 'args' => array( 'field' => $field ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$term  = self::factory()->category->create();
		$this->assertStringContainsString( "?cat=$term", do_blocks( get_comment_delimited_block_content( 'core/navigation-link', array( 'id' => $term, 'kind' => 'taxonomy', 'type' => 'category', 'label' => 'Shown', 'url' => '#' ) + $bound( 'url', 'core/term-data', 'link' ), '' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$post  = self::factory()->post->create( array( 'post_date' => '2024-03-15 12:00:00' ) );
		$block = new WP_Block( parse_blocks( get_comment_delimited_block_content( 'core/post-date', array( 'format' => 'Y' ) + $bound( 'datetime', 'core/post-data', 'date' ), '' ) )[0], array( 'postId' => $post ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertStringContainsString( '2024', $block->render() );
		add_filter( 'block_bindings_source_value', static fn ( mixed $value ): mixed => $value ?? '#of-another-plugin' );
		$this->assertStringContainsString( '#of-another-plugin', do_blocks( get_comment_delimited_block_content( 'core/navigation-link', array( 'label' => 'Shown' ) + $bound( 'url', 'core/post-data', 'link' ), '' ) ) );
	}

	/**
	 * A plugin for menus can replace what makes the HTML of a link after the block was registered.
	 */
	public function test_a_link_another_plugin_renders_is_left_out_as_well(): void {
		$block  = WP_Block_Type_Registry::get_instance()->get_registered( 'core/navigation-link' );
		$render = $block->render_callback;
		try {
			$block->render_callback = static fn ( array $values ): string => 'Own: ' . $values['label'];
			$show                   = static fn ( int $id ): string => do_blocks( get_comment_delimited_block_content( 'core/navigation-link', array( 'id' => $id, 'label' => 'Shown', 'kind' => 'post-type', 'type' => Notices::TYPE ), '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( '', $show( $this->content ) );
			wp_set_current_user( $this->member );
			$this->assertSame( 'Own: Shown', $show( $this->content ) );
		} finally {
			$block->render_callback = $render;
		}
	}

	/**
	 * WordPress takes any published post for the text of a menu. In another block it reads the ID before a hook can change it, and in some it asks no hook at all.
	 */
	public function test_a_block_shows_no_hidden_content_as_a_menu(): void {
		wp_update_post( array( 'ID' => $this->content, 'post_content' => '<!-- wp:paragraph --><p>We move in May.</p><!-- /wp:paragraph -->[menu_seen]' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$location = Locations::add( array(), array( 'post_title' => 'Harbour' ) );
		$rendered = 0;
		add_shortcode(
			'menu_seen',
			static function () use ( &$rendered ): string {
				++$rendered;
				return '';
			}
		);
		$link = '<!-- wp:navigation-link {"label":"Link","url":"#"} /-->';
		$ways = array(
			'alone'                 => '%s',
			'in a group'            => '<!-- wp:group --><div class="wp-block-group">%s</div><!-- /wp:group -->',
			'in a group of widgets' => '<!-- wp:widget-group -->%s<!-- /wp:widget-group -->',
			'in both'               => '<!-- wp:group --><div class="wp-block-group"><!-- wp:widget-group -->%s<!-- /wp:widget-group --></div><!-- /wp:group -->',
			'in a menu'             => '<!-- wp:navigation -->%s<!-- /wp:navigation -->',
			'in a submenu'          => '<!-- wp:navigation-submenu {"label":"Link","url":"#"} -->%s<!-- /wp:navigation-submenu -->',
		);
		// The numbers in the HTML count on, and those behind a name that was there before.
		$show = static fn ( string $around, string $name, int $id, string $inner ): string => (string) preg_replace( '/(?<=modal-)\d+| aria-label="[ \d]*"/', '', do_blocks( sprintf( $around, "<!-- wp:navigation {\"$name\":$id} -->$inner<!-- /wp:navigation -->" ) ) );
		foreach ( array( 0, $this->other, $this->member ) as $user_id ) {
			wp_set_current_user( $user_id );
			foreach ( $ways as $way => $around ) {
				foreach ( array( 'ref', 'navigationMenuId' ) as $name ) {
					foreach ( array( '', $link ) as $inner ) {
						$missing  = $show( $around, $name, 999999, $inner );
						$rendered = 0;
						$html     = $show( $around, $name, $this->content, $inner );
						if ( $this->member === $user_id && 'in a menu' !== $way ) {
							$this->assertStringContainsString( 'We move in May.', $html, "Whoever sees it: $way" );
							continue;
						}
						$this->assertSame( $missing, $html, "$way, $name, as if it did not exist" );
						$this->assertSame( 0, $rendered, "$way, $name: nothing of it was made and thrown away." );
						$this->assertSame( $missing, $show( $around, $name, $location, $inner ), "$way, $name: a location has no page." );
					}
				}
			}
		}
		remove_shortcode( 'menu_seen' );
	}

	public function test_numbers_of_authors_count_what_somebody_sees(): void {
		$this->assertContains( $this->author, array_map( 'intval', get_users( array( 'has_published_posts' => array( Notices::TYPE ), 'fields' => 'ID', 'blog_id' => 0 ) ) ), 'WordPress takes no notice of the posts then.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$answer = static fn (): array => array( 7 );
		add_filter( 'users_pre_query', $answer );
		$this->assertSame( array( 7 ), get_users( array( 'has_published_posts' => array( Notices::TYPE ), 'fields' => 'ID', 'blog_id' => 5 ) ), 'Another plugin answers for a site WordPress does not have.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		remove_filter( 'users_pre_query', $answer );
		$this->assertContains( $this->member, array_map( 'intval', get_users( array( 'fields' => 'ID' ) ) ), 'Whoever asks for all people gets them.' );
		$ask = fn (): array => array( (int) count_user_posts( $this->author, Notices::TYPE ), array_map( 'intval', get_users( array( 'has_published_posts' => array( Notices::TYPE ), 'fields' => 'ID' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 0, array() ), $ask() );
		wp_set_current_user( $this->member );
		$this->assertSame( array( 1, array( $this->author ) ), $ask() );
		if ( is_wp_version_compatible( '6.8' ) ) {
			$this->assertSame( array( $this->author => 1 ), array_map( 'intval', count_many_users_posts( array( $this->author ), Notices::TYPE ) ) );
			wp_set_current_user( $this->other );
			$this->assertSame( array( $this->author => 0 ), array_map( 'intval', count_many_users_posts( array( $this->author ), Notices::TYPE ) ) );
		}
		$this->assertNull( apply_filters( 'pre_count_many_users_posts', null, array(), Notices::TYPE, false ), 'Nobody to count for.' );
		$this->assertSame( '', $GLOBALS['wpdb']->last_error );
		$this->assertSame( 'mine', apply_filters( 'pre_count_many_users_posts', 'mine', array( $this->author ), 'post', false ), 'Another plugin counts other posts.' );
		$this->assertSame( array( 'mine' ), apply_filters( 'postmeta_form_keys', array( 'mine' ), get_post( $this->content ) ), 'Another plugin names the custom fields itself.' );
	}

	/**
	 * WordPress has a number with all, and one that leaves out private ones if whoever asks has no right for them in WordPress.
	 */
	public function test_private_contents_are_counted_as_wordpress_does(): void {
		Notices::send_as( $this->notice( array( 'post_status' => 'private' ) ), 'department-' . substr( $this->rule, strlen( 'departments-' ) ) );
		$count = static fn ( string $perm ): int => (int) ( wp_count_posts( Notices::TYPE, $perm )->private ?? 0 );
		$sales = Scope::department( (int) substr( $this->rule, strlen( 'departments-' ) ) );
		$head  = Grants::person( 'head_of_department', $sales );
		$both  = Grants::person( 'head_of_department', $sales, array( 'role' => 'administrator' ) );
		$asked = array();
		foreach ( array( 'head' => $head, 'head and administrator' => $both, 'author' => $this->author, 'other' => $this->other, 'visitor' => 0 ) as $name => $person ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			wp_set_current_user( $person );
			$asked[ $name ] = array( $count( '' ), $count( 'readable' ) );
		}
		$this->assertSame( array( 'head' => array( 1, 0 ), 'head and administrator' => array( 1, 1 ), 'author' => array( 1, 1 ), 'other' => array( 0, 0 ), 'visitor' => array( 0, 0 ) ), $asked ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		get_userdata( $this->author )->set_role( 'subscriber' );
		wp_set_current_user( $this->author );
		$this->assertSame( array( 1, 1 ), array( $count( '' ), $count( 'readable' ) ), 'Their own one.' );
		$queries = get_num_queries();
		$count( '' );
		$this->assertSame( $queries, get_num_queries(), 'The number is kept.' );

		wp_cache_set_posts_last_changed();
		$break = static fn ( string $query ): string => str_contains( $query, 'GROUP BY post_status' ) ? 'SELECT NOTHING FROM' : $query;
		add_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( true );
		$this->assertSame( 0, $count( '' ) );
		remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( false );
		$this->assertSame( 1, $count( '' ), 'That the database did not answer is not kept.' );
	}

	/**
	 * A content for a committee can have an author who does not belong to it. WordPress asks for this number with a statement of its own.
	 */
	public function test_the_number_of_ones_own_contents_leaves_out_closed_ones(): void {
		global $wpdb;
		$this->notice( array( 'post_author' => $this->other ) );
		Notices::force( Notices::add( array(), array( 'post_author' => $this->other ) ), 'committee-4' );
		$ask = fn (): string => (string) $wpdb->get_var( "SELECT COUNT( 1 )\n\t\t\tFROM $wpdb->posts\n\t\t\tWHERE post_type = 'test_notice'\n\t\t\tAND post_status NOT IN ( 'trash' )\n\t\t\tAND post_author = $this->other" ); // phpcs:ignore WordPress.DB -- As the list of WordPress asks.
		$this->assertSame( '2', $ask(), 'It is about the list only.' );
		foreach ( array( 'edit-post' => '2', 'edit-' . Notices::TYPE => '1' ) as $screen => $expected ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			set_current_screen( $screen );
			do_action( 'load-edit.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName -- A hook of WordPress.
			$this->assertSame( '5', $wpdb->get_var( 'SELECT 5' ), 'Every other statement stays.' );
			$this->assertSame( $expected, $ask(), $screen );
		}
		$this->assertSame( '2', $ask(), 'WordPress asks once.' );
		set_current_screen( 'front' );
	}

	/**
	 * The links below a post skip what somebody does not see.
	 */
	public function test_the_neighbours_of_a_content_are_those_somebody_sees(): void {
		$add = fn ( array $rules, string $date ): int => Notices::add( $rules, array( 'post_author' => $this->author, 'post_date' => "$date 12:00:00" ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$one = $add( array( 'organization' ), '2024-03-01' );
		$two = $add( array( $this->rule ), '2024-03-02' );
		$six = $add( array( 'organization' ), '2024-03-06' );
		Assignments::add( $this->other, array( 'department' => Departments::add( 'IT' ) ) );
		foreach ( array( $this->other => array( $six, $one ), $this->member => array( $two, $two ) ) as $person => $expected ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			wp_set_current_user( $person );
			$found = array();
			foreach ( array( array( $one, false ), array( $six, true ) ) as list( $from, $is_previous ) ) {
				$GLOBALS['post'] = get_post( $from ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress starts from there.
				$found[]         = get_adjacent_post( false, '', $is_previous )->ID;
			}
			$this->assertSame( $expected, $found );
		}
	}

	/**
	 * Programs keep sitemaps and feeds and pass them on, so there is none of it even for those who see it.
	 */
	public function test_sitemaps_and_feeds_hold_no_content_for_anybody(): void {
		$writer = self::factory()->user->create();
		self::factory()->post->create( array( 'post_author' => $writer ) );
		wp_set_current_user( $this->member );
		$types = ( new WP_Sitemaps_Posts() )->get_object_subtypes();
		$this->assertArrayHasKey( 'post', $types );
		$this->assertArrayNotHasKey( Notices::TYPE, $types );
		$this->assertSame( array( get_author_posts_url( $writer ) ), array_column( ( new WP_Sitemaps_Users() )->get_url_list( 1 ), 'loc' ) );
		$this->assertSame( array(), get_users( apply_filters( 'wp_sitemaps_users_query_args', array( 'has_published_posts' => array( Notices::TYPE ) ) ) ), 'A site may have nothing else.' );
		$this->assertCount( 1, ( new WP_Query( array( 'post_type' => Notices::TYPE ) ) )->posts );
		$this->assertCount( 0, ( new WP_Query( array( 'post_type' => Notices::TYPE, 'feed' => 'rss2' ) ) )->posts, 'A feed that a program makes itself.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
	}

	/**
	 * Feeds and themes say it to everybody.
	 */
	public function test_the_date_of_the_last_post_is_not_that_of_a_content(): void {
		self::factory()->post->create( array( 'post_date' => '2024-03-15 12:00:00' ) );
		$later = $this->notice( array( 'post_date' => '2024-05-15 12:00:00' ) );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_modified' => '2050-01-01 12:00:00', 'post_modified_gmt' => '2050-01-01 12:00:00' ), array( 'ID' => $later ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		clean_post_cache( $later );
		foreach ( array( $this->other, $this->member ) as $person ) {
			wp_set_current_user( $person );
			$this->assertSame( '2024-03-15 12:00:00', get_lastpostdate( 'blog' ) );
			$this->assertSame( '', get_lastpostdate( 'blog', Notices::TYPE ) );
			$this->assertLessThan( '2050', get_lastpostmodified( 'blog' ) );
			$this->assertSame( '', (string) get_lastpostmodified( 'blog', Notices::TYPE ) );
			$this->assertSame( '2024-03-15 12:00:00', get_lastpostdate( 'blog', 'post' ) );
		}
		$this->assertSame( 'days', apply_filters( 'get_calendar', 'days', array( 'post_type' => 'post' ) ) );
		$this->assertSame( '', apply_filters( 'get_calendar', 'days', array( 'post_type' => Notices::TYPE ) ) );
		$this->assertStringStartsWith( ' INNER JOIN', apply_filters( 'comment_feed_join', null ), 'Another plugin leaves nothing of the joins.' );
	}

	/**
	 * WordPress sends the date of the last comment along with each feed.
	 */
	public function test_the_date_of_the_last_comment_in_a_feed_is_not_that_on_a_content(): void {
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$post = self::factory()->post->create();
		self::factory()->comment->create( array( 'comment_post_ID' => $post, 'comment_date' => '2024-03-15 21:00:00', 'comment_date_gmt' => '2024-03-15 12:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		wp_set_current_user( $this->member );
		$this->go_to( '/?feed=rss2' );
		$this->assertSame( array( '2024-03-15 12:00:00', '2024-03-15 12:00:00', '2024-03-15 21:00:00' ), array_map( 'get_lastcommentmodified', array( 'gmt', 'server', 'blog' ) ) );
	}

	/**
	 * WordPress counts a file without a type as well.
	 */
	public function test_files_are_counted_by_type_as_wordpress_does(): void {
		wp_set_current_user( $this->member );
		foreach ( array( '', 'image/png', 'image/png' ) as $type ) {
			self::factory()->attachment->create( array( 'post_mime_type' => $type ) );
		}
		self::factory()->attachment->create( array( 'post_mime_type' => 'image/png', 'post_parent' => $this->content ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$count = static fn (): array => array_map( 'intval', (array) wp_count_attachments() );
		wp_set_current_user( $this->other );
		$this->assertEquals( array( '' => 1, 'image/png' => 2, 'trash' => 0 ), $count() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		wp_set_current_user( $this->member );
		$this->assertEquals( array( '' => 1, 'image/png' => 3, 'trash' => 0 ), $count() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
	}
}
