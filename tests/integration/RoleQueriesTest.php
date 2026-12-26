<?php
/**
 * Tests for the lists of roles.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments as Assignments_Reader;
use IntraPress\Assignments\Editor;
use IntraPress\Assignments\Status;
use IntraPress\Database\Schema;
use IntraPress\Organization\Department_Field;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Grant_Query;
use IntraPress\Permissions\Grants as Reader;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Position_Role_Query;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Role_Status;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_UnitTestCase;

/**
 * Holds that a list has exactly what the core of the permissions lets somebody see. The core decides about one role, the lists ask the database for all.
 *
 * @covers \IntraPress\Permissions\Reach
 * @covers \IntraPress\Permissions\Grant_Query
 * @covers \IntraPress\Permissions\Position_Role_Query
 * @covers \IntraPress\Assignments\List_Query
 */
final class RoleQueriesTest extends WP_UnitTestCase {

	/**
	 * Areas by name.
	 *
	 * @var array<string, Scope>
	 */
	private array $areas;

	/**
	 * IDs of departments and locations by name.
	 *
	 * @var array<string, int>
	 */
	private array $ids;

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'DELETE FROM %i', Schema::table( 'grants' ) ) );
		Reader::forget();
		$sales       = Departments::add( 'Sales' );
		$field       = Departments::add( 'Field Sales', $sales );
		$hamburg     = Locations::add();
		$munich      = Locations::add();
		$this->ids   = array(
			'sales'   => $sales,
			'field'   => $field,
			'north'   => Departments::add( 'North', $field ),
			'other'   => Departments::add( 'Other' ),
			'hamburg' => $hamburg,
			'munich'  => $munich,
		);
		$this->areas = array(
			'organization'  => Scope::organization(),
			'hamburg'       => Scope::location( $hamburg ),
			'munich'        => Scope::location( $munich ),
			'sales'         => Scope::department( $sales ),
			'sales hamburg' => Scope::team( $sales, $hamburg ),
			'field'         => Scope::department( $field ),
			'field munich'  => Scope::team( $field, $munich ),
			'north hamburg' => Scope::team( $this->ids['north'], $hamburg ),
			'other'         => Scope::department( $this->ids['other'] ),
			'other munich'  => Scope::team( $this->ids['other'], $munich ),
		);
		// `sales` hands down to `field`, and `field` nothing to `north`.
		update_term_meta( $field, Department_Field::Inheritance->key(), false );
	}

	/**
	 * Returns somebody for each area and each kind of role, a person with two areas, and one without any.
	 *
	 * @return array<string, int>
	 */
	private function people(): array {
		$people = array( 'nobody' => Grants::person() );
		foreach ( $this->areas as $name => $area ) {
			foreach ( array( 'administrator', 'head_of_department', 'head_of_location', 'team_lead' ) as $role ) {
				if ( \IntraPress\Permissions\Roles::get( $role )->fits( $area ) ) {
					$people[ "$role $name" ] = Grants::person( $role, $area );
				}
			}
		}
		$people['two areas'] = Grants::person( 'head_of_location', $this->areas['munich'] );
		Grants::add( $people['two areas'], 'head_of_department', $this->areas['sales'], '2020-01-01', Assignments::day( 20 ) );

		return $people;
	}

	/**
	 * Writes grants past the editor: one per area, for a committee, of a kind this version does not know, and with columns that make no sense.
	 */
	private function fill_grants(): void {
		$rows = array();
		foreach ( $this->areas as $area ) {
			$rows[] = array( $area->type->value, $area->id, $area->location_id );
		}
		array_push( $rows, array( 'committee', $this->ids['sales'], 0 ), array( 'project_group', $this->ids['sales'], $this->ids['hamburg'] ), array( 'person', 1, 0 ) );
		array_push( $rows, array( 'organization', $this->ids['sales'], 0 ), array( 'organization', 0, $this->ids['hamburg'] ), array( 'location', $this->ids['sales'], $this->ids['hamburg'] ), array( 'location', 0, 0 ) );
		array_push( $rows, array( 'department', $this->ids['sales'], $this->ids['hamburg'] ), array( 'department', 0, 0 ), array( 'team', $this->ids['sales'], 0 ), array( 'team', 0, $this->ids['hamburg'] ), array( '', 0, 0 ) );
		$user_id = Grants::person();
		foreach ( $rows as list( $scope, $scope_id, $location_id ) ) {
			$GLOBALS['wpdb']->insert(
				Schema::table( 'grants' ),
				array(
					'user_id'     => $user_id,
					'role'        => 'editor',
					'scope'       => $scope,
					'scope_id'    => $scope_id,
					'location_id' => $location_id,
					'first_day'   => '2020-01-01',
					'starts_at'   => '2020-01-01 00:00:00',
				)
			);
		}
		Reader::forget();
	}

	/**
	 * Returns all grants there are.
	 *
	 * @return Grant[]
	 */
	private function all_grants(): array {
		return array_map( array( Grant::class, 'from_row' ), $GLOBALS['wpdb']->get_results( $GLOBALS['wpdb']->prepare( 'SELECT * FROM %i ORDER BY id', Schema::table( 'grants' ) ), ARRAY_A ) );
	}

	public function test_the_list_of_grants_has_what_the_core_lets_somebody_read(): void {
		$people = $this->people();
		$this->fill_grants();
		$all  = $this->all_grants();
		$seen = array();
		foreach ( $people as $name => $user_id ) {
			// Their own ones are not found by an area, but by the person.
			$expected = array_column( array_filter( $all, static fn ( Grant $grant ): bool => $grant->user_id !== $user_id && Access::may_read( $user_id, $grant ) ), 'id' );
			$found    = Grant_Query::find( array( 'areas' => Access::areas( $user_id, Module::Grants, Right::Read ) ), 1, 500, 'first_day' );
			$ids      = array_diff( array_column( $found['items'], 'id' ), array_column( Reader::of( $user_id ), 'id' ) );
			sort( $ids );
			$this->assertSame( $expected, $ids, $name );
			$this->assertCount( $found['total'], $found['items'] );
			$seen[ $name ] = count( $ids );
		}
		$this->assertSame( 0, $seen['nobody'] + $seen['team_lead sales'] );
		$this->assertGreaterThan( $seen['head_of_department field'], $seen['head_of_department sales'], 'The guard would see nothing if nobody saw anything.' );
		$this->assertGreaterThan( $seen['head_of_department sales'], $seen['administrator organization'] );
		$this->assertLessThan( count( $all ), $seen['administrator organization'], 'Nobody sees those of committees and unknown areas.' );
		$this->assertCount( 1, array_unique( array( count( $all ), Grant_Query::find( array(), 1, 500 )['total'] ) ), 'Without areas it is really all.' );
	}

	/**
	 * Assigns people at each place in each position with a role, with each kind of decision.
	 *
	 * @return Role_By_Position[]
	 */
	private function fill_positions(): array {
		$positions = array_map( static fn ( string $role ): int => Departments::add_position( "Has $role", $role ), array( 'editor', 'team_lead', 'head_of_department', 'head_of_location', '' ) );
		// Two positions with the same role.
		$positions[] = Departments::add_position( 'Leads as well', 'team_lead' );
		$days        = array( '', Assignments::day( 10 ), Assignments::day( 20 ), Assignments::day( 21 ), Assignments::day( -1 ) );
		$all         = array();
		$index       = 0;
		foreach ( array( 'sales', 'field', 'north', 'other' ) as $department ) {
			foreach ( array( 0, $this->ids['hamburg'], $this->ids['munich'] ) as $location ) {
				foreach ( $positions as $position ) {
					$all[] = Assignments::add(
						Grants::person(),
						array(
							'department' => $this->ids[ $department ],
							'location'   => $location,
							'position'   => $position,
							'last_day'   => $days[ $index % 5 ],
						)
					);
					$added = end( $all );
					// Each way of having been decided about, and rows the plugin would not write.
					$decision = array(
						array(),
						array(
							'role_first_day' => '2020-01-01',
							'role_last_day'  => $added->last_day,
						),
						array( 'role_declined' => 1 ),
						array(
							'role_first_day' => '2020-01-01',
							'role_last_day'  => '2020-06-30',
						),
						array(
							'role_first_day' => '2020-01-01',
							'role_last_day'  => '2020-06-30',
							'role_declined'  => 1,
						),
						array(
							'role'           => 'administrator',
							'role_first_day' => '2020-01-01',
							'role_last_day'  => $added->last_day,
							'role_declined'  => 1,
						),
						array(
							'role_first_day' => '2019-01-01',
							'role_last_day'  => null,
							'role_declined'  => 0,
						),
						array(
							'role_first_day' => '2020-01-01',
							'role_last_day'  => $added->last_day,
							'role_declined'  => 1,
						),
					)[ $index % 8 ];
					if ( array() !== $decision ) {
						$role = Role_By_Position::of( $added );
						$GLOBALS['wpdb']->update( Schema::table( 'assignments' ), $decision + array( 'role' => $role?->role->key ?? 'editor' ), array( 'id' => $added->id ) );
					}
					++$index;
				}
			}
		}
		Assignments_Reader::forget();
		$roles = array_map( static fn ( Assignment $it ): ?Role_By_Position => Role_By_Position::of( Assignments_Reader::get( $it->id ) ), $all );

		return array_values( array_filter( $roles, static fn ( ?Role_By_Position $role ): bool => null !== $role && Status::Ended !== $role->assignment->status( time() ) ) );
	}

	/**
	 * Returns the IDs of the assignments, sorted.
	 *
	 * @param Role_By_Position[] $roles Roles.
	 * @return int[]
	 */
	private static function ids( array $roles ): array {
		$ids = array_map( static fn ( Role_By_Position $role ): int => $role->assignment->id, $roles );
		sort( $ids );

		return $ids;
	}

	public function test_the_list_of_roles_by_position_has_what_the_core_lets_somebody_read(): void {
		$people = $this->people();
		$all    = $this->fill_positions();
		$seen   = array();
		foreach ( $people as $name => $user_id ) {
			$areas    = Access::areas( $user_id, Module::Grants, Right::Read );
			$expected = array_filter( $all, static fn ( Role_By_Position $role ): bool => Access::may_read( $user_id, $role->wanted() ) );
			$found    = Position_Role_Query::find( array( 'areas' => $areas ), 1, 500 );
			$this->assertSame( self::ids( $expected ), self::ids( $found['items'] ), $name );

			$counts = array();
			foreach ( Role_Status::cases() as $status ) {
				$with                     = array_filter( $expected, static fn ( Role_By_Position $role ): bool => $status === $role->status() );
				$counts[ $status->value ] = count( $with );
				$listed                   = Position_Role_Query::find(
					array(
						'areas'  => $areas,
						'status' => $status,
					),
					1,
					500
				);
				$this->assertSame( self::ids( $with ), self::ids( $listed['items'] ), "$name $status->value" );
			}
			$this->assertSame( $counts, Position_Role_Query::count_by_status( array( 'areas' => $areas ) ), $name );
			$seen[ $name ] = $counts;
		}
		$this->assertSame( 0, array_sum( $seen['nobody'] ) );
		$this->assertSame( count( $all ), array_sum( $seen['administrator organization'] ) );
		foreach ( $seen['administrator organization'] as $number ) {
			$this->assertGreaterThan( 0, $number, 'Each status is there.' );
		}
	}

	public function test_the_number_in_the_menu_is_what_somebody_can_decide(): void {
		$people = $this->people();
		$all    = $this->fill_positions();
		$counts = array();
		foreach ( $people as $name => $user_id ) {
			$expected        = array_filter( $all, static fn ( Role_By_Position $role ): bool => Role_Status::Waiting === $role->status() && Access::may_give( $user_id, $role->wanted() ) );
			$counts[ $name ] = count( $expected );
			$this->assertSame( $counts[ $name ], Position_Role_Query::count_for( $user_id ), $name );
		}
		$this->assertGreaterThan( $counts['two areas'], $counts['administrator organization'] );
		$this->assertGreaterThan( 0, $counts['two areas'] );
		$this->assertSame( 0, $counts['team_lead sales'] );

		$own = Assignments::add(
			$people['administrator organization'],
			array(
				'department' => $this->ids['sales'],
				'position'   => Departments::add_position( 'Own', 'editor' ),
			)
		);
		$this->assertSame( Role_Status::Waiting, Role_By_Position::of( $own )->status() );
		$this->assertSame( $counts['administrator organization'], Position_Role_Query::count_for( $people['administrator organization'] ), 'Nobody decides about their own.' );
	}

	public function test_filters_and_order(): void {
		$ann  = Grants::person(
			'editor',
			$this->areas['sales'],
			array(
				'display_name' => 'Ann',
				'user_login'   => 'ann',
				'user_email'   => 'secret@example.org',
			)
		);
		$zoe  = Grants::person( 'team_lead', $this->areas['sales hamburg'], array( 'display_name' => 'Zoe' ) );
		$past = Grants::add( $zoe, 'auditor', null, '2019-01-01', '2019-12-31' );
		Grants::add( $ann, 'head_of_location', $this->areas['hamburg'], Assignments::day( 5 ) );
		$find = static fn ( array $filters, string $by = 'person', bool $is_up = true ): array => array_map( static fn ( Grant $grant ): string => get_userdata( $grant->user_id )->display_name . " $grant->role", Grant_Query::find( $filters, 1, 20, $by, $is_up )['items'] );

		$this->assertSame( array( 'Ann editor', 'Ann head_of_location', 'Zoe auditor', 'Zoe team_lead' ), $find( array() ) );
		$this->assertSame( array( 'Ann head_of_location', 'Zoe team_lead', 'Ann editor', 'Zoe auditor' ), $find( array(), 'first_day', false ) );
		$this->assertSame( array( 'Zoe auditor', 'Zoe team_lead' ), $find( array( 'user' => $zoe ) ) );
		$this->assertSame( array( 'Zoe auditor' ), $find( array( 'role' => 'auditor' ) ) );
		$this->assertSame( array( 'Ann editor', 'Zoe team_lead' ), $find( array( 'departments' => array( $this->ids['sales'] ) ) ) );
		$this->assertSame( array( 'Ann head_of_location', 'Zoe team_lead' ), $find( array( 'location' => $this->ids['hamburg'] ) ) );
		$this->assertSame( array( 'Zoe auditor' ), $find( array( 'status' => Status::Ended ) ) );
		$this->assertSame( array( 'Ann head_of_location' ), $find( array( 'status' => Status::Future ) ) );
		$this->assertSame(
			array(
				'current' => 2,
				'future'  => 1,
				'ended'   => 1,
			),
			Grant_Query::count_by_status( array( 'status' => Status::Ended ) )
		);
		$this->assertSame( array( 'Ann editor', 'Ann head_of_location' ), $find( array( 'search' => 'an' ) ) );
		$this->assertSame( array(), $find( array( 'search' => 'secret@' ) ), 'An address is found by those only who may see the users.' );
		wp_set_current_user( Grants::administrator( array( 'display_name' => 'Chief' ) ) );
		$this->assertSame( array( 'Ann editor', 'Ann head_of_location' ), $find( array( 'search' => 'secret@' ) ) );
		$this->assertSame( $past->id, Grant_Query::find( array( 'user' => $zoe ), 1, 1 )['items'][0]->id );
		$this->assertSame(
			array(
				'items' => array(),
				'total' => 2,
			),
			Grant_Query::find( array( 'user' => $zoe ), PHP_INT_MAX, 100 )
		);
	}

	public function test_filters_of_the_roles_by_position(): void {
		$lead = Departments::add_position( 'Lead', 'team_lead' );
		$ann  = Grants::person( '', null, array( 'display_name' => 'Ann' ) );
		$zoe  = Grants::person( '', null, array( 'display_name' => 'Zoe' ) );
		$one  = Assignments::add(
			$ann,
			array(
				'department' => $this->ids['sales'],
				'location'   => $this->ids['hamburg'],
				'position'   => $lead,
			)
		);
		$two  = Assignments::add(
			$zoe,
			array(
				'department' => $this->ids['field'],
				'position'   => Departments::add_position( 'Writes', 'editor' ),
				'first_day'  => Assignments::day( 5 ),
			)
		);
		Editor::confirm( $two->id );
		$find = static fn ( array $filters ): array => array_map( static fn ( Role_By_Position $role ): int => $role->assignment->id, Position_Role_Query::find( $filters, 1, 20 )['items'] );

		$this->assertSame( array( $one->id, $two->id ), $find( array() ) );
		$this->assertSame( array( $two->id ), $find( array( 'user' => $zoe ) ) );
		$this->assertSame( array( $one->id ), $find( array( 'role' => 'team_lead' ) ) );
		$this->assertSame( array(), $find( array( 'role' => 'invented' ) ) );
		$this->assertSame( array( $two->id ), $find( array( 'departments' => array( $this->ids['field'] ) ) ) );
		$this->assertSame( array( $one->id ), $find( array( 'location' => $this->ids['hamburg'] ) ) );
		$this->assertSame( array( $two->id ), $find( array( 'status' => Role_Status::Confirmed ) ) );
		$this->assertSame( array( $one->id ), $find( array( 'search' => 'ann' ) ) );
	}

	public function test_a_database_that_does_not_answer_is_no_empty_list(): void {
		$head = Grants::person( 'head_of_department', $this->areas['sales'] );
		Departments::add_position( 'Lead', 'team_lead' );
		$areas    = Access::areas( $head, Module::Grants, Right::Read );
		$ask      = static fn (): array => array(
			Grant_Query::find( array( 'areas' => $areas ), 1, 20 ),
			Grant_Query::count_by_status( array( 'areas' => $areas ) ),
			Position_Role_Query::find( array( 'areas' => $areas ), 1, 20 ),
			Position_Role_Query::count_by_status( array( 'areas' => $areas ) ),
			Position_Role_Query::count_for( $head ),
		);
		$this->assertSame( array(), array_filter( $ask(), 'is_wp_error' ) );
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		foreach ( array( 'break_reading', 'break_terms' ) as $break ) {
			Access::permissions( $head );
			if ( 'break_terms' === $break ) {
				Access::forget();
			}
			add_filter( 'query', array( Table_Audit::class, $break ) );
			$answers = $ask();
			remove_filter( 'query', array( Table_Audit::class, $break ) );
			$this->assertContainsOnlyInstancesOf( WP_Error::class, $answers, $break );
		}
		$GLOBALS['wpdb']->suppress_errors( $suppress );
	}
}
