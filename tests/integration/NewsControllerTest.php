<?php
/**
 * Tests for the news in the REST API.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Senders;
use IntraPress\Locations\Post_Type as Location_Type;
use IntraPress\News\Details;
use IntraPress\News\Field;
use IntraPress\News\Post_Type;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Scope;
use IntraPress\REST\Posts_Controller;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\News;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Holds that a request to save a news item is carried out as a whole or not at all, and that at no moment somebody can see what is not meant for them.
 *
 * @covers \IntraPress\Audience\Authors
 * @covers \IntraPress\Audience\Editor
 * @covers \IntraPress\Audience\Field
 * @covers \IntraPress\REST\Autosaves_Controller
 * @covers \IntraPress\REST\Contents_Controller
 * @covers \IntraPress\REST\News_Controller
 * @covers \IntraPress\REST\Null_Parameters
 */
final class NewsControllerTest extends WP_UnitTestCase {

	private const ROUTE = '/intrapress/v1/news';

	/**
	 * Departments: Sales and IT.
	 *
	 * @var int[]
	 */
	private array $departments;

	public function set_up(): void {
		parent::set_up();
		Departments::restore_fields();
		Field::register_all();
		$this->departments         = array( Departments::add(), Departments::add( 'IT' ) );
		$GLOBALS['wp_rest_server'] = null;
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Sends a request.
	 *
	 * @param array<string, mixed> $values Values.
	 * @param int|string           $id     ID of the item, or empty for a new one.
	 * @param string               $method Method.
	 * @return WP_REST_Response
	 */
	private function send( array $values, int|string $id = '', string $method = 'POST' ): WP_REST_Response {
		$request = new WP_REST_Request( $method, rtrim( self::ROUTE . "/$id", '/' ) );
		if ( 'GET' === $method ) {
			$request->set_query_params( $values );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $values ) );
		}

		return rest_do_request( $request );
	}

	/**
	 * Returns a rule for departments, or the whole organization.
	 *
	 * @param int ...$indexes Indexes of the departments.
	 * @return array<int, array<string, mixed>>
	 */
	private function rules( int ...$indexes ): array {
		return array() === $indexes ? array( array( 'type' => 'organization' ) ) : array_map( fn ( int $index ): array => array( 'type' => 'place', 'department' => $this->departments[ $index ] ), $indexes ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
	}

	/**
	 * Returns the values of a complete item in the name of Sales for Sales.
	 *
	 * @param array<string, mixed> $values Other values.
	 * @return array<string, mixed>
	 */
	private function item( array $values = array() ): array {
		return $values + array(
			'title'    => 'Trade fair',
			'content'  => 'Text',
			'status'   => 'publish',
			'sender'   => "department-{$this->departments[0]}",
			'audience' => $this->rules( 0 ),
		);
	}

	/**
	 * Logs in somebody with a role in a department.
	 *
	 * @param string   $role  Key of the role.
	 * @param int|null $index Index of the department, or null for the whole organization.
	 * @return int ID.
	 */
	private function log_in( string $role = 'editor', ?int $index = 0 ): int {
		$user_id = Grants::person( $role, null === $index ? null : Scope::department( $this->departments[ $index ] ) );
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Returns the error of an answer: status, and the first field that was wrong.
	 *
	 * @param WP_REST_Response $response Answer.
	 * @return array{int, string|null}
	 */
	private static function error( WP_REST_Response $response ): array {
		$data = $response->get_data()['data'] ?? array();

		return array( $response->get_status(), isset( $data['params'] ) ? (string) array_key_first( $data['params'] ) : null );
	}

	/**
	 * Counts the items, whatever their status.
	 *
	 * @return int
	 */
	private function count_items(): int {
		return (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $GLOBALS['wpdb']->posts, Post_Type::NAME ) );
	}

	/**
	 * Notes what is stored about an item each time its text or status is written.
	 *
	 * @return array{0: callable(): array<int, array<mixed>>} Returns the notes: status, text, sender, rules, end.
	 */
	private function watch(): array {
		$notes = array();
		add_action(
			// The first hook after WordPress has stored the text.
			'transition_post_status',
			static function ( string $status, string $was, \WP_Post $post ) use ( &$notes ): void {
				if ( Post_Type::NAME !== $post->post_type ) {
					return;
				}
				$post_id = $post->ID;
				$rules   = Audiences::keys( $post_id );
				sort( $rules );
				$notes[] = array( $post->post_status, $post->post_content, wp_get_object_terms( $post_id, Senders::TAXONOMY, array( 'fields' => 'slugs' ) ), $rules, Details::of( $post_id )->end );
			},
			10,
			3
		);

		return array(
			static function () use ( &$notes ): array {
				return $notes;
			},
		);
	}

	public function test_a_new_item_goes_live_after_everything_is_stored(): void {
		$this->log_in();
		list( $notes ) = $this->watch();
		$response      = $this->send( $this->item( array( 'urgent' => true, 'pinned' => true, 'end_gmt' => '2199-12-31T22:59:30' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$data          = $response->get_data();
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $data ) );
		$this->assertSame( rest_url( ltrim( self::ROUTE, '/' ) . "/{$data['id']}" ), $response->get_headers()['Location'] );
		$sales = $this->departments[0];
		$this->assertSame( array( 'publish', "department-$sales", 'Sales', true, true, '2199-12-31T22:59:00' ), array( $data['status'], $data['sender'], $data['sender_name'], $data['urgent'], $data['pinned'], $data['end_gmt'] ) );
		$this->assertSame( $sales, $data['audience'][0]['department'] );
		$this->assertSame( (string) $data['id'], $data['slug'] );
		$this->assertSame(
			array(
				array( 'draft', 'Text', array(), array(), null ),
				array( 'publish', 'Text', array( "department-$sales" ), array( "departments-$sales" ), '2199-12-31 22:59:00' ),
			),
			$notes()
		);
		$this->assertSame( 1, did_action( 'publish_' . Post_Type::NAME ) );
	}

	public function test_an_item_that_was_only_opened_has_its_id_as_slug(): void {
		$this->log_in();
		require_once ABSPATH . 'wp-admin/includes/post.php';
		$post    = get_default_post_to_edit( Post_Type::NAME, true );
		$request = new WP_REST_Request( 'GET', self::ROUTE . "/$post->ID" );
		$request->set_param( 'context', 'edit' );
		$this->assertSame( array( '', (string) $post->ID ), array( $post->post_name, rest_do_request( $request )->get_data()['slug'] ) );
	}

	/**
	 * Returns what an item lacks.
	 *
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public function data_incomplete(): array {
		return array(
			'no title'              => array( array( 'title' => ' ' ), 'title' ),
			'no sender'             => array( array( 'sender' => null ), 'sender' ),
			'an empty sender'       => array( array( 'sender' => '' ), 'sender' ),
			'no known sender'       => array( array( 'sender' => 'planet-1' ), 'sender' ),
			'no audience'           => array( array( 'audience' => null ), 'audience' ),
			'an empty audience'     => array( array( 'audience' => array() ), 'audience' ),
			'urgent without an end' => array( array( 'urgent' => true ), 'end' ),
			'over already'          => array( array( 'end_gmt' => '2020-01-01T00:00:00' ), 'end' ),
			'over before it begins' => array( array( 'end_gmt' => '2198-01-01T00:00:00', 'date_gmt' => '2199-01-01T00:00:00' ), 'end' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
			'no date'               => array( array( 'end' => 'tomorrow' ), 'end' ),
		);
	}

	/**
	 * Nothing of a refused item is stored, neither a new one nor a change.
	 *
	 * @dataProvider data_incomplete
	 *
	 * @param array<string, mixed> $values  Values.
	 * @param string               $missing Field that is wrong.
	 */
	public function test_an_incomplete_item_is_not_stored( array $values, string $missing ): void {
		$this->log_in();
		$count = $this->count_items();
		foreach ( array( 'publish', 'private', 'future' ) as $status ) {
			$response = $this->send( $this->item( array( 'status' => $status ) + $values ) );
			$this->assertSame( array( 400, $missing ), self::error( $response ), (string) wp_json_encode( $response->get_data() ) );
		}
		$this->assertSame( $count, $this->count_items() );

		$draft = News::add( '', array(), array( 'post_status' => 'draft', 'post_title' => '', 'post_content' => 'Before', 'post_author' => get_current_user_id() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$this->assertSame( array( 400, $missing ), self::error( $this->send( $this->item( $values ), $draft ) ) );
		$this->assertSame( array( 'draft', array(), array() ), News::stored( $draft ) );
		$this->assertSame( 'Before', get_post( $draft )->post_content );
	}

	public function test_a_draft_may_be_incomplete(): void {
		$this->log_in();
		$response = $this->send( array( 'content' => 'Text', 'urgent' => true, 'sender' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$this->assertSame( 201, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
		$data = $response->get_data();
		$this->assertSame( array( 'draft', '', '', array(), true, '', '' ), array( $data['status'], $data['sender'], $data['sender_name'], $data['audience'], $data['urgent'], $data['end'], $data['end_gmt'] ) );
		$this->assertSame( array( 400, 'end' ), self::error( $this->send( array( 'end' => 'x' ), $data['id'] ) ), 'But what is no date is none.' );
		$this->assertSame( 200, $this->send( array( 'urgent' => false, 'title' => 'New' ), $data['id'] )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$this->assertSame( array( 400, 'sender' ), self::error( $this->send( array( 'status' => 'publish' ), $data['id'] ) ) );
		$this->assertSame( 200, $this->send( $this->item(), $data['id'] )->get_status() );
		$this->assertSame( 'publish', get_post( $data['id'] )->post_status );
		$this->assertSame( array( 400, 'sender' ), self::error( $this->send( array( 'sender' => '' ), $data['id'] ) ), 'A sender is not taken away.' );
	}

	public function test_only_whoever_may_write_to_all_of_them_saves(): void {
		$this->log_in();
		$count = $this->count_items();
		foreach ( array(
			'another sender'        => $this->item( array( 'sender' => "department-{$this->departments[1]}" ) ),
			'the organization'      => $this->item( array( 'sender' => 'organization' ) ),
			'human resources'       => $this->item( array( 'sender' => 'human_resources' ) ),
			'another department'    => $this->item( array( 'audience' => $this->rules( 0, 1 ) ) ),
			'the whole one'         => $this->item( array( 'audience' => $this->rules() ) ),
			'also as a draft'       => $this->item( array( 'audience' => $this->rules( 0, 1 ), 'status' => 'draft' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
			'sender of others only' => array( 'sender' => 'organization' ),
		) as $name => $values ) {
			$this->assertSame( 403, $this->send( $values )->get_status(), $name );
		}
		$this->assertSame( $count, $this->count_items() );

		$this->log_in( 'human_resources', null );
		$this->assertSame( 403, $this->send( $this->item() )->get_status(), 'Human resources write in their own name only.' );
		$this->assertSame( 201, $this->send( $this->item( array( 'sender' => 'human_resources', 'audience' => $this->rules() ) ) )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		wp_set_current_user( Grants::person() );
		$this->assertSame( 403, $this->send( $this->item() )->get_status() );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->send( $this->item() )->get_status() );
	}

	/**
	 * A new text is out at once. Whoever should not get it any more must be gone before, and whoever is new comes after.
	 */
	public function test_a_new_text_reaches_nobody_it_is_not_meant_for(): void {
		$sales   = "departments-{$this->departments[0]}";
		$it      = "departments-{$this->departments[1]}";
		$post_id = News::add( 'organization', array( $sales, 'organization' ), array( 'post_content' => 'Old' ) );
		$this->log_in( 'administrator', null );
		list( $notes ) = $this->watch();
		$response      = $this->send( array( 'content' => 'New', 'audience' => $this->rules( 0, 1 ) ), $post_id ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
		$this->assertSame( 200, $response->get_status() );
		$this->assertSame( array( array( 'publish', 'New', array( 'organization' ), array( $sales ), null ) ), $notes() );
		$this->assertSame( array( 'publish', array( 'organization' ), array( $sales, $it ) ), News::stored( $post_id ) );

		// Nobody is left in between, and that is right.
		$this->assertSame( 200, $this->send( array( 'content' => 'Newer', 'audience' => $this->rules() ), $post_id )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
		$this->assertSame( array(), $notes()[1][3] );
		$this->assertSame( array( 'publish', array( 'organization' ), array( 'organization' ) ), News::stored( $post_id ) );
	}

	public function test_a_refused_change_leaves_what_is_out_as_it_was(): void {
		$sales   = "departments-{$this->departments[0]}";
		$post_id = News::add( "department-{$this->departments[0]}", array( $sales ), array( 'post_content' => 'Old' ) );
		$this->log_in();
		foreach ( array(
			'title'    => array( 'title' => '' ),
			'audience' => array( 'audience' => array() ),
			'end'      => array( 'urgent' => true ),
		) as $name => $values ) {
			$this->assertSame( array( 400, $name ), self::error( $this->send( array( 'content' => 'New' ) + $values, $post_id ) ) );
		}
		$this->assertSame( 403, $this->send( array( 'content' => 'New', 'audience' => $this->rules( 1 ) ), $post_id )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
		$this->assertSame( array( 'publish', array( "department-{$this->departments[0]}" ), array( $sales ) ), News::stored( $post_id ) );
		$this->assertSame( 'Old', get_post( $post_id )->post_content );
	}

	/**
	 * One after the other, each of the two would be refused.
	 */
	public function test_sender_and_audience_change_together(): void {
		$sales   = $this->departments[0];
		$user_id = $this->log_in( 'human_resources', null );
		Grants::add( $user_id, 'editor', Scope::department( $sales ) );
		$post_id = News::add( 'human_resources', array( 'organization' ) );
		$this->assertSame( 403, $this->send( array( 'sender' => "department-$sales" ), $post_id )->get_status(), 'Sales may not write to everybody.' );
		$this->assertSame( 200, $this->send( array( 'sender' => "department-$sales", 'audience' => $this->rules( 0 ) ), $post_id )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
		$this->assertSame( array( 'publish', array( "department-$sales" ), array( "departments-$sales" ) ), News::stored( $post_id ) );
		$this->assertSame( 403, $this->send( array( 'audience' => $this->rules() ), $post_id )->get_status() );
		$this->assertSame( 200, $this->send( array( 'sender' => 'human_resources', 'audience' => $this->rules() ), $post_id )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
		$this->assertSame( array( 'publish', array( 'human_resources' ), array( 'organization' ) ), News::stored( $post_id ) );
	}

	public function test_a_right_that_is_lost_while_it_is_saved_leaves_a_draft(): void {
		$user_id = $this->log_in();
		$take    = static function () use ( $user_id ): void {
			$GLOBALS['wpdb']->delete( \IntraPress\Database\Schema::table( 'grants' ), array( 'user_id' => $user_id ) );
			Access::forget();
		};
		add_action( 'rest_after_insert_' . Post_Type::NAME, $take );
		$response = $this->send( $this->item() );
		$this->assertSame( 403, $response->get_status() );
		$this->assertStringEndsWith( 'It is saved as a draft.', $response->get_data()['message'] );
		$this->assertSame( 0, did_action( 'publish_' . Post_Type::NAME ) );
		$found = get_posts( array( 'post_type' => Post_Type::NAME, 'post_status' => 'any', 'author' => $user_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question.
		$this->assertSame( array( 'draft' ), array_column( $found, 'post_status' ) );
	}

	/**
	 * WordPress lets a scheduled post out by itself if its date is moved into the past, before sender and audience of the same request are stored.
	 */
	public function test_an_item_that_is_scheduled(): void {
		$sales = $this->departments[0];
		$this->log_in();
		$created = $this->send( $this->item( array( 'date_gmt' => '2199-01-01T08:00:00' ) ) );
		$this->assertSame( array( 201, 'future', '2199-01-01T08:00:00' ), array( $created->get_status(), $created->get_data()['status'], $created->get_data()['date_gmt'] ) );
		$post_id = $created->get_data()['id'];
		$this->assertSame( array( 400, 'end' ), self::error( $this->send( array( 'end_gmt' => '2198-01-01T00:00:00' ), $post_id ) ) );
		$this->assertSame( 'future', $this->send( array( 'content' => 'New' ), $post_id )->get_data()['status'] );

		$post = get_post( $post_id );
		Grants::add( get_current_user_id(), 'editor', Scope::department( $this->departments[1] ) );
		list( $notes ) = $this->watch();
		$response      = $this->send( array( 'date_gmt' => '2026-01-01T08:00:00', 'content' => 'Now', 'audience' => $this->rules( 1 ) ), $post_id ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
		$this->assertSame( array( 200, 'publish', '2026-01-01T08:00:00' ), array( $response->get_status(), $response->get_data()['status'], $response->get_data()['date_gmt'] ) );
		$this->assertSame(
			array(
				// A draft, so those it was meant for until now do not see the new text.
				array( 'draft', 'Now', array( "department-$sales" ), array( "departments-$sales" ), null ),
				array( 'publish', 'Now', array( "department-$sales" ), array( "departments-{$this->departments[1]}" ), null ),
			),
			$notes()
		);
		$this->assertSame( 'New', $post->post_content );
	}

	/**
	 * The block editor sends `null` for "Now". If that got lost, the item would be scheduled again.
	 */
	public function test_a_date_can_be_taken_away(): void {
		$this->log_in();
		$post_id = $this->send( $this->item( array( 'status' => 'draft', 'date' => '2199-01-01T08:00:00' ) ) )->get_data()['id']; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$this->assertSame( '2199-01-01 08:00:00', get_post( $post_id )->post_date );
		$this->assertSame( 'publish', $this->send( array( 'date' => null, 'status' => 'publish' ), $post_id )->get_data()['status'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
		$this->assertLessThan( 60, abs( time() - (int) strtotime( get_post( $post_id )->post_date_gmt . ' UTC' ) ) );
	}

	public function test_an_item_that_is_out_can_be_ended_now(): void {
		$this->log_in();
		$post_id = $this->send( $this->item() )->get_data()['id'];
		$now     = Details::moment( time() );
		$this->assertSame( 200, $this->send( array( 'end_gmt' => mysql_to_rfc3339( $now ) ), $post_id )->get_status() );
		$this->assertTrue( Details::of( $post_id )->is_over_at( time() ) );
		$this->assertSame( 200, $this->send( array( 'content' => 'Correction' ), $post_id )->get_status(), 'It can still be corrected.' );
		$this->assertSame( 'private', $this->send( array( 'status' => 'private' ), $post_id )->get_data()['status'] );
		$this->assertSame( '', $this->send( array( 'end' => '' ), $post_id )->get_data()['end_gmt'] );
	}

	public function test_the_end_is_in_the_time_of_the_site(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->log_in();
		$data = $this->send( $this->item( array( 'end' => '2199-07-01T12:00:00' ) ) )->get_data();
		$this->assertSame( array( '2199-07-01T12:00:00', '2199-07-01T10:00:00' ), array( $data['end'], $data['end_gmt'] ) );
		$data = $this->send( array( 'end' => '2199-07-01T12:00:00Z' ), $data['id'] )->get_data();
		$this->assertSame( array( '2199-07-01T14:00:00', '2199-07-01T12:00:00' ), array( $data['end'], $data['end_gmt'] ) );
	}

	public function test_readers_see_the_sender_and_not_the_audience(): void {
		$sales   = $this->departments[0];
		$post_id = News::add( "department-$sales", array( "departments-$sales" ), details: new Details( true, false, '2199-12-31 22:59:00' ) );
		$reader  = Grants::person();
		Assignments::add( $reader, array( 'department' => $sales ) );
		wp_set_current_user( $reader );
		foreach ( array( $this->send( array(), $post_id, 'GET' )->get_data(), $this->send( array(), '', 'GET' )->get_data()[0] ) as $data ) {
			$this->assertSame( array( 'Sales', true, false, '2199-12-31T22:59:00' ), array( $data['sender_name'], $data['urgent'], $data['pinned'], $data['end_gmt'] ) );
			$this->assertSame( array(), array_intersect_key( $data, array_flip( array( 'audience', 'sender' ) ) ) );
		}
		$this->assertSame( array( 'id' => $post_id, 'urgent' => true ), $this->send( array( '_fields' => 'id,urgent' ), $post_id, 'GET' )->get_data() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$this->assertSame( 403, $this->send( array( 'title' => 'x' ), $post_id )->get_status() );
		$this->assertSame( 403, $this->send( array(), $post_id, 'DELETE' )->get_status() );
	}

	/**
	 * The text as it was written has comments of the author that no page shows, and the audience says who else has it. WordPress 6.7 gives both to everybody who may read an item, if they may change any other.
	 */
	public function test_a_list_for_editing_has_only_what_somebody_may_change(): void {
		list( $sales, $it ) = $this->departments;
		$head               = Grants::person( 'head_of_department', Scope::department( $sales ) );
		Assignments::add( $head, array( 'department' => $sales ) );
		// One stands before and one after the item that the person may change.
		$add    = static fn ( string $day, int $department, string $text ): int => News::add( "department-$department", array_unique( array( "departments-$sales", "departments-$department" ) ), array( 'post_content' => $text, 'post_date' => "2026-03-$day 12:00:00" ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$others = array( $add( '03', $it, '<!-- For the author only -->' ), $add( '01', $it, '<!-- For the author only -->' ) );
		$own    = $add( '02', $sales, '<!-- wp:latest-posts /-->' );
		wp_set_current_user( $head );
		$ids = fn ( array $values ): array => wp_list_pluck( (array) $this->send( $values, '', 'GET' )->get_data(), 'id' );
		$this->assertEqualsCanonicalizing( array( $own, ...$others ), $ids( array( 'section' => 'own_area' ) ) );
		$this->assertSame( array( $own ), $ids( array( 'context' => 'edit' ) ) );
		$this->assertSame( 200, $this->send( array(), $others[0], 'GET' )->get_status(), 'Somebody can still read it afterwards.' );
		$this->assertSame( array( $own ), $ids( array( 'context' => 'edit', 'section' => 'own_area' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		// What a plugin asks for in between is answered as if it had been asked for alone, also by WordPress, which lets the same controller say who may read the comments.
		$comments = new WP_REST_Request( 'GET', '/wp/v2/comments' );
		$comments->set_query_params( array( 'post' => $others[0] ) );
		$ask    = fn (): array => array( $this->send( array(), $others[0], 'GET' )->get_status(), rest_do_request( $comments )->get_status(), count( $ids( array() ) ) );
		$alone  = $ask();
		$inside = null;
		$filter = function ( mixed $same ) use ( &$inside, $ask ): mixed {
			if ( null === $inside ) {
				$inside = array();
				$inside = $ask();
			}
			return $same;
		};
		$this->assertSame( array( 200, 200, 3 ), $alone );
		foreach ( array( 'rest_' . Post_Type::NAME . '_query', 'posts_results', 'the_posts', 'rest_prepare_' . Post_Type::NAME ) as $hook ) {
			$inside = null;
			add_filter( $hook, $filter );
			$this->assertSame( array( $own ), $ids( array( 'context' => 'edit' ) ), $hook );
			$this->assertSame( $alone, $inside, $hook );
			remove_filter( $hook, $filter );
		}
		// A plugin can add items by their IDs, as WordPress takes them.
		$added  = $add( '04', $sales, 'Added' );
		$filter = static fn (): array => array( $added, $others[0], (string) $own );
		add_filter( 'the_posts', $filter );
		$this->assertSame( array( $added, $own ), $ids( array( 'context' => 'edit' ) ) );
		remove_filter( 'the_posts', $filter );
		wp_delete_post( $added, true );
		// What the text of an item asks for while the list is made is asked for on its own.
		$inside = null;
		add_filter(
			'render_block_core/latest-posts',
			function ( string $html ) use ( &$inside, $ids, $others ): string {
				if ( null === $inside ) {
					// The answers have the same text again.
					$inside = array();
					$inside = array( $ids( array() ), $this->send( array(), $others[0], 'GET' )->get_status() );
				}
				return $html;
			}
		);
		$this->assertSame( array( $own ), $ids( array( 'context' => 'edit' ) ) );
		$this->assertEqualsCanonicalizing( array( $own, ...$others ), $inside[0] );
		$this->assertSame( 200, $inside[1] );
		$this->assertEqualsCanonicalizing( array( $own, ...$others ), $ids( array() ) );
	}

	/**
	 * Another plugin can put contents into the list of another type, whose controller comes from WordPress. In 6.7 that one gives the text as it was written to everybody who may read a content.
	 */
	public function test_a_list_of_another_type_has_no_text_of_what_somebody_may_only_read(): void {
		list( $sales, $it ) = $this->departments;
		$author             = Grants::person( 'head_of_department', Scope::department( $sales ), array( 'role' => 'author' ) );
		Grants::add( $author, 'human_resources' );
		Assignments::add( $author, array( 'department' => $sales ) );
		$own      = News::add( "department-$sales", array( "departments-$sales" ) );
		$other    = News::add( "department-$it", array( "departments-$sales" ) );
		$location = Locations::add();
		self::factory()->post->create( array( 'post_author' => $author ) );
		self::factory()->post->create();
		wp_set_current_user( $author );
		$this->assertTrue( current_user_can( 'read_post', $other ) && current_user_can( 'read_post', $location ) );
		$ids  = static function (): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/posts' );
			$request->set_query_params( array( 'context' => 'edit' ) );
			return wp_list_pluck( (array) rest_do_request( $request )->get_data(), 'id' );
		};
		$ours = array( Posts_Controller::class, 'keep_editable' );
		remove_filter( 'the_posts', $ours, PHP_INT_MAX );
		$posts = $ids();
		add_filter( 'the_posts', $ours, PHP_INT_MAX, 2 );
		$this->assertNotEmpty( $posts );
		$this->assertSame( $posts, $ids(), 'Posts stay as WordPress has them.' );
		// Another plugin lets no filter into its list, or adds an object of its own.
		$none = static fn ( array $vars ): array => array( 'suppress_filters' => true ) + $vars; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- A test.
		$hide = static fn ( string $where ): string => "$where AND 1 = 0";
		add_filter( 'rest_post_query', $none );
		add_filter( 'posts_where', $hide );
		$this->assertSame( $posts, $ids(), 'No filter comes into a list of posts.' );
		remove_filter( 'posts_where', $hide );
		remove_filter( 'rest_post_query', $none );
		$found  = null;
		$change = static fn ( array $found ): array => array_map( static fn ( \WP_Post $post ): object => (object) ( array( 'post_title' => 'Translated' ) + $post->to_array() ), $found );
		$look   = static function ( array $posts ) use ( &$found ): array {
			$found = $posts;
			return $posts;
		};
		add_filter( 'the_posts', $change );
		add_filter( 'the_posts', $look, PHP_INT_MAX );
		$ids();
		$this->assertSame( array( 'Translated' ), array_values( array_unique( array_column( $found, 'post_title' ) ) ) );
		remove_filter( 'the_posts', $look, PHP_INT_MAX );
		remove_filter( 'the_posts', $change );
		foreach ( array( array( 'post', Post_Type::NAME, Location_Type::NAME ), Location_Type::NAME ) as $types ) {
			foreach ( array( false, true ) as $without_filters ) {
				$filter = static fn ( array $vars ): array => array( 'post_type' => $types, 'suppress_filters' => $without_filters ) + $vars; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- A test.
				add_filter( 'rest_post_query', $filter );
				$this->assertEqualsCanonicalizing( is_array( $types ) ? array( $own, ...$posts ) : array(), $ids() );
				remove_filter( 'rest_post_query', $filter );
			}
		}
	}

	/**
	 * Whoever wrote an item sees it. Another author is a way to show it to somebody it is not meant for.
	 */
	public function test_nobody_chooses_another_author(): void {
		$other   = Grants::person();
		$user_id = $this->log_in( 'head_of_department' );
		$post_id = $this->send( $this->item( array( 'author' => $other ) ) )->get_data()['id'];
		$this->assertSame( $user_id, (int) get_post( $post_id )->post_author );
		wp_update_post( array( 'ID' => $post_id, 'post_author' => $other ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( $user_id, (int) get_post( $post_id )->post_author, 'Nor on another way.' );
		$request = new WP_REST_Request( 'GET', '/wp/v2/users' );
		$request->set_param( 'who', 'authors' );
		$this->assertSame( 403, rest_do_request( $request )->get_status(), 'The list of authors is not theirs.' );

		$this->log_in( 'administrator', null );
		wp_update_post( array( 'ID' => $post_id, 'post_author' => $other ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( $other, (int) get_post( $post_id )->post_author, 'Other code can do it for those with the right for everything.' );
	}

	/**
	 * The text was stored with the old status, and after that came the new audience and the new status.
	 */
	public function test_a_new_text_waits_for_the_new_status(): void {
		$sales = $this->departments[0];
		$this->log_in( 'administrator', null );
		foreach ( array(
			'private' => array(),
			'future'  => array( 'date_gmt' => '2199-01-01T00:00:00' ),
		) as $status => $values ) {
			foreach ( array( $this->rules( 1 ), $this->rules( 0, 1 ) ) as $rules ) {
				$post_id       = News::add( "department-$sales", array( "departments-$sales" ), array( 'post_content' => 'Old' ) );
				list( $notes ) = $this->watch();
				$response      = $this->send( array( 'content' => 'New', 'status' => $status, 'audience' => $rules ) + $values, $post_id ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
				$this->assertSame( array( 200, $status ), array( $response->get_status(), $response->get_data()['status'] ) );
				$this->assertSame( array( 'draft', $status ), array_column( $notes(), 0 ) );
				$this->assertSame( array( $status, array( "department-$sales" ), array_map( static fn ( array $rule ): string => "departments-{$rule['department']}", $rules ) ), News::stored( $post_id ) );
			}
		}
	}

	public function test_an_item_that_is_over_can_still_be_made_private(): void {
		$this->log_in( 'administrator', null );
		$post_id = News::add();
		( new Details( end: Details::moment( time() - DAY_IN_SECONDS ) ) )->store( $post_id );
		$this->assertSame( 200, $this->send( array( 'status' => 'private' ), $post_id )->get_status() );
		$this->assertSame( 'private', get_post_status( $post_id ) );
	}

	public function test_no_item_is_scheduled_for_a_moment_after_its_end(): void {
		$this->log_in( 'administrator', null );
		$day     = static fn ( int $days ): string => str_replace( ' ', 'T', Details::moment( time() + $days * DAY_IN_SECONDS ) );
		$post_id = News::add( details: new Details( end: Details::moment( time() + 5 * DAY_IN_SECONDS ) ) );
		foreach ( array( 'publish', 'future' ) as $status ) {
			$this->assertSame( $status, get_post_status( $post_id ) );
			$this->assertSame( array( 400, 'end' ), self::error( $this->send( array( 'status' => 'future', 'date_gmt' => $day( 7 ) ), $post_id ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
			$this->assertSame( 200, $this->send( array( 'status' => 'future', 'date_gmt' => $day( 3 ) ), $post_id )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
		}
		$response = $this->send( array( 'date_gmt' => $day( 7 ), 'end_gmt' => $day( 9 ) ), $post_id ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
		$data     = $response->get_data();
		$this->assertSame( array( 200, 'future', $day( 7 ), $day( 9 ) ), array( $response->get_status(), $data['status'], $data['date_gmt'], $data['end_gmt'] ), 'Both together.' );
	}

	/**
	 * WordPress stores the custom fields of others after the text, and stops if one is refused. The item had lost its audience by then.
	 */
	public function test_a_custom_field_that_is_refused_takes_no_audience_away(): void {
		register_post_meta( Post_Type::NAME, 'colour', array( 'show_in_rest' => true, 'single' => true, 'type' => 'string', 'auth_callback' => '__return_false' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One field.
		$GLOBALS['wp_rest_server'] = null;
		$sales                     = $this->departments[0];
		$post_id                   = News::add( "department-$sales", array( "departments-$sales" ) );
		$this->log_in( 'administrator', null );
		$values   = array( 'content' => 'New', 'audience' => $this->rules( 1 ), 'meta' => array( 'colour' => 'red' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
		$response = $this->send( $values, $post_id );
		$this->assertSame( array( 403, 'rest_cannot_update' ), array( $response->get_status(), $response->get_data()['code'] ) );
		$this->assertStringNotContainsString( 'draft', $response->get_data()['message'] );
		$this->assertSame( array( 'publish', array( "department-$sales" ), array( "departments-{$this->departments[1]}" ) ), News::stored( $post_id ) );

		$response = $this->send( array( 'status' => 'private' ) + $values, $post_id );
		$this->assertSame( 403, $response->get_status() );
		$this->assertStringEndsWith( 'It is saved as a draft.', $response->get_data()['message'] );
		$this->assertSame( 'draft', get_post_status( $post_id ) );
	}

	/**
	 * WordPress has one controller for all requests to a route.
	 */
	public function test_a_request_within_a_request_stores_its_own_item(): void {
		$this->log_in();
		$inner = 0;
		$send  = function () use ( &$inner ): void {
			if ( 0 === $inner ) {
				$inner = -1;
				$inner = $this->send( $this->item( array( 'title' => 'Inner' ) ) )->get_data()['id'];
			}
		};
		foreach ( array( 'rest_insert_', 'rest_pre_insert_' ) as $hook ) {
			$inner = 0;
			$look  = static function ( mixed $value ) use ( $send ): mixed {
				$send();
				return $value;
			};
			add_filter( $hook . Post_Type::NAME, $look );
			$data = $this->send( $this->item( array( 'title' => 'Outer' ) ) )->get_data();
			remove_filter( $hook . Post_Type::NAME, $look );
			$this->assertSame( array( 'publish', 'Outer' ), array( $data['status'], $data['title']['raw'] ), $hook );
			$this->assertSame( array( 'publish', 'Inner' ), array( get_post_status( $inner ), get_post( $inner )->post_title ) );
			$this->assertSame( News::stored( $inner ), News::stored( $data['id'] ) );
		}
	}

	public function test_the_trash(): void {
		$this->log_in();
		$post_id = $this->send( $this->item() )->get_data()['id'];
		$this->assertSame( 'trash', $this->send( array(), $post_id, 'DELETE' )->get_data()['status'] );
		$this->assertSame( 'publish', $this->send( array( 'status' => 'publish' ), $post_id )->get_data()['status'] );
		$this->send( array(), $post_id, 'DELETE' );
		add_filter( 'map_meta_cap', static fn ( array $caps, string $cap ): array => 'delete_post' === $cap ? array( 'do_not_allow' ) : $caps, 10, 2 );
		$this->assertSame( 403, $this->send( array( 'status' => 'publish', 'title' => 'New' ), $post_id )->get_status(), 'Whoever may not delete it does not take it out either.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( 'trash', 'Trade fair' ), array( get_post( $post_id )->post_status, get_post( $post_id )->post_title ), 'Nothing of it is stored.' );
	}

	/**
	 * The autosave of a draft by whoever wrote it writes the draft itself, with the status that was sent.
	 */
	public function test_an_autosave_lets_nothing_out(): void {
		$user_id = $this->log_in();
		$draft   = News::add( '', array(), array( 'post_status' => 'draft', 'post_author' => $user_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$this->assertSame( 200, $this->send( array( 'title' => 'Autosave', 'status' => 'publish' ), "$draft/autosaves" )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$this->assertSame( array( 'draft', 'Autosave' ), array( get_post( $draft )->post_status, get_post( $draft )->post_title ) );
		$this->assertSame( 200, $this->send( array(), "$draft/autosaves", 'GET' )->get_status() );

		$post_id = $this->send( $this->item() )->get_data()['id'];
		$this->assertSame( 200, $this->send( array( 'title' => 'Later', 'content' => 'Later' ), "$post_id/autosaves" )->get_status() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$this->assertSame( 'Trade fair', get_post( $post_id )->post_title );
		$this->log_in( 'editor', 1 );
		foreach ( array( 'POST', 'GET' ) as $method ) {
			$this->assertSame( $this->send( array(), '99999999/autosaves', $method )->get_data(), $this->send( array(), "$post_id/autosaves", $method )->get_data(), 'It is as if it did not exist.' );
		}
		wp_set_current_user( 0 );
		$this->assertSame( array( 401, 401 ), array( $this->send( array(), "$post_id/autosaves", 'GET' )->get_status(), $this->send( array(), '99999999/autosaves', 'GET' )->get_status() ) );
	}

	/**
	 * WordPress does not look whether the controller has refused what was sent, and would answer that it is stored.
	 */
	public function test_an_autosave_that_is_refused_says_so(): void {
		$user_id = $this->log_in();
		$draft   = News::add( '', array(), array( 'post_status' => 'draft', 'post_author' => $user_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$out     = $this->send( $this->item() )->get_data()['id'];
		$long    = array(
			'title'   => str_repeat( 'x', 16384 ),
			'content' => 'What somebody has written since.',
		);
		foreach ( array( $draft, $out ) as $post_id ) {
			$before = get_post( $post_id )->post_content;
			$this->assertSame( array( 400, 'title' ), self::error( $this->send( $long, "$post_id/autosaves" ) ) );
			$this->assertSame( array(), wp_get_post_autosave( $post_id, $user_id ) ? array( 'an autosave' ) : array() );
			$this->assertSame( $before, get_post( $post_id )->post_content );
			$this->assertSame( 200, $this->send( array( 'title' => 'Short' ) + $long, "$post_id/autosaves" )->get_status() );
		}
	}

	public function test_what_cannot_be_stored_is_an_error_of_the_request(): void {
		$this->log_in();
		$this->assertSame( array( 400, 'title' ), self::error( $this->send( $this->item( array( 'title' => str_repeat( 'x', 16384 ) ) ) ) ) );
		$break    = static fn ( mixed $check, int $id, string $key ): mixed => Field::Pinned->key() === $key ? false : $check;
		add_filter( 'update_post_metadata', $break, 10, 3 );
		$response = $this->send( $this->item( array( 'pinned' => true ) ) );
		$this->assertSame( array( 500, 'intrapress_news_unwritten' ), array( $response->get_status(), $response->get_data()['code'] ) );
		$this->assertSame( 0, did_action( 'publish_' . Post_Type::NAME ), 'It does not go live without it.' );
	}
}
