<?php
/**
 * Tests for the REST API of departments and positions.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments as Type;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Departments;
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
 * @covers \IntraPress\REST\Departments_Controller
 * @covers \IntraPress\REST\Positions_Controller
 * @covers \IntraPress\REST\Terms_Controller
 */
final class DepartmentsControllerTest extends WP_UnitTestCase {

	private const DEPARTMENTS = '/intrapress/v1/departments';
	private const POSITIONS   = '/intrapress/v1/positions';

	public function set_up(): void {
		parent::set_up();
		Departments::restore_fields();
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

	public function test_a_department_is_added_changed_and_read(): void {
		$location = Locations::add();
		$sales    = $this->send( 'POST', self::DEPARTMENTS, array( 'name' => 'Sales' ) )->get_data();
		$this->assertSame(
			array(
				'locations'   => array(),
				'inheritance' => true,
				'archived'    => false,
			),
			$sales['meta'],
			'Not stated yet, and inheritance is on.'
		);
		$response = $this->send(
			'POST',
			self::DEPARTMENTS,
			array(
				'name'   => 'Field Sales',
				'parent' => $sales['id'],
				'meta'   => array(
					'locations'   => array( $location ),
					'inheritance' => false,
				),
			)
		);
		$this->assertSame( 201, $response->get_status() );
		$id = $response->get_data()['id'];

		$this->assertSame( 200, $this->send( 'PATCH', self::DEPARTMENTS . "/$id", array( 'meta' => array( 'locations' => array( 0, $location ) ) ) )->get_status() );
		$data = $this->send( 'GET', self::DEPARTMENTS . "/$id" )->get_data();
		$this->assertSame( array( 'Field Sales', $sales['id'], array( 0 ), false ), array( $data['name'], $data['parent'], $data['meta']['locations'], $data['meta']['inheritance'] ) );

		// Null takes a value away.
		$this->send( 'PATCH', self::DEPARTMENTS . "/$id", array( 'meta' => array( 'locations' => null ) ) );
		$this->assertSame( array(), Department_Field::Locations->of( $id ) );
		$this->assertSame( array( $id ), array_column( $this->send( 'GET', self::DEPARTMENTS, array( 'parent' => $sales['id'] ) )->get_data(), 'id' ) );
	}

	public function test_a_wrong_value_is_refused_with_a_reason(): void {
		$parent = Departments::add( 'Sales' );
		$id     = Departments::add( 'Field Sales', $parent, array( 'locations' => array( 0 ) ) );
		$child  = Departments::add( 'Key Accounts', $id );
		$post   = self::factory()->post->create();
		$count  = wp_count_terms( array( 'taxonomy' => Type::NAME ) );
		foreach ( array(
			array( array( 'name' => ' ' ), 'name' ),
			array( array( 'name' => str_repeat( 'x', 201 ) ), 'name' ),
			array( array( 'parent' => 999999 ), 'parent' ),
			array( array( 'meta' => array( 'locations' => array( $post ) ) ), 'meta.locations' ),
			array( array( 'meta' => array( 'locations' => array( 999999 ) ) ), 'meta.locations' ),
		) as list( $body, $parameter ) ) {
			foreach ( array( self::DEPARTMENTS, self::DEPARTMENTS . "/$id" ) as $route ) {
				$response = $this->send( 'POST', $route, $body + array( 'name' => 'New' ) );
				$this->assertSame( 400, $response->get_status(), $parameter );
				$this->assertSame( array( $parameter ), array_keys( $response->get_data()['data']['params'] ) );
			}
		}
		foreach ( array( $id, $child ) as $loop ) {
			$this->assertSame( 400, $this->send( 'PATCH', self::DEPARTMENTS . "/$id", array( 'parent' => $loop ) )->get_status() );
		}
		$this->assertSame( $count, wp_count_terms( array( 'taxonomy' => Type::NAME ) ) );
		$this->assertSame( array( 'Field Sales', $parent, array( 0 ) ), array( get_term( $id )->name, get_term( $id )->parent, Department_Field::Locations->of( $id ) ) );
		// The same name under the same parent.
		$this->assertSame(
			400,
			$this->send(
				'POST',
				self::DEPARTMENTS,
				array(
					'name'   => 'Field Sales',
					'parent' => $parent,
				)
			)->get_status()
		);
	}

	public function test_what_is_in_use_is_not_deleted_and_the_answer_says_why(): void {
		global $wpdb;
		$parent   = Departments::add( 'Sales' );
		$child    = Departments::add( 'Field Sales', $parent );
		$position = Departments::add_position();
		Departments::assign( $child, $position );
		foreach ( array( self::DEPARTMENTS . "/$parent", self::DEPARTMENTS . "/$child", self::POSITIONS . "/$position" ) as $route ) {
			$response = $this->send( 'DELETE', $route, array( 'force' => true ) );
			$this->assertSame( array( 409, 'intrapress_term_in_use' ), array( $response->get_status(), $response->get_data()['code'] ) );
		}

		$unused   = Departments::add_position( 'Deputy' );
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$status = $this->send( 'DELETE', self::POSITIONS . "/$unused", array( 'force' => true ) )->get_status();
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( 500, $status );
		$this->assertSame( 501, $this->send( 'DELETE', self::POSITIONS . "/$unused" )->get_status(), 'There is no Trash.' );
		$this->assertSame( 200, $this->send( 'DELETE', self::POSITIONS . "/$unused", array( 'force' => true ) )->get_status() );
		$this->assertSame( 404, $this->send( 'DELETE', self::POSITIONS . "/$unused", array( 'force' => true ) )->get_status() );
	}

	public function test_a_position_is_added_changed_and_read(): void {
		$id = $this->send( 'POST', self::POSITIONS, array( 'name' => 'Team Lead' ) )->get_data()['id'];
		$this->assertSame( 200, $this->send( 'PATCH', self::POSITIONS . "/$id", array( 'name' => 'Head' ) )->get_status() );
		$this->assertSame( 'Head', $this->send( 'GET', self::POSITIONS . "/$id" )->get_data()['name'] );
	}

	public function test_200_departments_and_5000_people_need_no_more_queries(): void {
		$run      = fn (): WP_REST_Response => $this->send( 'GET', self::DEPARTMENTS, array( 'per_page' => 100 ) );
		$location = Locations::add();
		$parent   = Departments::add( 'Sales', 0, array( 'locations' => array( $location ) ) );
		$child    = Departments::add( 'Field Sales', $parent, array( 'locations' => array( $location ) ) );
		Departments::add( 'Free', $parent, array( 'locations' => array( $location ) ) );
		Departments::assign( $child );
		$few = Query_Count::of( $run );
		$ids = Departments::add_many( array( $location ) );
		$this->assertCount( 200, $ids );
		Departments::assign( $ids[5], 0, 5000 );

		$this->assertCount( 100, $run()->get_data() );
		$this->assertSame( array(), Query_Count::grown( $few, Query_Count::of( $run ) ) );
	}

	public function test_a_head_changes_their_department_but_does_not_move_it(): void {
		$top   = Departments::add( 'Top' );
		$sales = Departments::add( 'Sales', $top );
		$other = Departments::add( 'Other' );
		wp_set_current_user( Grants::person( 'head_of_department', Scope::department( $sales ) ) );
		$path = self::DEPARTMENTS . "/$sales";
		$this->assertSame( 200, $this->send( 'PATCH', $path, array( 'name' => 'Sales 2' ) + array( 'parent' => $top ) + array( 'meta' => array( 'archived' => true ) + array( 'locations' => array( 0 ) ) ) )->get_status() );
		$this->assertSame( array( 'Sales 2', array( 0 ) ), array( get_term( $sales )->name, Department_Field::Locations->of( $sales ) ) );

		$refused = array(
			'moved'       => $this->send( 'PATCH', $path, array( 'parent' => $other ) ),
			'to the top'  => $this->send( 'PATCH', $path, array( 'parent' => 0 ) ),
			'inheritance' => $this->send( 'PATCH', $path, array( 'meta' => array( 'inheritance' => false ) ) ),
			'deleted'     => $this->send( 'DELETE', $path, array( 'force' => true ) ),
			'new'         => $this->send( 'POST', self::DEPARTMENTS, array( 'name' => 'Below' ) + array( 'parent' => $sales ) ),
			'another'     => $this->send( 'PATCH', self::DEPARTMENTS . "/$other", array( 'name' => 'Mine' ) ),
			'not there'   => $this->send( 'PATCH', self::DEPARTMENTS . '/987654', array( 'name' => 'Mine' ) ),
			'list'        => $this->send( 'GET', self::DEPARTMENTS ),
			'a position'  => $this->send( 'PATCH', self::POSITIONS . '/' . Departments::add_position(), array( 'name' => 'Mine' ) ),
		);
		$this->assertSame( array_fill_keys( array_keys( $refused ), 403 ), array_map( static fn ( WP_REST_Response $answer ): int => $answer->get_status(), $refused ) );
		$this->assertEquals( $refused['not there']->get_data(), $refused['another']->get_data(), 'Whether it exists is not told.' );
		$this->assertSame( 'intrapress_cannot_move_department', $refused['moved']->get_data()['code'] );
		$this->assertSame( array( $top, true ), array( get_term( $sales )->parent, Department_Field::Inheritance->of( $sales ) ) );
	}
}
