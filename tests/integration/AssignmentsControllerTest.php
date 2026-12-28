<?php
/**
 * Tests for the assignments in the REST API.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignment;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Query_Count;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Covers what `RestGuardTest` does not: what comes out, who may read what, and transfers.
 *
 * @covers \IntraPress\REST\Assignments_Controller
 */
final class AssignmentsControllerTest extends WP_UnitTestCase {

	private const ROUTE = '/intrapress/v1/assignments';

	/**
	 * Person with an assignment.
	 *
	 * @var int
	 */
	private int $ann;

	/**
	 * Assignment of the person.
	 *
	 * @var Assignment
	 */
	private Assignment $it;

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
		$this->ann                 = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		$this->it                  = Assignments::add(
			$this->ann,
			array(
				'department' => Departments::add(),
				'first_day'  => '2020-01-01',
				'last_day'   => '2198-12-31',
			)
		);
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Sends a request.
	 *
	 * @param string               $method Method.
	 * @param string               $path   What comes after the route.
	 * @param array<string, mixed> $body   Parameters.
	 * @return WP_REST_Response
	 */
	private function send( string $method, string $path = '', array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, self::ROUTE . $path );
		if ( 'GET' === $method ) {
			$request->set_query_params( $body );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		return rest_do_request( $request );
	}

	public function test_everybody_reads_their_own_and_nobody_that_of_others(): void {
		$other = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		foreach ( array(
			$this->ann => 200,
			$other     => 403,
			0          => 401,
		) as $user_id => $status ) {
			wp_set_current_user( $user_id );
			$answers = array(
				$this->send( 'GET', '/' . $this->it->id ),
				$this->send( 'GET', '', array( 'user' => $this->ann ) ),
			);
			$this->assertSame( array( $status, $status ), array_map( static fn ( WP_REST_Response $answer ): int => $answer->get_status(), $answers ), "User $user_id" );
		}
		wp_set_current_user( $other );
		$this->assertEquals( $this->send( 'GET', '/999999' )->get_data(), $this->send( 'GET', '/' . $this->it->id )->get_data(), 'Whether it exists is not told.' );
		$this->assertSame( '0', $this->send( 'GET', '', array( 'user' => $other ) )->get_headers()['X-WP-Total'] );

		wp_set_current_user( $this->ann );
		foreach ( array(
			$this->send( 'GET' ),
			$this->send( 'GET', '', array( 'user' => 0 ) ),
			$this->send( 'GET', '', array( 'user' => array( $this->ann, $other ) ) ),
			$this->send( 'POST', '/' . $this->it->id, array( 'last_day' => '' ) ),
			$this->send( 'DELETE', '/' . $this->it->id, array( 'force' => true ) ),
			$this->send(
				'POST',
				'',
				array(
					'user'      => $this->ann,
					'first_day' => '2020-01-01',
				)
			),
		) as $answer ) {
			$this->assertContains( $answer->get_status(), array( 400, 403 ) );
		}
		$this->assertSame( array( "{$this->it->department_id} at 0 as 0: 2020-01-01 to 2198-12-31" ), Assignments::of( $this->ann ) );
	}

	public function test_it_is_added_changed_and_deleted(): void {
		$place  = Locations::add();
		$answer = $this->send(
			'POST',
			'',
			array(
				'user'      => $this->ann,
				'location'  => $place,
				'first_day' => '2027-01-01',
			)
		);
		$data   = $answer->get_data();
		$this->assertSame( 201, $answer->get_status() );
		$this->assertStringEndsWith( "/assignments/{$data['id']}", $answer->get_headers()['Location'] );
		$this->assertSame(
			array(
				'user'          => $this->ann,
				'department'    => 0,
				'location'      => $place,
				'position'      => 0,
				'main_task'     => false,
				'first_day'     => '2027-01-01',
				'last_day'      => '',
				'starts_at_gmt' => '2027-01-01T00:00:00',
				'ends_at_gmt'   => null,
			),
			array_diff_key(
				$data,
				array(
					'id'     => 0,
					'status' => 0,
				)
			)
		);
		$changed = $this->send( 'PATCH', "/{$data['id']}", array( 'last_day' => '2027-01-31' ) )->get_data();
		$this->assertSame( array( '2027-01-01', '2027-01-31', '2027-02-01T00:00:00' ), array( $changed['first_day'], $changed['last_day'], $changed['ends_at_gmt'] ) );
		$this->assertSame( '', $this->send( 'PATCH', "/{$data['id']}", array( 'last_day' => '' ) )->get_data()['last_day'], 'Open again.' );

		$this->assertSame( 501, $this->send( 'DELETE', "/{$data['id']}" )->get_status() );
		$this->assertSame( $data['id'], $this->send( 'DELETE', "/{$data['id']}", array( 'force' => true ) )->get_data()['previous']['id'] );
		$this->assertSame( 404, $this->send( 'GET', "/{$data['id']}" )->get_status() );
		$this->assertSame( 404, $this->send( 'DELETE', "/{$data['id']}", array( 'force' => true ) )->get_status() );
	}

	public function test_a_refusal_names_the_field(): void {
		$answer = $this->send(
			'POST',
			'',
			array(
				'user'       => $this->ann,
				'department' => $this->it->department_id,
				'first_day'  => '2021-01-01',
			)
		);
		$this->assertSame( array( 409, array( 'first_day' ) ), array( $answer->get_status(), array_keys( $answer->get_data()['data']['params'] ) ) );
		$this->assertSame( 400, $this->send( 'PATCH', '/' . $this->it->id, array( 'user' => 1 ) )->get_status(), 'It stays with its person.' );
		$this->assertSame( 400, $this->send( 'PATCH', '/' . $this->it->id, array( 'last_day' => '31.12.2027' ) )->get_status() );
	}

	public function test_a_person_is_transferred_with_one_request(): void {
		$place  = Locations::add();
		$values = array(
			'user'      => $this->ann,
			'location'  => $place,
			'first_day' => '2021-01-01',
			'replaces'  => $this->it->id,
		);
		$this->assertSame( 400, $this->send( 'POST', '', array( 'user' => 1 ) + $values )->get_status(), 'That of another person.' );
		$this->assertSame( 400, $this->send( 'POST', '', array( 'replaces' => 999999 ) + $values )->get_status() );
		$this->assertSame( 201, $this->send( 'POST', '', $values )->get_status() );
		$sales = $this->it->department_id;
		$this->assertSame( array( "$sales at 0 as 0: 2020-01-01 to 2020-12-31", "$sales at $place as 0: 2021-01-01 to open" ), Assignments::of( $this->ann ) );
	}

	public function test_the_list_has_pages_filters_and_links(): void {
		$later = Assignments::add(
			$this->ann,
			array(
				'location'  => Locations::add(),
				'first_day' => '2199-01-01',
			)
		);
		$first = $this->send(
			'GET',
			'',
			array(
				'per_page' => 1,
				'orderby'  => 'first_day',
			)
		);
		$this->assertSame( array( '2', '2' ), array( $first->get_headers()['X-WP-Total'], $first->get_headers()['X-WP-TotalPages'] ) );
		$this->assertStringContainsString( 'rel="next"', $first->get_headers()['Link'] );
		$this->assertSame( array( $this->it->id ), array_column( $first->get_data(), 'id' ) );
		$this->assertArrayHasKey( 'wp:department', $first->get_data()[0]['_links'] );
		$this->assertSame( 400, $this->send( 'GET', '', array( 'page' => 99 ) )->get_status() );
		foreach ( array(
			array( 'status' => 'future' ),
			array( 'department' => 0 ),
			array( 'location' => $later->location_id ),
			array( 'user' => $this->ann ) + array( 'position' => 0 ) + array( 'department' => 0 ),
		) as $filter ) {
			$this->assertSame( array( $later->id ), array_column( $this->send( 'GET', '', $filter )->get_data(), 'id' ), (string) wp_json_encode( $filter ) );
		}
	}

	public function test_the_number_of_queries_does_not_grow(): void {
		$list = fn (): WP_REST_Response => $this->send( 'GET', '', array( 'per_page' => 100 ) );
		$few  = Query_Count::of( $list );
		foreach ( self::factory()->user->create_many( 10 ) as $person ) {
			Assignments::add( $person, array( 'department' => $this->it->department_id ) );
		}
		$this->assertSame( array(), Query_Count::grown( $few, Query_Count::of( $list ) ) );
	}
}
