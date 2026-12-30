<?php
/**
 * Tests for saving what stands above a content.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Options;
use IntraPress\Tests\Support\Meanwhile;
use IntraPress\Tests\Support\Notice_Tree;
use IntraPress\Tests\Support\Notices;
use IntraPress\Visibility\Single;
use IntraPress\Visibility\Tree;
use IntraPress\Visibility\Tree_Changes;
use WP_Error;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_UnitTestCase;
use wp_xmlrpc_server;

/**
 * Holds that nobody moves a content by accident, that somebody can move one on purpose, and that none stands below itself afterwards.
 *
 * `ParallelTest` moves two contents in the same moment, and `LeakTest` compares the answers for a hidden parent with those for none.
 *
 * @covers \IntraPress\Visibility\Tree_Changes
 */
final class TreeChangesTest extends WP_UnitTestCase {

	use Notice_Tree;

	/**
	 * An ID that nothing has.
	 */
	private const NOTHING = 999999999;

	public function set_up(): void {
		parent::set_up();
		Notices::register( true, true );
		$this->plant();
		$this->log_in( $this->reader );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test does not know the type.
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		wp_suspend_cache_invalidation( false );
		foreach ( $this->ids as $id ) {
			Tree_Changes::unlock( $id );
		}
		Notices::unregister();
		parent::tear_down();
	}

	/**
	 * Logs somebody in who may edit everything they see.
	 *
	 * @param int $user_id ID of the person.
	 */
	private function log_in( int $user_id ): void {
		wp_set_current_user( $user_id );
		wp_get_current_user()->set_role( 'editor' );
	}

	/**
	 * Returns what the database has above a content.
	 *
	 * @param string $name Name of the content.
	 * @return string Name of the one above, or empty for none.
	 */
	private function above( string $name ): string {
		global $wpdb;
		$above = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT post_parent FROM %i WHERE ID = %d', $wpdb->posts, $this->ids[ $name ] ) );
		$this->assertSame( $above, get_post( $this->ids[ $name ] )->post_parent, 'The cache has the same.' );

		$found = array_search( $above, $this->ids, true );

		return 0 === $above ? '' : (string) ( false === $found ? $above : $found );
	}

	/**
	 * Saves a content with another one above it, as a program does.
	 *
	 * @param string     $name  Name of the content.
	 * @param string|int $above Name of the other one, or an ID.
	 * @return string What the database has above it then.
	 */
	private function save( string $name, string|int $above ): string {
		$this->assertSame( $this->ids[ $name ], wp_update_post( array( 'ID' => $this->ids[ $name ], 'post_parent' => is_int( $above ) ? $above : $this->ids[ $above ] ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.

		return $this->above( $name );
	}

	/**
	 * Saves a content with the REST API.
	 *
	 * @param string               $name   Name of the content.
	 * @param array<string, mixed> $values Values.
	 * @return array{int|string, string} ID of the parent in the answer or code of the error, and what the database has above it then.
	 */
	private function request( string $name, array $values ): array {
		$request = new WP_REST_Request( 'POST', "/wp/v2/notices/{$this->ids[ $name ]}" );
		$request->set_body_params( $values );
		$answer = rest_do_request( $request );

		return array( $answer->as_error()?->get_error_code() ?? $answer->get_data()['parent'], $this->above( $name ) );
	}

	/**
	 * Returns the value of the lock.
	 *
	 * @return string|null
	 */
	private function lock(): ?string {
		return $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $GLOBALS['wpdb']->options, Options::ORGANIZATION_LOCK ) );
	}

	public function test_what_somebody_was_shown_is_no_move(): void {
		$alpha = $this->ids['alpha'];
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->options, array( 'option_name' => Options::ORGANIZATION_LOCK ) );
		foreach ( array( 'child' => 'hidden', 'deep' => 'lowest', 'sibling' => 'alpha' ) as $name => $stored ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( $stored, $this->save( $name, 'alpha' ) );
			$this->assertSame( array( $alpha, $stored ), $this->request( $name, array( 'parent' => $alpha, 'title' => 'New' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertSame( array( $alpha, $stored ), $this->request( $name, array( 'title' => 'Another' ) ) );
			$_POST = array( 'post_type' => Notices::TYPE, 'post_ID' => $this->ids[ $name ], 'post_title' => 'By form', 'parent_id' => (string) $alpha, 'user_ID' => get_current_user_id() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			edit_post();
			$this->assertSame( array( 'By form', $stored ), array( get_post( $this->ids[ $name ] )->post_title, $this->above( $name ) ) );
		}
		$this->assertSame( 'top', $this->save( 'echo', 0 ) );
		$this->assertSame( array( 0, 'top' ), $this->request( 'echo', array( 'parent' => 0 ) ) );
		wp_set_current_user( 0 );
		$this->assertSame( 'hidden', $this->save( 'child', 'hidden' ), 'As a task in the background does that changes something else.' );
		$this->assertNull( $this->lock(), 'Nothing of that needs the lock.' );
	}

	public function test_somebody_can_move_a_content_on_purpose(): void {
		$this->assertSame( 'sibling', $this->save( 'deep', 'sibling' ) );
		$this->assertSame( '', $this->save( 'child', 0 ) );
		$this->assertSame( array( $this->ids['child'], 'child' ), $this->request( 'echo', array( 'parent' => $this->ids['child'] ) ) );
		$this->assertSame( array( 0, '' ), $this->request( 'grandchild', array( 'parent' => 0 ) ) );
		$this->log_in( $this->insider );
		$this->assertSame( 'lower', $this->save( 'grandchild', 'lower' ) );
		$this->assertSame( 'alpha', $this->save( 'lower', 'alpha' ), 'They see the one above, so this is another place.' );
	}

	/**
	 * Otherwise somebody could try numbers.
	 */
	public function test_a_hidden_parent_is_refused_like_a_missing_one(): void {
		foreach ( array( $this->ids['hidden'], $this->ids['top'], self::NOTHING ) as $id ) {
			$this->assertSame( 'hidden', $this->save( 'child', $id ) );
			$this->assertSame( '', $this->save( 'alpha', $id ) );
			$this->assertSame( array( 'rest_post_invalid_id', 'hidden' ), $this->request( 'child', array( 'parent' => $id ) ) );
			$new = wp_insert_post( array( 'post_type' => Notices::TYPE, 'post_title' => 'New', 'post_parent' => $id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( 0, get_post( $new )->post_parent );
		}
		$new = wp_insert_post( array( 'post_type' => Notices::TYPE, 'post_title' => 'New', 'post_parent' => $this->ids['alpha'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( $this->ids['alpha'], get_post( $new )->post_parent );
	}

	/**
	 * A program reads a list as one person and saves it as another one, or without any.
	 */
	public function test_a_result_can_be_saved_by_somebody_else(): void {
		$find = fn ( string $name ): WP_Post => ( new WP_Query( array( 'post_type' => Notices::TYPE, 'p' => $this->ids[ $name ] ) ) )->posts[0]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$deep = $find( 'deep' );
		$echo = $find( 'echo' );
		$this->assertSame( array( $this->ids['alpha'], 0 ), array( $deep->post_parent, $echo->post_parent ) );
		foreach ( array( $this->reader, $this->insider, 0 ) as $person ) {
			wp_set_current_user( $person );
			wp_update_post( $deep );
			wp_update_post( $echo->to_array() );
			$this->assertSame( array( 'lowest', 'top' ), array( $this->above( 'deep' ), $this->above( 'echo' ) ) );
		}
		$deep->post_parent = $this->ids['sibling'];
		wp_update_post( $deep );
		$this->assertSame( 'sibling', $this->above( 'deep' ), 'Whoever changes it means that.' );
	}

	public function test_nothing_stands_below_itself(): void {
		foreach ( array( 'alpha', 'child', 'grandchild', 'deep' ) as $below ) {
			$this->assertSame( '', $this->save( 'alpha', $below ) );
			$this->assertSame( array( 'intrapress_below_itself', '' ), $this->request( 'alpha', array( 'parent' => $this->ids[ $below ] ) ) );
		}
		$this->assertSame( 'hidden', $this->save( 'child', 'grandchild' ), 'It stays below a hidden one.' );
		$this->assertSame( '0', $this->lock(), 'A refusal frees the lock.' );
		wp_set_current_user( 0 );
		$this->assertSame( array( '', 'hidden' ), array( $this->save( 'alpha', 'deep' ), $this->save( 'child', 'grandchild' ) ), 'Nor in a task in the background.' );
		$this->assertSame( self::NOTHING, (int) $this->save( 'sibling', self::NOTHING ), 'What else a program does is up to it.' );
		$this->assertSame( 'hidden', $this->save( 'sibling', 'hidden' ) );
	}

	/**
	 * WordPress does not look whether an autosave was refused, and would keep an empty one.
	 */
	public function test_an_autosave_keeps_the_text(): void {
		$draft = Notices::add( array( 'organization' ), array( 'post_status' => 'draft', 'post_author' => $this->reader ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		foreach ( array( $this->ids['alpha'] => 'autosaves', $draft => 'Autosaves' ) as $id => $route ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$request = new WP_REST_Request( 'POST', "/wp/v2/notices/$id/$route" );
			$request->set_body_params( array( 'title' => 'Typed', 'content' => 'A long text.', 'parent' => $id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$data = rest_do_request( $request )->get_data();
			$this->assertSame( array( 'Typed', 'A long text.' ), array( $data['title']['raw'], $data['content']['raw'] ) );
			$this->assertSame( 0, get_post( $id )->post_parent );
		}
	}

	/**
	 * A circle can come from an import or an older version. WordPress takes one apart by itself, content by content, when something below it is saved.
	 */
	public function test_a_circle_that_is_there_already(): void {
		$this->put( 'hidden', $this->ids['lower'] );
		$this->assertSame( 'alpha', $this->save( 'sibling', 'child' ), 'Nothing gets into it.' );
		$this->assertSame( array( 'intrapress_below_itself', 'alpha' ), $this->request( 'sibling', array( 'parent' => $this->ids['child'] ) ) );
		$this->assertSame( array( 'lower', 'hidden' ), array( $this->above( 'hidden' ), $this->above( 'lower' ) ), 'It was left alone.' );
		$this->assertSame( 'hidden', $this->save( 'child', 0 ), 'What was shown at the top stays where it is.' );
		$this->assertContains( '', array( $this->above( 'hidden' ), $this->above( 'lower' ) ), 'WordPress has taken it apart, also for somebody who does not see it.' );

		// Somebody can take out what they see.
		$this->put( 'hidden', $this->ids['child'] );
		$this->assertSame( '', $this->save( 'child', 0 ) );
		$this->assertSame( 'child', $this->above( 'hidden' ) );
	}

	/**
	 * What the request has read before is too old then.
	 */
	public function test_a_move_goes_by_what_somebody_else_did_right_before(): void {
		global $wpdb;
		$move = fn ( string $name, int $above ): callable => fn () => $wpdb->update( $wpdb->posts, array( 'post_parent' => $above ), array( 'ID' => $this->ids[ $name ] ) );
		$this->assertSame( array( '', '' ), array( $this->above( 'alpha' ), $this->save( 'child', 0 ) ) );
		Meanwhile::change( $move( 'child', $this->ids['alpha'] ), fn () => $this->update( 'alpha', 'child' ) );
		clean_post_cache( $this->ids['child'] );
		$this->assertSame( array( '', 'alpha' ), array( $this->above( 'alpha' ), $this->above( 'child' ) ) );

		// The other way round WordPress would see a circle that is no longer there, and put the content at the top.
		get_post( $this->ids['child'] );
		Meanwhile::change( $move( 'child', 0 ), fn () => $this->update( 'alpha', 'child' ) );
		$this->assertSame( array( 'child', '' ), array( $this->above( 'alpha' ), $this->above( 'child' ) ) );

		// If it is refused, it stays where the other one has put it.
		Meanwhile::change( $move( 'child', $this->ids['echo'] ), fn () => $this->update( 'child', 'alpha' ) );
		$this->assertSame( 'echo', $this->above( 'child' ) );
	}

	/**
	 * Saves a content with another one above it.
	 *
	 * @param string $name  Name.
	 * @param string $above Name of the other one.
	 */
	private function update( string $name, string $above ): void {
		wp_update_post( array( 'ID' => $this->ids[ $name ], 'post_parent' => $this->ids[ $above ] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
	}

	public function test_nothing_moves_while_somebody_else_has_the_lock(): void {
		update_option( Options::ORGANIZATION_LOCK, ( time() + MINUTE_IN_SECONDS ) . ' another', false );
		$this->assertSame( 'hidden', $this->save( 'child', 'sibling' ) );
		$this->assertSame( array( 'intrapress_organization_locked', 'hidden' ), $this->request( 'child', array( 'parent' => $this->ids['sibling'] ) ) );
		$this->assertSame( array( $this->ids['alpha'], 'hidden' ), $this->request( 'child', array( 'parent' => $this->ids['alpha'] ) ), 'Whoever does not move anything need not wait.' );
		$this->assertSame( '', $this->save( 'deep', 0 ), 'Nor who takes it to the top, as that makes no circle.' );
		$this->assertStringEndsWith( ' another', $this->lock() );
	}

	/**
	 * Others hear of the change next, and some of them take their time.
	 */
	public function test_the_lock_is_free_again_as_soon_as_the_content_is_written(): void {
		$seen  = array();
		$watch = function () use ( &$seen ): void {
			$seen[ current_action() ] = $this->lock();
		};
		foreach ( array( 'pre_post_update', 'transition_post_status', 'save_post' ) as $hook ) {
			add_action( $hook, $watch, PHP_INT_MIN );
		}
		$this->save( 'child', 'sibling' );
		$this->assertNotSame( '0', $seen['pre_post_update'] );
		$this->assertSame( array( '0', '0' ), array( $seen['transition_post_status'], $seen['save_post'] ) );
		$this->request( 'child', array( 'parent' => $this->ids['echo'] ) );
		$this->assertNotSame( '0', $seen['pre_post_update'] );
		$this->assertSame( array( '0', '0' ), array( $seen['transition_post_status'], $seen['save_post'] ), 'The REST API has taken it twice.' );
		wp_suspend_cache_invalidation( true );
		$this->update( 'child', 'sibling' );
		$this->assertNotSame( '0', $seen['pre_post_update'] );
		$this->assertSame( '0', $seen['save_post'], 'An import tells nobody that the cache is old.' );
	}

	/**
	 * Whoever saves a title does not mean the place. WordPress would write back what the request has read before.
	 */
	public function test_saving_something_else_leaves_a_move_of_somebody_else_alone(): void {
		global $wpdb;
		$moved = function () use ( $wpdb ): void {
			$wpdb->update( $wpdb->posts, array( 'post_parent' => $this->ids['echo'] ), array( 'ID' => $this->ids['child'] ) );
		};
		$title = fn (): mixed => wp_update_post( array( 'ID' => $this->ids['child'], 'post_title' => 'New' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$ways  = array( $title, fn (): mixed => $this->request( 'child', array( 'title' => 'New' ) ), fn (): mixed => $this->save( 'child', 'grandchild' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( $ways as $way ) {
			$this->put( 'child', $this->ids['hidden'] );
			add_action( 'pre_post_update', $moved );
			$way();
			remove_action( 'pre_post_update', $moved );
			$this->assertSame( 'echo', $this->above( 'child' ) );
		}
		$this->put( 'child', $this->ids['hidden'] );
		$other = fn ( array $data ): array => array( 'post_parent' => $this->ids['echo'] ) + $data;
		add_filter( 'wp_insert_post_data', $other );
		$title();
		$this->assertSame( 'echo', $this->above( 'child' ), 'Another plugin can still move it.' );
	}

	/**
	 * Without an answer nobody can say whether it would stand below itself, nor whether it is a move at all.
	 */
	public function test_nothing_moves_if_the_database_does_not_say_what_is_above(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		foreach ( array( 'SELECT post_parent FROM' => 'sibling', 'AS is_seen FROM' => 'alpha' ) as $question => $above ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$break = static fn ( string $sql ): string => str_contains( $sql, $question ) ? 'SELECT broken' : $sql;
			clean_post_cache( $this->ids['child'] );
			add_filter( 'query', $break );
			$request = new WP_REST_Request( 'POST', "/wp/v2/notices/{$this->ids['child']}" );
			$request->set_body_params( array( 'parent' => $this->ids[ $above ] ) );
			$answer = rest_do_request( $request );
			$this->update( 'child', $above );
			remove_filter( 'query', $break );
			$this->assertSame( 'hidden', $this->above( 'child' ) );
			$this->assertSame( 'intrapress_parent_unknown', $answer->as_error()?->get_error_code() );
		}

		// Half an answer is none, also for whoever asks again.
		$count = 0;
		$break = static function ( string $sql ) use ( &$count ): string {
			return str_contains( $sql, 'AS is_seen FROM' ) && 2 === ++$count ? 'SELECT broken' : $sql;
		};
		clean_post_cache( $this->ids['deep'] );
		add_filter( 'query', $break );
		$this->assertNull( Tree::above( get_post( $this->ids['deep'] ) ) );
		$this->update( 'deep', 'alpha' );
		remove_filter( 'query', $break );
		$this->assertSame( 'lowest', $this->above( 'deep' ) );
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( 'sibling', $this->save( 'child', 'sibling' ) );
	}

	/**
	 * WordPress and other plugins can refuse a request after the lock was taken, or write something else first.
	 */
	public function test_the_lock_is_kept_for_the_move_only(): void {
		$above = array( 'parent' => $this->ids['echo'] );
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->assertSame( array( 'empty_content', 'hidden' ), $this->request( 'child', $above ) );
		remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->assertSame( '0', $this->lock() );

		// For the Trash WordPress changes the slug and cleans the cache before it writes the rest.
		$seen = null;
		add_action(
			'pre_post_update',
			function () use ( &$seen ): void {
				$seen ??= $this->lock();
			}
		);
		wp_update_post( array( 'ID' => $this->ids['child'], 'post_status' => 'trash', 'post_parent' => $this->ids['echo'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertNotSame( '0', $seen );
		$this->assertSame( array( 'echo', '0' ), array( $this->above( 'child' ), $this->lock() ) );
	}

	public function test_the_lock_is_kept_if_another_plugin_cleans_the_cache_before_the_statement(): void {
		add_action( 'pre_post_update', 'clean_post_cache' );
		$seen = null;
		add_action(
			'pre_post_update',
			function () use ( &$seen ): void {
				$seen = $this->lock();
			},
			99
		);
		$this->update( 'child', 'sibling' );
		$this->assertNotSame( '0', $seen );
		$this->assertSame( array( 'sibling', '0' ), array( $this->above( 'child' ), $this->lock() ) );
	}

	/**
	 * What this request has read before can look like a circle together with what others have moved since. WordPress would put the content at the top.
	 */
	public function test_a_circle_that_is_in_the_cache_only(): void {
		$this->put( 'alpha', $this->ids['sibling'] );
		$this->put( 'sibling', 0 );
		get_post( $this->ids['alpha'] );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => 0 ), array( 'ID' => $this->ids['alpha'] ) );
		$this->put( 'sibling', $this->ids['alpha'] );
		wp_update_post( array( 'ID' => $this->ids['sibling'], 'post_title' => 'Another title' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( 'alpha', '' ), array( $this->above( 'sibling' ), $this->above( 'alpha' ) ) );

		// Or this one was moved itself since, and the other one below it.
		get_post( $this->ids['sibling'] );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $this->ids['echo'] ), array( 'ID' => $this->ids['sibling'] ) );
		$this->put( 'alpha', $this->ids['sibling'] );
		wp_update_post( array( 'ID' => $this->ids['sibling'], 'post_title' => 'One more title' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( 'echo', 'sibling' ), array( $this->above( 'sibling' ), $this->above( 'alpha' ) ) );
	}

	/**
	 * Somebody deletes a content while another one goes up past it.
	 */
	public function test_a_deletion_on_the_way_up_makes_no_circle(): void {
		$this->log_in( $this->insider );
		$delete = function ( string $sql ) use ( &$delete ): string {
			if ( 1 === preg_match( "/^SELECT post_parent FROM \S+ WHERE ID = {$this->ids['hidden']}$/", $sql ) ) {
				remove_filter( 'query', $delete );
				$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $this->ids['alpha'] ), array( 'post_parent' => $this->ids['hidden'] ) );
				$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->posts, array( 'ID' => $this->ids['hidden'] ) );
			}
			return $sql;
		};
		add_filter( 'query', $delete );
		$this->update( 'alpha', 'child' );
		$this->assertFalse( has_filter( 'query', $delete ) );
		$this->assertSame( array( '', 'alpha' ), array( $this->above( 'alpha' ), $this->above( 'child' ) ) );
	}

	public function test_a_move_within_a_move_makes_no_circle(): void {
		$once = function () use ( &$once ): void {
			remove_action( 'pre_post_update', $once );
			$this->update( 'sibling', 'child' );
		};
		add_action( 'pre_post_update', $once );
		$this->update( 'child', 'sibling' );
		$this->assertSame( array( 'sibling', 'alpha' ), array( $this->above( 'child' ), $this->above( 'sibling' ) ) );
		$this->assertSame( '0', $this->lock() );
	}

	/**
	 * A plugin that brings back what it had before means the move, although the result says that it was shown there.
	 */
	public function test_a_result_can_be_moved_there_and_back(): void {
		$this->log_in( $this->insider );
		$sibling              = ( new WP_Query( array( 'post_type' => Notices::TYPE, 'p' => $this->ids['sibling'] ) ) )->posts[0]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$sibling->post_parent = $this->ids['top'];
		wp_update_post( $sibling );
		$this->assertSame( 'top', $this->above( 'sibling' ) );
		$sibling->post_parent = $this->ids['alpha'];
		wp_update_post( $sibling );
		$this->assertSame( 'alpha', $this->above( 'sibling' ) );

		wp_update_post( array( 'ID' => $this->ids['sibling'], 'post_title' => 'Another title' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->update( 'sibling', 'top' );
		$this->update( 'sibling', 'alpha' );
		$this->assertSame( 'alpha', $this->above( 'sibling' ), 'Also after something else was saved.' );
	}

	/**
	 * Returns what the form of a content sends as the one above.
	 *
	 * @param string $name Name of the content.
	 * @return array<string, string> Values by the names of the fields.
	 */
	private function form( string $name ): array {
		require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
		$html = get_echo( 'page_attributes_meta_box', array( get_post( $this->ids[ $name ] ) ) );
		preg_match( '/value="(\d*)" selected/', $html, $chosen );
		preg_match( '/<input type="hidden" name="(\w+)" value="(\d+)"/', $html, $shown );

		return array( 'parent_id' => $chosen[1] ?? '' ) + ( isset( $shown[1] ) ? array( $shown[1] => $shown[2] ) : array() );
	}

	/**
	 * The one above can become visible, move or be a draft, which WordPress does not offer, while the form is open.
	 */
	public function test_an_old_form_moves_nothing(): void {
		$send = function ( string $name, array $values ): string {
			$_POST = $values + array( 'post_type' => Notices::TYPE, 'post_ID' => $this->ids[ $name ], 'post_title' => 'By form', 'user_ID' => get_current_user_id() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			edit_post();
			return $this->above( $name );
		};
		$form = $this->form( 'child' );
		$this->assertSame( (string) $this->ids['alpha'], $form['parent_id'] );
		$this->put( 'hidden', $this->ids['sibling'] );
		$this->assertSame( 'hidden', $send( 'child', $form ) );
		$this->assertSame( 'echo', $send( 'child', array( 'parent_id' => (string) $this->ids['echo'] ) + $form ) );

		wp_update_post( array( 'ID' => $this->ids['alpha'], 'post_status' => 'draft', 'post_author' => $this->reader ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$form = $this->form( 'deep' );
		$this->assertSame( '', $form['parent_id'] );
		$this->assertSame( 'lowest', $send( 'deep', $form ) );
	}

	/**
	 * WordPress saves a draft by itself while the form is open, and before it shows a preview. If that moved the content, the form would no longer say what is stored.
	 */
	public function test_what_is_saved_while_the_form_is_open_moves_nothing(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		wp_update_post( array( 'ID' => $this->ids['child'], 'post_status' => 'draft', 'post_author' => $this->reader ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->ids['new'] = get_default_post_to_edit( Notices::TYPE, true )->ID;
		// The function of WordPress there sets a constant, and no test after this one would get a revision. So its last line stands here.
		$this->assertSame( 500, has_filter( 'heartbeat_received', 'heartbeat_autosave' ) );
		remove_filter( 'heartbeat_received', 'heartbeat_autosave', 500 );
		add_filter( 'heartbeat_received', static fn ( array $answer, array $data ): int => edit_post( $data['wp_autosave'] ), 500, 2 );
		foreach ( array( 'child' => 'hidden', 'new' => '' ) as $name => $above ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$id     = $this->ids[ $name ];
			$values = array( 'post_type' => Notices::TYPE, 'post_ID' => $id, 'post_status' => 'draft', 'post_title' => 'Typed', 'parent_id' => (string) $this->ids['echo'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$form   = array( 'wp-preview' => '', 'user_ID' => $this->reader ) + $values + $this->form( $name ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertSame( $id, apply_filters( 'heartbeat_received', array(), array( 'wp_autosave' => array( 'ID' => $id ) + $values ), 'post' ) );
			$this->assertSame( array( 'Typed', $above ), array( get_post( $id )->post_title, $this->above( $name ) ) );
			$_POST = array( 'wp-preview' => 'dopreview' ) + $form;
			post_preview();
			$this->assertSame( $above, $this->above( $name ) );
			$_POST = $form;
			edit_post();
			$this->assertSame( 'echo', $this->above( $name ), 'The choice counts when somebody saves.' );
		}
	}

	public function test_xmlrpc_keeps_and_moves_as_well(): void {
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		wp_set_password( 'intrapress-test', $this->reader );
		$this->log_in( $this->reader );
		$login = wp_get_current_user()->user_login;
		$edit  = function ( string $name, int $above ) use ( $login ): string {
			( new wp_xmlrpc_server() )->wp_editPost( array( 1, $login, 'intrapress-test', $this->ids[ $name ], array( 'post_parent' => $above ) ) );
			return $this->above( $name );
		};
		$this->assertSame( array( 'hidden', 'hidden', 'sibling', '' ), array( $edit( 'child', $this->ids['alpha'] ), $edit( 'child', $this->ids['grandchild'] ), $edit( 'child', $this->ids['sibling'] ), $edit( 'child', 0 ) ) );
	}

	/**
	 * Other plugins ask the hooks of WordPress by themselves, some with fewer values.
	 */
	public function test_the_hooks_take_what_others_give_them(): void {
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertSame( 7, Tree_Changes::keep_parent( 7 ) );
		$this->assertSame( self::NOTHING, Tree_Changes::keep_parent( self::NOTHING, $page ) );
		$this->assertSame( $this->ids['hidden'], apply_filters( 'wp_insert_post_parent', $this->ids['alpha'], $this->ids['child'] ) );
		$refusal = new WP_Error( 'other', 'Another plugin says no.' );
		foreach ( array( null, $refusal, (object) array( 'post_parent' => 7 ), (object) array( 'ID' => $page ), (object) array( 'ID' => self::NOTHING, 'post_parent' => 7 ) ) as $prepared ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( $prepared, Tree_Changes::refuse_parent( $prepared ) );
		}

		// They find all values, and the parent they name in a request is looked at as well.
		$seen = array();
		add_filter(
			'wp_insert_post_data',
			static function ( array $data ) use ( &$seen ): array {
				$seen[] = $data['post_parent'] ?? null;
				return $data;
			}
		);
		$this->save( 'child', 'alpha' );
		$this->assertSame( $this->ids['hidden'], $seen[0] );
		add_filter( 'rest_pre_insert_' . Notices::TYPE, fn ( object $prepared ): object => (object) ( array( 'post_parent' => $this->ids['grandchild'] ) + (array) $prepared ) );
		$this->assertSame( array( 'intrapress_below_itself', 'hidden' ), $this->request( 'child', array( 'title' => 'Child' ) ) );
	}
}
