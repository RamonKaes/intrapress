<?php
/**
 * Tests for the roles in the REST API.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments as Assignments_Reader;
use IntraPress\Assignments\Editor as Assignments_Editor;
use IntraPress\Capabilities;
use IntraPress\Database\Schema;
use IntraPress\Options;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Editor;
use IntraPress\Permissions\Grants as Reader;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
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
 * Covers what `RestGuardTest` does not: which area a list is about, what comes out, and what is changed.
 *
 * @covers \IntraPress\REST\Roles_Controller
 * @covers \IntraPress\REST\Grants_Controller
 * @covers \IntraPress\REST\Confirmations_Controller
 */
final class RolesControllerTest extends WP_UnitTestCase {

	/**
	 * Department.
	 *
	 * @var int
	 */
	private int $sales;

	/**
	 * Department below it.
	 *
	 * @var int
	 */
	private int $field;

	/**
	 * Location.
	 *
	 * @var int
	 */
	private int $hamburg;

	/**
	 * Position that comes with the role Team Lead.
	 *
	 * @var int
	 */
	private int $position;

	/**
	 * Head of the department.
	 *
	 * @var int
	 */
	private int $head;

	/**
	 * Person with roles.
	 *
	 * @var int
	 */
	private int $ann;

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
		$this->sales               = Departments::add( 'Sales' );
		$this->field               = Departments::add( 'Field Sales', $this->sales );
		$this->hamburg             = Locations::add();
		$this->position            = Departments::add_position( 'Lead', 'team_lead' );
		$this->head                = Grants::person( 'head_of_department', Scope::department( $this->sales ), array( 'display_name' => 'Head' ) );
		$this->ann                 = Grants::person( '', null, array( 'display_name' => 'Ann' ) );
	}

	/**
	 * Sends a request.
	 *
	 * @param string               $method Method.
	 * @param string               $path   What comes after the namespace.
	 * @param array<string, mixed> $body   Parameters.
	 * @return WP_REST_Response
	 */
	private function send( string $method, string $path, array $body = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, "/intrapress/v1/$path" );
		if ( 'GET' === $method || 'HEAD' === $method ) {
			$request->set_query_params( $body );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $body ) );
		}

		return rest_do_request( $request );
	}

	/**
	 * Returns the status, and the code of an error.
	 *
	 * @param WP_REST_Response $answer Answer.
	 * @return string
	 */
	private static function outcome( WP_REST_Response $answer ): string {
		return trim( $answer->get_status() . ' ' . ( $answer->get_data()['code'] ?? '' ) );
	}

	/**
	 * Assigns Ann as a lead whose position comes with the role.
	 *
	 * @param array<string, mixed> $values Other values.
	 * @return Assignment
	 */
	private function lead( array $values = array() ): Assignment {
		return Assignments::add(
			$this->ann,
			$values + array(
				'department' => $this->field,
				'location'   => $this->hamburg,
				'position'   => $this->position,
			)
		);
	}

	/**
	 * Returns somebody who is head of the department for 20 more days.
	 *
	 * @return int ID.
	 */
	private function limited_head(): int {
		$user_id = Grants::person();
		Grants::add( $user_id, 'head_of_department', Scope::department( $this->sales ), '2020-01-01', Assignments::day( 20 ) );

		return $user_id;
	}

	public function test_a_list_is_about_the_area_that_is_asked_for(): void {
		$other = Departments::add( 'Other' );
		$ids   = array(
			'department' => Grants::add( $this->ann, 'editor', Scope::department( $this->sales ) )->id,
			'team'       => Grants::add( $this->ann, 'editor', Scope::team( $this->sales, $this->hamburg ) )->id,
			'below'      => Grants::add( $this->ann, 'editor', Scope::department( $this->field ) )->id,
			'location'   => Grants::add( $this->ann, 'editor', Scope::location( $this->hamburg ) )->id,
			'other'      => Grants::add( $this->ann, 'editor', Scope::department( $other ) )->id,
			'all'        => Grants::add( $this->ann, 'editor' )->id,
		);
		$this->write( $this->ann, 'committee', $this->sales );
		$ask = function ( array $body ) use ( $ids ): string {
			$answer = $this->send(
				'GET',
				'grants',
				$body + array(
					'role'     => 'editor',
					'orderby'  => 'first_day',
					'per_page' => 100,
				)
			);
			$data   = $answer->get_data();
			return 200 === $answer->get_status() ? implode( ', ', array_map( static fn ( array $item ): string => array_flip( $ids )[ $item['id'] ] ?? 'committee', $data ) ) : self::outcome( $answer );
		};

		wp_set_current_user( $this->head );
		$this->assertSame( 'department, team', $ask( array( 'department' => $this->sales ) ) );
		$this->assertSame( 'below', $ask( array( 'department' => $this->field ) ) );
		$this->assertSame(
			'team',
			$ask(
				array(
					'department' => $this->sales,
					'location'   => $this->hamburg,
				)
			)
		);
		// Refused, and not a list that has only a part.
		foreach ( array( array(), array( 'department' => $other ), array( 'location' => $this->hamburg ), array( 'user' => $this->ann ), array( 'department' => null ) ) as $body ) {
			$this->assertSame( '403 rest_forbidden', $ask( $body ), (string) wp_json_encode( $body ) );
		}

		wp_set_current_user( Grants::administrator() );
		$this->assertSame( 'department, team, below, location, other, all', $ask( array() ) );
		$this->assertSame( 'department, team, below, location, other, all', $ask( array( 'user' => $this->ann ) ), 'Nobody learns of a role in a committee.' );
		$this->assertSame( 'team, location', $ask( array( 'location' => $this->hamburg ) ) );

		wp_set_current_user( $this->ann );
		$this->assertSame( 'department, team, below, location, other, all, committee', $ask( array( 'user' => $this->ann ) ) );
		$this->assertSame( '403 rest_forbidden', $ask( array( 'user' => $this->head ) ) );
		wp_set_current_user( 0 );
		$this->assertSame( '401 rest_forbidden', $ask( array() ) );
	}

	/**
	 * Writes a grant of an editor past the editor of the plugin.
	 *
	 * @param int    $user_id  ID of the person.
	 * @param string $scope    Kind of area.
	 * @param int    $scope_id ID of the area.
	 * @return int ID.
	 */
	private function write( int $user_id, string $scope, int $scope_id ): int {
		$row = array(
			'user_id'   => $user_id,
			'role'      => 'editor',
			'scope'     => $scope,
			'scope_id'  => $scope_id,
			'first_day' => '2020-01-01',
			'starts_at' => '2020-01-01 00:00:00',
		);
		$GLOBALS['wpdb']->insert( Schema::table( 'grants' ), $row );
		Reader::forget();

		return $GLOBALS['wpdb']->insert_id;
	}

	public function test_a_role_nobody_may_know_of_does_not_exist(): void {
		$hidden = array( $this->write( $this->ann, 'committee', $this->sales ), $this->write( $this->ann, 'project_group', $this->sales ) );
		$ask    = fn ( int $id ): array => array(
			$this->send( 'GET', "grants/$id" )->get_data(),
			$this->send( 'PATCH', "grants/$id", array( 'last_day' => '2030-01-01' ) )->get_data(),
			$this->send( 'DELETE', "grants/$id", array( 'force' => true ) )->get_data(),
		);
		foreach ( array(
			$this->head             => 'rest_forbidden',
			Grants::administrator() => 'rest_role_invalid_id',
		) as $user_id => $code ) {
			wp_set_current_user( $user_id );
			$missing = $ask( 99999999 );
			$this->assertSame( array( $code, $code, $code ), array_column( $missing, 'code' ) );
			foreach ( $hidden as $id ) {
				$this->assertEquals( $missing, $ask( $id ) );
			}
		}
		wp_set_current_user( $this->ann );
		$this->assertSame( array( 'committee', 0 ), array( $this->send( 'GET', "grants/$hidden[0]" )->get_data()['scope'], $this->send( 'GET', "grants/$hidden[0]" )->get_data()['department'] ) );
		$this->assertSame( '', $this->send( 'GET', "grants/$hidden[1]" )->get_data()['scope'] );
	}

	public function test_a_role_is_given_changed_and_taken_back(): void {
		wp_set_current_user( $this->head );
		$body   = array(
			'user'       => $this->ann,
			'role'       => 'team_lead',
			'scope'      => 'team',
			'department' => $this->field,
			'location'   => $this->hamburg,
			'first_day'  => Assignments::day( 0 ),
			'last_day'   => Assignments::day( 30 ),
		);
		$answer = $this->send( 'POST', 'grants', $body );
		$data   = $answer->get_data();
		$this->assertSame( 201, $answer->get_status() );
		$this->assertStringEndsWith( "/grants/{$data['id']}", $answer->get_headers()['Location'] );
		$this->assertSame( $body, array_intersect_key( $data, $body ) );
		$this->assertSame( 'current', $data['status'] );
		$this->assertArrayNotHasKey( 'granted_by', $data );
		$this->assertTrue( Access::may( $this->ann, Module::Assignments, Right::Edit, array( Scope::team( $this->field, $this->hamburg ) ) ) );

		$path = "grants/{$data['id']}";
		// What stays may be sent along, as a program does that sends back what it got.
		$this->assertSame( Assignments::day( 10 ), $this->send( 'PUT', $path, array( 'last_day' => Assignments::day( 10 ) ) + $data )->get_data()['last_day'] );
		$this->assertSame( Assignments::day( 10 ), $this->send( 'PATCH', $path, array( 'first_day' => '2020-01-01' ) )->get_data()['last_day'] );
		$this->assertSame( '', $this->send( 'PATCH', $path, array( 'last_day' => '' ) )->get_data()['last_day'] );
		foreach ( array( array( 'user' => $this->head ), array( 'role' => 'editor' ), array( 'scope' => 'department' ), array( 'department' => $this->sales ), array( 'location' => 0 ) ) as $other ) {
			$this->assertSame( '400 rest_invalid_param', self::outcome( $this->send( 'PATCH', $path, $other ) ), (string) wp_json_encode( $other ) );
		}

		$this->assertSame( '501 rest_trash_not_supported', self::outcome( $this->send( 'DELETE', $path ) ) );
		$deleted = $this->send( 'DELETE', $path, array( 'force' => true ) )->get_data();
		$this->assertSame( array( true, $data['id'] ), array( $deleted['deleted'], $deleted['previous']['id'] ) );
		$this->assertSame( array(), Reader::of( $this->ann ) );
	}

	public function test_an_area_has_to_be_named_twice(): void {
		$body = array(
			'user'      => $this->ann,
			'role'      => 'editor',
			'first_day' => '2020-01-01',
		);
		foreach ( array(
			$this->head                         => 400,
			Grants::administrator()             => 400,
			Grants::person( 'human_resources' ) => 403,
		) as $user_id => $status ) {
			wp_set_current_user( $user_id );
			foreach ( array(
				array( 'scope' => 'department' ),
				array(
					'scope'      => 'team',
					'department' => $this->sales,
				),
				array(
					'scope'      => 'organization',
					'department' => $this->sales,
				),
				array(
					'scope'      => 'location',
					'department' => $this->sales,
					'location'   => $this->hamburg,
				),
			) as $area ) {
				$this->assertSame( $status, $this->send( 'POST', 'grants', $area + $body )->get_status(), (string) wp_json_encode( $area ) );
			}
			// The kind itself is checked by WordPress before anybody is asked for a right.
			$this->assertSame( '400 rest_missing_callback_param', self::outcome( $this->send( 'POST', 'grants', array( 'department' => $this->sales ) + $body ) ) );
			$this->assertSame(
				'400 rest_invalid_param',
				self::outcome(
					$this->send(
						'POST',
						'grants',
						array(
							'scope'      => 'committee',
							'department' => $this->sales,
						) + $body
					)
				)
			);
		}
		$this->assertSame( array(), Reader::of( $this->ann ) );
	}

	public function test_nobody_gives_more_than_they_may(): void {
		$limited = $this->limited_head();
		$body    = array(
			'user'       => $this->ann,
			'role'       => 'editor',
			'scope'      => 'department',
			'department' => $this->sales,
			'first_day'  => Assignments::day( 0 ),
			'last_day'   => Assignments::day( 20 ),
		);
		wp_set_current_user( $limited );
		foreach ( array(
			'role'     => array( 'role' => 'head_of_department' ),
			'time'     => array( 'last_day' => Assignments::day( 21 ) ),
			'no end'   => array( 'last_day' => '' ),
			'themself' => array( 'user' => $limited ),
		) as $case => $wrong ) {
			$this->assertSame( '403 intrapress_grant_forbidden', self::outcome( $this->send( 'POST', 'grants', $wrong + $body ) ), $case );
		}
		$this->assertSame( '403 rest_forbidden', self::outcome( $this->send( 'POST', 'grants', array( 'department' => Departments::add( 'Other' ) ) + $body ) ) );
		$this->assertSame( 201, $this->send( 'POST', 'grants', $body )->get_status() );

		$id = Reader::of( $this->ann )[0]->id;
		$this->assertSame( '403 intrapress_grant_forbidden', self::outcome( $this->send( 'PATCH', "grants/$id", array( 'last_day' => '' ) ) ) );
		$higher = Editor::add( $this->ann, 'head_of_department', Scope::department( $this->field ), '2020-01-01' );
		$this->assertSame( 200, $this->send( 'GET', "grants/$higher->id" )->get_status() );
		$this->assertSame( '403 rest_forbidden', self::outcome( $this->send( 'DELETE', "grants/$higher->id", array( 'force' => true ) ) ) );
	}

	public function test_a_role_by_position_is_confirmed_declined_and_taken_back(): void {
		$it   = $this->lead( array( 'last_day' => Assignments::day( 30 ) ) );
		$path = "confirmations/$it->id";
		wp_set_current_user( $this->head );
		$data = $this->send( 'GET', $path )->get_data();
		$this->assertSame(
			array( $it->id, $this->ann, 'team_lead', 'team', $this->field, $this->hamburg, $it->position_id, 'waiting', '', '' ),
			array( $data['id'], $data['user'], $data['role'], $data['scope'], $data['department'], $data['location'], $data['position'], $data['status'], $data['confirmed_first_day'], $data['confirmed_last_day'] )
		);
		$decide = fn ( string $status ): string => implode( ' ', array_intersect_key( $this->send( 'PATCH', $path, array( 'status' => $status ) )->get_data(), array_flip( array( 'status', 'confirmed_first_day', 'confirmed_last_day' ) ) ) );
		$this->assertSame( "confirmed $it->first_day $it->last_day", $decide( 'confirmed' ) );
		$this->assertSame( "confirmed $it->first_day $it->last_day", $decide( 'confirmed' ), 'Once more changes nothing.' );
		$this->assertSame( '409 intrapress_role_settled', self::outcome( $this->send( 'PATCH', $path, array( 'status' => 'declined' ) ) ), 'What is confirmed has to be taken back.' );
		foreach ( array( array( 'status' => 'waiting' ), array(), array( 'status' => null ) ) as $nothing ) {
			$this->assertSame( 400, $this->send( 'PATCH', $path, $nothing )->get_status() );
		}

		$deleted = $this->send( 'DELETE', $path )->get_data();
		$this->assertSame( array( true, 'confirmed' ), array( $deleted['deleted'], $deleted['previous']['status'] ) );
		$this->assertSame( 'declined', $this->send( 'GET', $path )->get_data()['status'] );
		$this->assertSame( '409 intrapress_role_settled', self::outcome( $this->send( 'DELETE', $path ) ) );

		Assignments_Editor::confirm( $it->id );
		Assignments_Editor::change( $it->id, array( 'last_day' => '' ) );
		$data = $this->send( 'GET', $path )->get_data();
		$this->assertSame( array( 'waiting', $it->first_day, $it->last_day, '' ), array( $data['status'], $data['confirmed_first_day'], $data['confirmed_last_day'], $data['last_day'] ), 'The days that were confirmed go on.' );
		$this->assertSame( "declined $it->first_day $it->last_day", $decide( 'declined' ) );
	}

	public function test_who_may_decide_about_a_role_by_position(): void {
		$it   = $this->lead();
		$path = "confirmations/$it->id";
		foreach ( array(
			'human resources' => Grants::person( 'human_resources' ),
			'team lead'       => Grants::person( 'team_lead', Scope::department( $this->field ) ),
			'head elsewhere'  => Grants::person( 'head_of_department', Scope::department( Departments::add( 'Other' ) ) ),
			'themself'        => $this->ann,
		) as $who => $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertSame( 'themself' === $who ? 200 : 403, $this->send( 'GET', $path )->get_status(), $who );
			$this->assertSame( '403 rest_forbidden', self::outcome( $this->send( 'PATCH', $path, array( 'status' => 'confirmed' ) ) ), $who );
			$this->assertSame( '403 rest_forbidden', self::outcome( $this->send( 'PATCH', $path, array( 'status' => 'declined' ) ) ), $who );
			$this->assertSame( '403 rest_forbidden', self::outcome( $this->send( 'DELETE', $path ) ), $who );
		}
		// The head for a limited time may take it away, but not give it without an end.
		wp_set_current_user( $this->limited_head() );
		$this->assertSame( '403 rest_forbidden', self::outcome( $this->send( 'PATCH', $path, array( 'status' => 'confirmed' ) ) ) );
		$this->assertSame( 200, $this->send( 'PATCH', $path, array( 'status' => 'declined' ) )->get_status() );

		$plain = Assignments::add( $this->ann, array( 'department' => $this->sales ) );
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( '404 rest_role_invalid_id', self::outcome( $this->send( 'GET', "confirmations/$plain->id" ) ), 'An assignment without a role is not here.' );
	}

	public function test_the_list_of_roles_by_position(): void {
		$one  = $this->lead();
		$two  = $this->lead(
			array(
				'department' => $this->sales,
				'location'   => 0,
			)
		);
		$past = $this->lead(
			array(
				'department' => $this->sales,
				'last_day'   => '2020-12-31',
			)
		);
		Assignments_Editor::confirm( $two->id );
		$ids = fn ( array $body ): array => array_column( $this->send( 'GET', 'confirmations', $body )->get_data(), 'id' );

		wp_set_current_user( $this->head );
		$this->assertSame( array( $two->id ), $ids( array( 'department' => $this->sales ) ) );
		$this->assertSame(
			array( $one->id ),
			$ids(
				array(
					'department' => $this->field,
					'location'   => $this->hamburg,
				)
			)
		);
		$this->assertSame( '403 rest_forbidden', self::outcome( $this->send( 'GET', 'confirmations' ) ) );
		$this->assertSame( 200, $this->send( 'GET', "confirmations/$past->id" )->get_status() );
		$this->assertSame( '409 intrapress_role_settled', self::outcome( $this->send( 'PATCH', "confirmations/$past->id", array( 'status' => 'confirmed' ) ) ) );

		wp_set_current_user( Grants::administrator() );
		$this->assertSame( array( $one->id ), $ids( array( 'status' => 'waiting' ) ) );
		$this->assertSame( array( $two->id ), $ids( array( 'status' => 'confirmed' ) ) );
		$this->assertCount( 2, $ids( array( 'user' => $this->ann ) ) );
		$this->assertSame( array(), $ids( array( 'role' => 'editor' ) ) );
		wp_set_current_user( $this->ann );
		$this->assertCount( 2, $ids( array( 'user' => $this->ann ) ) );
	}

	public function test_an_assignment_says_what_became_of_the_role(): void {
		$it    = $this->lead();
		$plain = Assignments::add( $this->ann, array( 'department' => $this->sales ) );
		wp_set_current_user( $this->ann );
		$read = fn ( int $id ): array => array_intersect_key( $this->send( 'GET', "assignments/$id" )->get_data(), array_flip( array( 'role', 'role_status' ) ) );
		$this->assertSame(
			array(
				'role'        => 'team_lead',
				'role_status' => 'waiting',
			),
			$read( $it->id )
		);
		$this->assertSame(
			array(
				'role'        => '',
				'role_status' => '',
			),
			$read( $plain->id )
		);

		// Whoever assigns and may give the role confirms it with that, and nobody else.
		$body = array(
			'user'       => $this->ann,
			'department' => $this->field,
			'position'   => $it->position_id,
			'first_day'  => '2021-01-01',
		);
		foreach ( array(
			Grants::person( 'human_resources' ) => 'waiting',
			$this->head                         => 'confirmed',
		) as $user_id => $status ) {
			wp_set_current_user( $user_id );
			$answer = $this->send( 'POST', 'assignments', array( 'last_day' => 'waiting' === $status ? '2021-06-30' : '' ) + ( 'waiting' === $status ? array() : array( 'first_day' => '2021-07-01' ) ) + $body );
			$this->assertSame( $status, $answer->get_data()['role_status'], self::outcome( $answer ) );
		}
		$this->send( 'PATCH', "assignments/$it->id", array( 'role_status' => 'confirmed' ) );
		$this->assertSame( 'waiting', Assignments_Reader::get( $it->id )->decision->role ? 'decided' : 'waiting', 'It is no field of the assignment that could be written.' );
	}

	public function test_a_change_in_the_meantime_is_not_lost(): void {
		$grant = Grants::add( $this->ann, 'editor', Scope::department( $this->sales ), '2020-01-01', '2030-06-30' );
		wp_set_current_user( Grants::administrator() );
		// Between reading and writing somebody else ends it.
		$meanwhile = static function ( string $query ) use ( &$meanwhile, $grant ): string {
			if ( str_contains( $query, Options::ORGANIZATION_LOCK ) ) {
				remove_filter( 'query', $meanwhile );
				$GLOBALS['wpdb']->update( Schema::table( 'grants' ), array( 'last_day' => '2025-01-31' ), array( 'id' => $grant->id ) );
			}
			return $query;
		};
		add_filter( 'query', $meanwhile );
		$this->assertSame( '409 intrapress_grant_changed', self::outcome( $this->send( 'PATCH', "grants/$grant->id", array( 'first_day' => '2021-01-01' ) ) ) );
	}

	public function test_links_and_pages(): void {
		Grants::add( $this->ann, 'editor', Scope::team( $this->sales, $this->hamburg ) );
		wp_set_current_user( Grants::administrator() );
		$answer = $this->send(
			'GET',
			'grants',
			array(
				'user'     => $this->ann,
				'per_page' => 1,
			)
		);
		$links  = $answer->get_data()[0]['_links'];
		$this->assertStringEndsWith( "/intrapress/v1/departments/$this->sales", $links['wp:department'][0]['href'] );
		$this->assertStringEndsWith( "/wp/v2/users/$this->ann", $links['wp:user'][0]['href'] );
		$this->assertSame( '1', (string) $answer->get_headers()['X-WP-Total'] );
		$this->assertSame(
			'400 rest_invalid_page_number',
			self::outcome(
				$this->send(
					'GET',
					'grants',
					array(
						'user' => $this->ann,
						'page' => 2,
					)
				)
			)
		);
		$head = $this->send( 'HEAD', 'grants', array( 'user' => $this->ann ) );
		$this->assertSame( array( array(), '1' ), array( $head->get_data(), (string) $head->get_headers()['X-WP-Total'] ) );
	}

	/**
	 * WordPress would ask the routes of each entry for its methods, which reads each of them again. The list says it by itself, so it has to say the same.
	 */
	public function test_the_lists_need_no_more_queries_for_more_entries_and_say_what_their_routes_allow(): void {
		$add  = function ( int $number ): void {
			$last_day = $number > 2 ? Assignments::day( $number ) : '';
			foreach ( array( 0, $this->hamburg ) as $location_id ) {
				$user_id = self::factory()->user->create();
				Grants::add( $user_id, 0 === $number % 2 ? 'editor' : 'head_of_department', Scope::of_place( $this->sales, $location_id ), '2020-01-01', $last_day );
				Assignments::add(
					$user_id,
					array(
						'department' => $this->sales,
						'location'   => $location_id,
						'position'   => $this->position,
						'last_day'   => $last_day,
					)
				);
			}
		};
		$seen = array();
		$add( 1 );
		$add( 2 );
		$people = array(
			'administrator'    => Grants::administrator(),
			'head'             => $this->head,
			'limited head'     => $this->limited_head(),
			'head of location' => Grants::person( 'head_of_location', Scope::location( $this->hamburg ) ),
		);
		// Each asks for what they may read.
		$lists = array(
			'head of location' => array( 'location' => $this->hamburg ),
			'Ann'              => array( 'user' => $this->ann ),
		);
		$ask   = fn ( string $path, string $who ): WP_REST_Response => $this->send( 'GET', $path, ( $lists[ $who ] ?? array( 'department' => $this->sales ) ) + array( 'per_page' => 100 ) );
		$count = static function () use ( $people, $ask ): array {
			$counts = array();
			foreach ( $people as $who => $user_id ) {
				foreach ( array( 'grants', 'confirmations' ) as $path ) {
					wp_set_current_user( $user_id );
					$counts[ "$who, $path" ] = Query_Count::of( static fn (): array => rest_get_server()->response_to_data( $ask( $path, $who ), false ) );
				}
			}
			return $counts;
		};
		$few   = $count();
		array_map( $add, range( 3, 30, 3 ) );
		foreach ( $count() as $case => $many ) {
			$this->assertSame( array(), Query_Count::grown( $few[ $case ], $many ), $case );
		}

		// Ann reads her own.
		Grants::add( $this->ann, 'editor', Scope::department( $this->sales ) );
		$this->lead();
		foreach ( $people + array( 'Ann' => $this->ann ) as $who => $user_id ) {
			foreach ( array( 'grants', 'confirmations' ) as $path ) {
				wp_set_current_user( $user_id );
				foreach ( rest_get_server()->response_to_data( $ask( $path, $who ), false ) as $item ) {
					$request  = new WP_REST_Request( 'GET', "/intrapress/v1/$path/{$item['id']}" );
					$expected = rest_send_allow_header( rest_do_request( $request ), rest_get_server(), $request )->get_headers()['Allow'];
					$this->assertSame( $expected, implode( ', ', $item['_links']['self'][0]['targetHints']['allow'] ), "$who, $path, {$item['id']}" );
					$seen[ $path ][ $who ][ $expected ] = true;
				}
			}
		}
		$all  = 'GET, POST, PUT, PATCH, DELETE';
		$some = array( 'GET', $all );
		foreach ( array(
			// A Head of Department gives no Heads of Department, and a Head of Location gives Editors only.
			'grants'        => array(
				'administrator'    => array( $all ),
				'head'             => $some,
				'limited head'     => $some,
				'head of location' => $some,
				'Ann'              => array( 'GET' ),
			),
			// Whoever is head for a limited time may take a role away but not give it for longer.
			'confirmations' => array(
				'administrator'    => array( $all ),
				'head'             => array( $all ),
				'limited head'     => array( 'GET, DELETE', $all ),
				'head of location' => array( 'GET' ),
				'Ann'              => array( 'GET' ),
			),
		) as $path => $expected ) {
			foreach ( $expected as $who => $methods ) {
				$this->assertEqualSets( $methods, array_keys( $seen[ $path ][ $who ] ?? array() ), "$who, $path" );
			}
		}
	}
}
