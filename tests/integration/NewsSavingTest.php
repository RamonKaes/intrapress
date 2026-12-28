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
					$this->assertSame( 'rest' === $way, '' !== $text, "$hook, $way" );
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
	 * WordPress counts too many hooks after somebody has caught an exception from one.
	 */
	public function test_an_exception_that_another_plugin_catches_changes_nothing(): void {
		$throw = static function (): void {
			throw new RuntimeException( 'Caught.' );
		};
		add_action( 'plugin_inner', $throw );
		$catch = static function ( mixed $value = null ): mixed {
			try {
				do_action( 'plugin_inner' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Of another plugin.
			} catch ( RuntimeException ) {
				return $value;
			}

			return $value;
		};
		$hooks = $GLOBALS['wp_current_filter'];
		foreach ( array( 'wp_insert_post_parent', 'wp_insert_post_data', 'transition_post_status', 'save_post' ) as $hook ) {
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
		$this->assertSame( array( 200, 200 ), array_map( static fn ( WP_REST_Response $answer ): int => $answer->get_status(), $answers ), (string) wp_json_encode( $answers ) );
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
}
