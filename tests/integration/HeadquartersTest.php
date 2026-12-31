<?php
/**
 * Tests for the headquarters.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Choices;
use IntraPress\Admin\Location_Form;
use IntraPress\Admin\Locations_Screen;
use IntraPress\Admin\Suggested_Info_Pages_Screen;
use IntraPress\Capabilities;
use IntraPress\Locations\Headquarters;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Covers that there is one at most, that it stays, who may choose it, and what the audit log says.
 *
 * @covers \IntraPress\Locations\Headquarters
 * @covers \IntraPress\Locations\Deletion
 * @covers \IntraPress\Audit\Location_Changes
 * @covers \IntraPress\Admin\Location_Form
 * @covers \IntraPress\Admin\Locations_Screen
 * @covers \IntraPress\REST\Locations_Controller
 */
final class HeadquartersTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Locations::restore_fields();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( Grants::administrator() );
	}

	public function tear_down(): void {
		$_POST                     = array();
		$_GET                      = array();
		$GLOBALS['wp_rest_server'] = null;
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Takes the right to choose the headquarters away, and leaves all others.
	 */
	private function forbid(): void {
		add_filter( 'map_meta_cap', static fn ( array $caps, string $cap ): array => Capabilities::CHOOSE_HEADQUARTERS === $cap ? array( 'do_not_allow' ) : $caps, 20, 2 );
	}

	/**
	 * Saves the box of the form.
	 *
	 * @param int  $post_id ID of the location.
	 * @param bool $was     Whether it was checked when the form was opened.
	 * @param bool $is      Whether it is checked now.
	 */
	private function save( int $post_id, bool $was, bool $is ): void {
		$_POST = array(
			'post_title'                => 'Test Location',
			'intrapress_location_nonce' => wp_create_nonce( "intrapress_location_$post_id" ),
			'intrapress_location'       => array( 'was_headquarters' => $was ? '1' : '0' ) + ( $is ? array( 'headquarters' => '1' ) : array() ),
		);
		Location_Form::save( $post_id, get_post( $post_id ) );
	}

	/**
	 * Sends a request.
	 *
	 * @param string               $method Method.
	 * @param int                  $id     ID of the location, 0 for the list.
	 * @param array<string, mixed> $body   Body.
	 * @return WP_REST_Response
	 */
	private function send( string $method, int $id, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/intrapress/v1/locations' . ( $id > 0 ? "/$id" : '' ) );
		$request->set_body_params( $body );

		return rest_do_request( $request );
	}

	/**
	 * Returns the fields of the form.
	 *
	 * @param int $post_id ID of the location.
	 * @return string HTML.
	 */
	private function form( int $post_id ): string {
		ob_start();
		Location_Form::show_fields( get_post( $post_id ) );
		Location_Form::show_save_box( get_post( $post_id ) );

		return (string) ob_get_clean();
	}

	public function test_the_form_moves_the_mark_and_takes_it_away(): void {
		$berlin  = Locations::add( array(), array( 'post_title' => 'Berlin & Co' ) );
		$hamburg = Locations::add();
		$this->assertSame( 0, Headquarters::id() );

		$this->save( $berlin, false, true );
		$this->assertSame( $berlin, Headquarters::id() );
		$this->assertMatchesRegularExpression( '/id="intrapress_location-headquarters" value="1"[^>]* checked=/', $this->form( $berlin ) );
		$this->assertStringNotContainsString( 'submitdelete', $this->form( $berlin ) );
		$this->assertStringContainsString( 'At the moment it is Berlin &amp; Co.', $this->form( $hamburg ) );
		$this->assertStringContainsString( 'submitdelete', $this->form( $hamburg ) );

		$this->save( $hamburg, false, true );
		$this->assertSame( $hamburg, Headquarters::id() );
		$this->save( $berlin, true, true );
		$this->assertSame( $hamburg, Headquarters::id(), 'A form that was open for long does not take the mark back.' );
		$this->save( $berlin, true, false );
		$this->assertSame( $hamburg, Headquarters::id(), 'Nor does it take it from another one.' );
		$this->save( $hamburg, true, false );
		$this->assertSame( 0, Headquarters::id() );
	}

	public function test_only_who_may_choose_it_changes_it(): void {
		$berlin  = Locations::add();
		$hamburg = Locations::add();
		Headquarters::set( $berlin, true );
		$this->forbid();

		$this->assertStringNotContainsString( 'headquarters', $this->form( $hamburg ) );
		$this->save( $hamburg, false, true );
		$this->assertSame( $berlin, Headquarters::id() );
		$bodies = array(
			array( $hamburg, true, 403 ),
			array( $berlin, false, 403 ),
			array( $hamburg, false, 200 ),
			array( $berlin, true, 200 ),
		);
		foreach ( $bodies as list( $id, $is, $status ) ) {
			$response = $this->send( 'POST', $id, array( 'headquarters' => $is ) );
			$this->assertSame( $status, $response->get_status() );
			$this->assertSame( $berlin, Headquarters::id() );
		}
		$count = wp_count_posts( Post_Type::NAME );
		$this->assertSame(
			403,
			$this->send(
				'POST',
				0,
				array(
					'title'        => 'New',
					'headquarters' => true,
				)
			)->get_status()
		);
		$this->assertEquals( $count, wp_count_posts( Post_Type::NAME ), 'Nothing is stored.' );

		// A route of another plugin has another controller, but the same field.
		$GLOBALS['wp_rest_additional_fields'][ Post_Type::NAME ][ Headquarters::NAME ]['update_callback']( true, get_post( $hamburg ) );
		$this->assertSame( $berlin, Headquarters::id() );
	}

	public function test_the_rest_api_reads_and_changes_it(): void {
		$berlin = Locations::add();
		$new    = $this->send(
			'POST',
			0,
			array(
				'title'        => 'Hamburg',
				'status'       => 'publish',
				'headquarters' => true,
			)
		)->get_data();
		$this->assertTrue( $new['headquarters'] );
		$this->assertFalse( $this->send( 'GET', $berlin )->get_data()['headquarters'] );

		$this->assertTrue( $this->send( 'POST', $berlin, array( 'headquarters' => true ) )->get_data()['headquarters'] );
		$this->assertFalse( $this->send( 'GET', $new['id'] )->get_data()['headquarters'] );
		$this->send( 'POST', $berlin, array( 'title' => 'Berlin' ) );
		$this->assertSame( $berlin, Headquarters::id(), 'What is not named does not change.' );
		$this->assertSame( 400, $this->send( 'POST', $berlin, array( 'headquarters' => 'maybe' ) )->get_status() );

		foreach ( array( false, true ) as $force ) {
			$response = $this->send( 'DELETE', $berlin, array( 'force' => $force ) );
			$this->assertSame( array( 409, 'intrapress_location_is_headquarters' ), array( $response->get_status(), $response->get_data()['code'] ) );
		}
		$this->assertSame( 'publish', get_post_status( $berlin ) );
	}

	public function test_it_stays_until_another_one_is_chosen(): void {
		$berlin = Locations::add();
		$other  = Locations::add();
		Headquarters::set( $berlin, true );

		$this->assertFalse( wp_trash_post( $berlin ) );
		$this->assertFalse( wp_delete_post( $berlin, true ) );
		$this->assertNotEmpty( wp_trash_post( $other ) );
		$this->assertSame( 'publish', get_post_status( $berlin ) );

		wp_untrash_post( $other );
		Headquarters::set( $other, true );
		$this->assertNotEmpty( wp_delete_post( $berlin, true ) );
	}

	public function test_what_is_no_location_or_in_the_trash_is_no_headquarters(): void {
		$post = self::factory()->post->create();
		// Not stored: WordPress 6.7 keeps an option that once was null in its cache after it is deleted.
		$this->assertSame( 0, Headquarters::to_id( null ) );
		foreach ( array( $post, 999999, 0, -1, '', 'x', array( 1 ) ) as $value ) {
			update_option( Options::HEADQUARTERS, $value );
			$this->assertSame( 0, Headquarters::id() );
		}

		// Code can store a status without asking.
		$id = Locations::add();
		Headquarters::set( $id, true );
		wp_update_post(
			array(
				'ID'          => $id,
				'post_status' => 'trash',
			)
		);
		$this->assertSame( 0, Headquarters::id() );
		wp_delete_post( $id, true );
		$this->assertFalse( get_option( Options::HEADQUARTERS ), 'Nothing is left of it.' );
	}

	public function test_the_audit_log_has_an_entry_for_each_of_the_two(): void {
		$berlin  = Locations::add();
		$hamburg = Locations::add();
		$start   = count( Log_Data::rows() );
		Headquarters::set( $berlin, true );
		Headquarters::set( $berlin, true );
		Headquarters::set( $hamburg, true );
		Headquarters::set( $hamburg, false );

		$entries = array_map(
			static fn ( array $entry ): array => array( $entry['action'], (int) $entry['object_id'], $entry['new_values'] ),
			array_slice( Log_Data::rows(), $start )
		);
		$this->assertSame(
			array_map(
				static fn ( array $change ): array => array( 'location_headquarters_changed', $change[0], (string) wp_json_encode( array( 'headquarters' => $change[1] ) ) ),
				array( array( $berlin, true ), array( $berlin, false ), array( $hamburg, true ), array( $hamburg, false ) )
			),
			$entries
		);
	}

	public function test_it_is_named_and_comes_first(): void {
		Locations::add( array(), array( 'post_title' => 'Aachen' ) );
		Locations::add( array(), array( 'post_title' => 'Berlin' ) );
		$last = Locations::add( array(), array( 'post_title' => 'Zwickau' ) );
		Headquarters::set( $last, true );

		preg_match_all( '#>([^<]+)</option>#', Choices::locations( null, false ), $names );
		$this->assertSame( array( 'Zwickau (Headquarters)', 'Aachen', 'Berlin' ), $names[1] );
		ob_start();
		do_action( 'intrapress_department_add_form_fields', 'intrapress_department' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertMatchesRegularExpression( '/All locations.*Zwickau \(Headquarters\).*Aachen.*Berlin/s', (string) ob_get_clean() );

		$this->assertSame( array( 'intrapress_headquarters' => 'Headquarters' ), Locations_Screen::states( array(), get_post( $last ) ) );
		$left = array(
			'edit'             => 'x',
			'intrapress_pages' => Suggested_Info_Pages_Screen::link( Scope::location( $last ), 'Zwickau' ),
		);
		$this->assertSame( $left, Locations_Screen::row_actions( array_fill_keys( array( 'edit', 'trash', 'delete' ), 'x' ), get_post( $last ) ), 'It can neither go to the Trash nor be deleted.' );
	}

	public function test_moving_several_to_the_trash_goes_on_after_it(): void {
		$berlin = Locations::add();
		$other  = Locations::add();
		Headquarters::set( $berlin, true );
		set_current_screen( 'edit-intrapress_location' );
		Locations_Screen::load();
		foreach ( array( $berlin, $other ) as $id ) {
			// `wp-admin/edit.php` stops with an error if the answer is false.
			$this->assertNotEmpty( wp_trash_post( $id ) );
		}
		$this->assertSame( array( 'publish', 'trash' ), array( get_post_status( $berlin ), get_post_status( $other ) ) );

		$next = apply_filters( 'wp_redirect', "http://example.org/edit.php?trashed=2&ids=$berlin,$other", 302 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		wp_parse_str( (string) wp_parse_url( $next, PHP_URL_QUERY ), $query );
		$this->assertSame( array( '1', (string) $other, '1' ), array( $query['trashed'], $query['ids'], $query['intrapress_kept_headquarters'] ) );
		$this->assertArrayNotHasKey( 'deleted', $query );

		$_GET = $query;
		ob_start();
		Locations_Screen::show_kept();
		$this->assertStringContainsString( 'The headquarters cannot be moved to the Trash or deleted.', (string) ob_get_clean() );
		$this->assertContains( 'intrapress_kept_headquarters', wp_removable_query_args() );
	}

	public function test_a_single_move_to_the_trash_says_why_it_is_refused(): void {
		$id = Locations::add();
		Headquarters::set( $id, true );
		Locations_Screen::explain_refusals();

		$this->expectException( \WPDieException::class );
		$this->expectExceptionMessage( 'Test Location: The headquarters cannot be moved to the Trash or deleted.' );
		wp_trash_post( $id );
	}
}
