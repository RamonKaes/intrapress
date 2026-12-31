<?php
/**
 * Tests of what can come in between while a news item is saved.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Content_Form;
use IntraPress\Admin\Content_List;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Exchange;
use IntraPress\Database\Schema;
use IntraPress\News\Details;
use IntraPress\News\Field;
use IntraPress\News\Post_Type;
use IntraPress\Options;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\News;
use IntraPress\Tests\Support\Notices;
use RuntimeException;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification -- The tests fill in what a browser sends.

/**
 * Covers the way of an item from the old text and audience to the new ones, with the classic editor and with the REST API, if something goes wrong or another plugin does something at the same time.
 *
 * @covers \IntraPress\Audience\Exchange
 * @covers \IntraPress\Audience\Publication
 * @covers \IntraPress\Admin\Content_Form
 * @covers \IntraPress\REST\Contents_Controller
 * @covers \IntraPress\REST\Content_Save
 */
final class NewsSavingTest extends WP_UnitTestCase {

	private const DRAFT = 'It is a draft now. Nobody it is meant for sees it until you publish it again.';

	/**
	 * IDs of two departments: that of before and the new one.
	 *
	 * @var int[]
	 */
	private array $departments = array();

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		Departments::restore_fields();
		Field::register_all();
		$this->departments = array( Departments::add( 'Sales' ), Departments::add( 'IT' ) );
		add_filter( 'use_block_editor_for_post', '__return_false' );
	}

	public function tear_down(): void {
		$_POST                     = array();
		$_GET                      = array();
		$GLOBALS['wp_rest_server'] = null;
		$GLOBALS['current_screen'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		parent::tear_down();
	}

	/**
	 * Logs in somebody who writes for both departments and has written none of the items.
	 */
	private function log_in_colleague(): void {
		$user_id = Grants::person( 'editor', Scope::department( $this->departments[0] ) );
		Grants::add( $user_id, 'editor', Scope::department( $this->departments[1] ) );
		wp_set_current_user( $user_id );
	}

	/**
	 * Adds an item from the first department for the first one.
	 *
	 * @param string       $status  Status.
	 * @param Details|null $details Details.
	 * @return int ID.
	 */
	private function add( string $status = 'publish', ?Details $details = null ): int {
		$date = 'future' === $status ? array( 'post_date_gmt' => $this->day( 1 ), 'post_date' => get_date_from_gmt( $this->day( 1 ) ) ) : array(); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One date.

		return News::add( "department-{$this->departments[0]}", array( "departments-{$this->departments[0]}" ), array( 'post_content' => 'Old', 'post_status' => $status ) + $date, $details ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
	}

	/**
	 * Returns a moment in UTC.
	 *
	 * @param int $days Days from now.
	 * @return string
	 */
	private function day( int $days ): string {
		return Details::moment( time() + $days * DAY_IN_SECONDS );
	}

	/**
	 * Saves an item with the new text for the second department only, pinned.
	 *
	 * @param string      $way    `form` or `rest`.
	 * @param int         $id     ID of the item, 0 for a new one with the REST API.
	 * @param string      $status New status.
	 * @param string|null $date   New date in UTC.
	 * @param mixed[]     $more   More fields of the request.
	 * @return string What the person is told, empty if all is well.
	 */
	private function save( string $way, int $id, string $status, ?string $date = null, array $more = array() ): string {
		if ( 'rest' === $way ) {
			$request = new WP_REST_Request( 'POST', '/intrapress/v1/news' . ( 0 === $id ? '' : "/$id" ) );
			$request->set_body_params(
				$more + array(
					'title'    => 'News item',
					'content'  => 'New',
					'status'   => 'future' === $status ? 'publish' : $status,
					'sender'   => "department-{$this->departments[0]}",
					'audience' => array( array( 'type' => 'place', 'department' => $this->departments[1] ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
					'pinned'   => true,
				) + ( null === $date ? array() : array( 'date_gmt' => str_replace( ' ', 'T', $date ) ) )
			);
			$response = rest_do_request( $request );

			return $response->is_error() ? $response->as_error()->get_error_message() : '';
		}

		$local   = null === $date ? null : get_date_from_gmt( $date );
		$fields  = array(
			'action'                    => 'editpost',
			'post_ID'                   => $id,
			'post_type'                 => Post_Type::NAME,
			'post_title'                => 'News item',
			'content'                   => 'New',
			'excerpt'                   => '',
			'original_post_status'      => get_post_status( $id ),
			'post_status'               => $status,
			'visibility'                => 'private' === $status ? 'private' : 'public',
			'publish'                   => 'draft' === $status ? '' : 'Publish',
			'intrapress_audience'       => array(
				'sender'          => "department-{$this->departments[0]}",
				'shown'           => array( "departments-{$this->departments[0]}" ),
				'kept'            => array(),
				'department'      => (string) $this->departments[1],
				'sub_departments' => '1',
			),
			'intrapress_audience_nonce' => wp_create_nonce( "intrapress_audience_$id" ),
			'intrapress_news'           => array( 'pinned' => '1' ),
			'intrapress_news_nonce'     => wp_create_nonce( "intrapress_news_$id" ),
		);
		$fields += null === $local ? array() : array_combine( array( 'edit_date', 'aa', 'mm', 'jj', 'hh', 'mn', 'ss' ), array( '1', ...(array) preg_split( '/\D/', $local ) ) );
		$_POST   = wp_slash( $more + $fields );
		edit_post();
		$_POST = array();
		parse_str( (string) wp_parse_url( apply_filters( 'redirect_post_location', 'http://example.org/?message=6', $id ), PHP_URL_QUERY ), $_GET ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		set_current_screen( get_post_type( $id ) );
		ob_start();
		Content_Form::show_refused();

		return trim( wp_strip_all_tags( str_replace( '</p><p>', ' ', (string) ob_get_clean() ) ) );
	}

	/**
	 * Fails if an item is not as `save()` leaves it.
	 *
	 * @param int    $id     ID.
	 * @param string $status Status.
	 */
	private function assert_new( int $id, string $status ): void {
		$this->assertSame( array( $status, array( "department-{$this->departments[0]}" ), array( "departments-{$this->departments[1]}" ) ), News::stored( $id ) );
		$this->assertSame( 'New', get_post( $id )->post_content );
		$this->assertTrue( Details::of( $id )->is_pinned );
	}

	/**
	 * Fails if an item is not as it was before.
	 *
	 * @param int    $id     ID.
	 * @param string $status Status.
	 */
	private function assert_old( int $id, string $status = 'publish' ): void {
		$this->assertSame( array( $status, array( "department-{$this->departments[0]}" ), array( "departments-{$this->departments[0]}" ) ), News::stored( $id ) );
		$this->assertSame( 'Old', get_post( $id )->post_content );
		$this->assertFalse( Details::of( $id )->is_pinned );
	}

	/**
	 * State of an item as the database has it, with `Sales` for the audience of before and `IT` for the new one.
	 *
	 * @param int $id ID.
	 * @return string
	 */
	private function state( int $id ): string {
		global $wpdb;
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT post_status, post_content FROM %i WHERE ID = %d', $wpdb->posts, $id ), ARRAY_N );
		$names = array( "departments-{$this->departments[0]}" => 'Sales', "departments-{$this->departments[1]}" => 'IT' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$rules = array_map( static fn ( string $key ): string => $names[ $key ] ?? $key, (array) Audiences::keys( $id ) );
		sort( $rules );

		return "$row[0], text $row[1], for " . ( array() === $rules ? 'nobody' : implode( ' and ', $rules ) );
	}

	/**
	 * Notes the state of an item on a hook, and returns the function that ends it.
	 *
	 * @param int      $id   ID.
	 * @param string[] $seen States.
	 * @param string   $hook Hook.
	 * @return callable
	 */
	private function watch( int $id, array &$seen, string $hook = 'edit_post' ): callable {
		$look = function ( int $post_id ) use ( &$seen, $id ): void {
			if ( $post_id === $id ) {
				$seen[] = $this->state( $id );
			}
		};
		add_action( $hook, $look, 1 );

		return static fn (): bool => remove_action( $hook, $look, 1 );
	}

	/**
	 * Returns a filter with which the database refuses the new text.
	 *
	 * @return callable
	 */
	private static function too_long(): callable {
		return static fn ( array $data ): array => ( 'New' === $data['post_content'] ? array( 'post_mime_type' => str_repeat( 'x', 200 ) ) : array() ) + $data;
	}

	/**
	 * Returns both ways with each change of the status.
	 *
	 * @return array<string, array{string, string, string}>
	 */
	public function data_changes(): array {
		$changes = array();
		foreach ( array( 'form', 'rest' ) as $way ) {
			foreach ( array( 'publish publish', 'publish private', 'publish future', 'private private', 'private publish', 'future future', 'future publish', 'draft publish' ) as $change ) {
				$changes[ "$way: $change" ] = array( $way, ...explode( ' ', $change ) );
			}
		}

		return $changes;
	}

	/**
	 * Whoever has not written an item may edit it because of its audience. With the old rules gone and the new ones not there yet they could not, and the date, the status or the end were lost.
	 *
	 * @dataProvider data_changes
	 *
	 * @param string $way    Way.
	 * @param string $was    Status before.
	 * @param string $status New status.
	 */
	public function test_a_colleague_changes_the_whole_audience( string $way, string $was, string $status ): void {
		$id = $this->add( $was );
		$this->log_in_colleague();
		$old = Grants::person();
		Assignments::add( $old, array( 'department' => $this->departments[0] ) );
		$seen = array();
		$look = static function ( string $after, string $before, WP_Post $post ) use ( &$seen, $id, $old ): void {
			if ( $post->ID === $id && 'New' === $post->post_content ) {
				$seen[] = user_can( $old, 'read_post', $id );
			}
		};
		add_action( 'transition_post_status', $look, 10, 3 );
		$date = 'future' === $status ? $this->day( 3 ) : ( 'future' === $was ? $this->day( -1 ) : null );
		$this->assertSame( '', $this->save( $way, $id, $status, $date ) );
		$this->assertNotContains( true, $seen, 'Those of before do not see the new text.' );
		$this->assert_new( $id, $status );
		if ( null !== $date ) {
			$this->assertSame( substr( $date, 0, 16 ), substr( get_post( $id )->post_date_gmt, 0, 16 ) );
		}
	}

	/**
	 * WordPress saves a form once more if the database has refused a text, and that was taken for a plugin that saves it in between.
	 */
	public function test_the_second_attempt_of_wordpress_is_a_form_like_the_first(): void {
		foreach ( array( 'draft', 'private', 'publish' ) as $was ) {
			$id = $this->add( $was );
			$this->log_in_colleague();
			$count = 0;
			$look  = static function ( mixed $data ) use ( &$count ): mixed {
				++$count;
				return $data;
			};
			add_filter( 'wp_insert_post_data', $look );
			$this->assertSame( '', $this->save( 'form', $id, 'publish', null, array( 'excerpt' => str_repeat( 'x', 70000 ) ) ) );
			remove_filter( 'wp_insert_post_data', $look );
			$this->assertGreaterThan( 1, $count );
			$this->assert_new( $id, 'publish' );
		}
	}

	/**
	 * The rules were taken away, and then nothing was stored. The item was out for nobody.
	 */
	public function test_an_item_whose_text_is_not_stored_keeps_its_audience(): void {
		$stops = array(
			// Another plugin does not want this text, or the database refuses it. It would take a draft with the old one.
			'wp_insert_post_empty_content' => static fn ( bool $is_empty, array $postarr ): bool => $is_empty || 'New' === $postarr['post_content'],
			'wp_insert_post_data'          => static fn ( array $data ): array => ( 'New' === $data['post_content'] ? array( 'post_mime_type' => str_repeat( 'x', 200 ) ) : array() ) + $data,
		);
		foreach ( $stops as $hook => $stop ) {
			foreach ( array( 'form', 'rest' ) as $way ) {
				foreach ( array( 'publish publish', 'publish private', 'private private' ) as $change ) {
					list( $was, $status ) = explode( ' ', $change );
					$id                   = $this->add( $was );
					$this->log_in_colleague();
					add_filter( $hook, $stop, 10, 2 );
					$text = $this->save( $way, $id, $status );
					remove_filter( $hook, $stop );
					// If another plugin refuses the text before anybody has looked at it, the form says of any post that it was updated.
					$is_told = 'rest' === $way || 'wp_insert_post_data' === $hook;
					$this->assertSame( $is_told, '' !== $text, "$hook, $way" );
					$this->assertSame( ! $is_told, 'form' === $way && isset( $_GET['message'] ) );
					$this->assert_old( $id, $was );
				}
			}
		}
	}

	/**
	 * Rules somebody else adds between the check and the new text would have gone out with it, without a right for them.
	 */
	public function test_nobody_else_changes_the_audience_until_the_new_one_is_stored(): void {
		global $wpdb;
		$holder = static fn (): int => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, Options::ORGANIZATION_LOCK ) );
		$seen   = array();
		$look   = static function () use ( &$seen, $holder ): void {
			$seen[] = $holder() > time();
		};
		add_action( 'pre_post_update', $look );
		add_action( 'save_post', $look );
		foreach ( array( 'form', 'rest' ) as $way ) {
			foreach ( array( 'publish', 'private' ) as $status ) {
				$id = $this->add();
				$this->log_in_colleague();
				$seen = array();
				$this->assertSame( '', $this->save( $way, $id, $status ) );
				$this->assertSame( array( true, false ), array_slice( $seen, 0, 2 ), "$way, $status" );
			}

			$id = $this->add();
			$this->log_in_colleague();
			$wpdb->update( $wpdb->options, array( 'option_value' => ( time() + 30 ) . ' another' ), array( 'option_name' => Options::ORGANIZATION_LOCK ) );
			$this->assertStringContainsString( 'Please try again.', $this->save( $way, $id, 'private' ) );
			$this->assert_old( $id );
			$wpdb->update( $wpdb->options, array( 'option_value' => '0' ), array( 'option_name' => Options::ORGANIZATION_LOCK ) );
		}

		// Of a draft only sender and audience are refused, and nobody has to wait for the rest.
		$id = $this->add( 'draft' );
		$this->log_in_colleague();
		$seen = array();
		$this->assertStringStartsWith( 'Sender and audience were not changed.', $this->save( 'form', $id, 'draft', null, array( 'intrapress_audience' => array( 'sender' => 'organization' ) ) ) );
		$this->assertNotContains( true, $seen );
	}

	/**
	 * The order holds also if the content is stored in between with its old text.
	 */
	public function test_a_plugin_that_saves_an_item_in_between_changes_nothing_of_the_order(): void {
		foreach ( array( 'wp_insert_post_parent', 'wp_insert_post_data', 'save_post' ) as $hook ) {
			foreach ( array( 'form', 'rest' ) as $way ) {
				foreach ( array( 'publish publish', 'publish private', 'private publish', 'draft publish' ) as $change ) {
					list( $was, $status ) = explode( ' ', $change );
					$id                   = $this->add( $was );
					$this->log_in_colleague();
					$is_done = false;
					$inner   = static function ( mixed $value ) use ( &$is_done, $id ): mixed {
						if ( ! $is_done ) {
							$is_done = true;
							wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'Added' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
						}

						return $value;
					};
					$notes   = array();
					$note    = static function ( int $post_id ) use ( &$notes, $id ): void {
						if ( $post_id === $id ) {
							$notes[] = array( get_post( $id )->post_content, News::stored( $id )[2], get_post( $id )->post_status );
						}
					};
					add_filter( $hook, $inner, 10 );
					add_action( 'save_post', $note, 99 );
					$text = $this->save( $way, $id, $status );
					remove_filter( $hook, $inner, 10 );
					remove_action( 'save_post', $note, 99 );
					$name = "$hook, $way, $change";
					$this->assertSame( '', $text, $name );
					$this->assert_new( $id, $status );
					$old     = array( "departments-{$this->departments[0]}" );
					$new     = array( "departments-{$this->departments[1]}" );
					$held    = $was === $status ? $status : 'draft';
					$between = 'save_post' === $hook ? array( 'New', $new, $held ) : array( 'Old', $old, $was );
					$this->assertContains( $notes[0], array( $between, array( 'Old', array(), $was ) ), "$name: " . wp_json_encode( $notes ) );
					$this->assertSame( array( 'New', $new, $held ), $notes[1], "$name: " . wp_json_encode( $notes ) );
				}
			}
		}
	}

	/**
	 * If the new audience cannot be stored any more, the old one must not see the new text. The item is a draft with the old audience, and whoever saved it is told.
	 */
	public function test_an_item_whose_audience_is_not_stored_becomes_a_draft(): void {
		global $wpdb;
		$count = 0;
		$break = static function ( string $query ) use ( &$count, $wpdb ): string {
			return 1 === preg_match( "/^INSERT[A-Z ]* INTO `$wpdb->term_relationships`/", $query ) && 0 === $count++ ? 'SELECT NOTHING FROM' : $query;
		};
		$start = static function () use ( &$count, $break ): void {
			$count = 0;
			add_filter( 'query', $break );
		};
		$end   = static fn (): bool => remove_filter( 'query', $break );
		add_action( 'pre_post_update', $start );
		add_action( 'save_post', $end );
		foreach ( array( 'form', 'rest' ) as $way ) {
			foreach ( array( 'publish publish', 'private private', 'publish private' ) as $change ) {
				list( $was, $status ) = explode( ' ', $change );
				$end();
				$id = $this->add( $was );
				$this->log_in_colleague();
				$suppress = $wpdb->suppress_errors();
				$text     = $this->save( $way, $id, $status );
				$wpdb->suppress_errors( $suppress );
				$this->assertSame( array( 'draft', array( "department-{$this->departments[0]}" ), array( "departments-{$this->departments[0]}" ) ), News::stored( $id ), "$way, $change" );
				$this->assertSame( 'New', get_post( $id )->post_content );
				$this->assertStringEndsWith( 'form' === $way ? self::DRAFT : 'It is saved as a draft.', $text );
			}
		}
	}

	/**
	 * The new audience is stored, and the database does not answer when it is read once more. The old one alone comes back, not both.
	 */
	public function test_an_item_gets_back_only_the_audience_it_had(): void {
		global $wpdb;
		foreach ( array( 'form', 'rest' ) as $way ) {
			$id = $this->add();
			$this->log_in_colleague();
			$is_added = false;
			$count    = 0;
			$break    = static function ( string $query ) use ( &$is_added, &$count, $wpdb, $id ): string {
				$is_added = $is_added || 1 === preg_match( "/^INSERT[A-Z ]* INTO `$wpdb->term_relationships`/", $query );
				return $is_added && 1 === preg_match( "/^SELECT term\.slug .* WHERE relation\.object_id = $id AND kind\.taxonomy = 'intrapress_audience'/", $query ) && 0 === $count++ ? 'SELECT NOTHING FROM' : $query;
			};
			$quiet    = $wpdb->suppress_errors();
			add_filter( 'query', $break );
			$text = $this->save( $way, $id, 'publish' );
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $quiet );
			$this->assertGreaterThan( 0, $count );
			$this->assertNotSame( '', $text, $way );
			$this->assertSame( array( 'draft', array( "department-{$this->departments[0]}" ), array( "departments-{$this->departments[0]}" ) ), News::stored( $id ), $way );
		}
	}

	/**
	 * An item with a sender and without an audience would look as if somebody had chosen that.
	 */
	public function test_a_first_sender_goes_again_if_its_audience_is_not_stored(): void {
		global $wpdb;
		foreach ( array( 'form', 'rest' ) as $way ) {
			$id = News::add( '', array(), array( 'post_status' => 'draft' ) );
			wp_set_current_user( Grants::administrator() );
			$count = 0;
			// The sender is the first one.
			$break = static function ( string $query ) use ( &$count, $wpdb ): string {
				return 1 === preg_match( "/^INSERT[A-Z ]* INTO `$wpdb->term_relationships`/", $query ) && 1 === $count++ ? 'SELECT NOTHING FROM' : $query;
			};
			$quiet = $wpdb->suppress_errors();
			add_filter( 'query', $break );
			$text = $this->save( $way, $id, 'draft' );
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $quiet );
			$this->assertNotSame( '', $text, $way );
			$this->assertSame( array( 'draft', array(), array() ), News::stored( $id ), $way );
			// The next attempt is one of a new item.
			$this->assertSame( '', $this->save( $way, $id, 'draft' ), $way );
			$this->assertSame( array( "department-{$this->departments[0]}" ), News::stored( $id )[1], $way );
		}
	}

	/**
	 * Somebody makes a draft of an item with an audience they have no right for, and another plugin wants to keep it published.
	 */
	public function test_another_plugin_keeps_no_new_text_out_whose_audience_is_refused(): void {
		$id = $this->add();
		$this->log_in_colleague();
		$keep = static fn ( array $data ): array => ( Post_Type::NAME === $data['post_type'] ? array( 'post_status' => 'publish' ) : array() ) + $data;
		add_filter( 'wp_insert_post_data', $keep );
		$text = $this->save( 'form', $id, 'draft', null, array( 'intrapress_audience' => array( 'sender' => 'organization' ) ) );
		$this->assertStringStartsWith( 'Sender and audience were not changed.', $text );
		$this->assertStringEndsWith( self::DRAFT, $text );
		$this->assertSame( array( 'draft', array( "department-{$this->departments[0]}" ), array( "departments-{$this->departments[0]}" ) ), News::stored( $id ) );
		$this->assertSame( 'New', get_post( $id )->post_content );
	}

	/**
	 * An item that cannot even be taken back reaches fewer people and not the wrong ones. A type that nobody checks before it goes out is taken back all the same.
	 */
	public function test_the_old_rules_do_not_come_back_to_a_text_that_is_out(): void {
		$this->log_in_colleague();
		$end = static function ( int $id ): void {
			$change = new Exchange( $id );
			$change->begin();
			$change->take( Audiences::keys( $id ) );
			$change->end( true );
		};
		$id  = $this->add();
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$end( $id );
		remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->assertSame( array( 'publish', array( "department-{$this->departments[0]}" ), array() ), News::stored( $id ) );

		Notices::register();
		wp_set_current_user( Grants::administrator() );
		$notice = Notices::add( array( 'organization' ) );
		$end( $notice );
		$this->assertSame( array( 'draft', array( 'organization' ) ), array( get_post( $notice )->post_status, Audiences::keys( $notice ) ) );
		Notices::unregister();
	}

	/**
	 * The place in the lists was stored first, and the audience not at all if that failed.
	 */
	public function test_an_item_gets_its_audience_also_if_its_place_cannot_be_stored(): void {
		$id = $this->add();
		$this->log_in_colleague();
		add_filter( 'update_post_metadata', static fn ( mixed $check, int $post_id, string $key ): mixed => Field::Pinned->key() === $key ? false : $check, 10, 3 );
		$this->assertStringStartsWith( 'Not everything about the news item could be stored.', $this->save( 'rest', $id, 'publish' ) );
		$this->assertSame( array( "departments-{$this->departments[1]}" ), Audiences::keys( $id ) );
	}

	/**
	 * Other plugins save an item once more on `save_post`. They ask for no status, and the refusal was forgotten with that.
	 */
	public function test_a_refusal_is_told_also_if_another_plugin_saves_the_item_once_more(): void {
		$again = static function ( int $post_id ) use ( &$again ): void {
			remove_action( 'save_post', $again, 20 );
			wp_update_post( array( 'ID' => $post_id, 'post_excerpt' => 'Added' ), false, false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
			add_action( 'save_post', $again, 20 );
		};
		add_action( 'save_post', $again, 20 );
		$draft = $this->add( 'draft' );
		$this->log_in_colleague();
		$past = array( 'intrapress_news' => array( 'end' => get_date_from_gmt( $this->day( -1 ), 'Y-m-d\TH:i' ) ) );
		$text = 'It was not published. Choose an end that is later than the moment of publishing. Otherwise nobody finds the news item in a list.';
		$this->assertSame( $text, $this->save( 'form', $draft, 'publish', null, $past ) );
		$this->assertSame( "$text " . self::DRAFT, $this->save( 'form', $this->add( 'private' ), 'publish', null, $past ) );

		// A right that is lost while the item is saved.
		$id   = $this->add( 'draft' );
		$take = static function (): void {
			$GLOBALS['wpdb']->delete( Schema::table( 'grants' ), array( 'user_id' => get_current_user_id() ) );
			wp_cache_flush();
		};
		add_action( 'rest_after_insert_' . Post_Type::NAME, $take );
		$this->assertStringEndsWith( 'It is saved as a draft.', $this->save( 'rest', $id, 'publish' ) );

		$this->log_in_colleague();
		$empty = News::add( "department-{$this->departments[0]}", array(), array( 'post_status' => 'draft', 'post_author' => get_current_user_id() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		bulk_edit_posts( array( 'post_type' => Post_Type::NAME, '_status' => 'publish', 'post' => array( $empty ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		$this->assertStringContainsString( 'intrapress_status_kept=1', (string) apply_filters( 'wp_redirect', 'http://example.org/edit.php?updated=1', 302 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		remove_filter( 'wp_redirect', array( Content_List::class, 'add_kept' ) );
	}

	/**
	 * Returns a plugin that catches an exception from one of its own hooks. WordPress counts too many hooks from then on.
	 *
	 * @return callable
	 */
	private static function catching(): callable {
		$throw = static function (): void {
			throw new RuntimeException( 'Caught.' );
		};
		add_action( 'plugin_inner', $throw );

		return static function ( mixed $value = null ): mixed {
			try {
				do_action( 'plugin_inner' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Of another plugin.
			} catch ( RuntimeException ) {
				return $value;
			}

			return $value;
		};
	}

	public function test_an_exception_that_another_plugin_catches_changes_nothing(): void {
		$catch = self::catching();
		$hooks = $GLOBALS['wp_current_filter'];
		foreach ( array( 'wp_insert_post_parent', 'wp_insert_post_data', 'pre_post_update', 'transition_post_status', 'save_post' ) as $hook ) {
			add_filter( $hook, $catch, 1 );
			foreach ( array( 'form', 'rest' ) as $way ) {
				foreach ( array( 'publish', 'private' ) as $status ) {
					$id = $this->add();
					$this->log_in_colleague();
					$this->assertSame( '', $this->save( $way, $id, $status ), "$hook, $way" );
					$this->assert_new( $id, $status );
					$GLOBALS['wp_current_filter'] = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
				}
			}
			remove_filter( $hook, $catch, 1 );
		}
	}

	public function test_a_slug_that_is_sent_with_a_new_item_counts_for_nothing(): void {
		$this->log_in_colleague();
		foreach ( array( 'draft', 'publish' ) as $status ) {
			$this->assertSame( '', $this->save( 'rest', 0, $status, null, array( 'slug' => 'party' ) ) );
			$found = get_posts( array( 'post_type' => Post_Type::NAME, 'post_status' => $status, 'numberposts' => 1, 'orderby' => 'ID' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question.
			$this->assertSame( 'draft' === $status ? '' : (string) $found[0]->ID, $found[0]->post_name, 'A draft that WordPress has stored only once has none.' );
		}
		$this->assertSame( '', wp_unique_post_slug( 'party', null, 'publish', Post_Type::NAME, 0 ), 'WordPress asks so for a draft that has no ID yet.' );
	}

	/**
	 * Those it is meant for do not see a private item, so it goes live for them when it is published.
	 */
	public function test_a_private_item_that_is_over_is_not_published(): void {
		$id = $this->add( 'private', new Details( end: $this->day( 1 ) ) );
		( new Details( end: $this->day( -1 ) ) )->store( $id );
		$this->log_in_colleague();
		$this->assertStringStartsWith( 'Choose an end that is later', $this->save( 'rest', $id, 'publish' ) );
		$this->assert_old( $id, 'private' );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( 'private', get_post_status( $id ) );
	}

	/**
	 * WordPress plans by the local date when an item goes out, and code can change that one alone.
	 */
	public function test_an_item_is_not_moved_after_its_end_with_one_date_alone(): void {
		$id = $this->add( 'future', new Details( end: $this->day( 5 ) ) );
		$this->log_in_colleague();
		foreach ( array( 'post_date', 'post_date_gmt' ) as $column ) {
			$before = get_post( $id )->to_array();
			wp_update_post( array( 'ID' => $id, $column => $this->day( 7 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
			$this->assertSame( $before[ $column ], get_post( $id )->$column );
		}
	}

	/**
	 * WordPress has forgotten by then what the item was before, and says that it is restored.
	 */
	public function test_an_item_that_may_not_go_out_comes_back_from_the_trash_as_a_draft(): void {
		$id = $this->add( 'publish', new Details( end: $this->day( 1 ) ) );
		wp_set_current_user( Grants::administrator() );
		wp_trash_post( $id );
		( new Details( end: $this->day( -1 ) ) )->store( $id );
		add_filter( 'wp_untrash_post_status', 'wp_untrash_post_set_previous_status', 10, 3 );
		$this->assertInstanceOf( WP_Post::class, wp_untrash_post( $id ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	/**
	 * WordPress has one controller for contents and for autosaves.
	 */
	public function test_an_autosave_while_an_item_is_saved_is_one_of_its_own(): void {
		$other = $this->add();
		$this->log_in_colleague();
		$draft   = News::add( '', array(), array( 'post_status' => 'draft', 'post_author' => get_current_user_id() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$answers = array();
		$send    = static function () use ( &$send, &$answers, $other, $draft ): void {
			remove_action( 'save_post', $send );
			foreach ( array( $other, $draft ) as $id ) {
				$request = new WP_REST_Request( 'POST', "/intrapress/v1/news/$id/autosaves" );
				$request->set_body_params( array( 'content' => 'Autosave', 'audience' => array() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
				$answers[] = rest_do_request( $request );
			}
		};
		$id      = $this->add();
		add_action( 'save_post', $send );
		$this->assertSame( '', $this->save( 'rest', $id, 'publish' ) );
		$this->assert_new( $id, 'publish' );
		$this->assert_old( $other );
		// An item that is out keeps its audience, and the first one is told so.
		$this->assertSame( array( 400, 200 ), array_map( static fn ( WP_REST_Response $answer ): int => $answer->get_status(), $answers ), (string) wp_json_encode( $answers ) );
		$this->assertSame( 'Autosave', get_post( $draft )->post_content );
	}

	/**
	 * Somebody types for a closed audience into a post that everybody reads, and changes its type with the same form.
	 */
	public function test_a_post_that_should_become_news_keeps_its_text(): void {
		wp_set_current_user( Grants::administrator() );
		$id     = self::factory()->post->create( array( 'post_content' => 'Old' ) );
		$switch = static fn ( array $data ): array => 'post' === $data['post_type'] ? array( 'post_type' => Post_Type::NAME ) + $data : $data;
		add_filter( 'wp_insert_post_data', $switch, 20 );
		$this->assertStringStartsWith( 'The type was not changed, and nothing else was either:', $this->save( 'form', $id, 'publish', null, array( 'post_type' => 'post' ) ) );
		$this->assertSame( array( 'post', 'Old' ), array( get_post_type( $id ), get_post( $id )->post_content ) );
		$this->assertSame( 'New', wp_get_post_autosave( $id, get_current_user_id() )->post_content );
	}

	/**
	 * A plugin changes the type on `wp_insert_post_data`, as the box of a type switcher does.
	 */
	public function test_nothing_is_stored_with_another_type(): void {
		$wrong = array();
		foreach ( array( 'form', 'rest' ) as $way ) {
			foreach ( array( 'publish publish', 'publish private', 'draft draft' ) as $change ) {
				list( $was, $status ) = explode( ' ', $change );
				$id                   = $this->add( $was );
				$this->log_in_colleague();
				update_post_meta( $id, '_thumbnail_id', '5' );
				$switch = static fn ( array $data ): array => Post_Type::NAME === $data['post_type'] ? array( 'post_type' => 'post' ) + $data : $data;
				add_filter( 'wp_insert_post_data', $switch );
				$text   = $this->save( $way, $id, $status, null, 'rest' === $way ? array( 'featured_media' => 0 ) : array() );
				remove_filter( 'wp_insert_post_data', $switch );
				if ( "$was, text Old, for Sales" !== $this->state( $id ) || '5' !== get_post_meta( $id, '_thumbnail_id', true ) || Details::of( $id )->is_pinned || '' === $text ) {
					$wrong[] = "$way, $change: " . $this->state( $id ) . ( Details::of( $id )->is_pinned ? ', pinned' : '' ) . ". Told: '$text'";
				}
			}
		}
		$this->assertSame( array(), $wrong );
	}

	/**
	 * A plugin sets the status of what is saved.
	 */
	public function test_a_status_of_another_plugin_does_not_show_the_new_text_to_those_of_before(): void {
		$wrong = array();
		$keep  = static function ( mixed $data ): mixed {
			if ( is_array( $data ) && Post_Type::NAME === $data['post_type'] ) {
				$data['post_status'] = 'publish';
			} elseif ( is_object( $data ) ) {
				$data->post_status = 'publish';
			}
			return $data;
		};
		foreach ( array( 'wp_insert_post_data', 'rest_pre_insert_' . Post_Type::NAME ) as $hook ) {
			foreach ( array( 'form', 'rest' ) as $way ) {
				foreach ( array( 'publish draft', 'publish private', 'private publish', 'draft publish' ) as $change ) {
					list( $was, $status ) = explode( ' ', $change );
					$id                   = $this->add( $was );
					$this->log_in_colleague();
					$old = Grants::person();
					Assignments::add( $old, array( 'department' => $this->departments[0] ) );
					$seen = array();
					$look = static function ( string $after, string $before, WP_Post $post ) use ( &$seen, $id, $old ): void {
						$seen[] = $post->ID === $id && 'New' === $post->post_content && user_can( $old, 'read_post', $id );
					};
					add_action( 'transition_post_status', $look, 10, 3 );
					add_filter( $hook, $keep );
					$this->save( $way, $id, $status );
					remove_filter( $hook, $keep );
					remove_action( 'transition_post_status', $look, 10 );
					if ( in_array( true, $seen, true ) ) {
						$wrong[] = "$hook, $way, $change";
					}
				}
			}
		}
		$this->assertSame( array(), $wrong, 'Somebody of Sales reads the new text for IT.' );
	}

	/**
	 * A plugin saves the item once more on `pre_post_update`, after the rules were taken away.
	 */
	public function test_a_save_right_before_the_text_does_not_store_the_audience(): void {
		$wrong = array();
		foreach ( array( false, true ) as $is_refused ) {
			foreach ( array( 'publish publish', 'publish private' ) as $change ) {
				list( $was, $status ) = explode( ' ', $change );
				$id                   = $this->add( $was );
				$this->log_in_colleague();
				$is_done = false;
				$inner   = static function () use ( &$is_done, $id ): void {
					if ( ! $is_done ) {
						$is_done = true;
						wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'Added' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
					}
				};
				$seen    = array();
				$end     = $this->watch( $id, $seen, 'save_post' );
				$stop    = self::too_long();
				add_action( 'pre_post_update', $inner );
				if ( $is_refused ) {
					add_filter( 'wp_insert_post_data', $stop );
				}
				$text = $this->save( 'form', $id, $status );
				remove_action( 'pre_post_update', $inner );
				remove_filter( 'wp_insert_post_data', $stop );
				$end();
				if ( in_array( 'publish, text Old, for IT', array( ...$seen, $this->state( $id ) ), true ) ) {
					$wrong[] = "$change" . ( $is_refused ? ', the database refuses the text' : '' ) . ': ' . implode( ' > ', $seen ) . ' > in the end ' . $this->state( $id ) . ". Told: '$text'";
				}
				if ( ! $is_refused ) {
					$this->assertSame( '', $text );
					$this->assert_new( $id, $status );
				}
			}
		}
		$this->assertSame( array(), $wrong );
	}

	/**
	 * A plugin saves the item before the form or the request does so.
	 */
	public function test_a_save_before_that_of_the_person_does_not_store_the_audience(): void {
		$wrong = array();
		foreach ( array( 'form', 'rest' ) as $way ) {
			foreach ( array( false, true ) as $is_refused ) {
				$id = $this->add();
				$this->log_in_colleague();
				// The form: WordPress notes who edited it last before it stores the text.
				$note   = static function ( mixed $meta_id, int $post_id, string $key ) use ( $id ): void {
					if ( '_edit_last' === $key && $post_id === $id ) {
						wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'Added' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
					}
				};
				$before = static function ( mixed $post ) use ( $id ): mixed {
					wp_update_post( array( 'ID' => $id, 'post_excerpt' => 'Added' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
					return $post;
				};
				$stop   = self::too_long();
				$seen   = array();
				$end    = $this->watch( $id, $seen, 'save_post' );
				add_action( 'added_post_meta', $note, 10, 3 );
				add_filter( 'rest_pre_insert_' . Post_Type::NAME, $before );
				if ( $is_refused ) {
					add_filter( 'wp_insert_post_data', $stop );
				}
				$text = $this->save( $way, $id, 'publish' );
				remove_action( 'added_post_meta', $note, 10 );
				remove_filter( 'rest_pre_insert_' . Post_Type::NAME, $before );
				remove_filter( 'wp_insert_post_data', $stop );
				$end();
				if ( in_array( 'publish, text Old, for IT', array( ...$seen, $this->state( $id ) ), true ) ) {
					$wrong[] = $way . ( $is_refused ? ', the database refuses the text' : '' ) . ': ' . implode( ' > ', $seen ) . ' > in the end ' . $this->state( $id ) . ". Told: '$text'";
				}
			}
		}
		$this->assertSame( array(), $wrong );
	}

	/**
	 * A plugin adds an item of its own while a new one is prepared.
	 */
	public function test_a_new_item_is_not_mixed_up_with_one_of_another_plugin(): void {
		$this->log_in_colleague();
		$other = 0;
		$inner = static function ( mixed $post ) use ( &$other ): mixed {
			$other = wp_insert_post( array( 'post_type' => Post_Type::NAME, 'post_title' => 'Of the plugin', 'post_content' => 'Internal' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
			return $post;
		};
		add_filter( 'rest_pre_insert_' . Post_Type::NAME, $inner );
		$this->assertSame( '', $this->save( 'rest', 0, 'publish' ) );
		$this->assertSame( 'draft, text Internal, for nobody', $this->state( $other ), 'The draft of the plugin is not published.' );
	}

	/**
	 * Another theme is active, or somebody has deleted the template in the site editor.
	 */
	public function test_an_item_whose_template_is_gone_goes_live_as_a_whole(): void {
		$wrong = array();
		foreach ( array( 'draft publish', 'publish future' ) as $change ) {
			list( $was, $status ) = explode( ' ', $change );
			$id                   = $this->add( $was );
			update_post_meta( $id, '_wp_page_template', 'gone' );
			$this->log_in_colleague();
			$heard = array();
			$look  = static function ( string $after, string $before, WP_Post $post ) use ( &$heard, $id ): void {
				if ( $post->ID === $id ) {
					$heard[] = $after;
				}
			};
			add_action( 'transition_post_status', $look, 10, 3 );
			$text = $this->save( 'rest', $id, $status, 'future' === $status ? $this->day( 3 ) : null );
			remove_action( 'transition_post_status', $look, 10 );
			$is_planned = 'future' !== $status || false !== wp_next_scheduled( 'publish_future_post', array( $id ) );
			if ( '' !== $text || ! in_array( $status, $heard, true ) || ! $is_planned ) {
				$wrong[] = "$change: " . $this->state( $id ) . ', other plugins heard of: ' . implode( ', ', $heard ) . ( $is_planned ? '' : ', Cron does not know it' ) . ". Told: '$text'";
			}
		}
		$this->assertSame( array(), $wrong );
	}

	/**
	 * Another plugin stops the request with `wp_die()` between the rules that go and the new ones. The fiber stands for it: nothing after that hook is carried out but `shutdown`.
	 */
	public function test_an_item_is_not_left_for_nobody_if_the_request_dies(): void {
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		$states = array();
		$fibers = array();
		foreach ( array( 'form pre_post_update', 'rest wp_insert_post_data', 'rest pre_post_update', 'form transition_post_status', 'rest transition_post_status' ) as $case ) {
			list( $way, $hook ) = explode( ' ', $case );
			$id                 = $this->add();
			$this->log_in_colleague();
			$is_dead = false;
			$die     = static function ( mixed $value = null ) use ( &$is_dead ): mixed {
				if ( ! $is_dead ) {
					$is_dead = true;
					\Fiber::suspend();
				}
				return $value;
			};
			add_filter( $hook, $die );
			$hooks = $GLOBALS['wp_current_filter'];
			$fiber = new \Fiber( fn (): string => $this->save( $way, $id, 'publish' ) );
			$fiber->start();
			$fibers[] = $fiber;
			remove_filter( $hook, $die );
			$GLOBALS['wp_current_filter'] = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
			$GLOBALS['wp_rest_server']    = null;
			// Before the lock is released.
			$look = function () use ( &$states, $case, $id ): void {
				$states[ $case ] = $this->state( $id );
			};
			add_action( 'shutdown', $look, 9 );
			do_action( 'shutdown' );
			remove_action( 'shutdown', $look, 9 );
		}
		$this->assertSame(
			array(
				'form pre_post_update'        => 'publish, text Old, for Sales',
				'rest wp_insert_post_data'    => 'publish, text Old, for Sales',
				'rest pre_post_update'        => 'publish, text Old, for Sales',
				'form transition_post_status' => 'draft, text New, for Sales',
				'rest transition_post_status' => 'draft, text New, for Sales',
			),
			$states
		);

		$id = $this->add();
		$this->log_in_colleague();
		$this->assertSame( '', $this->save( 'rest', $id, 'publish' ) );
		$this->assertArrayNotHasKey( 0, $GLOBALS['wp_filter']['shutdown']->callbacks, 'Nothing is left to do after a save.' );
	}

	/**
	 * Nobody has a right for the old audience and the new sender together.
	 */
	public function test_the_old_audience_comes_back_with_the_old_sender(): void {
		$wrong = array();
		$block = static fn ( mixed $term, string $taxonomy ): mixed => Audiences::TAXONOMY === $taxonomy ? new \WP_Error( 'no', 'No new terms.' ) : $term;
		foreach ( array( 'form', 'rest' ) as $way ) {
			$new     = Departments::add( "New $way" );
			$user_id = Grants::person( 'human_resources', Scope::organization() );
			Grants::add( $user_id, 'editor', Scope::department( $new ) );
			wp_set_current_user( $user_id );
			$id = News::add( 'human_resources', array( 'organization' ), array( 'post_content' => 'Old' ) );
			add_filter( 'pre_insert_term', $block, 10, 2 );
			$form = array(
				'sender'          => "department-$new",
				'shown'           => array( 'organization' ),
				'department'      => (string) $new,
				'sub_departments' => '1',
			);
			$text = $this->save(
				$way,
				$id,
				'publish',
				null,
				'form' === $way ? array( 'intrapress_audience' => $form ) : array(
					'sender'   => "department-$new",
					'audience' => array( array( 'type' => 'place', 'department' => $new ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
				)
			);
			remove_filter( 'pre_insert_term', $block, 10 );
			if ( array( 'human_resources' ) !== News::stored( $id )[1] || ! current_user_can( 'edit_post', $id ) || '' === $text ) {
				$wrong[] = "$way: " . $this->state( $id ) . ', in the name of ' . implode( News::stored( $id )[1] ) . ( current_user_can( 'edit_post', $id ) ? '' : ', the author may not edit it any more' ) . ". Told: '$text'";
			}
		}
		$this->assertSame( array(), $wrong );
	}

	/**
	 * The database refuses the new sender of an item that is out.
	 */
	public function test_an_item_that_is_out_does_not_lose_its_sender(): void {
		global $wpdb;
		$wrong = array();
		$break = static fn ( string $query ): string => 1 === preg_match( "/^INSERT[A-Z ]* INTO `$wpdb->term_relationships`/", $query ) ? 'SELECT NOTHING FROM' : $query;
		foreach ( array( 'form', 'rest' ) as $way ) {
			$id = $this->add();
			$this->log_in_colleague();
			$suppress = $wpdb->suppress_errors();
			add_filter( 'query', $break );
			$text = $this->save( $way, $id, 'publish', null, 'form' === $way ? array( 'intrapress_audience' => array( 'sender' => "department-{$this->departments[1]}" ) ) : array( 'sender' => "department-{$this->departments[1]}", 'audience' => null ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $suppress );
			if ( 'draft' !== get_post_status( $id ) && array() === News::stored( $id )[1] ) {
				$wrong[] = "$way: " . $this->state( $id ) . ", in nobody's name. Told: '$text'";
			}
		}
		$this->assertSame( array(), $wrong );
	}

	/**
	 * WordPress saves an item once more itself after the form, `_fix_attachment_links()`.
	 */
	public function test_what_was_typed_is_kept_if_wordpress_saves_the_links_to_files(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'wp_attachment_pages_enabled', 1 );
		$file = self::factory()->attachment->create( array( 'post_title' => 'Plan' ) );
		$link = '<p>Old</p><a href="' . home_url( "/?attachment_id=$file" ) . '" rel="attachment wp-att-' . $file . '">Plan</a>';
		$id   = News::add( "department-{$this->departments[0]}", array( "departments-{$this->departments[0]}" ), array( 'post_content' => $link ) );
		$this->log_in_colleague();
		$text = $this->save( 'form', $id, 'publish', null, array( 'intrapress_audience' => array( 'sender' => 'organization' ) ) );
		$this->assertStringEndsWith( 'What you have written is kept as an autosave.', $text );
		$this->assertSame( 'New', wp_get_post_autosave( $id, get_current_user_id() )->post_content );
	}

	/**
	 * The database takes the text neither the first nor the second time. The old one was saved right after that, and it got the new audience.
	 */
	public function test_the_old_text_does_not_get_the_new_audience_if_wordpress_saves_the_links_to_files(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'wp_attachment_pages_enabled', 1 );
		$file  = self::factory()->attachment->create( array( 'post_title' => 'Plan' ) );
		$link  = '<p>Old</p><a href="' . home_url( "/?attachment_id=$file" ) . '" rel="attachment wp-att-' . $file . '">Plan</a>';
		$id    = News::add( "department-{$this->departments[0]}", array( "departments-{$this->departments[0]}" ), array( 'post_content' => $link ) );
		$fixed = false;
		$note  = static function () use ( &$fixed ): void {
			$fixed = true;
		};
		$break = static fn ( array $data ): array => ( 'New' === $data['post_content'] ? array( 'post_mime_type' => str_repeat( 'x', 200 ) ) : array() ) + $data;
		$this->log_in_colleague();
		add_filter( 'wp_insert_post_data', $break );
		add_action( 'edit_post_' . Post_Type::NAME, $note );
		$text = $this->save( 'form', $id, 'publish' );
		$this->assertTrue( $fixed );
		$this->assertSame( 'Not everything could be stored. Please look at what is here now.', $text );
		$this->assertStringContainsString( '<p>Old</p>', get_post( $id )->post_content );
		$this->assertStringEndsWith( ', for Sales', $this->state( $id ) );
		$this->assertFalse( Details::of( $id )->is_pinned );
	}

	/**
	 * The block editor stores the item with the REST API and sends the boxes of other plugins after it. That form names neither sender nor audience, and the item was taken back and planned again each time.
	 */
	public function test_the_boxes_of_the_block_editor_change_nothing(): void {
		foreach ( array( 'draft', 'future', 'private', 'publish' ) as $was ) {
			$id = $this->add( $was );
			$this->log_in_colleague();
			$heard                   = array();
			$note                    = static function ( string $after, string $before, WP_Post $post ) use ( &$heard, $id ): void {
				if ( $id === $post->ID ) {
					$heard[] = "$before $after";
				}
			};
			$_GET['meta-box-loader'] = '1';
			$_POST                   = array(
				'action'               => 'editpost',
				'post_ID'              => $id,
				'post_type'            => Post_Type::NAME,
				'original_post_status' => $was,
			);
			add_action( 'transition_post_status', $note, 10, 3 );
			edit_post();
			remove_action( 'transition_post_status', $note );
			$this->assertSame( array( array( "$was $was" ), "$was, text Old, for Sales" ), array( $heard, $this->state( $id ) ) );
			unset( $_GET['meta-box-loader'] );
		}
	}

	/**
	 * Without the last rule a colleague of the author may not edit the draft any more. They could when they sent the form.
	 */
	public function test_the_place_is_stored_with_a_draft_for_nobody(): void {
		$id = $this->add();
		$this->log_in_colleague();
		$end = $this->day( 2 );
		$this->assertSame( '', $this->save( 'form', $id, 'draft', null, array( 'intrapress_audience' => array( 'shown' => array( "departments-{$this->departments[0]}" ) ), 'intrapress_news' => array( 'pinned' => '1', 'end' => get_date_from_gmt( $end, 'Y-m-d\TH:i' ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		$this->assertFalse( current_user_can( 'edit_post', $id ) );
		$this->assertSame( array( 'draft, text New, for nobody', true, substr( $end, 0, 16 ) ), array( $this->state( $id ), Details::of( $id )->is_pinned, substr( (string) Details::of( $id )->end, 0, 16 ) ) );
	}

	/**
	 * Another plugin hands the form to WordPress without asking whether whoever sent it may still edit the item.
	 */
	public function test_nothing_of_the_form_is_stored_for_somebody_who_may_not_edit_the_item(): void {
		$id = $this->add( 'draft' );
		wp_set_current_user( self::factory()->user->create() );
		$_POST = wp_slash(
			array(
				'action'                => 'editpost',
				'post_ID'               => $id,
				'intrapress_news'       => array( 'pinned' => '1' ),
				'intrapress_news_nonce' => wp_create_nonce( "intrapress_news_$id" ),
			)
		);
		wp_update_post( array( 'ID' => $id, 'post_content' => 'New' ) + $_POST ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( array( 'draft, text New, for Sales', false ), array( $this->state( $id ), Details::of( $id )->is_pinned ) );
	}

	/**
	 * The form asks for a draft or the Trash, and the item stays out all the same.
	 */
	public function test_what_stays_out_does_not_lose_its_last_rule(): void {
		$nobody = array(
			'publish'             => '',
			'intrapress_audience' => array( 'shown' => array( "departments-{$this->departments[0]}" ) ),
		);
		$hooks  = array(
			'trash' => array( 'map_meta_cap', static fn ( array $caps, string $cap ): array => 'delete_post' === $cap ? array( 'do_not_allow' ) : $caps ),
			'draft' => array( 'wp_insert_post_data', static fn ( array $data ): array => ( Post_Type::NAME === $data['post_type'] ? array( 'post_status' => 'publish' ) : array() ) + $data ),
		);
		foreach ( $hooks as $status => list( $hook, $change ) ) {
			$id = $this->add();
			$this->log_in_colleague();
			add_filter( $hook, $change, 'trash' === $status ? PHP_INT_MAX : 10, 2 );
			$text = $this->save( 'form', $id, $status, null, $nobody );
			remove_filter( $hook, $change, 'trash' === $status ? PHP_INT_MAX : 10 );
			$this->assertStringContainsString( self::DRAFT, $text );
			$this->assertSame( 'draft, text New, for Sales', $this->state( $id ) );
		}
	}

	/**
	 * Others fire the hooks of WordPress as well, and do not always know what belongs to them.
	 */
	public function test_other_code_may_say_less_on_the_hooks(): void {
		$post = self::factory()->post->create_and_get();
		foreach ( array(
			array( 'save_post', $post->ID ),
			array( 'save_post', $post->ID, $post ),
			array( 'save_post', $post->ID, $post, null ),
			array( 'pre_post_update', $post->ID ),
		) as $arguments ) {
			do_action( ...$arguments ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Hooks of WordPress.
		}
		$this->assertSame( 'publish', get_post_status( $post ) );
	}

	public function test_a_title_that_is_kept_is_told_if_wordpress_saves_the_links_to_files(): void {
		$this->set_permalink_structure( '/%postname%/' );
		update_option( 'wp_attachment_pages_enabled', 1 );
		$file = self::factory()->attachment->create( array( 'post_title' => 'Plan' ) );
		$id   = $this->add();
		$this->log_in_colleague();
		$link = '<p>New</p><a href="' . home_url( "/?attachment_id=$file" ) . '" rel="attachment wp-att-' . $file . '">Plan</a>';
		$this->assertSame( 'What is published needs a title. The old one was kept.', $this->save( 'form', $id, 'publish', null, array( 'post_title' => '', 'content' => $link ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
	}

	/**
	 * WordPress would say that both were updated.
	 */
	public function test_the_list_says_that_the_type_was_not_changed(): void {
		$ids = array( $this->add(), $this->add() );
		wp_set_current_user( Grants::administrator() );
		$switch = static fn ( array $data ): array => array( 'post_type' => 'page' ) + $data;
		add_filter( 'wp_insert_post_data', $switch );
		$done   = bulk_edit_posts( array( 'post_type' => Post_Type::NAME, '_status' => '-1', 'post' => $ids ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		remove_filter( 'wp_insert_post_data', $switch );
		$this->assertSame( array( 'publish, text Old, for Sales', Post_Type::NAME ), array( $this->state( $ids[0] ), get_post_type( $ids[0] ) ) );
		$address = (string) apply_filters( 'wp_redirect', 'http://example.org/edit.php?updated=' . count( $done['updated'] ), 302 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		remove_filter( 'wp_redirect', array( Content_List::class, 'add_kept' ) );
		parse_str( (string) wp_parse_url( $address, PHP_URL_QUERY ), $_GET );
		$this->assertSame( array( 'updated' => '0', 'intrapress_type_kept' => '2' ), $_GET ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertContains( 'intrapress_type_kept', wp_removable_query_args() );
		set_current_screen( 'edit-' . Post_Type::NAME );
		ob_start();
		Content_List::show_kept();
		$this->assertSame( '2 were not changed, since their type would have changed: an audience belongs to the type, and without one everybody could read the text.', trim( wp_strip_all_tags( (string) ob_get_clean() ) ) );
	}

	public function test_the_form_says_that_the_end_was_not_stored(): void {
		$block = static fn ( mixed $check, int $post_id, string $key ): mixed => Field::End->key() === $key ? false : $check;
		foreach ( array(
			'draft'   => array( 'Not everything could be stored. Please look at what is here now before you publish it.', 'draft, text New, for IT' ),
			'publish' => array( 'Not everything could be stored. Please look at what is here now.', 'publish, text New, for IT' ),
		) as $was => $expected ) {
			$id = $this->add( $was );
			$this->log_in_colleague();
			add_filter( 'update_post_metadata', $block, 10, 3 );
			$text = $this->save( 'form', $id, 'publish', null, array( 'intrapress_news' => array( 'end' => get_date_from_gmt( $this->day( 2 ), 'Y-m-d\TH:i' ) ) ) );
			remove_filter( 'update_post_metadata', $block, 10 );
			$this->assertSame( $expected, array( $text, $this->state( $id ) ) );
		}
	}

	/**
	 * Somebody has taken the box with sender and audience away from the form. The rest is stored in the same order.
	 */
	public function test_the_rest_of_the_form_is_stored_without_the_box_of_the_audience(): void {
		foreach ( array( 'publish publish', 'publish private', 'draft publish' ) as $change ) {
			list( $was, $status ) = explode( ' ', $change );
			$id                   = $this->add( $was );
			$this->log_in_colleague();
			$this->assertSame( '', $this->save( 'form', $id, $status, null, array( 'intrapress_audience_nonce' => '' ) ) );
			$this->assertSame( array( "$status, text New, for Sales", true ), array( $this->state( $id ), Details::of( $id )->is_pinned ) );
		}
	}

	/**
	 * Somebody may edit it, but not move it to the Trash. Then it stays out.
	 */
	public function test_a_trash_that_is_refused_does_not_let_the_new_text_out(): void {
		$id = $this->add();
		$this->log_in_colleague();
		$forbid = static fn ( array $caps, string $cap ): array => 'delete_post' === $cap ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $forbid, PHP_INT_MAX, 2 );
		$text   = $this->save( 'form', $id, 'trash', null, array( 'publish' => '', 'save' => 'Update', 'intrapress_audience' => array( 'sender' => 'organization' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		$this->assertStringStartsWith( 'Sender and audience were not changed.', $text );
		$this->assertNotSame( 'publish, text New, for Sales', $this->state( $id ) );
	}

	public function test_the_reason_for_a_new_item_is_found_by_its_id(): void {
		$this->log_in_colleague();
		$id = wp_insert_post( array( 'post_type' => Post_Type::NAME, 'post_title' => 'Party', 'post_status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertNotNull( \IntraPress\Audience\Publication::refusal_of( $id ) );
	}

	public function test_an_item_becomes_a_draft_for_nobody_in_one_step(): void {
		$rule = "departments-{$this->departments[0]}";
		foreach ( array(
			'rest' => array( 'audience' => array() ),
			'form' => array( 'intrapress_audience' => array( 'shown' => array( $rule ) ) ),
		) as $way => $fields ) {
			$id = $this->add();
			$this->log_in_colleague();
			$this->assertSame( '', $this->save( $way, $id, 'draft', null, $fields ) );
			$this->assertSame( 'draft, text New, for nobody', $this->state( $id ) );
		}
	}

	/**
	 * WordPress calls two hooks after it has stored the text of a request. The fields are stored on the first one only.
	 */
	public function test_what_another_plugin_changes_after_the_fields_stays(): void {
		$id    = $this->add();
		$unpin = static function ( int $post_id ): void {
			delete_post_meta( $post_id, Field::Pinned->key() );
		};
		$this->log_in_colleague();
		add_action( 'save_post_' . Post_Type::NAME, $unpin );
		$this->assertSame( '', $this->save( 'rest', $id, 'publish' ) );
		$this->assertFalse( Details::of( $id )->is_pinned );
	}

	/**
	 * A plugin that comes after all others changes the text, or has caught an exception right before the text is stored, or both. In the last case nobody can say whose save it is.
	 */
	public function test_a_text_that_is_changed_at_the_last_moment_reaches_nobody_too_early(): void {
		$catch  = self::catching();
		$change = static fn ( array $data ): array => array( 'post_content' => 'Changed' ) + $data;
		$hooks  = $GLOBALS['wp_current_filter'];
		$told   = 'Not everything could be stored. Please look at what is here now before you publish it.';
		foreach ( array(
			array( true, false, 'publish', array( '', 'publish, text Changed, for IT' ) ),
			array( false, true, 'publish', array( 'What is published needs a title. The old one was kept.', 'publish, text New, for IT' ) ),
			array( true, true, 'publish', array( "$told " . self::DRAFT, 'draft, text Changed, for Sales' ) ),
			array( true, true, 'draft', array( $told, 'draft, text Changed, for Sales' ) ),
		) as list( $is_changed, $is_caught, $was, $expected ) ) {
			$id = $this->add( $was );
			$this->log_in_colleague();
			if ( $is_changed ) {
				add_filter( 'wp_insert_post_data', $change, PHP_INT_MAX );
			}
			if ( $is_caught ) {
				add_action( 'pre_post_update', $catch, 1 );
			}
			$text = $this->save( 'form', $id, 'publish', null, $is_changed ? array() : array( 'post_title' => '' ) );
			remove_filter( 'wp_insert_post_data', $change, PHP_INT_MAX );
			remove_action( 'pre_post_update', $catch, 1 );
			$GLOBALS['wp_current_filter'] = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
			$this->assertSame( $expected, array( $text, $this->state( $id ) ) );
		}
	}

	/**
	 * The database refuses the excerpt, and WordPress tries it once more. Another plugin has caught an exception before, so WordPress counts its hooks too high.
	 */
	public function test_the_second_attempt_after_an_exception_is_held_as_well(): void {
		$catch = self::catching();
		$id    = $this->add( 'private' );
		$this->log_in_colleague();
		$hooks = $GLOBALS['wp_current_filter'];
		$seen  = array();
		$end   = $this->watch( $id, $seen );
		add_filter( 'wp_insert_post_data', $catch, 1 );
		$this->save( 'form', $id, 'publish', null, array( 'excerpt' => str_repeat( 'x', 70000 ) ) );
		$GLOBALS['wp_current_filter'] = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
		$end();
		$this->assertNotContains( 'publish, text New, for Sales', $seen, implode( ' > ', $seen ) );
	}

	public function test_a_batch_keeps_its_requests_apart(): void {
		$a = $this->add();
		$b = $this->add( 'draft', new Details( end: $this->day( -1 ) ) );
		$this->log_in_colleague();
		$it      = array( array( 'type' => 'place', 'department' => $this->departments[1] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
		$put     = static fn ( int $id, array $body ): array => array( 'method' => 'PUT', 'path' => "/intrapress/v1/news/$id", 'body' => $body ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One request.
		$request = new WP_REST_Request( 'POST', '/batch/v1' );
		$request->set_body_params(
			array(
				'requests' => array(
					$put( $b, array( 'status' => 'publish' ) ),
					$put( $a, array( 'content' => 'New', 'audience' => $it, 'status' => 'private' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One request.
					$put( $b, array( 'content' => 'New', 'end' => '' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One request.
					$put( $b, array( 'status' => 'publish', 'audience' => $it ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One request.
					$put( $a, array( 'status' => 'publish' ) ),
					$put( $a, array( 'content' => 'Newer', 'sender' => 'organization' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One request.
				),
			)
		);
		$this->assertSame( array( 400, 200, 200, 200, 200, 403 ), array_column( rest_do_request( $request )->get_data()['responses'], 'status' ) );
		$this->assertSame( array( 'publish, text New, for IT', 'publish, text New, for IT' ), array( $this->state( $a ), $this->state( $b ) ) );
	}
}
