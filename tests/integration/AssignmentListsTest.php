<?php
/**
 * Tests for the lists of assignments for those who may see some areas only.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Assignments_Screen;
use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments as Reader;
use IntraPress\Assignments\Editor;
use IntraPress\Assignments\Query;
use IntraPress\Assignments\Status;
use IntraPress\Capabilities;
use IntraPress\Database\Schema;
use IntraPress\Organization\Department_Field;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Editor as Grants_Editor;
use IntraPress\Permissions\Grants as Granted;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use IntraPress\REST\Assignments_Controller;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Holds that heads and team leads get exactly the assignments in their areas, and that nothing on the screen or in the REST API differs because of
 * somebody outside of them.
 *
 * @covers \IntraPress\Assignments\Query
 * @covers \IntraPress\Permissions\Reach
 * @covers \IntraPress\REST\Assignments_Controller
 * @covers \IntraPress\Admin\Assignments_Screen
 * @covers \IntraPress\Admin\Assignments_List_Table
 * @covers \IntraPress\Admin\People_List_Table
 */
final class AssignmentListsTest extends WP_UnitTestCase {

	private const SCREEN = 'intrapress_location_page_intrapress-assignments';

	/**
	 * Name of a person and a department outside of the areas.
	 */
	private const SECRET = 'Secret';

	/**
	 * IDs of departments, locations and positions by name.
	 *
	 * @var array<string, int>
	 */
	private array $ids;

	/**
	 * Areas by name.
	 *
	 * @var array<string, Scope>
	 */
	private array $areas;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$GLOBALS['wp_rest_server'] = null;
		// No role of ours has this right for a location, but an own role can.
		$this->set_roles(
			array(
				'reads_location' => new Role( 'reads_location', array( Scope_Type::Location ), array( Module::Assignments->value => array( Right::Read ) ) ),
				'edits_location' => new Role( 'edits_location', array( Scope_Type::Location ), array( Module::Assignments->value => array( Right::Read, Right::Edit ) ) ),
			) + Roles::all()
		);
		$sales       = Departments::add( 'Sales' );
		$field       = Departments::add( 'Field Sales', $sales );
		$north       = Departments::add( 'North', $field );
		$other       = Departments::add( 'Other' );
		$hamburg     = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$munich      = Locations::add( array(), array( 'post_title' => 'Munich' ) );
		$this->ids   = compact( 'sales', 'field', 'north', 'other', 'hamburg', 'munich' ) + array( 'lead' => Departments::add_position( 'Lead', 'team_lead' ) );
		$this->areas = array(
			'organization'  => Scope::organization(),
			'hamburg'       => Scope::location( $hamburg ),
			'munich'        => Scope::location( $munich ),
			'sales'         => Scope::department( $sales ),
			'sales hamburg' => Scope::team( $sales, $hamburg ),
			'field'         => Scope::department( $field ),
			'field munich'  => Scope::team( $field, $munich ),
			'north hamburg' => Scope::team( $north, $hamburg ),
			'other'         => Scope::department( $other ),
			'other munich'  => Scope::team( $other, $munich ),
		);
		// `sales` hands down to `field`, and `field` nothing to `north`.
		update_term_meta( $field, Department_Field::Inheritance->key(), false );
	}

	public function tear_down(): void {
		$this->set_roles( null );
		$_GET                      = array();
		$_REQUEST                  = array();
		$GLOBALS['wp_rest_server'] = null;
		$GLOBALS['hook_suffix']    = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		$GLOBALS['title']          = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Sets the roles there are.
	 *
	 * @param array<string, Role>|null $roles Roles, or null for those of the plugin.
	 */
	private function set_roles( ?array $roles ): void {
		( new \ReflectionProperty( Roles::class, 'roles' ) )->setValue( null, $roles );
	}

	/**
	 * Returns somebody for each area and each kind of role, a person with two areas, one whose role ended, and one without any.
	 *
	 * @return array<string, int>
	 */
	private function readers(): array {
		$people = array( 'nobody' => Grants::person() );
		foreach ( $this->areas as $name => $area ) {
			foreach ( Roles::all() as $key => $role ) {
				if ( $role->fits( $area ) ) {
					$people[ "$key $name" ] = Grants::person( $key, $area );
				}
			}
		}
		$people['chair']     = Grants::person();
		$people['ended']     = Grants::person();
		$people['two areas'] = Grants::person( 'team_lead', $this->areas['sales hamburg'] );
		Grants::add( $people['ended'], 'head_of_department', $this->areas['sales'], '2020-01-01', Assignments::day( -1 ) );
		Grants::add( $people['two areas'], 'reads_location', $this->areas['munich'], '2020-01-01', Assignments::day( 20 ) );

		// There are no committees yet, so nobody can grant this one.
		$GLOBALS['wpdb']->insert(
			Schema::table( 'grants' ),
			array(
				'user_id'   => $people['chair'],
				'role'      => 'committee_chair',
				'scope'     => 'committee',
				'scope_id'  => $this->ids['sales'],
				'first_day' => '2020-01-01',
				'starts_at' => '2020-01-01 00:00:00',
			)
		);
		Granted::forget();

		return $people;
	}

	/**
	 * Assigns people at each place there is: one now, one later, one no longer, and one who works at two places.
	 *
	 * @param callable(Scope): bool $is_wanted Tells whether a place gets some.
	 * @param int[]                 $people    IDs of those who are assigned, at least four for each place. New ones if there are none.
	 */
	private function fill( callable $is_wanted, array $people = array() ): void {
		$busy = 0;
		foreach ( array( 0, $this->ids['sales'], $this->ids['field'], $this->ids['north'], $this->ids['other'] ) as $department ) {
			foreach ( array( 0, $this->ids['hamburg'], $this->ids['munich'] ) as $location ) {
				$place = compact( 'department', 'location' );
				if ( 0 === $department + $location || ! $is_wanted( Scope::of_place( $department, $location ) ) ) {
					continue;
				}
				foreach ( array(
					array( 'position' => 0 === $department ? 0 : $this->ids['lead'] ),
					array( 'first_day' => Assignments::day( 5 ) ),
					array( 'last_day' => '2020-12-31' ),
				) as $values ) {
					Assignments::add( array_shift( $people ) ?? self::factory()->user->create(), $place + $values );
				}
				// Somebody who works at every place where this is possible.
				$busy = 0 === $busy ? ( array_shift( $people ) ?? self::factory()->user->create() ) : $busy;
				if ( $department > 0 ) {
					Assignments::add( $busy, $place + array( 'main_task' => $location > 0 ) );
				}
			}
		}
	}

	/**
	 * Returns all assignments there are.
	 *
	 * @return Assignment[]
	 */
	private function all(): array {
		return array_map( array( Assignment::class, 'from_row' ), $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare( 'SELECT * FROM %i ORDER BY id', Schema::table( 'assignments' ) ), ARRAY_A ) );
	}

	/**
	 * Returns the IDs of assignments in their order.
	 *
	 * @param Assignment[] $items Assignments.
	 * @return int[]
	 */
	private static function ids( array $items ): array {
		$ids = array_column( $items, 'id' );
		sort( $ids );

		return $ids;
	}

	public function test_a_list_has_what_the_core_lets_somebody_read(): void {
		$readers = $this->readers();
		$this->fill( '__return_true' );
		$all     = $this->all();
		$filters = array(
			array( array(), static fn (): bool => true ),
			array( array( 'departments' => array( 0 ) ), static fn ( Assignment $it ): bool => 0 === $it->department_id ),
			array( array( 'departments' => array( $this->ids['sales'], $this->ids['other'] ) ), fn ( Assignment $it ): bool => in_array( $it->department_id, array( $this->ids['sales'], $this->ids['other'] ), true ) ),
			array( array( 'location' => 0 ), static fn ( Assignment $it ): bool => 0 === $it->location_id ),
			array( array( 'location' => $this->ids['munich'] ), fn ( Assignment $it ): bool => $this->ids['munich'] === $it->location_id ),
			array( array( 'position' => $this->ids['lead'] ), fn ( Assignment $it ): bool => $this->ids['lead'] === $it->position_id ),
			array( array( 'user' => $all[0]->user_id ), static fn ( Assignment $it ): bool => $all[0]->user_id === $it->user_id ),
		);
		$seen    = array();
		foreach ( $readers as $name => $user_id ) {
			$areas         = Access::areas( $user_id, Module::Assignments, Right::Read );
			$readable      = array_filter( $all, static fn ( Assignment $it ): bool => user_can( $user_id, Capabilities::READ_ASSIGNMENTS, $it ) );
			$seen[ $name ] = count( $readable );
			foreach ( $filters as $key => list( $filter, $fits ) ) {
				$expected = array_filter( $readable, $fits );
				$counts   = array();
				foreach ( Status::cases() as $status ) {
					$with                     = array_filter( $expected, static fn ( Assignment $it ): bool => $status === $it->status( time() ) );
					$counts[ $status->value ] = count( $with );
					$this->assertSame( self::ids( $with ), self::ids( Query::find( $areas, $filter + array( 'status' => $status ), 1, 500 )['items'] ), "$name, filter $key, $status->value" );
				}
				$found = Query::find( $areas, $filter, 1, 500 );
				$this->assertSame( self::ids( $expected ), self::ids( $found['items'] ), "$name, filter $key" );
				$this->assertSame( array( count( $expected ), $counts ), array( $found['total'], Query::count_by_status( $areas, $filter ) ), "$name, filter $key" );
			}
		}
		$this->assertSame( 0, $seen['nobody'] + $seen['chair'] + $seen['ended'] + $seen['editor sales'] + $seen['head_of_location hamburg'] );
		$this->assertSame( array( count( $all ), count( $all ) ), array( $seen['administrator organization'], $seen['human_resources organization'] ) );
		// Four at each place, at a location three with the main location as well. `sales` hands down to `field` only.
		$this->assertSame( array( 24, 8, 12, 4, 19 ), array( $seen['head_of_department sales'], $seen['team_lead sales hamburg'], $seen['team_lead field'], $seen['team_lead north hamburg'], $seen['reads_location munich'] ) );
		$this->assertSame( 27, $seen['two areas'] );
	}

	public function test_an_area_that_has_no_assignments_gives_nothing(): void {
		$this->fill( '__return_true' );
		$total = static fn ( Scope ...$areas ): int => Query::find( $areas, array(), 1, 1 )['total'];
		$this->assertGreaterThan( 50, $total( Scope::organization() ) );
		$this->assertSame( 0, $total(), 'No area is not everything.' );
		$this->assertSame( 0, $total( Scope::committee( $this->ids['sales'] ) ), 'A committee has members, and no assignments.' );
		$ann = Assignments::add( self::factory()->user->create(), array( 'department' => $this->ids['north'] ) )->user_id;
		$this->assertSame( array( 1, 0 ), array( $total( Scope::person( $ann ) ), $total( Scope::person( 999999 ) ) ) );
		$this->assertSame( 9, $total( Scope::person( $ann ), $this->areas['sales hamburg'] ), 'One is enough.' );
	}

	/**
	 * Asks the REST API for a list.
	 *
	 * @param array<string, mixed> $query Parameters.
	 * @return WP_REST_Response
	 */
	private function rest( array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', '/intrapress/v1/assignments' );
		$request->set_query_params( $query );

		return rest_do_request( $request );
	}

	/**
	 * Shows the screen.
	 *
	 * @param array<string, string> $query Parameters of the address.
	 * @return string HTML.
	 */
	private function show( array $query = array() ): string {
		$_GET                   = wp_slash( $query );
		$_REQUEST               = wp_slash( $query );
		$GLOBALS['hook_suffix'] = self::SCREEN; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		$GLOBALS['title']       = 'Assignments'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		set_current_screen( self::SCREEN );
		Assignments_Screen::load();
		ob_start();
		Assignments_Screen::render();

		return (string) ob_get_clean();
	}

	/**
	 * Returns questions about every parameter: each value alone, with a small page, and with another order.
	 *
	 * @param array<string, array<int|string>> $values Values by parameter.
	 * @param array<string, int|string>        ...$with What is asked for at the same time.
	 * @return array<string, array<string, int|string>>
	 */
	private static function questions( array $values, array ...$with ): array {
		$questions = array();
		foreach ( array( array(), ...$with ) as $more ) {
			$questions[] = $more;
			foreach ( $values as $name => $all ) {
				foreach ( $all as $value ) {
					$questions[] = array( $name => $value ) + $more;
				}
			}
		}

		return array_combine( array_map( 'wp_json_encode', $questions ), $questions );
	}

	/**
	 * Returns every answer about the list: of the REST API with its headers, and of the screen.
	 *
	 * @param int[] $people IDs of people, inside and outside.
	 * @return array<string, mixed> Question to its answer.
	 */
	private function answers( array $people ): array {
		$places    = array(
			'user'       => array( 0, ...$people, 999999 ),
			'department' => array( 0, $this->ids['sales'], $this->ids['field'], $this->ids['north'], $this->ids['other'], 999999 ),
			'location'   => array( 0, $this->ids['hamburg'], $this->ids['munich'], 999999 ),
			'position'   => array( 0, $this->ids['lead'], 999999 ),
			'status'     => array( 'current', 'future', 'ended' ),
		);
		$text      = array( self::SECRET, 'Ann', '@example.org', 'login', '%' );
		$rest      = $places + array(
			'context'  => array( 'view', 'embed', 'edit' ),
			'page'     => array( 2, 3, 9 ),
			'per_page' => array( 1, 100 ),
			'search'   => $text,
			'orderby'  => array( 'person', 'first_day' ),
			'order'    => array( 'asc', 'desc' ),
		);
		$parameter = array_keys( ( new Assignments_Controller() )->get_collection_params() );
		$this->assertEqualsCanonicalizing( $parameter, array_keys( $rest ), 'A new parameter has to be asked about here as well.' );
		$screen  = $places + array(
			's'       => $text,
			'orderby' => array( 'person', 'first_day' ),
			'order'   => array( 'asc', 'desc' ),
			'paged'   => array( 2, 9 ),
			'message' => array( 'add', 'edit', 'transfer', 'end', 'delete' ),
		);
		$answers = array();
		foreach ( self::questions( $rest, array( 'per_page' => 1 ), array( 'orderby' => 'first_day' ) + array( 'order' => 'desc' ), array( 'status' => 'current' ) ) as $key => $query ) {
			$answer                  = $this->rest( $query );
			$answers[ "REST: $key" ] = array( $answer->get_status(), $answer->get_headers(), rest_get_server()->response_to_data( $answer, false ) );
		}
		foreach ( self::questions( $screen, array( 's' => 'Ann' ) ) as $key => $query ) {
			$answers[ "Screen: $key" ] = $this->show( array_map( 'strval', $query ) );
		}

		return $answers;
	}

	/**
	 * Returns who sees some areas only.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function leads(): array {
		return array(
			'team lead at a location'       => array( 'team_lead', 'sales hamburg' ),
			'team lead of a sub-department' => array( 'team_lead', 'field munich' ),
			'head of a department'          => array( 'head_of_department', 'sales' ),
			'reader for a location'         => array( 'reads_location', 'hamburg' ),
		);
	}

	/**
	 * Asks everything twice: first there is nobody outside of the area, then there are many, with the same people among them. Whoever sees a difference,
	 * learns something.
	 *
	 * @dataProvider leads
	 *
	 * @param string $role Key of the role.
	 * @param string $area Name of the area.
	 */
	public function test_nothing_differs_because_of_somebody_outside( string $role, string $area ): void {
		$people = array();
		foreach ( range( 1, 60 ) as $number ) {
			$people[] = self::factory()->user->create( array( 'display_name' => sprintf( 'Ann %02d', $number ) ) + array( 'user_login' => "login$number" ) );
		}
		$secret = self::factory()->user->create( array( 'display_name' => self::SECRET ) + array( 'user_login' => 'secret' ) );
		$lead   = Grants::person( $role, $this->areas[ $area ] );
		$admin  = Grants::administrator();
		$inside = static fn ( Scope $place ): bool => user_can( $lead, Capabilities::READ_ASSIGNMENTS, $place );
		$this->fill( $inside, $people );
		$asked  = array( $people[0], $people[3], end( $people ), $secret );

		wp_set_current_user( $admin );
		$all = $this->rest( array( 'per_page' => 100 ) )->get_data();
		wp_set_current_user( $lead );
		$before = $this->answers( $asked );
		$this->assertSame( count( $all ), (int) $before['REST: []'][1]['X-WP-Total'], 'Nobody is outside yet.' );
		$this->assertGreaterThan( 3, count( $all ), 'And the guard would see nothing if nobody was inside.' );

		// The same people elsewhere, and somebody who is only there.
		list( $one, $two, $three, $four, $five ) = $people;
		$this->fill( static fn ( Scope $place ): bool => ! $inside( $place ), array( $secret, $four, $five, $one, $two, $three, ...array_slice( $people, 5 ) ) );
		$unit = Departments::add( self::SECRET . ' Unit', 0, array( 'locations' => array( $this->ids['munich'] ) ) );
		Assignments::add( $secret, array( 'department' => $unit ) + array( 'location' => $this->ids['munich'] ) );
		wp_set_current_user( $admin );
		$this->assertGreaterThan( count( $all ), count( $this->rest( array( 'per_page' => 100 ) )->get_data() ) );
		wp_set_current_user( $lead );
		$after = $this->answers( $asked );
		foreach ( $before as $question => $answer ) {
			$this->assertSame( $answer, $after[ $question ], $question );
		}
		foreach ( array( $this->rest( array( 'per_page' => 100 ) )->get_data(), $this->show() ) as $answer ) {
			$this->assertStringNotContainsString( self::SECRET, (string) wp_json_encode( $answer ) );
		}

		// Whoever sees everything sees the difference, so the questions are the right ones.
		wp_set_current_user( $admin );
		$this->assertNotSame( $before['REST: []'], $this->answers( $asked )['REST: []'] );
	}

	/**
	 * Returns the IDs the REST API gives.
	 *
	 * @param array<string, mixed> $query Parameters.
	 * @return int[]|int IDs, or the status of a refusal.
	 */
	private function listed( array $query = array() ): array|int {
		$answer = $this->rest( $query + array( 'per_page' => 100 ) );
		$ids    = array_column( (array) $answer->get_data(), 'id' );
		sort( $ids );

		return 200 === $answer->get_status() ? $ids : $answer->get_status();
	}

	/**
	 * Returns the number of rows on the screen.
	 *
	 * @param string $html HTML.
	 * @return int
	 */
	private static function rows( string $html ): int {
		return (int) preg_match_all( '/<tr>\s*<t[dh][^>]* data-colname=/', $html );
	}

	public function test_whoever_asks_for_their_own_gets_all_of_them(): void {
		$lead  = Grants::person( 'team_lead', $this->areas['sales hamburg'] );
		$place = array( 'department' => $this->ids['sales'] ) + array( 'location' => $this->ids['hamburg'] );
		$mine  = Assignments::add( $lead, $place + array( 'main_task' => true ) )->id;
		$other = Assignments::add( $lead, array( 'department' => $this->ids['other'] ) )->id;
		$ann   = self::factory()->user->create();
		$hers  = Assignments::add( $ann, $place )->id;
		Assignments::add( $ann, array( 'department' => $this->ids['other'] ) );
		wp_set_current_user( $lead );

		$this->assertSame( array( $mine, $hers ), $this->listed() );
		$this->assertSame( array( $mine, $other ), $this->listed( array( 'user' => $lead ) ) );
		$this->assertSame( array( $other ), $this->listed( array( 'user' => $lead ) + array( 'department' => $this->ids['other'] ) ) );
		$this->assertSame( array( $hers ), $this->listed( array( 'user' => $ann ) ) );
		$this->assertSame( array(), $this->listed( array( 'department' => $this->ids['other'] ) ) );
		$this->assertSame( 1, self::rows( $this->show( array( 'user' => (string) $lead ) ) ), 'The screen is about the area. The profile has all of their own.' );
	}

	public function test_the_main_task_is_told_only_with_all_tasks_of_the_person(): void {
		$ann   = self::factory()->user->create();
		$place = array( 'department' => $this->ids['sales'] ) + array( 'location' => $this->ids['hamburg'] );
		$here  = Assignments::add( $ann, $place );
		$marks = function ( int $user_id ): array {
			wp_set_current_user( $user_id );
			$one = rest_do_request( new WP_REST_Request( 'GET', '/intrapress/v1/assignments/' . $this->all()[0]->id ) )->get_data();

			return array( substr_count( $this->show(), '— Main task' ), array_column( $this->rest()->get_data(), 'main_task' ), $one['main_task'] ?? null );
		};
		$lead  = Grants::person( 'team_lead', $this->areas['sales hamburg'] );
		$staff = Grants::person( 'human_resources' );
		$this->assertSame( array( 0, array(), null ), $marks( $lead ) );
		$this->assertSame( array( 1, array( false ), false ), $marks( $staff ), 'The only one is the main task, marked or not.' );
		Editor::change( $here->id, array( 'main_task' => true ) );
		$this->assertSame( array( 0, array(), null ), $marks( $lead ) );
		$this->assertSame( array( 1, array( true ), true ), $marks( $staff ) );
		Editor::change( $here->id, array( 'first_day' => Assignments::day( 5 ) ) );
		$this->assertSame( array( 0, array(), null ), $marks( $lead ), 'Also not for one that begins later.' );
		$this->assertSame( array( 1, array( true ), true ), $marks( $staff ) );

		// Their own are theirs to know.
		Assignments::add( $lead, $place + array( 'main_task' => true ) );
		$this->assertSame( array( 1, array( true ) ), array_slice( $marks( $lead ), 0, 2 ) );
	}

	public function test_a_change_counts_at_once(): void {
		$head  = Grants::person();
		$role  = Grants::add( $head, 'head_of_department', $this->areas['sales'] );
		$add   = fn ( string $department ): int => Assignments::add( self::factory()->user->create(), array( 'department' => $this->ids[ $department ] ) + array( 'location' => $this->ids['hamburg'] ) )->id;
		$sales = $add( 'sales' );
		$field = $add( 'field' );
		$north = $add( 'north' );
		$other = $add( 'other' );
		$admin = Grants::administrator();
		$sees  = function ( array $expected, string $what ) use ( $head, $admin ): void {
			wp_set_current_user( $head );
			$this->assertSame( $expected, $this->listed(), $what );
			$this->assertSame( count( $expected ), self::rows( $this->show() ), $what );
			// Whoever changes the departments next is somebody else.
			wp_set_current_user( $admin );
		};
		$sees( array( $sales, $field ), 'As it begins.' );

		update_term_meta( $this->ids['field'], Department_Field::Inheritance->key(), true );
		$sees( array( $sales, $field, $north ), 'A department hands down.' );
		$this->assertIsArray( wp_update_term( $this->ids['other'], 'intrapress_department', array( 'parent' => $this->ids['north'] ) ) );
		$sees( array( $sales, $field, $north, $other ), 'A department is moved into the area.' );
		$this->assertIsArray( wp_update_term( $this->ids['field'], 'intrapress_department', array( 'parent' => 0 ) ) );
		$sees( array( $sales ), 'And another one out of it, with all below.' );
		$new = Editor::transfer( $sales, array( 'department' => $this->ids['other'] ) + array( 'first_day' => '2021-01-01' ) );
		$this->assertInstanceOf( Assignment::class, $new );
		$sees( array( $sales ), 'Of a person who was transferred the time here stays.' );
		wp_set_current_user( $head );
		$this->assertSame( array( '1', array( 'ended' ) ), array( (string) $this->rest( array( 'user' => $new->user_id ) )->get_headers()['X-WP-Total'], array_column( $this->rest()->get_data(), 'status' ) ) );

		$this->assertNotInstanceOf( WP_Error::class, Grants_Editor::change( $role->id, $role->first_day, Assignments::day( -1 ) ) );
		$this->assertSame( 403, $this->listed(), 'The role has ended.' );
		$this->assertFalse( current_user_can( Capabilities::READ_SOME_ASSIGNMENTS ) );
	}

	public function test_an_address_or_username_is_found_only_by_who_may_list_users(): void {
		$ann = self::factory()->user->create(
			array(
				'user_login'   => 'hidden-login',
				'user_email'   => 'hidden-address@example.org',
				'display_name' => 'Ann Archer',
			)
		);
		$it  = Assignments::add( $ann, array( 'department' => $this->ids['sales'] ) )->id;
		foreach ( array(
			array( Grants::person( 'head_of_department', $this->areas['sales'] ), array() ),
			array( is_multisite() ? $this->super_admin() : Grants::administrator(), array( $it ) ),
		) as list( $user_id, $expected ) ) {
			wp_set_current_user( $user_id );
			$this->assertSame( array( $it ), $this->listed( array( 'search' => 'archer' ) ) );
			$this->assertStringNotContainsString( 'hidden-', $this->show( array( 's' => 'archer' ) ) );
			foreach ( array( 'hidden-login', 'hidden-address' ) as $text ) {
				$this->assertSame( $expected, $this->listed( array( 'search' => $text ) ) );
				$this->assertSame( count( $expected ), self::rows( $this->show( array( 's' => $text ) ) ) );
			}
		}
	}

	/**
	 * Returns an administrator of the network, who alone may list users there.
	 *
	 * @return int
	 */
	private function super_admin(): int {
		$user_id = Grants::administrator();
		grant_super_admin( $user_id );

		return $user_id;
	}

	/**
	 * Returns what a filter offers.
	 *
	 * @param string $name Name of the parameter.
	 * @param string $html HTML.
	 * @return string[]
	 */
	private function offered( string $name, string $html ): array {
		$this->assertSame( 1, preg_match( "/<select name=\"$name\".*?<\/select>/s", $html, $select ), $name );
		preg_match_all( '/<option value="[^"]*"[^>]*>([^<]*)/', $select[0], $options );

		return array_map( static fn ( string $text ): string => trim( html_entity_decode( $text ), " \u{00A0}" ), $options[1] );
	}

	/**
	 * Returns who gets which buttons and filters.
	 *
	 * @return array<string, array{string, string, string[], string[], string[]}>
	 */
	public function choices(): array {
		$all  = array( 'All departments', 'Main locations only', 'Other', 'Sales', 'Field Sales', 'North' );
		$both = array( 'Any location', 'Assigned to all locations', 'Hamburg', 'Munich' );

		return array(
			'team lead'           => array( 'team_lead', 'sales hamburg', array( 'add' ), array( 'All departments', 'Sales', 'Field Sales' ), array( 'Any location', 'Hamburg' ) ),
			'head'                => array( 'head_of_department', 'field', array( 'add' ), array( 'All departments', 'Field Sales' ), $both ),
			'reader at a place'   => array( 'reads_location', 'hamburg', array(), $all, array( 'Any location', 'Hamburg' ) ),
			'whoever assigns'     => array( 'edits_location', 'hamburg', array( 'add', 'main_location' ), $all, array( 'Any location', 'Hamburg' ) ),
			'the human resources' => array( 'human_resources', 'organization', array( 'add', 'main_location' ), $all, $both ),
		);
	}

	/**
	 * Holds that somebody gets the buttons for what they may add, and filters with the names of their own areas.
	 *
	 * @dataProvider choices
	 *
	 * @param string   $role        Key of the role.
	 * @param string   $area        Name of the area.
	 * @param string[] $buttons     Buttons.
	 * @param string[] $departments What the filter of the departments offers.
	 * @param string[] $locations   What the filter of the locations offers.
	 */
	public function test_buttons_and_filters_are_those_of_the_areas( string $role, string $area, array $buttons, array $departments, array $locations ): void {
		$ann = Assignments::add( self::factory()->user->create(), array( 'department' => $this->ids['field'] ) + array( 'location' => $this->ids['hamburg'] ) )->user_id;
		wp_set_current_user( Grants::person( $role, $this->areas[ $area ] ) );
		$html = $this->show();
		$this->assertSame( array( $departments, $locations ), array( $this->offered( 'department', $html ), $this->offered( 'location', $html ) ) );
		$this->assertSame( 'organization' === $area ? 0 : 1, substr_count( $html, 'You see the assignments in your area:' ) );

		$found = array();
		$html  = $this->show( array( 'user' => (string) $ann ) );
		preg_match_all( '/<a href="([^"]*)" class="page-title-action"/', $html, $links );
		foreach ( $links[1] as $link ) {
			wp_parse_str( (string) wp_parse_url( html_entity_decode( $link ), PHP_URL_QUERY ), $query );
			$found[] = $query['kind'] ?? 'add';
			$this->assertStringContainsString( 'intrapress_assignment[person]', $this->show( $query ), 'The button leads to a form that asks for the person.' );
		}
		$this->assertSame( $buttons, $found );
		// Only whoever may change all assignments of the person gets links to forms that name them.
		$this->assertSame( 'organization' === $area ? 2 : 0, preg_match_all( "/do=add&#038;user=$ann\\b/", $html ) );
	}

	public function test_several_areas_are_listed_above_the_list(): void {
		wp_set_current_user( $this->readers()['two areas'] );
		$this->assertStringContainsString( '<p>You see the assignments in your areas. People can have other assignments elsewhere.</p><ul class="ul-disc"><li>Sales, Hamburg</li><li>All departments, Munich</li></ul>', $this->show() );
	}

	public function test_the_number_of_queries_does_not_grow(): void {
		foreach ( array( 'team_lead', 'head_of_department' ) as $role ) {
			$lead = Grants::person( $role, $this->areas['sales'] );
			wp_set_current_user( $lead );
			$add    = fn ( int $number ): Assignment => Assignments::add(
				self::factory()->user->create(),
				array(
					'department' => Departments::add( "$role $number", $this->ids[ 0 === $number % 2 ? 'sales' : 'other' ] ),
					'location'   => $this->ids['hamburg'],
					'position'   => Departments::add_position( "$role $number", 'team_lead' ),
				)
			);
			$add( 0 );
			$screen = fn (): array => Query_Count::of( fn (): string => $this->show() );
			$rest   = fn (): array => Query_Count::of( fn (): WP_REST_Response => $this->rest( array( 'per_page' => 100 ) ) );
			$few    = array( $screen(), $rest() );
			array_map( $add, range( 1, 16 ) );
			$this->assertSame( array( array(), array() ), array( Query_Count::grown( $few[0], $screen() ), Query_Count::grown( $few[1], $rest() ) ), $role );
		}
	}

	/**
	 * The list says for each assignment what can be done with it. WordPress would ask the route of each one, which reads all of them again.
	 */
	public function test_the_list_says_what_the_route_of_an_assignment_allows(): void {
		$this->fill( static fn ( Scope $place ): bool => 0 !== $place->location_id );
		$seen = array();
		foreach ( array(
			'reads_location'  => 'hamburg',
			'edits_location'  => 'hamburg',
			'team_lead'       => 'field munich',
			'human_resources' => 'organization',
		) as $role => $area ) {
			wp_set_current_user( Grants::person( $role, $this->areas[ $area ] ) );
			foreach ( rest_get_server()->response_to_data( $this->rest(), false ) as $item ) {
				$request  = new WP_REST_Request( 'GET', "/intrapress/v1/assignments/{$item['id']}" );
				$expected = rest_send_allow_header( rest_do_request( $request ), rest_get_server(), $request )->get_headers()['Allow'];
				$this->assertSame( $expected, implode( ', ', $item['_links']['self'][0]['targetHints']['allow'] ), $role );
				$seen[ $role ] = $expected;
			}
		}
		$this->assertSame(
			array(
				'reads_location'  => 'GET',
				'edits_location'  => 'GET, POST, PUT, PATCH',
				'team_lead'       => 'GET, POST, PUT, PATCH',
				'human_resources' => 'GET, POST, PUT, PATCH, DELETE',
			),
			$seen
		);
	}

	public function test_a_database_that_does_not_answer_is_no_empty_list(): void {
		$lead = Grants::person( 'head_of_department', $this->areas['sales'] );
		Assignments::add( self::factory()->user->create(), array( 'department' => $this->ids['sales'] ) );
		wp_set_current_user( $lead );
		$areas    = Access::areas( $lead, Module::Assignments, Right::Read );
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		foreach ( array( 'break_reading', 'break_terms' ) as $break ) {
			// What they may do was read before, but not the tree of the departments.
			Access::forget();
			Access::permissions( $lead );
			add_filter( 'query', array( Table_Audit::class, $break ) );
			$answers = array( Query::find( $areas, array(), 1, 20 ), Query::count_by_status( $areas, array() ) );
			$status  = $this->rest()->get_status();
			$html    = $this->show();
			remove_filter( 'query', array( Table_Audit::class, $break ) );
			$this->assertContainsOnlyInstancesOf( WP_Error::class, $answers, $break );
			$this->assertSame( 500, $status, $break );
			$this->assertStringContainsString( 'could not be read', $html, $break );
			$this->assertStringNotContainsString( 'No assignments', $html, $break );
		}
		$GLOBALS['wpdb']->suppress_errors( $suppress );
	}
}
