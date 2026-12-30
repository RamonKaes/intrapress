<?php
/**
 * Tests for the REST API of locations and regions.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Locations\Field;
use IntraPress\Locations\Headquarters;
use IntraPress\Locations\Post_Type;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Tests\Support\Table_Audit;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Covers what the routes do. Who is refused, and what malformed values do, is held by `RestGuardTest`.
 *
 * @covers \IntraPress\REST\Locations_Controller
 * @covers \IntraPress\REST\Posts_Controller
 * @covers \IntraPress\REST\Revisions_Controller
 * @covers \IntraPress\REST\Terms_Controller
 * @covers \IntraPress\REST\Null_Parameters
 */
final class LocationsControllerTest extends WP_UnitTestCase {

	private const LOCATIONS = '/intrapress/v1/locations';
	private const REGIONS   = '/intrapress/v1/regions';

	public function set_up(): void {
		parent::set_up();
		Locations::restore_fields();
		$GLOBALS['wp_rest_server'] = null;
		wp_set_current_user( Grants::administrator() );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Sends a request with a body in JSON.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $body   Body.
	 * @return WP_REST_Response
	 */
	private function send( string $method, string $route, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		return rest_do_request( $request );
	}

	public function test_a_location_is_added_changed_and_read(): void {
		$meta     = array(
			'address'   => "O'Hare \\ 1\nOrt",
			'country'   => 'US',
			'time_zone' => 'America/Chicago',
			'languages' => array( 'en', 'es' ),
		);
		$region   = $this->send( 'POST', self::REGIONS, array( 'name' => 'Midwest' ) )->get_data()['id'];
		$response = $this->send(
			'POST',
			self::LOCATIONS,
			array(
				'title'   => 'Chicago',
				'status'  => 'publish',
				'meta'    => $meta,
				'regions' => array( $region ),
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$id = $response->get_data()['id'];

		$response = $this->send( 'PATCH', self::LOCATIONS . "/$id", array( 'meta' => array( 'country' => 'CA' ) ) );
		$this->assertSame( 200, $response->get_status() );
		$data = $this->send( 'GET', self::LOCATIONS . "/$id" )->get_data();
		$this->assertSame( array( 'Chicago', 'publish', array( $region ) ), array( $data['title']['rendered'], $data['status'], $data['regions'] ) );
		$this->assertEquals( array( 'country' => 'CA' ) + $meta, $data['meta'] );
		$this->assertArrayNotHasKey( 'password', $data );

		// Null takes a value away.
		$this->send( 'PATCH', self::LOCATIONS . "/$id", array( 'meta' => array( 'country' => null ) ) );
		$this->assertSame( '', Field::Country->of( $id ) );
	}

	/**
	 * Returns what is refused with 400, and the parameter that is named.
	 *
	 * @return array<string, array{array<string, mixed>, string}>
	 */
	public function data_refused(): array {
		return array(
			'no name'           => array( array( 'title' => ' ' ), 'title' ),
			'only tags'         => array( array( 'title' => '<b></b>' ), 'title' ),
			'too long'          => array( array( 'title' => str_repeat( 'x', 20000 ) ), 'title' ),
			'unknown country'   => array( array( 'meta' => array( 'country' => 'QQ' ) ), 'meta.country' ),
			'offset'            => array( array( 'meta' => array( 'time_zone' => 'UTC+2' ) ), 'meta.time_zone' ),
			'unknown language'  => array( array( 'meta' => array( 'languages' => array( 'qqq' ) ) ), 'meta.languages' ),
			'status of a post'  => array( array( 'status' => 'private' ), 'status' ),
			'date in the plans' => array( array( 'status' => 'future' ), 'status' ),
		);
	}

	/**
	 * A wrong value is refused with its name, and nothing is stored.
	 *
	 * @dataProvider data_refused
	 *
	 * @param array<string, mixed> $body      Body.
	 * @param string               $parameter Parameter that is named.
	 */
	public function test_a_wrong_value_is_refused_with_a_reason( array $body, string $parameter ): void {
		$id    = Locations::add(
			array(
				'country'   => 'DE',
				'languages' => array( 'de' ),
			)
		);
		$count = wp_count_posts( Post_Type::NAME );
		foreach ( array( self::LOCATIONS, self::LOCATIONS . "/$id" ) as $route ) {
			$response = $this->send( 'POST', $route, $body + array( 'title' => 'New' ) );
			$this->assertSame( 400, $response->get_status() );
			$this->assertSame( array( $parameter ), array_keys( $response->get_data()['data']['params'] ) );
		}
		$this->assertEquals( $count, wp_count_posts( Post_Type::NAME ) );
		$this->assertSame( array( 'Test Location', 'DE', array( 'de' ) ), array( get_post( $id )->post_title, Field::Country->of( $id ), Field::Languages->of( $id ) ) );
	}

	public function test_a_location_that_was_used_is_not_deleted_and_the_answer_says_why(): void {
		global $wpdb;
		$used   = Locations::add();
		$unused = Locations::add();
		Locations::assign( $used );

		$this->assertSame( 200, $this->send( 'DELETE', self::LOCATIONS . "/$used" )->get_status() );
		$this->assertSame( 'trash', get_post_status( $used ) );
		$response = $this->send( 'DELETE', self::LOCATIONS . "/$used", array( 'force' => true ) );
		$this->assertSame( array( 409, 'intrapress_location_in_use' ), array( $response->get_status(), $response->get_data()['code'] ) );

		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$response = $this->send( 'DELETE', self::LOCATIONS . "/$unused", array( 'force' => true ) );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( 500, $response->get_status() );

		$this->assertSame( 200, $this->send( 'DELETE', self::LOCATIONS . "/$unused", array( 'force' => true ) )->get_status() );
		$this->assertSame( array( 404, 404 ), array( $this->send( 'GET', self::LOCATIONS . "/$unused" )->get_status(), $this->send( 'DELETE', self::LOCATIONS . "/$unused", array( 'force' => true ) )->get_status() ) );
	}

	public function test_wrong_texts_of_a_region_are_refused(): void {
		$id = $this->send( 'POST', self::REGIONS, array( 'name' => 'North' ) )->get_data()['id'];
		foreach ( array( self::REGIONS, self::REGIONS . "/$id" ) as $route ) {
			foreach ( array( ' ', str_repeat( 'x', 201 ) ) as $name ) {
				$this->assertSame( 400, $this->send( 'POST', $route, array( 'name' => $name ) )->get_status() );
			}
		}
		$this->assertSame( 'North', get_term( $id )->name );
		$this->assertSame( 200, $this->send( 'POST', self::REGIONS . "/$id", array( 'name' => null ) )->get_status(), 'Null says nothing.' );
		$this->assertSame( 'North', get_term( $id )->name );
	}

	public function test_a_page_beyond_all_numbers_is_refused(): void {
		$this->assertSame( 400, $this->send( 'GET', self::REGIONS, array( 'page' => '99999999999999999999' ) )->get_status() );
		$this->assertSame( 200, $this->send( 'GET', self::REGIONS, array( 'page' => '99999999' ) )->get_status() );
	}

	public function test_deleting_a_region_keeps_its_locations(): void {
		$region = $this->send( 'POST', self::REGIONS, array( 'name' => 'North' ) )->get_data()['id'];
		$id     = Locations::add();
		wp_set_object_terms( $id, array( $region ), Post_Type::REGION );
		$this->assertSame( 200, $this->send( 'DELETE', self::REGIONS . "/$region", array( 'force' => true ) )->get_status() );
		$this->assertSame( 'publish', get_post_status( $id ) );
	}

	/**
	 * WordPress asks for the number of revisions of each post in a list, here as in `/wp/v2/posts`.
	 */
	public function test_more_locations_need_no_more_queries(): void {
		$region = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
		$add    = static function ( int $count ) use ( $region ): void {
			while ( $count-- > 0 ) {
				wp_set_object_terms( Locations::add( array( 'country' => 'DE' ), array( 'post_title' => "L$count" ) ), array( $region ), Post_Type::REGION );
			}
		};
		foreach ( array( self::LOCATIONS, self::REGIONS ) as $route ) {
			$run = fn (): WP_REST_Response => $this->send( 'GET', $route, array( 'per_page' => 100 ) );
			$add( 2 );
			$few = Query_Count::of( $run );
			$add( 50 );
			$grown = Query_Count::grown( $few, Query_Count::of( $run ) );
			$this->assertSame( array(), preg_grep( '/SELECT SQL_CALC_FOUND_ROWS \S+ FROM \S+ INNER JOIN \( SELECT \? AS intrapress_1 \) AS intrapress_1 ON \( .+ \) WHERE \?=\? AND \S+post_parent = \?/', $grown, PREG_GREP_INVERT ), $route );
		}
	}

	public function test_other_routes_keep_their_null(): void {
		$request = new WP_REST_Request( 'POST', '/wp/v2/posts' );
		$request->set_body_params( array( 'title' => null ) );
		apply_filters( 'rest_pre_dispatch', null, rest_get_server(), $request ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.

		$this->assertArrayHasKey( 'title', $request->get_params() );
	}

	public function test_a_head_of_location_changes_their_location_but_not_what_it_is_for_others(): void {
		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$munich  = Locations::add();
		$region  = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
		wp_set_current_user( Grants::person( 'head_of_location', Scope::location( $hamburg ) ) );
		$path = self::LOCATIONS . "/$hamburg";
		$this->assertSame( 200, $this->send( 'PATCH', $path, array( 'title' => 'Hamburg 2' ) + array( 'status' => 'publish' ) + array( 'meta' => array( 'country' => 'DE' ) ) )->get_status() );
		$this->assertSame( array( 'Hamburg 2', 'DE' ), array( get_the_title( $hamburg ), Field::Country->of( $hamburg ) ) );

		$refused = array(
			'draft'        => $this->send( 'PATCH', $path, array( 'status' => 'draft' ) ),
			'region'       => $this->send( 'PATCH', $path, array( 'regions' => array( $region ) ) ),
			'headquarters' => $this->send( 'PATCH', $path, array( Headquarters::NAME => true ) ),
			'deleted'      => $this->send( 'DELETE', $path ),
			'new'          => $this->send( 'POST', self::LOCATIONS, array( 'title' => 'New' ) ),
			'another'      => $this->send( 'PATCH', self::LOCATIONS . "/$munich", array( 'title' => 'Mine' ) ),
			'not there'    => $this->send( 'PATCH', self::LOCATIONS . '/987654', array( 'title' => 'Mine' ) ),
			'list'         => $this->send( 'GET', self::LOCATIONS ),
			'a revision'   => $this->send( 'GET', self::LOCATIONS . "/$munich/revisions" ),
		);
		$this->assertSame( array_fill_keys( array_keys( $refused ), 403 ), array_map( static fn ( WP_REST_Response $answer ): int => $answer->get_status(), $refused ) );
		$this->assertEquals( $refused['not there']->get_data(), $refused['another']->get_data(), 'Whether it exists is not told.' );
		$this->assertSame( 'publish', get_post_status( $hamburg ) );
		$this->assertSame( 200, $this->send( 'GET', "$path/revisions" )->get_status() );
	}

	/**
	 * WordPress asks the controller of a post whether somebody may read its comments, and takes what is published for public.
	 */
	public function test_comments_are_as_hidden_as_the_location(): void {
		$hamburg = Locations::add();
		$munich  = Locations::add();
		foreach ( array( $hamburg, $munich ) as $post_id ) {
			self::factory()->comment->create( array( 'comment_post_ID' => $post_id ) );
		}
		$ask = static function ( int $post_id ): array {
			$request = new WP_REST_Request( 'GET', '/wp/v2/comments' );
			$request->set_param( 'post', $post_id );
			$answer = rest_do_request( $request );

			return array( $answer->get_status(), 200 === $answer->get_status() ? count( $answer->get_data() ) : 0 );
		};
		wp_set_current_user( Grants::person( 'head_of_location', Scope::location( $hamburg ) ) );
		$this->assertSame( array( 200, 1 ), $ask( $hamburg ) );
		$this->assertSame( array( 403, 0 ), $ask( $munich ) );
		wp_set_current_user( 0 );
		$this->assertSame( array( 401, 0 ), $ask( $hamburg ) );
		$this->assertSame( array(), rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/comments' ) )->get_data(), 'Nor in a list of all.' );
	}

	/**
	 * WordPress asks for the right to assign each term that is sent, so not for one that is missing.
	 */
	public function test_a_head_of_location_neither_adds_a_region_nor_takes_one_away(): void {
		list( $north, $south ) = self::factory()->term->create_many( 2, array( 'taxonomy' => Post_Type::REGION ) );

		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$path    = self::LOCATIONS . "/$hamburg";
		$regions = static fn (): array => wp_get_object_terms( $hamburg, Post_Type::REGION, array( 'fields' => 'ids' ) );
		$this->assertSame( 200, $this->send( 'PATCH', $path, array( 'regions' => array( $north, $south ) ) )->get_status() );

		wp_set_current_user( Grants::person( 'head_of_location', Scope::location( $hamburg ) ) );
		foreach ( array( array(), array( $north ), array( $north, 987654 ), array( $north, $north ) ) as $some ) {
			$this->assertSame( 403, $this->send( 'PATCH', $path, array( 'regions' => $some ) )->get_status() );
			$this->assertEqualsCanonicalizing( array( $north, $south ), $regions() );
		}
		$same = $this->send(
			'PATCH',
			$path,
			array(
				'title'   => 'Hamburg 2',
				'regions' => array( $south, $north ),
			)
		);
		$this->assertSame( 200, $same->get_status(), 'What was read can be sent back.' );
		$this->assertSame( 'Hamburg 2', get_the_title( $hamburg ) );
		$this->assertEqualsCanonicalizing( array( $north, $south ), $regions() );
	}
}
