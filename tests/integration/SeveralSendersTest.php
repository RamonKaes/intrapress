<?php
/**
 * Tests for a content with several senders.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Audience_Box;
use IntraPress\Admin\Content_Form;
use IntraPress\Admin\Content_List;
use IntraPress\Admin\Info_Page_Form;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Content_Rights;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Blocks\Texts;
use IntraPress\Info_Pages\Field as Info_Page_Field;
use IntraPress\Info_Pages\New_Page;
use IntraPress\Info_Pages\Places;
use IntraPress\Info_Pages\Post_Type as Info_Page;
use IntraPress\News\Post_Type as News_Item;
use IntraPress\News\Sections;
use IntraPress\News\Field as News_Field;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\News;
use IntraPress\Tests\Support\Stopped;
use IntraPress\Visibility\Tree_Queries;
use WP_Error;
use WP_Query;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Holds that a content with two senders, as a request leaves it that dies while the sender changes, can be put right by whoever has the right for both of them and by nobody else, and that nobody learns from it who they are.
 *
 * @covers \IntraPress\Admin\Audience_Box
 * @covers \IntraPress\Admin\Content_List
 * @covers \IntraPress\Audience\Content_Rights
 * @covers \IntraPress\Audience\Editor
 * @covers \IntraPress\Audience\Exchange
 * @covers \IntraPress\Audience\Field
 * @covers \IntraPress\Audience\Sender_Terms
 * @covers \IntraPress\Audience\Senders
 * @covers \IntraPress\Audience\Term_Store
 * @covers \IntraPress\Info_Pages\Places
 */
final class SeveralSendersTest extends WP_UnitTestCase {

	/**
	 * IDs of departments.
	 *
	 * @var array{sales: int, it: int}
	 */
	private array $departments;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
		Departments::restore_fields();
		News_Field::register_all();
		Info_Page_Field::register_all();
		$this->departments         = array( 'sales' => Departments::add( 'Sales' ), 'it' => Departments::add( 'IT' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$GLOBALS['wp_rest_server'] = null;
		add_filter( 'use_block_editor_for_post_type', '__return_false' );
	}

	public function tear_down(): void {
		$_POST                     = array();
		$_REQUEST                  = array();
		$_GET                      = array();
		$GLOBALS['wp_rest_server'] = null;
		unset( $GLOBALS['post'], $GLOBALS['wp_meta_boxes'], $GLOBALS['wp_query'], $GLOBALS['wp_the_query'] );
		parent::tear_down();
	}

	/**
	 * Returns the key of a department.
	 *
	 * @param string $name `sales` or `it`.
	 * @return string
	 */
	private function key( string $name ): string {
		return "department-{$this->departments[ $name ]}";
	}

	/**
	 * Adds a content and then a second sender, as a request leaves it that dies in between.
	 *
	 * @param string               $type   Post type.
	 * @param string[]|null        $rules  Keys of the rules, or null for both departments.
	 * @param array<string, mixed> $post   Data of the post.
	 * @param string|null          $second Key of the second sender, or null for IT.
	 * @return int ID.
	 */
	private function add( string $type, ?array $rules = null, array $post = array(), ?string $second = null ): int {
		$rules ??= array( $this->key( 'sales' ), $this->key( 'it' ) );
		$post_id = News_Item::NAME === $type ? News::add( $this->key( 'sales' ), $rules, $post ) : Info_Pages::add( $this->key( 'sales' ), $rules, $post );
		wp_set_object_terms( $post_id, $second ?? $this->key( 'it' ), Senders::TAXONOMY, true );

		return $post_id;
	}

	/**
	 * Logs in an editor of some departments.
	 *
	 * @param string ...$names `sales` or `it`.
	 * @return int ID.
	 */
	private function log_in( string ...$names ): int {
		$user_id = self::factory()->user->create();
		foreach ( $names as $name ) {
			Grants::add( $user_id, 'editor', Scope::department( $this->departments[ $name ] ) );
		}
		// They read what is meant for everybody.
		Assignments::add( $user_id, array( 'department' => $this->departments[ $names[0] ] ) );
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Returns the senders, the status and the title as they are stored.
	 *
	 * @param int $post_id ID.
	 * @return array{list<string>, string, string}
	 */
	private static function stored( int $post_id ): array {
		clean_post_cache( $post_id );
		$keys = Term_Store::stored( $post_id, Senders::TAXONOMY );
		sort( $keys );

		return array( $keys, get_post_status( $post_id ), get_post( $post_id )->post_title );
	}

	/**
	 * Returns both keys in the order of `stored()`.
	 *
	 * @return list<string>
	 */
	private function both(): array {
		$keys = array( $this->key( 'sales' ), $this->key( 'it' ) );
		sort( $keys );

		return $keys;
	}

	/**
	 * Sends a request.
	 *
	 * @param string               $type    Post type.
	 * @param int                  $post_id ID.
	 * @param array<string, mixed> $values  Values.
	 * @param string               $method  Method.
	 * @return array{int, array<string, mixed>}
	 */
	private static function send( string $type, int $post_id, array $values = array(), string $method = 'POST' ): array {
		$request = new WP_REST_Request( $method, rest_get_route_for_post_type_items( $type ) . "/$post_id" );
		if ( 'GET' === $method ) {
			$request->set_query_params( $values );
		} else {
			$request->set_body_params( $values );
		}
		$response = rest_do_request( $request );

		return array( $response->get_status(), (array) $response->get_data() );
	}

	/**
	 * Returns the types.
	 *
	 * @return array<string, array{string}>
	 */
	public static function data_types(): array {
		return array(
			'news'       => array( News_Item::NAME ),
			'info pages' => array( Info_Page::NAME ),
		);
	}

	/**
	 * The right is the one somebody would have with each of the senders alone, and never more.
	 *
	 * @dataProvider data_types
	 *
	 * @param string $type Post type.
	 */
	public function test_a_right_is_needed_for_each_sender( string $type ): void {
		$hamburg = Locations::add();
		$areas   = array(
			$this->key( 'sales' )                    => Scope::department( $this->departments['sales'] ),
			$this->key( 'it' )                       => Scope::department( $this->departments['it'] ),
			"location-$hamburg"                      => Scope::location( $hamburg ),
			'organization'                           => Scope::organization(),
			'human_resources'                        => Scope::human_resources(),
			"{$this->key( 'it' )}-location-$hamburg" => Scope::of_place( $this->departments['it'], $hamburg ),
			'committee-9'                            => Scope::committee( 9 ),
		);
		$people  = array(
			'nobody'          => Grants::person(),
			'administrator'   => Grants::administrator(),
			'human resources' => Grants::person( 'human_resources' ),
			'head of Hamburg' => Grants::person( 'head_of_location', Scope::location( $hamburg ) ),
			'editor of Sales' => $this->log_in( 'sales' ),
			'editor of IT'    => $this->log_in( 'it' ),
			'editor of both'  => $this->log_in( 'sales', 'it' ),
		);
		$found   = array();
		$keys    = array_keys( $areas );
		foreach ( array( array(), array( $this->key( 'sales' ) ), array( $this->key( 'sales' ), $this->key( 'it' ) ), array( 'organization' ) ) as $rules ) {
			foreach ( array( 'draft', 'publish' ) as $status ) {
				if ( 'publish' === $status && array() === $rules ) {
					continue;
				}
				$post_id = $this->add( $type, $rules, array( 'post_status' => $status, 'post_author' => $people['editor of Sales'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
				$may     = static function ( array $senders ) use ( $post_id, $people ): array {
					wp_set_object_terms( $post_id, $senders, Senders::TAXONOMY );
					$answers = array();
					foreach ( $people as $name => $user_id ) {
						foreach ( array( Right::Edit, Right::Publish, Right::Delete ) as $right ) {
							$answers[ "$name, $right->value" ] = Content_Rights::may( $user_id, $right, get_post( $post_id ) );
						}
					}

					return $answers;
				};
				$alone   = array_combine( $keys, array_map( static fn ( string $key ): array => $may( array( $key ) ), $keys ) );
				foreach ( $keys as $index => $one ) {
					foreach ( array_slice( $keys, $index + 1 ) as $other ) {
						$both = $may( array( $one, $other ) );
						foreach ( $both as $case => $is_allowed ) {
							$this->assertSame( $alone[ $one ][ $case ] && $alone[ $other ][ $case ], $is_allowed, "$case, $status, $one and $other for " . implode( ', ', $rules ) );
							if ( $this->both() === array( min( $one, $other ), max( $one, $other ) ) ) {
								$found[ $case ][] = $is_allowed;
							}
						}
					}
				}
				$this->assertSame( array( false ), array_values( array_unique( $may( array( $this->key( 'sales' ), 'project-4' ) ) ) ), 'One of a later version.' );
			}
		}
		foreach ( array( Right::Edit, Right::Publish, Right::Delete ) as $right ) {
			foreach ( array( 'administrator', 'editor of both' ) as $name ) {
				$this->assertContains( true, $found[ "$name, $right->value" ] );
			}
			foreach ( array( 'editor of Sales', 'editor of IT', 'nobody' ) as $name ) {
				$this->assertSame( array( false ), array_values( array_unique( $found[ "$name, $right->value" ] ) ), "$name, $right->value" );
			}
		}
	}

	/**
	 * WordPress asks with its own capabilities, and the editor for whoever wants to choose.
	 *
	 * @dataProvider data_types
	 *
	 * @param string $type Post type.
	 */
	public function test_wordpress_asks_for_both_as_well( string $type ): void {
		$post_id = $this->add(
			$type,
			null,
			array(
				'post_status' => 'draft',
				'post_title'  => 'Old',
			)
		);
		foreach ( array( array( array( 'sales' ), false ), array( array( 'it' ), false ), array( array( 'sales', 'it' ), true ) ) as list( $names, $is_allowed ) ) {
			$this->log_in( ...$names );
			$message = implode( ' and ', $names );
			$this->assertSame( array_fill( 0, 3, $is_allowed ), array( current_user_can( 'edit_post', $post_id ), current_user_can( 'publish_post', $post_id ), current_user_can( 'delete_post', $post_id ) ), $message );
			$this->assertSame( $is_allowed ? 200 : 404, self::send( $type, $post_id, array( 'title' => $message ) )[0], $message );
			$this->assertSame( $is_allowed ? $message : 'Old', self::stored( $post_id )[2], $message );
			$choice = Editor::send_as( $post_id, Scope::department( $this->departments[ $names[0] ] ), \IntraPress\Capabilities::may_send_as( $post_id ) );
			$this->assertSame( $is_allowed, $choice instanceof Scope, $message );
		}
		$this->assertSame( array( $this->key( 'sales' ) ), self::stored( $post_id )[0] );
	}

	/**
	 * The block editor works with this.
	 *
	 * @dataProvider data_types
	 *
	 * @param string $type Post type.
	 */
	public function test_the_rest_api_says_which_ones_and_lets_choose( string $type ): void {
		$post_id = $this->add( $type, null, array( 'post_status' => 'draft' ) );
		$this->log_in( 'sales', 'it' );
		list( $status, $answer ) = self::send( $type, $post_id, array( 'context' => 'edit' ), 'GET' );
		sort( $answer['sender_names'] );
		$this->assertSame( array( 200, null, array( 'IT', 'Sales' ) ), array( $status, $answer['sender'], $answer['sender_names'] ) );

		$department = static fn ( int $id ): array => array( 'type' => 'place', 'department' => $id, 'sub_departments' => false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
		$sales      = $department( $this->departments['sales'] );
		$it         = $department( $this->departments['it'] );
		$this->assertSame( 200, self::send( $type, $post_id, array( 'title' => 'Text', 'audience' => array( $sales ) ) )[0], 'Fewer people are possible.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		foreach ( array( array( 'status' => 'publish' ), array( 'audience' => array( $sales, $it ) ) ) as $change ) {
			list( $status, $answer ) = self::send( $type, $post_id, $change + array( 'title' => 'Refused' ) );
			$this->assertSame( array( 409, 'intrapress_sender_several' ), array( $status, $answer['code'] ) );
			$this->assertStringNotContainsString( 'Sales', $answer['message'] );
		}
		$this->assertSame( array( $this->both(), 'draft', 'Text' ), self::stored( $post_id ) );

		list( $status, $answer ) = self::send( $type, $post_id, array( 'sender' => $this->key( 'it' ), 'audience' => array( $sales, $it ), 'status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( array( 200, $this->key( 'it' ), array(), 2 ), array( $status, $answer['sender'], $answer['sender_names'], count( $answer['audience'] ) ) );
		$this->assertSame( array( array( $this->key( 'it' ) ), 'publish', 'Text' ), self::stored( $post_id ) );
	}

	/**
	 * What is out stays out, can be changed and withdrawn, and goes to the Trash.
	 *
	 * @dataProvider data_types
	 *
	 * @param string $type Post type.
	 */
	public function test_what_is_out_can_be_changed_and_withdrawn( string $type ): void {
		$post_id = $this->add( $type );
		$this->log_in( 'sales', 'it' );
		// The block editor saves what is out only as a whole, so one has to be chosen there.
		list( $status, $answer ) = self::send( $type, $post_id, array( 'title' => 'Refused' ) );
		$this->assertSame( array( 409, 'intrapress_sender_several' ), array( $status, $answer['code'] ) );
		$this->assertSame( '', self::fill_in( $post_id, array( 'sender' => '' ), array( 'post_title' => 'New' ) ) );
		$this->assertSame( array( $this->both(), 'publish', 'New' ), self::stored( $post_id ) );
		$this->assertSame( 200, self::send( $type, $post_id, array( 'status' => 'draft' ) )[0] );
		$this->assertSame( 409, self::send( $type, $post_id, array( 'status' => 'publish' ) )[0] );
		$this->assertSame( 200, self::send( $type, $post_id, array(), 'DELETE' )[0] );
		$this->assertSame( array( $this->both(), 'trash' ), array_slice( self::stored( $post_id ), 0, 2 ) );
		wp_untrash_post( $post_id );
		$this->assertSame( array( $this->both(), 'draft' ), array_slice( self::stored( $post_id ), 0, 2 ) );
	}

	/**
	 * Sends the form of the classic editor and returns what the next page says.
	 *
	 * @param int                  $post_id  ID.
	 * @param array<string, mixed> $audience Fields of the box.
	 * @param array<string, mixed> $post     Fields of WordPress.
	 * @return string
	 */
	private static function fill_in( int $post_id, array $audience, array $post = array() ): string {
		$old   = get_post( $post_id );
		$_POST = wp_slash(
			$post + array(
				'action'                    => 'editpost',
				'post_ID'                   => $post_id,
				'post_type'                 => $old->post_type,
				'post_title'                => $old->post_title,
				'content'                   => $old->post_content,
				'original_post_status'      => $old->post_status,
				'post_status'               => $old->post_status,
				'intrapress_audience'       => $audience + array( 'sender_shown' => '' ),
				'intrapress_audience_nonce' => wp_create_nonce( "intrapress_audience_$post_id" ),
			)
		);
		edit_post();
		$location = apply_filters( 'redirect_post_location', 'http://example.org/?message=6', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$_POST    = array();
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Written, not read.
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		set_current_screen( $old->post_type );
		ob_start();
		Content_Form::show_refused();

		return trim( wp_strip_all_tags( (string) ob_get_clean() ) );
	}

	/**
	 * What somebody has not chosen stays, and says why nothing else was done.
	 *
	 * @dataProvider data_types
	 *
	 * @param string $type Post type.
	 */
	public function test_the_classic_editor_lets_choose( string $type ): void {
		$post_id = $this->add( $type, array( $this->key( 'sales' ) ), array( 'post_status' => 'draft' ) );
		$this->log_in( 'sales', 'it' );
		ob_start();
		Audience_Box::show( get_post( $post_id ) );
		$box = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/Several areas are stored here: (Sales; IT|IT; Sales)\. Choose one\./', $box );
		$this->assertStringContainsString( 'name="intrapress_audience[sender_shown]" value=""', $box );
		$this->assertStringContainsString( sprintf( 'value="%s"', $this->key( 'it' ) ), $box );

		$untouched = array( 'sender' => '', 'shown' => array( $this->key( 'sales' ) ), 'kept' => array( $this->key( 'sales' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		$this->assertSame( '', self::fill_in( $post_id, $untouched, array( 'post_title' => 'Text' ) ) );
		$this->assertSame( array( $this->both(), 'draft', 'Text' ), self::stored( $post_id ), 'A form nobody has chosen anything in leaves both.' );
		$more = array( 'department' => (string) $this->departments['it'], 'sub_departments' => '1' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
		$this->assertStringContainsString( 'Several areas are stored for this content. Choose one of them first.', self::fill_in( $post_id, $untouched + $more ) );
		$this->assertStringContainsString( 'Several areas are stored for this content. Choose one of them first.', self::fill_in( $post_id, $untouched, array( 'post_status' => 'publish', 'publish' => 'Publish' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( $this->both(), 'draft', 'Text' ), self::stored( $post_id ) );
		$this->assertCount( 1, \IntraPress\Audience\Audiences::keys( $post_id ) );
		$this->assertSame( '', self::fill_in( $post_id, array( 'sender' => $this->key( 'it' ) ) + $untouched + $more, array( 'post_status' => 'publish', 'publish' => 'Publish' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( array( $this->key( 'it' ) ), 'publish', 'Text' ), self::stored( $post_id ) );
		$this->assertCount( 2, \IntraPress\Audience\Audiences::keys( $post_id ) );
	}

	/**
	 * Quick Edit, bulk edit and XML-RPC know no senders. They change the text, and let nothing out.
	 *
	 * @dataProvider data_types
	 *
	 * @param string $type Post type.
	 */
	public function test_the_other_ways_change_the_text_and_let_nothing_out( string $type ): void {
		$post_id = $this->add( $type, null, array( 'post_status' => 'draft' ) );
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		add_filter( 'xmlrpc_enabled', '__return_true' );
		foreach ( array( array( array( 'sales' ), false ), array( array( 'sales', 'it' ), true ) ) as list( $names, $is_allowed ) ) {
			$user_id = $this->log_in( ...$names );
			$before  = self::stored( $post_id )[2];
			$this->assertSame( $is_allowed ? '' : 'refused', $this->quick_edit( $post_id, 'draft', 'Quick' ) );
			$this->assertSame( array( $this->both(), 'draft', $is_allowed ? 'Quick' : $before ), self::stored( $post_id ) );
			$this->assertStringContainsString( $is_allowed ? 'Several areas are stored' : 'refused', $this->quick_edit( $post_id, 'publish', 'Out' ) );
			$done = bulk_edit_posts( array( 'post_type' => $type, '_status' => 'publish', 'post' => array( $post_id ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
			$this->assertSame( $is_allowed ? array( $post_id ) : array(), $done['updated'] );
			$this->assertSame( array( $this->both(), 'draft', $is_allowed ? 'Quick' : $before ), self::stored( $post_id ) );

			wp_set_password( 'password', $user_id );
			$server = new \wp_xmlrpc_server();
			$answer = $server->wp_editPost( array( 1, get_userdata( $user_id )->user_login, 'password', $post_id, array( 'post_title' => 'Remote', 'post_status' => 'publish' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( $is_allowed, true === $answer );
			$this->assertSame( array( $this->both(), 'draft', $is_allowed ? 'Remote' : $before ), self::stored( $post_id ) );
		}
	}

	/**
	 * Sends quick edit.
	 *
	 * @param int    $post_id ID.
	 * @param string $status  Status.
	 * @param string $title   Title.
	 * @return string What it says, `refused` for somebody who may not edit it.
	 */
	private function quick_edit( int $post_id, string $status, string $title ): string {
		$type  = get_post_type( $post_id );
		$_POST = wp_slash(
			array(
				'action'       => 'inline-save',
				'_inline_edit' => wp_create_nonce( 'inlineeditnonce' ),
				'post_ID'      => $post_id,
				'post_type'    => $type,
				'post_title'   => $title,
				'_status'      => $status,
				'screen'       => "edit-$type",
				'post_view'    => 'list',
			)
		);

		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- Set above.
		$text     = '';
		$die      = static function ( mixed $message ) use ( &$text ): void {
			$text = is_scalar( $message ) ? (string) $message : '';
			throw new Stopped( 'Stopped.' );
		};
		$stop     = static fn (): callable => $die;
		$hooks    = $GLOBALS['wp_current_filter'];
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $stop, PHP_INT_MAX );
		ob_start();
		try {
			wp_ajax_inline_save();
		} catch ( Stopped ) {
			$GLOBALS['wp_current_filter'] = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The request would be over.
		} finally {
			ob_end_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $stop, PHP_INT_MAX );
			$_POST    = array();
			$_REQUEST = array();
		}

		return str_contains( $text, 'not allowed' ) ? 'refused' : $text;
	}

	/**
	 * A reader who gets the content, and somebody with the right for one of the two, find no sentence, list or field that names one of them.
	 *
	 * @dataProvider data_types
	 *
	 * @param string $type Post type.
	 */
	public function test_nobody_else_learns_the_senders( string $type ): void {
		$id    = $this->add( $type, null, array( 'post_title' => 'Both' ) );
		$sales = Scope::department( $this->departments['sales'] );
		foreach ( array( array( 'sales' ), array( 'sales', 'it' ) ) as $names ) {
			$this->log_in( ...$names );
			$is_allowed = 2 === count( $names );
			$this->assertTrue( current_user_can( 'read_post', $id ) );
			$this->assertSame( $is_allowed ? 2 : 0, count( Senders::several( $id ) ) );
			$texts = array( Texts::sender( $id ), (string) wp_json_encode( self::send( $type, $id, array(), 'GET' )[1] ) );
			$list  = new WP_REST_Request( 'GET', rest_get_route_for_post_type_items( $type ) );
			$list->set_query_params( array( 'context' => 'edit' ) );
			$items = array_column( (array) rest_do_request( $list )->get_data(), 'sender_names', 'id' );
			// Whoever may not edit it does not get it in this form at all.
			$this->assertCount( $is_allowed ? 2 : 0, $items[ $id ] ?? array() );
			ob_start();
			Content_List::show_column( 'intrapress_sender', $id );
			$column = (string) ob_get_clean();
			$this->assertSame( $is_allowed, str_contains( $column, 'Sales' ) && str_contains( $column, 'IT' ), $column );
			foreach ( array( ...$texts, ...$is_allowed ? array() : array( $column ) ) as $text ) {
				$this->assertDoesNotMatchRegularExpression( '/Sales|\bIT\b|department-/', $text );
			}

			// The list of an area would say whose it is.
			$query = News_Item::NAME === $type
				? new WP_Query( array( 'post_type' => $type, Sections::VARIABLE => 'area', Sections::AREA => $this->key( 'sales' ) ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
				: (object) array( 'posts' => Places::pages( $sales ) );
			$this->assertSame( array(), $query->posts );
			// WordPress asks for the term in the address, in the admin also of a taxonomy that is not public.
			foreach ( array( array( Senders::TAXONOMY, $this->key( 'sales' ) ), array( Senders::TAXONOMY, $this->key( 'it' ) ), array( Audiences::TAXONOMY, $this->key( 'it' ) ), array( Senders::TAXONOMY, 'department-999999' ) ) as list( $taxonomy, $term ) ) {
				set_current_screen( "edit-$type" );
				$_GET = array( 'post_type' => $type, 'taxonomy' => $taxonomy, 'term' => $term ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
				wp_edit_posts_query();
				$this->assertContains( $id, array_column( $GLOBALS['wp_query']->posts, 'ID' ), "$taxonomy $term is not asked for, as if it were not there." );
			}
			$_GET = array();
			set_current_screen( 'front' );
		}
		Editor::send_as( $id, $sales );
		$query = News_Item::NAME === $type
			? new WP_Query( array( 'post_type' => $type, Sections::VARIABLE => 'area', Sections::AREA => $this->key( 'sales' ) ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
			: (object) array( 'posts' => Places::pages( $sales ) );
		$this->assertSame( array( $id ), array_column( $query->posts, 'ID' ), 'With one it is there.' );
	}

	public function test_the_list_of_pages_offers_no_area_because_of_such_a_page(): void {
		$both = $this->add( Info_Page::NAME, array( 'organization' ), array( 'post_title' => 'Both', 'menu_order' => 7 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		Info_Pages::add( 'organization', array( 'organization' ), array( 'post_title' => 'One' ) );
		Info_Pages::add( 'human_resources', array( 'organization' ), array( 'post_title' => 'Two' ) );
		$this->log_in( 'sales' );
		$show = static function ( array $query ): string {
			$_GET                    = $query + array( 'post_type' => Info_Page::NAME );
			$_REQUEST['post_type']   = Info_Page::NAME;
			$GLOBALS['wp_query']     = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
			$GLOBALS['wp_the_query'] = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The same.
			set_current_screen( 'edit-' . Info_Page::NAME );
			$table = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => get_current_screen() ) );
			$table->prepare_items();
			ob_start();
			$table->display();

			return (string) ob_get_clean();
		};
		$list = $show( array() );
		$this->assertStringContainsString( "post-$both", $list );
		$this->assertStringContainsString( 'value="human_resources"', $list );
		$this->assertStringNotContainsString( $this->key( 'sales' ), $list );
		$this->assertStringNotContainsString( $this->key( 'it' ), $list );
		$this->assertStringNotContainsString( "post-$both", $show( array( 'intrapress_area' => $this->key( 'sales' ) ) ) );
		$this->assertSame( 1, New_Page::order( Scope::department( $this->departments['sales'] ), 0 ), 'The number of a new page would tell it as well.' );
	}

	/**
	 * The tree stays as it is until an area is chosen. Then everything goes where it belongs, as with any other change.
	 */
	public function test_a_page_keeps_its_place_if_the_area_fits(): void {
		$page   = static fn ( string $key, int $above = 0 ): int => Info_Pages::add( $key, array( 'organization' ), array( 'post_parent' => $above ) );
		$tree   = function () use ( $page ): array {
			$above = $page( $this->key( 'sales' ) );
			$both  = $page( $this->key( 'sales' ), $above );
			$below = $page( $this->key( 'sales' ), $both );
			wp_set_object_terms( $both, $this->key( 'it' ), Senders::TAXONOMY, true );

			return array( $above, $both, $below );
		};
		$places = static function ( array $ids ): array {
			array_map( 'clean_post_cache', $ids );

			return array_map( static fn ( int $id ): int => get_post( $id )->post_parent, $ids );
		};
		wp_set_current_user( Grants::administrator() );
		$ids                          = $tree();
		list( $above, $both, $below ) = $ids;
		wp_update_post( array( 'ID' => $both, 'post_title' => 'Text' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		self::fill_in( $both, array( 'sender' => '' ) );
		$this->assertSame( array( 0, $above, $both ), $places( $ids ), 'A text moves nothing.' );
		$other                   = $page( $this->key( 'it' ) );
		list( $status, $answer ) = self::send( Info_Page::NAME, $both, array( 'parent' => $other ) );
		$this->assertSame( array( 409, 'intrapress_sender_several' ), array( $status, $answer['code'] ) );
		list( $status, $answer ) = self::send( Info_Page::NAME, $other, array( 'parent' => $both ) );
		$this->assertSame( array( 409, 'Several areas are stored for the page above. Nothing can be put below it until one of them is chosen there.' ), array( $status, $answer['message'] ) );
		$this->assertSame( array( 0, $above, $both ), $places( $ids ) );

		$this->assertSame( 200, self::send( Info_Page::NAME, $both, array( 'sender' => $this->key( 'sales' ) ) )[0] );
		$this->assertSame( array( 0, $above, $both ), $places( $ids ), 'The old area.' );
		$ids                          = $tree();
		list( $above, $both, $below ) = $ids;
		$this->assertSame( 200, self::send( Info_Page::NAME, $both, array( 'sender' => $this->key( 'it' ) ) )[0] );
		$this->assertSame( array( 0, 0, $above ), $places( $ids ), 'The new one.' );
		$ids = $tree();
		self::fill_in( $ids[1], array( 'sender' => $this->key( 'sales' ) ) );
		$this->assertSame( array( 0, $ids[0], $ids[1] ), $places( $ids ), 'The form.' );
		$this->assertSame( array( $this->key( 'sales' ) ), self::stored( $ids[1] )[0] );
	}

	/**
	 * Nothing is half done: if the audience cannot be stored, the two are back and nothing has moved.
	 *
	 * @dataProvider data_types
	 *
	 * @param string $type Post type.
	 */
	public function test_both_come_back_if_the_audience_is_not_stored( string $type ): void {
		wp_set_current_user( Grants::administrator() );
		$id    = News_Item::NAME === $type ? News::add( $this->key( 'sales' ), array( $this->key( 'sales' ) ) ) : Info_Pages::add( $this->key( 'sales' ), array( $this->key( 'sales' ) ) );
		$below = Info_Page::NAME === $type ? Info_Pages::add( $this->key( 'sales' ), array( 'organization' ), array( 'post_parent' => $id ) ) : 0;
		wp_set_object_terms( $id, $this->key( 'it' ), Senders::TAXONOMY, true );
		$rules  = Term_Store::keys( $id, Audiences::TAXONOMY );
		$break  = static fn ( mixed $term, string $taxonomy ): mixed => Audiences::TAXONOMY === $taxonomy ? new WP_Error( 'broken', 'Broken.' ) : $term;
		add_filter( 'pre_insert_term', $break, 10, 2 );
		$values = array( 'sender' => 'human_resources', 'audience' => array( array( 'type' => 'place', 'department' => $this->departments['it'], 'sub_departments' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$answer = self::send( $type, $id, $values );
		remove_filter( 'pre_insert_term', $break );
		$this->assertSame( 500, $answer[0] );
		$this->assertSame( array( $this->both(), 'draft' ), array_slice( self::stored( $id ), 0, 2 ) );
		$this->assertSame( $rules, Term_Store::keys( $id, Audiences::TAXONOMY ) );
		clean_post_cache( $below );
		$this->assertSame( $below > 0 ? $id : 0, get_post( $below )->post_parent ?? 0 );
	}

	/**
	 * Somebody had the right for these people when it was scheduled, so a second sender does not keep it from them.
	 *
	 * @dataProvider data_types
	 *
	 * @param string $type Post type.
	 */
	public function test_what_was_scheduled_goes_out_to_the_same_people( string $type ): void {
		$id = $this->add( $type, null, array( 'post_status' => 'future', 'post_date' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ), 'post_date_gmt' => gmdate( 'Y-m-d H:i:s', time() + HOUR_IN_SECONDS ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( 'future', get_post_status( $id ) );
		$rules = Term_Store::keys( $id, Audiences::TAXONOMY );
		wp_set_current_user( 0 );
		wp_publish_post( $id );
		// Whoever is not logged in would find another status.
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( array( $this->both(), 'publish' ), array_slice( self::stored( $id ), 0, 2 ) );
		$this->assertSame( $rules, Term_Store::keys( $id, Audiences::TAXONOMY ) );
	}

	/**
	 * Revisions and drafts that are saved by themselves show and keep the text, so they take the same right.
	 *
	 * @dataProvider data_types
	 *
	 * @param string $type Post type.
	 */
	public function test_revisions_take_the_right_for_both( string $type ): void {
		$id = $this->add( $type );
		wp_set_current_user( Grants::administrator() );
		wp_update_post( array( 'ID' => $id, 'post_content' => 'Another text' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$route = rest_get_route_for_post( $id );
		foreach ( array( 'sales' => false, 'both' => true ) as $who => $is_allowed ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->log_in( ...'both' === $who ? array( 'sales', 'it' ) : array( 'sales' ) );
			foreach ( array( 'GET revisions', 'GET autosaves', 'POST autosaves' ) as $way ) {
				list( $method, $name ) = explode( ' ', $way );
				$request               = new WP_REST_Request( $method, "$route/$name" );
				if ( 'POST' === $method ) {
					$request->set_param( 'content', 'Saved by itself' );
				}
				$this->assertSame( $is_allowed ? 200 : 403, rest_do_request( $request )->get_status(), "$who, $way" );
			}
		}
	}

	/**
	 * A page below such a one is not at the top, and its form does not say so. Saving leaves it there.
	 */
	public function test_a_page_below_says_where_it_stands(): void {
		$above = Info_Pages::add( $this->key( 'sales' ), array( 'organization' ), array( 'post_title' => 'Tools' ) );
		$id    = Info_Pages::add( $this->key( 'sales' ), array( $this->key( 'sales' ) ), array( 'post_parent' => $above ) );
		wp_set_object_terms( $above, $this->key( 'it' ), Senders::TAXONOMY, true );
		$free = Info_Pages::add( $this->key( 'sales' ), array( 'organization' ) );
		$this->log_in( 'sales' );
		$this->assertSame( array( 'It stands below “Tools”.', '' ), array( Places::standing( get_post( $id ) ), Places::standing( get_post( $free ) ) ) );
		ob_start();
		Info_Page_Form::show( get_post( $id ) );
		$this->assertStringContainsString( 'It stands below “Tools”.', (string) ob_get_clean() );
		self::fill_in( $id, array( 'sender' => $this->key( 'sales' ) ), array( 'parent_id' => '0', Tree_Queries::SHOWN => '0', 'post_title' => 'New' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		clean_post_cache( $id );
		$this->assertSame( array( $above, 'New' ), array( get_post( $id )->post_parent, get_post( $id )->post_title ) );
	}

	/**
	 * Whoever gives a page below it another area would learn the two if it left its place with some areas and not with others.
	 */
	public function test_a_page_below_stays_with_every_area_until_one_is_chosen(): void {
		foreach ( array( 'sales', 'it', 'organization' ) as $name ) {
			$area  = 'organization' === $name ? $name : $this->key( $name );
			$above = Info_Pages::add( $this->key( 'sales' ), array( 'organization' ) );
			$id    = Info_Pages::add( $this->key( 'sales' ), array( $this->key( 'sales' ) ), array( 'post_parent' => $above ) );
			wp_set_object_terms( $above, $this->key( 'it' ), Senders::TAXONOMY, true );
			wp_set_current_user( Grants::administrator() );
			self::fill_in( $id, array( 'sender' => $area ), array( 'parent_id' => '0', Tree_Queries::SHOWN => '0' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			clean_post_cache( $id );
			$this->assertSame( array( $area, $above ), array( Senders::key( Senders::of( $id ) ), get_post( $id )->post_parent ), $name );
			self::fill_in( $above, array( 'sender' => $this->key( 'sales' ) ) );
			clean_post_cache( $id );
			$this->assertSame( 'sales' === $name ? $above : 0, get_post( $id )->post_parent, $name );
		}
	}

	/**
	 * With one of the two the pages below can stay, so those with more readers are named. Whoever may not choose does not learn from it which ones the two are.
	 */
	public function test_more_readers_below_are_named_for_each_of_the_two(): void {
		$id    = Info_Pages::add( $this->key( 'sales' ), array( $this->key( 'sales' ) ) );
		$below = Info_Pages::add( $this->key( 'sales' ), array( 'organization' ), array( 'post_parent' => $id ) );
		wp_set_object_terms( $id, $this->key( 'it' ), Senders::TAXONOMY, true );
		$ask = function ( string $name ) use ( $id ): array {
			$request = new WP_REST_Request( 'POST', '/intrapress/v1/info-page-audience' );
			$request->set_body_params( array( 'area' => $this->key( $name ), 'page' => $id, 'audience' => array( array( 'type' => 'place', 'department' => $this->departments['sales'], 'sub_departments' => false ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.

			return array_column( (array) ( rest_do_request( $request )->get_data()['below'] ?? array() ), 'id' );
		};
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( array( $below ), $ask( 'sales' ) );
		$this->log_in( 'sales' );
		$this->assertSame( array(), $ask( 'sales' ) );
	}
}
