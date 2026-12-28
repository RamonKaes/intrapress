<?php
/**
 * Tests for the assignments in the REST API.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments as Reader;
use IntraPress\Assignments\Editor;
use IntraPress\Capabilities;
use IntraPress\Database\Schema;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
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
		wp_set_current_user( Grants::administrator() );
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
				'role'          => '',
				'role_status'   => '',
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

	/**
	 * Logs in somebody who leads departments.
	 *
	 * @param int ...$departments IDs.
	 */
	private function log_in_head_of( int ...$departments ): void {
		$head = Grants::person();
		foreach ( $departments as $department_id ) {
			Grants::add( $head, 'head_of_department', Scope::department( $department_id ) );
		}
		wp_set_current_user( $head );
	}

	public function test_the_old_and_the_new_place_need_the_right(): void {
		$sales   = $this->it->department_id;
		$service = Departments::add( 'Service' );
		$theirs  = Assignments::add( $this->ann, array( 'department' => $service ) );
		$before  = Assignments::of( $this->ann );
		$path    = '/' . $this->it->id;
		$new     = array(
			'user'      => $this->ann,
			'first_day' => '2021-01-01',
		);
		$this->log_in_head_of( $sales );
		$refused = array(
			'out of the area'                         => $this->send( 'PATCH', $path, array( 'department' => $service ) ),
			'into the area'                           => $this->send( 'PATCH', "/$theirs->id", array( 'department' => $sales ) ),
			'one of another area'                     => $this->send( 'PATCH', "/$theirs->id", array( 'last_day' => '2030-12-31' ) ),
			'one that does not exist'                 => $this->send( 'PATCH', '/999999', array( 'last_day' => '2030-12-31' ) ),
			'a new one elsewhere'                     => $this->send( 'POST', '', array( 'department' => $service ) + $new ),
			'a new one with the mark'                 => $this->send( 'POST', '', array( 'department' => $sales ) + array( 'position' => Departments::add_position( 'Deputy' ) ) + array( 'main_task' => true ) + $new ),
			'a main location'                         => $this->send( 'POST', '', array( 'location' => Locations::add() ) + $new ),
			'a transfer out'                          => $this->send(
				'POST',
				'',
				array(
					'department' => $service,
					'replaces'   => $this->it->id,
				) + $new
			),
			'a transfer in'                           => $this->send(
				'POST',
				'',
				array(
					'department' => $sales,
					'replaces'   => $theirs->id,
				) + $new
			),
			'a transfer of one that does not exist'   => $this->send(
				'POST',
				'',
				array(
					'department' => $sales,
					'replaces'   => 999999,
				) + $new
			),
			'the mark, which is about all their work' => $this->send( 'PATCH', $path, array( 'main_task' => true ) ),
			'deleted'                                 => $this->send( 'DELETE', $path, array( 'force' => true ) ),
			'the list of everybody'                   => $this->send( 'GET' ),
			'the list of a person'                    => $this->send( 'GET', '', array( 'user' => $this->ann ) ),
			'one to read'                             => $this->send( 'GET', "/$theirs->id" ),
		);
		$this->assertSame( array_fill_keys( array_keys( $refused ), 403 ), array_map( static fn ( WP_REST_Response $answer ): int => $answer->get_status(), $refused ) );
		$this->assertEquals( $refused['one that does not exist']->get_data(), $refused['one of another area']->get_data(), 'Whether it exists is not told.' );
		$this->assertEquals( $refused['a transfer of one that does not exist']->get_data(), $refused['a transfer in']->get_data() );
		$this->assertSame( $before, Assignments::of( $this->ann ) );

		$this->assertSame( 200, $this->send( 'GET', $path )->get_status() );
		$this->assertSame( 200, $this->send( 'PATCH', $path, array( 'last_day' => '2030-12-31' ) )->get_status() );
		$bob = Grants::person();
		$this->assertSame( 201, $this->send( 'POST', '', array( 'user' => $bob ) + array( 'department' => $sales ) + $new )->get_status() );

		$this->log_in_head_of( $sales, $service );
		$this->assertSame( 201, $this->send( 'POST', '', array( 'department' => $service ) + array( 'replaces' => $this->it->id ) + array( 'position' => Departments::add_position() ) + $new )->get_status() );
	}

	public function test_a_team_is_a_department_at_one_location(): void {
		$sales   = $this->it->department_id;
		$hamburg = Locations::add();
		$new     = array(
			'user'       => Grants::person(),
			'department' => $sales,
			'first_day'  => '2021-01-01',
		);
		wp_set_current_user( Grants::person( 'team_lead', Scope::team( $sales, $hamburg ) ) );
		$this->assertSame( 403, $this->send( 'POST', '', $new )->get_status(), 'At all locations.' );
		$this->assertSame( 403, $this->send( 'POST', '', $new + array( 'location' => Locations::add() ) )->get_status() );
		$answer = $this->send( 'POST', '', $new + array( 'location' => $hamburg ) );
		$this->assertSame( 201, $answer->get_status() );
		$this->assertSame( 403, $this->send( 'PATCH', "/{$answer->get_data()['id']}", array( 'location' => 0 ) )->get_status() );
	}

	/**
	 * Somebody else moves the assignment between the check of the rights and the change. Without the new department, the new place is
	 * refused; with it, only the old one is.
	 */
	public function test_the_right_is_asked_again_when_nobody_else_can_change_it(): void {
		$service = Departments::add( 'Service' );
		$move    = function ( mixed $answer ) use ( $service ): mixed {
			if ( Reader::get( $this->it->id )?->department_id !== $service ) {
				Editor::change( $this->it->id, array( 'department' => $service ) );
			}
			return $answer;
		};
		$sales   = $this->it->department_id;
		$new     = array(
			'user'      => $this->ann,
			'position'  => Departments::add_position(),
			'first_day' => '2021-01-01',
			'replaces'  => $this->it->id,
		);
		$this->log_in_head_of( $sales );
		foreach ( array(
			array( 'PATCH', '/' . $this->it->id, array( 'last_day' => '2030-12-31' ) ),
			array( 'PATCH', '/' . $this->it->id, array( 'department' => $sales ) ),
			array( 'POST', '', $new ),
			array( 'POST', '', array( 'department' => $sales ) + $new ),
		) as $request ) {
			Editor::change( $this->it->id, array( 'department' => $sales ) );
			add_filter( 'rest_dispatch_request', $move );
			$answer = $this->send( ...$request );
			remove_filter( 'rest_dispatch_request', $move );
			$this->assertSame( array( 403, 'intrapress_assignment_forbidden' ), array( $answer->get_status(), $answer->get_data()['code'] ) );
			$this->assertSame( array( "$service at 0 as 0: 2020-01-01 to 2198-12-31" ), Assignments::of( $this->ann ) );
		}
	}

	/**
	 * The role is withdrawn by another request while this one waits for the lock. What it has read before must not count any more.
	 */
	public function test_a_role_that_was_withdrawn_while_waiting_does_not_count(): void {
		$withdraw = static function ( mixed $answer ): mixed {
			// Past the cache of this request, as another process does it.
			$GLOBALS['wpdb']->delete( Schema::table( 'grants' ), array( 'user_id' => get_current_user_id() ) );
			return $answer;
		};
		$new      = array(
			'user'       => Grants::person(),
			'department' => $this->it->department_id,
			'first_day'  => '2021-01-01',
		);
		foreach ( array(
			array( 'PATCH', '/' . $this->it->id, array( 'last_day' => '2030-12-31' ) ),
			array( 'POST', '', $new ),
		) as $request ) {
			$this->log_in_head_of( $this->it->department_id );
			$this->assertTrue( current_user_can( Capabilities::EDIT_ASSIGNMENTS, $this->it ) );
			add_filter( 'rest_dispatch_request', $withdraw );
			$answer = $this->send( ...$request );
			remove_filter( 'rest_dispatch_request', $withdraw );
			$this->assertSame( array( 403, 'intrapress_assignment_forbidden' ), array( $answer->get_status(), $answer->get_data()['code'] ?? '' ) );
		}

		// The role that is left may edit, but not delete.
		$this->log_in_head_of( $this->it->department_id );
		$role = Grants::add( get_current_user_id(), 'human_resources' );
		$this->assertTrue( current_user_can( Capabilities::DELETE_ASSIGNMENTS, $this->it ) );
		$withdraw = static function ( mixed $answer ) use ( $role ): mixed {
			$GLOBALS['wpdb']->delete( Schema::table( 'grants' ), array( 'id' => $role->id ) );
			return $answer;
		};
		add_filter( 'rest_dispatch_request', $withdraw );
		$answer = $this->send( 'DELETE', '/' . $this->it->id, array( 'force' => true ) );
		remove_filter( 'rest_dispatch_request', $withdraw );
		$this->assertSame( array( 403, 'intrapress_assignment_forbidden' ), array( $answer->get_status(), $answer->get_data()['code'] ?? '' ) );
		$this->assertTrue( current_user_can( Capabilities::EDIT_ASSIGNMENTS, $this->it ) );
	}

	public function test_the_mark_of_another_area_stays(): void {
		$service = Departments::add( 'Service' );
		$sales   = $this->it->department_id;
		Editor::change( $this->it->id, array( 'main_task' => true ) );
		$theirs = Assignments::add(
			$this->ann,
			array(
				'department' => $service,
				'main_task'  => true,
				'first_day'  => '2199-01-01',
			)
		);
		$this->log_in_head_of( $service );
		// The mark was set by somebody who may, and the days are changed by somebody who may only that.
		$this->assertSame( 200, $this->send( 'PATCH', "/$theirs->id", array( 'first_day' => '2020-01-01' ) )->get_status() );
		$this->assertSame( array( "$sales at 0 as 0: 2020-01-01 to 2198-12-31 main", "$service at 0 as 0: 2020-01-01 to open main" ), Assignments::of( $this->ann ) );
	}
}
