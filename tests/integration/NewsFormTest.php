<?php
/**
 * Tests for the forms in which news are written without the block editor.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use Closure;
use IntraPress\Admin\Audience_Box;
use IntraPress\Admin\Content_Form;
use IntraPress\Admin\Content_List;
use IntraPress\Admin\News_Form;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\News\Details;
use IntraPress\News\Field;
use IntraPress\News\Post_Type;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\News;
use IntraPress\Tests\Support\Stopped;
use WP_Post;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification -- The tests fill in what a browser sends.

/**
 * Holds that sender, audience and details of an item are stored before it goes live, and that whoever is refused hears why: in the form of the classic editor, in quick edit, in bulk edit and over XML-RPC.
 *
 * @covers \IntraPress\Admin\Audience_Box
 * @covers \IntraPress\Admin\Content_Form
 * @covers \IntraPress\Admin\Content_List
 * @covers \IntraPress\Admin\News_Form
 * @covers \IntraPress\Admin\Sender_Choices
 * @covers \IntraPress\Audience\Publication
 */
final class NewsFormTest extends WP_UnitTestCase {

	/**
	 * Department of the head, and another one.
	 *
	 * @var int[]
	 */
	private array $departments;

	/**
	 * What was stored about an item each time it got a status in which it is out.
	 *
	 * @var array<int, array{string, string[], string[], Details}>
	 */
	private array $published = array();

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
		Departments::restore_fields();
		Field::register_all();
		$this->departments = array( Departments::add( 'Sales' ), Departments::add( 'IT' ) );
		add_action(
			'transition_post_status',
			function ( string $now, string $before, WP_Post $post ): void {
				if ( $now !== $before && in_array( $now, array( 'publish', 'future', 'private' ), true ) && Post_Type::NAME === $post->post_type ) {
					$this->published[] = array( ...News::stored( $post->ID ), Details::of( $post->ID ) );
				}
			},
			10,
			3
		);
		add_filter( 'use_block_editor_for_post_type', '__return_false' );
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		unset( $GLOBALS['post'], $GLOBALS['wp_meta_boxes'] );
		update_option( 'timezone_string', '' );
		parent::tear_down();
	}

	/**
	 * Logs somebody in.
	 *
	 * @param string     $role  Role, or empty for an intranet administrator.
	 * @param Scope|null $scope Area, or null for that of the department.
	 * @return int ID.
	 */
	private function log_in( string $role = '', ?Scope $scope = null ): int {
		$user_id = '' === $role ? Grants::administrator() : Grants::person( $role, $scope ?? Scope::department( $this->departments[0] ) );
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Creates the empty item with which WordPress opens the form.
	 *
	 * @return int ID.
	 */
	private function open(): int {
		return get_default_post_to_edit( Post_Type::NAME, true )->ID;
	}

	/**
	 * Sends the form of the classic editor and returns what the next page says.
	 *
	 * @param int                  $post_id  ID of the item.
	 * @param array<string, mixed> $post     Fields of WordPress.
	 * @param array<string, mixed> $audience Fields of the box for sender and audience.
	 * @param array<string, mixed> $details  Fields of the box for news.
	 * @return string
	 */
	private function send( int $post_id, array $post = array(), array $audience = array(), ?array $details = null ): string {
		$old   = get_post( $post_id );
		$_POST = wp_slash(
			$post + array(
				'action'                    => 'editpost',
				'post_ID'                   => $post_id,
				'post_type'                 => Post_Type::NAME,
				'post_title'                => $old->post_title,
				'content'                   => $old->post_content,
				'excerpt'                   => $old->post_excerpt,
				'original_post_status'      => $old->post_status,
				'post_status'               => $old->post_status,
				'intrapress_audience'       => $audience,
				'intrapress_audience_nonce' => wp_create_nonce( "intrapress_audience_$post_id" ),
			) + ( null === $details ? array() : array(
				'intrapress_news'       => $details,
				'intrapress_news_nonce' => wp_create_nonce( "intrapress_news_$post_id" ),
			) )
		);
		edit_post();
		$location = apply_filters( 'redirect_post_location', 'http://example.org/?message=6', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$_POST    = array();
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $_GET );
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		set_current_screen( Post_Type::NAME );
		ob_start();
		Content_Form::show_refused();

		return trim( wp_strip_all_tags( str_replace( '</p><p>', ' ', (string) ob_get_clean() ) ) );
	}

	/**
	 * Returns what a box shows.
	 *
	 * @param callable $box     Box.
	 * @param int      $post_id ID of the item.
	 * @return string
	 */
	private function box( callable $box, int $post_id ): string {
		ob_start();
		$box( get_post( $post_id ) );

		return (string) ob_get_clean();
	}

	/**
	 * Returns the sender of the department and the rule for it, as they are stored.
	 *
	 * @param int $index Index of the department.
	 * @return array{string, string}
	 */
	private function keys( int $index = 0 ): array {
		return array( "department-{$this->departments[ $index ]}", "departments-{$this->departments[ $index ]}" );
	}

	/**
	 * Returns the fields with the sender and a rule for the department.
	 *
	 * @param int $index Index of the department.
	 * @return array<string, string>
	 */
	private function fields( int $index = 0 ): array {
		return array(
			'sender'          => $this->keys( $index )[0],
			'department'      => (string) $this->departments[ $index ],
			'sub_departments' => '1',
		);
	}

	public function test_everything_is_stored_before_a_new_item_goes_live(): void {
		$this->log_in( 'head_of_department' );
		list( $sender, $rule ) = $this->keys();
		$end                   = Details::moment( time() + WEEK_IN_SECONDS );
		$details               = array(
			'urgent' => '1',
			'pinned' => '1',
			'end'    => get_date_from_gmt( $end, 'Y-m-d\TH:i' ),
		);
		$later                 = time() + DAY_IN_SECONDS;
		$statuses              = array(
			'publish' => array( 'publish' => 'Publish' ),
			'private' => array(
				'publish'     => 'Publish',
				'visibility'  => 'private',
				'post_status' => 'private',
			),
			'future'  => array(
				'publish'   => 'Schedule',
				'edit_date' => '1',
				'aa'        => wp_date( 'Y', $later ),
				'mm'        => wp_date( 'm', $later ),
				'jj'        => wp_date( 'd', $later ),
				'hh'        => wp_date( 'H', $later ),
				'mn'        => wp_date( 'i', $later ),
				'ss'        => '00',
			),
		);
		foreach ( $statuses as $status => $fields ) {
			$this->published = array();
			$id              = $this->open();
			$this->assertSame( '', $this->send( $id, array( 'post_title' => 'Party' ) + $fields, $this->fields(), $details ), $status );
			$this->assertEquals( array( array( $status, array( $sender ), array( $rule ), new Details( true, true, $end ) ) ), $this->published, $status );
		}

		// From one status into the other as well, together with a new audience.
		$this->log_in();
		foreach ( array( 'private', 'future' ) as $status ) {
			$id              = News::add(
				$sender,
				array( $rule ),
				array( 'post_status' => $status ) + ( 'future' === $status ? array( 'post_date' => wp_date( 'Y-m-d H:i:s', $later ) ) : array() )
			);
			$this->published = array();
			$audience        = array(
				'shown' => array( $rule ),
				'kept'  => array(),
			) + $this->fields( 1 );
			$now             = array(
				'edit_date'   => '1',
				'publish'     => 'Publish',
				'visibility'  => 'public',
				'post_status' => 'publish',
				'aa'          => wp_date( 'Y' ),
				'mm'          => wp_date( 'm' ),
				'jj'          => wp_date( 'd' ),
				'hh'          => '00',
				'mn'          => '00',
				'ss'          => '00',
			);
			$this->assertSame( '', $this->send( $id, $now, $audience, array() ), $status );
			$this->assertEquals( array( array( 'publish', array( $this->keys( 1 )[0] ), array( $this->keys( 1 )[1] ), new Details() ) ), $this->published, "$status to publish" );
		}
	}

	public function test_an_item_that_may_not_go_live_stays_a_draft_and_says_why(): void {
		$user_id = $this->log_in( 'head_of_department' );
		$publish = array(
			'post_title' => 'Party',
			'publish'    => 'Publish',
		);
		$dated   = static fn ( string $end ): array => array( 'end' => $end );
		$cases   = array(
			'It was not published. Add a title before you publish. Lists and links show nothing else.' => array( array( 'post_title' => ' ', 'content' => 'Text' ) + $publish, $this->fields(), array() ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'It was not published. Choose in whose name you write before you publish.' => array( $publish, array( 'sender' => '' ) + $this->fields(), array() ),
			'It was not published. Choose for whom it is meant before you publish. Without an audience nobody sees it.' => array( $publish, array( 'sender' => $this->keys()[0] ), array() ),
			'It was not published. Choose an end for the urgent news item. Until then it stands in front of all others.' => array( $publish, $this->fields(), array( 'urgent' => '1' ) ),
			'It was not published. Choose an end that is later than the moment of publishing. Otherwise nobody finds the news item in a list.' => array( $publish, $this->fields(), $dated( '2020-01-01T10:00' ) ),
			'Sender and audience were not changed. You are not allowed to write in the name of this area. It was not published.' => array( $publish, $this->fields( 1 ), array() ),
			'Sender and audience were not changed. You are not allowed to write to everybody this content is meant for in the name of this area. It was not published.' => array( $publish, array( 'organization' => '1', 'sender' => $this->keys()[0] ), array() ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		);
		foreach ( $cases as $text => list( $post, $audience, $details ) ) {
			$id = $this->open();
			$this->assertSame( $text, $this->send( $id, $post, $audience, $details ) );
			$this->assertSame( 'draft', get_post_status( $id ), $text );
			$this->assertSame( '0000-00-00 00:00:00', get_post( $id )->post_date_gmt, 'It gets its date when it goes live.' );
			$this->assertSame( $post['content'] ?? '', get_post( $id )->post_content );
		}
		$this->assertSame( array(), $this->published );

		// What is missing is worked out again: the notice says nothing of what is there by now.
		$id = $this->open();
		$this->send( $id, $publish, array( 'sender' => $this->keys()[0] ), array() );
		wp_set_current_user( $user_id );
		\IntraPress\Audience\Editor::set( $id, array( \IntraPress\Audience\Rule::from_key( $this->keys()[1] ) ) );
		ob_start();
		Content_Form::show_refused();
		$this->assertStringContainsString( 'It was not published. Please try again.', (string) ob_get_clean() );
	}

	/**
	 * Those who are taken out of the audience read the old text and never the new one.
	 */
	public function test_an_item_that_is_out_loses_readers_before_its_new_text_is_stored(): void {
		$this->log_in();
		list( $sender, $rule ) = $this->keys();
		$other                 = $this->keys( 1 )[1];
		$id                    = News::add( $sender, array( $rule, $other ), array( 'post_content' => 'Old' ) );
		$seen                  = array();
		$look                  = static function ( int $post_id ) use ( &$seen, $id ): void {
			if ( $post_id === $id ) {
				$seen[] = Audiences::keys( $id );
			}
		};
		add_action( 'pre_post_update', $look );
		$this->assertSame(
			'',
			$this->send(
				$id,
				array(
					'content' => 'New',
					'save'    => 'Update',
				),
				array(
					'organization' => '1',
					'shown'        => array( $rule, $other ),
					'kept'         => array( $rule ),
				)
			)
		);
		$this->assertSame( array( array( $rule ) ), $seen );
		$this->assertSame( array( 'publish', array( $sender ), array( $rule, 'organization' ) ), News::stored( $id ) );
		$this->assertSame( 'New', get_post( $id )->post_content );
	}

	public function test_an_item_that_is_out_is_changed_as_a_whole_or_not_at_all(): void {
		$editor                = $this->log_in( 'head_of_department' );
		list( $sender, $rule ) = $this->keys();
		foreach ( array( 'publish', 'private', 'future' ) as $status ) {
			$id   = News::add(
				$sender,
				array( $rule ),
				array(
					'post_author'  => $editor,
					'post_content' => 'Old',
					'post_status'  => $status,
				) + ( 'future' === $status ? array( 'post_date' => wp_date( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ) ) : array() )
			);
			$sent = array(
				'content' => 'It\'s "new"',
				'save'    => 'Update',
			);
			$text = $this->send(
				$id,
				$sent,
				array(
					'organization' => '1',
					'shown'        => array( $rule ),
				),
				array( 'pinned' => '1' )
			);
			$this->assertSame( 'Sender and audience were not changed. You are not allowed to write to everybody this rule reaches. It is published, so nothing else was changed either: the new text would have reached the wrong people. What you have written is kept as an autosave.', $text, $status );
			$this->assertArrayNotHasKey( 'message', $_GET, 'WordPress does not say that it was updated.' );
			$this->assertSame( array( $status, array( $sender ), array( $rule ) ), News::stored( $id ) );
			$this->assertSame( 'Old', get_post( $id )->post_content );
			$this->assertEquals( new Details(), Details::of( $id ) );
			$this->assertSame( 'It\'s "new"', wp_get_post_autosave( $id, $editor )->post_content );

			// The last rule cannot go either. Nothing was written, so there is nothing to keep.
			wp_delete_post_revision( wp_get_post_autosave( $id, $editor ) );
			$this->assertStringStartsWith( 'Sender and audience were not changed. ', $this->send( $id, array( 'save' => 'Update' ), array( 'shown' => array( $rule ) ) ) );
			$this->assertFalse( wp_get_post_autosave( $id, $editor ) );
			$this->assertSame( array( $status, array( $sender ), array( $rule ) ), News::stored( $id ) );
		}
	}

	/**
	 * It is a draft for a moment, and as one it could not go live after its end.
	 */
	public function test_an_item_that_is_over_can_still_be_made_private(): void {
		$this->log_in();
		$end = Details::moment( time() - DAY_IN_SECONDS );
		$id  = News::add();
		( new Details( end: $end ) )->store( $id );
		$private = array(
			'save'        => 'Update',
			'visibility'  => 'private',
			'post_status' => 'private',
		);
		$this->assertSame( '', $this->send( $id, $private, array(), array( 'end' => get_date_from_gmt( $end, 'Y-m-d\TH:i' ) ) ) );
		$this->assertSame( 'private', get_post_status( $id ) );
	}

	/**
	 * Those a private item is meant for do not see it yet.
	 */
	public function test_a_private_item_stays_private_if_its_end_was_not_stored(): void {
		$this->log_in();
		$id = News::add( $this->keys()[0], array( $this->keys()[1] ), array( 'post_status' => 'private' ) );
		add_filter( 'add_post_metadata', '__return_false' );
		$this->published = array();
		$text            = $this->send( $id, array( 'post_status' => 'publish', 'visibility' => 'public', 'post_title' => 'New title' ), array(), array( 'end' => '2040-01-01T10:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Three fields.
		$this->assertSame( 'Not everything could be stored. Please look at what is here now. It was not published.', $text );
		$this->assertSame( array( 'private', 'New title' ), array( get_post_status( $id ), get_post( $id )->post_title ) );
		// Of a draft one sentence says both.
		remove_filter( 'add_post_metadata', '__return_false' );
		$id = News::add( $this->keys()[0], array( $this->keys()[1] ), array( 'post_status' => 'draft' ) );
		add_filter( 'add_post_metadata', '__return_false' );
		$text = $this->send( $id, array( 'post_status' => 'publish', 'visibility' => 'public' ), array(), array( 'end' => '2040-01-01T10:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two fields.
		$this->assertSame( 'Not everything could be stored. Please look at what is here now before you publish it.', $text );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_nobody_is_kept_from_withdrawing_an_item(): void {
		$this->log_in( 'head_of_department' );
		list( $sender, $rule ) = $this->keys();
		$id                    = News::add( $sender, array( $rule ), array( 'post_author' => get_current_user_id() ) );
		$text                  = $this->send(
			$id,
			array(
				'post_status' => 'draft',
				'content'     => 'New',
				'save'        => 'Update',
			),
			array( 'organization' => '1' )
		);
		$this->assertSame( 'Sender and audience were not changed. You are not allowed to write to everybody this rule reaches.', $text );
		$this->assertSame( array( 'draft', array( $sender ), array( $rule ) ), News::stored( $id ) );
		$this->assertSame( 'New', get_post( $id )->post_content );
	}

	public function test_a_title_is_not_taken_away_from_what_is_out(): void {
		$this->log_in();
		$id = News::add( post: array( 'post_title' => 'Party' ) );
		$this->assertSame( 'What is published needs a title. The old one was kept.', $this->send( $id, array( 'post_title' => '', 'save' => 'Update' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( 'Party', get_post( $id )->post_title );
	}

	public function test_another_plugin_that_saves_once_more_changes_nothing_of_the_order(): void {
		$this->log_in( 'head_of_department' );
		foreach ( array( 'save_post', 'wp_insert_post', 'wp_after_insert_post' ) as $hook ) {
			// Whoever saves it can also leave out the last hook.
			foreach ( array( true, false ) as $has_last_hook ) {
				$this->published = array();
				$id              = $this->open();
				$twice           = static function ( int $post_id ) use ( &$twice, $hook, $has_last_hook ): void {
					remove_action( $hook, $twice, 1 );
					wp_update_post( array( 'ID' => $post_id, 'post_excerpt' => 'Added' ), false, $has_last_hook ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
				};
				add_action( $hook, $twice, 1 );
				$this->assertSame( '', $this->send( $id, array( 'post_title' => 'Party', 'publish' => 'Publish' ), $this->fields(), array( 'pinned' => '1' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
				$this->assertEquals( array( array( 'publish', array( $this->keys()[0] ), array( $this->keys()[1] ), new Details( false, true ) ) ), $this->published, $hook );
			}
		}
	}

	public function test_the_box_offers_the_senders_somebody_may_write_for(): void {
		$munich             = Locations::add( post: array( 'post_title' => 'Munich' ) );
		$berlin             = Locations::add( post: array( 'post_title' => 'Berlin' ) );
		$options            = static function ( string $html, string $name ): array {
			if ( 1 !== preg_match( '/<select name="intrapress_audience\[' . $name . '\]".*?<\/select>/s', $html, $found ) ) {
				return array();
			}
			preg_match_all( '/<option value="([^"]*)"( selected=\'selected\')?/', $found[0], $all, PREG_SET_ORDER );

			return array_map( static fn ( array $option ): string => $option[1] . ( isset( $option[2] ) ? '*' : '' ), $all );
		};
		list( $sales, $it ) = $this->departments;

		$this->log_in();
		$html = $this->box( array( Audience_Box::class, 'show' ), $this->open() );
		$this->assertSame( array( '*', 'organization', 'human_resources', "department-$it", "department-$sales", "location-$berlin", "location-$munich" ), $options( $html, 'sender' ), 'Who may write in every name chooses one.' );
		$this->assertSame( array( '*', "$berlin", "$munich" ), $options( $html, 'sender_place' ) );
		$only = 'It counts for a department only.';
		$this->assertStringContainsString( $only, $html, 'The list stays there for a location or the whole organization.' );

		$this->log_in( 'head_of_department' );
		$html = $this->box( array( Audience_Box::class, 'show' ), $this->open() );
		$this->assertSame( array( '', "department-$sales*" ), $options( $html, 'sender' ), 'The only one is chosen already.' );
		$draft = News::add( '', array(), array( 'post_status' => 'draft' ) );
		$this->assertSame( array( '*', "department-$sales" ), $options( $this->box( array( Audience_Box::class, 'show' ), $draft ), 'sender' ), 'A draft without a sender shows that it has none.' );

		$this->log_in( 'head_of_department', Scope::of_place( $sales, $munich ) );
		$html = $this->box( array( Audience_Box::class, 'show' ), $this->open() );
		$this->assertSame( array( '', "department-$sales*" ), $options( $html, 'sender' ) );
		$this->assertSame( array( '', "$munich*" ), $options( $html, 'sender_place' ) );
		$this->assertStringNotContainsString( $only, $html, 'There is nothing but departments.' );

		$whole = $this->box( array( Audience_Box::class, 'show' ), News::add( "department-$sales", array( "departments-$sales" ), array( 'post_status' => 'draft' ) ) );
		$this->assertSame( array( '', "department-$sales*" ), $options( $whole, 'sender' ), 'The department is there once, also if somebody else has chosen it at all locations.' );
		$this->assertStringContainsString( '<option value="" selected=\'selected\'>All locations</option>', $whole );
		$this->assertStringNotContainsString( 'All locations', $html );

		// Somebody else has chosen it. It is there and stays, but nothing else that is not theirs.
		$foreign = News::add( "department-$it", array( "departments-$sales" ), array( 'post_status' => 'draft' ) );
		$this->assertSame( array( '', "department-$it*", "department-$sales" ), $options( $this->box( array( Audience_Box::class, 'show' ), $foreign ), 'sender' ) );

		$this->log_in( 'human_resources', Scope::organization() );
		$this->assertSame( array( '', 'human_resources*' ), $options( $this->box( array( Audience_Box::class, 'show' ), $this->open() ), 'sender' ) );
	}

	public function test_the_two_lists_make_one_sender(): void {
		$this->log_in();
		$munich = Locations::add( post: array( 'post_title' => 'Munich' ) );
		$sales  = $this->departments[0];
		$cases  = array(
			array( 'organization', (string) $munich, 'organization' ),
			array( "department-$sales", '', "department-$sales" ),
			array( "department-$sales", (string) $munich, "department-$sales-location-$munich" ),
			array( "department-$sales-location-$munich", '', "department-$sales-location-$munich" ),
			array( "location-$munich", (string) $munich, "location-$munich" ),
		);
		foreach ( $cases as list( $area, $place, $key ) ) {
			$id = News::add( '', array(), array( 'post_status' => 'draft' ) );
			$this->assertSame( '', $this->send( $id, array(), array( 'sender' => $area, 'sender_place' => $place ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertSame( array( $key ), News::stored( $id )[1] );
			$this->send( $id, array(), array( 'sender' => '' ) );
			$this->assertSame( array( $key ), News::stored( $id )[1], 'An empty list takes nothing away.' );
		}
	}

	public function test_the_end_is_in_the_time_zone_of_the_site(): void {
		$this->log_in();
		update_option( 'timezone_string', 'Europe/Berlin' );
		$id = News::add( '', array(), array( 'post_status' => 'draft' ) );
		foreach ( array( '2030-01-15T10:30' => '2030-01-15 09:30:00', '2030-07-15T10:30' => '2030-07-15 08:30:00', '2030-07-15T10:30:59' => '2030-07-15 08:30:00' ) as $sent => $stored ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Pairs.
			$this->send( $id, array(), array(), array( 'end' => $sent ) );
			$this->assertSame( $stored, Details::of( $id )->end );
			$html = $this->box( array( News_Form::class, 'show' ), $id );
			$this->assertStringContainsString( 'value="' . substr( $sent, 0, 16 ) . '"', $html );
			$this->assertStringContainsString( 'Time zone: Europe/Berlin.', $html );
		}
		foreach ( array( '2030-02-30T10:00', '2030-01-15', 'tomorrow', array( '2030-01-15T10:30' ) ) as $wrong ) {
			$before = is_array( $wrong ) ? null : '2030-07-15 08:30:00';
			$this->send( $id, array(), array(), array( 'end' => $wrong ) );
			$this->assertSame( $before, Details::of( $id )->end );
		}
		$this->send( $id, array(), array(), array( 'urgent' => '1' ) );
		$this->assertStringContainsString( 'Without an end it does not count as urgent.', $this->box( array( News_Form::class, 'show' ), $id ) );
		$this->send( $id );
		$this->assertTrue( Details::of( $id )->is_urgent, 'Another form leaves the details alone.' );
	}

	public function test_the_block_editor_gets_the_panel_for_news_only(): void {
		$load = static function ( string $screen ): bool {
			$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh list.
			set_current_screen( $screen );
			News_Form::enqueue();
			return wp_script_is( News_Form::SCRIPT );
		};
		update_option( 'timezone_string', 'Europe/Berlin' );

		$this->assertSame( array( false, false, true ), array( $load( 'post' ), $load( 'edit-' . Post_Type::NAME ), $load( Post_Type::NAME ) ) );
		$script = wp_scripts()->registered[ News_Form::SCRIPT ];
		$this->assertStringContainsString( 'Europe/Berlin', implode( '', array_filter( (array) $script->extra['before'] ) ) );
		$this->assertStringContainsString( '"type":"' . Post_Type::NAME . '"', implode( '', array_filter( (array) $script->extra['before'] ) ), 'With another type the script shows nothing.' );
		$this->assertFileExists( str_replace( plugins_url( '', \IntraPress\PLUGIN_FILE ), \IntraPress\PLUGIN_DIR, $script->src ) );
		foreach ( $script->deps as $handle ) {
			$this->assertTrue( wp_script_is( $handle, 'registered' ), $handle );
		}
	}

	/**
	 * Returns the fields of the box for sender and audience as a browser sends them if nobody touches them.
	 *
	 * @param int $post_id ID of the item.
	 * @return array<string, mixed>
	 */
	private function untouched( int $post_id ): array {
		$html = $this->box( array( Audience_Box::class, 'show' ), $post_id );
		$page = new \DOMDocument();
		$page->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR );
		$pairs = array();
		foreach ( ( new \DOMXPath( $page ) )->query( '//input[@type="hidden" or @checked] | //select//option[@selected] | //select[not(.//option[@selected])]//option[1]' ) as $field ) {
			$list = $field;
			while ( ! $list->hasAttribute( 'name' ) ) {
				$list = $list->parentNode; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- A name of PHP.
			}
			$pairs[] = rawurlencode( $list->getAttribute( 'name' ) ) . '=' . rawurlencode( $field->getAttribute( 'value' ) );
		}
		parse_str( implode( '&', $pairs ), $fields );

		return $fields['intrapress_audience'];
	}

	public function test_an_old_form_takes_nothing_back_that_a_colleague_has_changed(): void {
		$this->log_in();
		list( $sender, $rule ) = $this->keys();
		list( $other )         = $this->keys( 1 );
		$id                    = News::add( $sender, array( $rule ) );
		$old                   = $this->untouched( $id );
		$this->assertSame( array( $sender, array( $rule ), array( $rule ) ), array( $old['sender'], $old['shown'], $old['kept'] ) );

		Editor::address( $id, Senders::from_key( $other ), array( Rule::organization() ) );
		$this->assertSame( '', $this->send( $id, array( 'post_title' => 'Another title' ), $old ) );
		$this->assertSame( array( 'publish', array( $other ), array( 'organization' ) ), News::stored( $id ) );
		$this->assertSame( 'Another title', get_post( $id )->post_title );
		// Whoever chooses another one means it.
		$this->assertSame( '', $this->send( $id, array(), array( 'sender' => 'organization' ) + $old ) );
		$this->assertSame( array( 'publish', array( 'organization' ), array( 'organization' ) ), News::stored( $id ) );
		// A form without the field, such as one that was open while the plugin was updated, says only what is chosen in it.
		$this->send( $id, array(), array_diff_key( $old, array( 'sender_shown' => true ) ) );
		$this->assertSame( array( $sender ), News::stored( $id )[1] );
	}

	/**
	 * For a preview WordPress stores the form of one's own draft, and the form stays open. What is chosen after that still counts, also if it is what the form was opened with.
	 */
	public function test_an_area_chosen_for_a_preview_waits_until_somebody_saves(): void {
		$user_id        = $this->log_in();
		list( $sender ) = $this->keys();
		list( $other )  = $this->keys( 1 );
		$id             = News::add( $sender, array(), array( 'post_status' => 'draft', 'post_author' => $user_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$old            = $this->untouched( $id );
		$this->send( $id, array( 'wp-preview' => 'dopreview', 'post_title' => 'Preview' ), array( 'sender' => $other ) + $old ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		$this->assertSame( array( 'Preview', array( $sender ) ), array( get_post( $id )->post_title, News::stored( $id )[1] ) );
		foreach ( array( $sender, $other ) as $chosen ) {
			$this->send( $id, array( 'post_title' => $chosen ), array( 'sender' => $chosen ) + $old );
			$this->assertSame( array( $chosen, array( $chosen ) ), array( get_post( $id )->post_title, News::stored( $id )[1] ) );
		}
	}

	/**
	 * A mark in the form that stayed open would not say any more that something is to go again.
	 */
	public function test_an_audience_chosen_for_a_preview_waits_until_somebody_saves(): void {
		$user_id               = $this->log_in();
		list( $sender, $rule ) = $this->keys();
		$other                 = $this->fields( 1 );
		$id                    = News::add( $sender, array( $rule ), array( 'post_status' => 'draft', 'post_author' => $user_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$old                   = $this->untouched( $id );
		$preview               = array(
			'one more'     => array( 'sender' => $sender ) + $other + $old,
			'none of them' => array_diff_key( $old, array( 'kept' => true ) ),
			'both'         => $other + array_diff_key( $old, array( 'kept' => true ) ),
		);
		foreach ( $preview as $name => $fields ) {
			$this->assertSame( '', $this->send( $id, array( 'wp-preview' => 'dopreview', 'post_title' => $name ), $fields ), $name ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
			$this->assertSame( array( $name, array( 'draft', array( $sender ), array( $rule ) ) ), array( get_post( $id )->post_title, News::stored( $id ) ) );
			$this->assertSame( '', $this->send( $id, array(), $old ), $name );
			$this->assertSame( array( 'draft', array( $sender ), array( $rule ) ), News::stored( $id ), "$name, taken back" );
		}
		$this->assertSame( '', $this->send( $id, array(), $preview['one more'] ) );
		$this->assertEqualsCanonicalizing( array( $rule, $this->keys( 1 )[1] ), News::stored( $id )[2] );
	}

	/**
	 * The box of a new item shows the only area somebody has. That says no more than any other area shown there.
	 */
	public function test_an_area_that_was_only_suggested_takes_nothing_back(): void {
		$this->log_in( 'head_of_department' );
		list( $sender, $rule ) = $this->keys();
		$below                 = 'department-' . Departments::add( 'Below', $this->departments[0] );
		foreach ( array( 'colleague', 'preview' ) as $between ) {
			$id  = $this->open();
			$old = $this->untouched( $id );
			$this->assertSame( $sender, $old['sender'] );
			if ( 'preview' === $between ) {
				$this->send( $id, array( 'post_status' => 'draft', 'wp-preview' => 'dopreview' ), array( 'sender' => $below ) + $old ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
			} else {
				wp_update_post( array( 'ID' => $id, 'post_status' => 'draft', 'post_title' => 'By itself' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
				Editor::address( $id, Senders::from_key( $below ), array( Rule::from_key( $rule ) ) );
			}
			$this->assertSame( '', $this->send( $id, array( 'post_status' => 'draft' ), $old ) );
			$this->assertSame( array( 'draft', array( 'preview' === $between ? $sender : $below ), 'preview' === $between ? array() : array( $rule ) ), News::stored( $id ), $between );
		}
	}

	public function test_the_area_that_is_chosen_already_is_stored_with_a_new_item(): void {
		$this->log_in( 'head_of_department' );
		$id = $this->open();
		$this->assertSame( '', $this->send( $id, array( 'post_status' => 'draft' ), $this->untouched( $id ) ) );
		$this->assertSame( array( 'draft', array( $this->keys()[0] ), array() ), News::stored( $id ) );
	}

	/**
	 * WordPress would offer the accounts that may write posts, and those who write news need not be among them.
	 */
	public function test_nobody_is_offered_another_author(): void {
		require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
		$this->log_in();
		$GLOBALS['wp_meta_boxes'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
		set_current_screen( Post_Type::NAME );
		register_and_do_post_meta_boxes( get_post( $this->open() ) );
		$this->assertArrayNotHasKey( 'authordiv', $GLOBALS['wp_meta_boxes'][ Post_Type::NAME ]['normal']['core'] );
	}

	/**
	 * The text was stored while the old audience still read it, or the new status was refused since no audience was left for a moment.
	 */
	public function test_a_new_text_waits_for_the_new_status(): void {
		$this->log_in();
		list( $sender, $rule ) = $this->keys();
		$later                 = time() + YEAR_IN_SECONDS;
		$statuses              = array(
			'private' => array(
				'visibility'  => 'private',
				'post_status' => 'private',
			),
			'future'  => array(
				'edit_date' => '1',
				'aa'        => wp_date( 'Y', $later ),
				'mm'        => wp_date( 'm', $later ),
				'jj'        => wp_date( 'd', $later ),
				'hh'        => wp_date( 'H', $later ),
				'mn'        => wp_date( 'i', $later ),
				'ss'        => '00',
			),
		);
		foreach ( $statuses as $status => $fields ) {
			$id       = News::add( $sender, array( $rule ), array( 'post_content' => 'Old' ) );
			$seen     = array();
			$look     = static function ( int $post_id, WP_Post $post ) use ( &$seen, $id ): void {
				if ( $post_id === $id ) {
					$seen[] = array( $post->post_status, $post->post_content );
				}
			};
			$audience = array(
				'shown' => array( $rule ),
				'kept'  => array(),
			) + $this->fields( 1 );
			add_action( 'wp_after_insert_post', $look, 10, 2 );
			$this->assertSame( '', $this->send( $id, array( 'content' => 'New', 'publish' => 'Update' ) + $fields, $audience ), $status ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			remove_action( 'wp_after_insert_post', $look );
			$this->assertSame( array( array( 'draft', 'New' ), array( $status, 'New' ) ), $seen );
			$this->assertSame( array( $status, array( $this->keys( 1 )[0] ), array( $this->keys( 1 )[1] ) ), News::stored( $id ) );
		}

		// It is scheduled now. With an end before its date it would go live into no list.
		$text = 'It was not published. Choose an end that is later than the moment of publishing. Otherwise nobody finds the news item in a list. It is a draft now. Nobody it is meant for sees it until you publish it again.';
		$this->assertSame( $text, $this->send( $id, $fields + array( 'publish' => 'Update' ), array(), array( 'end' => wp_date( 'Y-m-d\TH:i', time() + DAY_IN_SECONDS ) ) ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
	}

	public function test_a_refused_status_and_type_are_told_also_if_the_item_is_out(): void {
		$this->log_in();
		$change = static fn ( string $key, string $value ): Closure => static fn ( array $data ): array => array( $key => $value ) + $data;
		foreach ( array(
			'The status and the date were not changed.' => $change( 'post_status', 'trash' ),
			'The type was not changed, and nothing else was either: an audience belongs to the type, and without one everybody could read the text. What you have written is kept as an autosave.' => $change( 'post_type', 'post' ),
		) as $text => $filter ) {
			$id = News::add();
			add_filter( 'wp_insert_post_data', $filter, 1000 );
			$forbid = static fn ( array $caps, string $cap ): array => 'delete_post' === $cap ? array( 'do_not_allow' ) : $caps;
			add_filter( 'map_meta_cap', $forbid, PHP_INT_MAX, 2 );
			$this->assertSame( $text, $this->send( $id, array( 'save' => 'Update' ) ) );
			remove_filter( 'map_meta_cap', $forbid, PHP_INT_MAX );
			remove_filter( 'wp_insert_post_data', $filter, 1000 );
			$this->assertSame( array( 'publish', Post_Type::NAME ), array( get_post_status( $id ), get_post_type( $id ) ) );
		}
	}

	public function test_quick_edit_stops_with_the_reason(): void {
		$this->log_in( 'head_of_department' );
		$draft = News::add( $this->keys()[0], array(), array( 'post_author' => get_current_user_id(), 'post_status' => 'draft', 'post_title' => 'Old' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( 'Choose for whom it is meant before you publish. Without an audience nobody sees it.', $this->quick_edit( $draft, 'publish', 'New' ) );
		$this->assertSame( array( 'draft', 'Old' ), array( get_post_status( $draft ), get_post( $draft )->post_title ), 'Nothing is stored.' );

		$id = News::add( $this->keys()[0], array( $this->keys()[1] ), array( 'post_author' => get_current_user_id(), 'post_title' => 'Old' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( 'What is published needs a title.', $this->quick_edit( $id, 'publish', ' ' ) );
		$this->quick_edit( $id, 'publish', 'New' );
		$this->assertSame( array( 'publish', 'New' ), array( get_post_status( $id ), get_post( $id )->post_title ) );
		$switch = static fn ( array $data ): array => array( 'post_type' => 'page' ) + $data;
		add_filter( 'wp_insert_post_data', $switch );
		$this->assertSame( 'The type was not changed, and nothing else was either: an audience belongs to the type, and without one everybody could read the text.', $this->quick_edit( $id, 'publish', 'Newer' ) );
		remove_filter( 'wp_insert_post_data', $switch );
		$this->assertSame( array( Post_Type::NAME, 'New' ), array( get_post_type( $id ), get_post( $id )->post_title ) );

		// Of another item, since an answer stays until the end of the request.
		$id = News::add( $this->keys()[0], array( $this->keys()[1] ), array( 'post_author' => get_current_user_id() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->quick_edit( $id, 'draft', 'New' );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->quick_edit( $id, 'publish', 'New' );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	/**
	 * Sends quick edit and returns the text of the answer.
	 *
	 * @param int    $post_id ID of the item.
	 * @param string $status  Status.
	 * @param string $title   Title.
	 * @return string
	 */
	private function quick_edit( int $post_id, string $status, string $title ): string {
		$_POST    = wp_slash(
			array(
				'action'       => 'inline-save',
				'_inline_edit' => wp_create_nonce( 'inlineeditnonce' ),
				'post_ID'      => $post_id,
				'post_type'    => Post_Type::NAME,
				'post_title'   => $title,
				'_status'      => $status,
				'screen'       => 'edit-' . Post_Type::NAME,
				'post_view'    => 'list',
			)
		);
		$_REQUEST = $_POST;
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
			// The request would be over. WordPress still counts the hooks in which it was stopped.
			$GLOBALS['wp_current_filter'] = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- See above.
		} finally {
			ob_end_clean();
			remove_filter( 'wp_doing_ajax', '__return_true' );
			remove_filter( 'wp_die_ajax_handler', $stop, PHP_INT_MAX );
			$_POST    = array();
			$_REQUEST = array();
		}

		return $text;
	}

	public function test_bulk_edit_says_how_many_kept_their_status(): void {
		$this->log_in( 'head_of_department' );
		$own    = array( 'post_author' => get_current_user_id(), 'post_status' => 'draft' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$ready  = News::add( $this->keys()[0], array( $this->keys()[1] ), $own );
		$others = array( News::add( $this->keys()[0], array(), $own ), News::add( '', array( $this->keys()[1] ), $own ) );
		$sent   = array(
			'post_type' => Post_Type::NAME,
			'_status'   => 'publish',
			'post'      => array( $ready, ...$others ),
		);
		$this->assertCount( 3, bulk_edit_posts( $sent )['updated'] );
		$this->assertSame( array( 'publish', 'draft', 'draft' ), array_map( 'get_post_status', array( $ready, ...$others ) ) );
		$location = apply_filters( 'wp_redirect', 'http://example.org/edit.php?updated=3&skipped=0', 302 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		remove_filter( 'wp_redirect', array( Content_List::class, 'add_kept' ) );
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $_GET );
		$this->assertSame( array( 'updated' => '1', 'skipped' => '0', 'intrapress_status_kept' => '2' ), $_GET ); // phpcs:ignore -- Set above, and only read.
		$this->assertContains( 'intrapress_status_kept', wp_removable_query_args() );

		$notice = static function ( string $screen ): string {
			set_current_screen( $screen );
			ob_start();
			Content_List::show_kept();

			return trim( wp_strip_all_tags( (string) ob_get_clean() ) );
		};
		$this->assertSame( '2 kept their status. Open them to see what is missing before they can be published.', $notice( 'edit-' . Post_Type::NAME ) );
		$this->assertSame( '', $notice( 'edit-post' ) );

		bulk_edit_posts( array( 'post' => array( $ready ) ) + $sent );
		$this->assertFalse( has_filter( 'wp_redirect', array( Content_List::class, 'add_kept' ) ) );
	}

	public function test_messages_speak_of_news(): void {
		$this->log_in();
		$id              = News::add();
		$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		$messages        = apply_filters( 'post_updated_messages', array( 'post' => array() ) )[ Post_Type::NAME ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertStringStartsWith( 'News item published. <a href="', $messages[6] );
		$this->assertStringContainsString( esc_url( get_permalink( $id ) ), $messages[6] );
		$counts = array(
			'updated'   => 1,
			'locked'    => 2,
			'deleted'   => 1,
			'trashed'   => 2,
			'untrashed' => 1,
		);
		$bulk   = apply_filters( 'bulk_post_updated_messages', array( 'post' => array() ), $counts )[ Post_Type::NAME ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertSame( array_keys( $counts ), array_keys( $bulk ) );
		$this->assertSame( array( '%s news item updated.', '%s news items moved to the Trash.' ), array( $bulk['updated'], $bulk['trashed'] ) );
	}

	/**
	 * XML-RPC knows neither sender nor audience, so it can write a draft and change what is out, but let out only what has both.
	 */
	public function test_xmlrpc_lets_nothing_out_that_has_no_sender_and_audience(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		add_filter( 'xmlrpc_enabled', '__return_true' );
		$user_id = $this->log_in( 'head_of_department' );
		wp_set_password( 'password', $user_id );
		$name   = get_userdata( $user_id )->user_login;
		$server = new \wp_xmlrpc_server();
		$id     = $server->wp_newPost( array( 1, $name, 'password', array( 'post_type' => Post_Type::NAME, 'post_status' => 'publish', 'post_title' => 'Party' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertIsNumeric( $id );
		$this->assertSame( 'draft', get_post_status( (int) $id ) );
		$this->assertTrue( $server->wp_editPost( array( 1, $name, 'password', (int) $id, array( 'post_status' => 'publish', 'post_title' => 'New' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 'draft', 'New' ), array( get_post_status( (int) $id ), get_post( (int) $id )->post_title ) );
		$this->assertSame( array(), $this->published );

		$ready = News::add( $this->keys()[0], array( $this->keys()[1] ), array( 'post_author' => $user_id, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertTrue( $server->wp_editPost( array( 1, $name, 'password', $ready, array( 'post_status' => 'publish' ) ) ) );
		$this->assertSame( 'publish', get_post_status( $ready ) );
	}
}
