<?php
/**
 * Tests for the right to grant roles.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Capabilities;
use IntraPress\Database\Schema;
use IntraPress\Organization\Department_Field;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Editor;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Grants as Reader;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers who may give, change and take away which role, where, for how long and to whom. The rules stand in docs/permissions.md.
 *
 * @covers \IntraPress\Permissions\Access
 * @covers \IntraPress\Permissions\Editor
 * @covers \IntraPress\Capabilities
 */
final class GrantingTest extends WP_UnitTestCase {

	/**
	 * Person who gets the roles.
	 *
	 * @var int
	 */
	private int $ann;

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

	public function set_up(): void {
		parent::set_up();
		$this->ann     = Grants::person();
		$this->sales   = Departments::add( 'Sales' );
		$this->field   = Departments::add( 'Field Sales', $this->sales );
		$this->hamburg = Locations::add();
	}

	/**
	 * Returns areas by name.
	 *
	 * @return array<string, Scope>
	 */
	private function areas(): array {
		$munich = Locations::add();

		return array(
			'organization'  => Scope::organization(),
			'Hamburg'       => Scope::location( $this->hamburg ),
			'Munich'        => Scope::location( $munich ),
			'Sales'         => Scope::department( $this->sales ),
			'Sales Hamburg' => Scope::team( $this->sales, $this->hamburg ),
			'Sales Munich'  => Scope::team( $this->sales, $munich ),
			'Field'         => Scope::department( $this->field ),
			'Field Hamburg' => Scope::team( $this->field, $this->hamburg ),
			'Other'         => Scope::department( Departments::add( 'Other' ) ),
			'committee'     => Scope::committee( $this->sales ),
			'the person'    => Scope::person( $this->ann ),
		);
	}

	/**
	 * Returns what somebody may give and take away, as "role in area". Both have to be the same if time does not matter.
	 *
	 * @param int                  $user_id ID of whoever gives.
	 * @param array<string, Scope> $areas   Areas by name.
	 * @return string[]
	 */
	private function gives( int $user_id, array $areas ): array {
		$found = array(
			Capabilities::EDIT_GRANTS   => array(),
			Capabilities::DELETE_GRANTS => array(),
		);
		foreach ( array_keys( $found ) as $capability ) {
			foreach ( array( ...array_keys( Roles::all() ), 'invented' ) as $role ) {
				foreach ( $areas as $name => $scope ) {
					if ( user_can( $user_id, $capability, Grant::make( $this->ann, $role, $scope, '2020-01-01', '', 0 ) ) ) {
						$found[ $capability ][] = "$role in $name";
					}
				}
			}
		}
		$this->assertSame( ...array_values( $found ) );

		return $found[ Capabilities::EDIT_GRANTS ];
	}

	public function test_nobody_gives_a_role_or_an_area_that_is_not_theirs_to_give(): void {
		$areas = $this->areas();
		$gives = fn ( string $role, ?string $area = null ): array => $this->gives( Grants::person( $role, null === $area ? null : $areas[ $area ] ), $areas );

		$below = array( 'Sales', 'Sales Hamburg', 'Sales Munich', 'Field', 'Field Hamburg' );
		$this->assertSame( array( ...preg_filter( '/^/', 'editor in ', $below ), ...preg_filter( '/^/', 'team_lead in ', $below ) ), $gives( 'head_of_department', 'Sales' ) );
		$this->assertSame( array( 'editor in Sales Hamburg', 'editor in Field Hamburg', 'team_lead in Sales Hamburg', 'team_lead in Field Hamburg' ), $gives( 'head_of_department', 'Sales Hamburg' ) );
		$this->assertSame( array( 'editor in Hamburg', 'editor in Sales Hamburg', 'editor in Field Hamburg' ), $gives( 'head_of_location', 'Hamburg' ) );
		foreach ( array( 'editor', 'human_resources', 'auditor' ) as $role ) {
			$this->assertSame( array(), $gives( $role ), $role );
		}
		$this->assertSame( array(), $gives( 'team_lead', 'Sales' ) );

		$open     = array_diff( array_keys( $areas ), array( 'committee' ) );
		$expected = array();
		foreach ( array_diff( array_keys( Roles::all() ), array( 'committee_chair', Roles::EMPLOYEE ) ) as $role ) {
			array_push( $expected, ...preg_filter( '/^/', "$role in ", $open ) );
		}
		$this->assertSame( $expected, $gives( Roles::ADMINISTRATOR ), 'Everything outside of the committees. Whether a role fits an area is said by the rules.' );

		update_term_meta( $this->sales, Department_Field::Inheritance->key(), false );
		$this->assertSame( array( 'editor in Sales Hamburg', 'team_lead in Sales Hamburg' ), $gives( 'head_of_department', 'Sales Hamburg' ), 'What is not inherited cannot be given.' );
	}

	/**
	 * Two half permissions are no whole one.
	 */
	public function test_one_permission_has_to_be_enough_for_role_area_and_time(): void {
		$user_id = Grants::person( 'head_of_location', Scope::location( $this->hamburg ) );
		Grants::add( $user_id, 'head_of_department', Scope::department( $this->sales ), '2020-01-01', Assignments::day( 10 ) );
		$may = fn ( string $role, Scope $scope, string $last_day ): bool => user_can( $user_id, Capabilities::EDIT_GRANTS, Grant::make( $this->ann, $role, $scope, '2020-01-01', $last_day, 0 ) );
		$own = Scope::team( $this->sales, $this->hamburg );

		$this->assertTrue( $may( 'team_lead', $own, Assignments::day( 10 ) ) );
		$this->assertFalse( $may( 'team_lead', $own, Assignments::day( 11 ) ), 'The location lasts longer, but does not give this role.' );
		$this->assertTrue( $may( 'editor', $own, '' ), 'The location is enough for this one.' );
		$this->assertFalse( $may( 'editor', Scope::department( $this->sales ), '' ) );
		$this->assertFalse( $may( 'team_lead', Scope::team( Departments::add( 'Other' ), $this->hamburg ), Assignments::day( 1 ) ) );
	}

	public function test_nobody_gives_a_role_for_longer_than_their_own(): void {
		$end  = Assignments::day( 30 );
		$head = Grants::person();
		Grants::add( $head, 'head_of_department', Scope::department( $this->sales ), '2020-01-01', $end );
		$grant = fn ( string $first_day, string $last_day ): Grant => Grant::make( $this->ann, 'editor', Scope::department( $this->sales ), $first_day, $last_day, 0 );
		$may   = static fn ( Grant $grant, string $right = Capabilities::EDIT_GRANTS ): bool => user_can( $head, $right, $grant );

		$this->assertTrue( $may( $grant( Assignments::day( 0 ), $end ) ), 'The same day.' );
		$this->assertTrue( $may( $grant( '1990-01-01', Assignments::day( 1 ) ) ), 'A day in the past gives no rights for the past.' );
		$this->assertTrue( $may( $grant( Assignments::day( 5 ), Assignments::day( 5 ) ) ) );
		$this->assertFalse( $may( $grant( Assignments::day( 0 ), Assignments::day( 31 ) ) ) );
		$this->assertFalse( $may( $grant( Assignments::day( 0 ), '' ) ), 'An open end is longer than any day.' );
		$this->assertTrue( $may( $grant( Assignments::day( 0 ), '' ), Capabilities::DELETE_GRANTS ), 'It can be taken away, however long it lasts.' );

		$later = Grants::person();
		Grants::add( $later, 'head_of_department', Scope::department( $this->sales ), Assignments::day( 2 ) );
		$this->assertFalse( user_can( $later, Capabilities::EDIT_GRANTS, $grant( Assignments::day( 5 ), '' ) ), 'Whoever has it later gives it later.' );
	}

	/**
	 * Days are compared as days, although one that ends in New York ends later than one that ends at the site.
	 */
	public function test_the_same_last_day_is_not_longer_at_another_location(): void {
		update_option( 'timezone_string', 'Asia/Tokyo' );
		$york = Locations::add( array( 'time_zone' => 'America/New_York' ) );
		$end  = Assignments::day( 30 );
		$head = Grants::person();
		Grants::add( $head, 'head_of_department', Scope::department( $this->sales ), '2020-01-01', $end );
		$grant = Grant::make( $this->ann, 'editor', Scope::team( $this->sales, $york ), '2020-01-01', $end, 0 );
		$this->assertGreaterThan( Reader::of( $head )[0]->ends_at, $grant->ends_at );
		$this->assertTrue( user_can( $head, Capabilities::EDIT_GRANTS, $grant ) );
	}

	public function test_nobody_gives_themselves_anything(): void {
		$admin = Grants::administrator();
		$head  = Grants::person( 'head_of_department', Scope::department( $this->sales ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		foreach ( array( $admin, $head ) as $user_id ) {
			$own = Grant::make( $user_id, 'editor', Scope::department( $this->sales ), '2020-01-01', '', 0 );
			$this->assertFalse( user_can( $user_id, Capabilities::EDIT_GRANTS, $own ) );
			$this->assertTrue( user_can( $user_id, Capabilities::DELETE_GRANTS, $own ), 'They may give up what they could take from others.' );

			wp_set_current_user( $user_id );
			$added = Editor::add( $user_id, 'editor', Scope::department( $this->sales ), '2020-01-01', '', Capabilities::may_grant() );
			$this->assertSame( 'intrapress_grant_forbidden', $added->get_error_code() );
			$this->assertStringContainsString( 'themselves', $added->get_error_message() );

			$own   = Grants::add( $user_id, 'editor', Scope::department( $this->sales ), '2020-01-01', Assignments::day( 5 ) );
			$more  = Editor::change( $own->id, '2020-01-01', Assignments::day( 6 ), '', Capabilities::may_grant() );
			$early = Editor::change( $own->id, '2019-12-31', Assignments::day( 5 ), '', Capabilities::may_grant() );
			$this->assertSame( array( 'intrapress_grant_forbidden', 'intrapress_grant_forbidden' ), array( $more->get_error_code(), $early->get_error_code() ) );
			$less = Editor::change( $own->id, '2020-01-02', Assignments::day( 4 ), '', Capabilities::may_grant() );
			$this->assertInstanceOf( Grant::class, $less );
			$back = Editor::change( $own->id, '2020-01-02', Assignments::day( 5 ), '', Capabilities::may_grant() );
			$this->assertSame( 'intrapress_grant_forbidden', $back->get_error_code(), 'Not even back to what it was.' );
			$this->assertInstanceOf( Grant::class, Editor::delete( $own->id, '', Capabilities::may_grant() ) );
		}
		$role = Grants::add( $head, 'team_lead', Scope::department( $this->sales ) );
		$this->assertSame( 'intrapress_grant_forbidden', Editor::delete( Reader::of( $head )[0]->id, '', Capabilities::may_grant() )->get_error_code(), 'The head cannot give the role of a head, so not take it either.' );
		$this->assertInstanceOf( Grant::class, Editor::delete( $role->id, '', Capabilities::may_grant() ) );
	}

	public function test_the_last_administrator_stays_whoever_asks(): void {
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'DELETE FROM %i', Schema::table( 'grants' ) ) );
		Reader::forget();
		$admin = Grants::administrator();
		wp_set_current_user( $admin );
		$own = Reader::of( $admin )[0];
		foreach ( array( Editor::delete( $own->id, '', Capabilities::may_grant() ), Editor::change( $own->id, '2020-01-01', Assignments::day( 5 ), '', Capabilities::may_grant() ) ) as $result ) {
			$this->assertSame( array( 'intrapress_grant_refused', 409 ), array( $result->get_error_code(), $result->get_error_data()['status'] ) );
		}
		$added = Editor::add( $this->ann, Roles::ADMINISTRATOR, Scope::organization(), '2020-01-01', '', Capabilities::may_grant() );
		$this->assertInstanceOf( Grant::class, $added );
		$this->assertInstanceOf( Grant::class, Editor::delete( $own->id, '', Capabilities::may_grant() ), 'Now there is another one.' );
	}

	/**
	 * Fewer days take something away, more days give something. Both are asked for the grant as it is and as it will be.
	 */
	public function test_other_days_need_the_right_for_what_they_give(): void {
		$head = Grants::person();
		$end  = Assignments::day( 30 );
		Grants::add( $head, 'head_of_department', Scope::department( $this->sales ), '2020-01-01', $end );
		wp_set_current_user( $head );
		$open   = Grants::add( $this->ann, 'editor', Scope::department( $this->sales ), '2020-01-01' );
		$change = static fn ( int $id, string $first_day, string $last_day ): Grant|WP_Error => Editor::change( $id, $first_day, $last_day, '', Capabilities::may_grant() );

		$this->assertSame( 'intrapress_grant_forbidden', $change( $open->id, '2019-01-01', '' )->get_error_code() );
		$this->assertInstanceOf( Grant::class, $change( $open->id, '2020-01-01', Assignments::day( 90 ) ), 'It gets shorter, although it still lasts longer than the right of the head.' );
		$this->assertSame( 'intrapress_grant_forbidden', $change( $open->id, '2020-01-01', Assignments::day( 91 ) )->get_error_code() );
		$this->assertInstanceOf( Grant::class, $change( $open->id, '2020-01-01', Assignments::day( 5 ) ) );
		$this->assertInstanceOf( Grant::class, $change( $open->id, '2019-01-01', $end ) );

		$foreign = Grants::add( $this->ann, 'editor', Scope::department( Departments::add( 'Other' ) ) );
		$higher  = Grants::add( $this->ann, 'head_of_department', Scope::department( $this->sales ) );
		foreach ( array( $foreign, $higher ) as $grant ) {
			$this->assertSame( 'intrapress_grant_forbidden', $change( $grant->id, '2020-01-01', $end )->get_error_code() );
			$this->assertSame( 'intrapress_grant_forbidden', Editor::delete( $grant->id, '', Capabilities::may_grant() )->get_error_code() );
		}
	}

	/**
	 * A refusal must not tell whether a department exists, the person is there, or somebody has changed the role.
	 */
	public function test_a_refusal_tells_nothing(): void {
		$other = Grants::add( $this->ann, 'editor', Scope::location( $this->hamburg ) );
		wp_set_current_user( Grants::person( 'head_of_department', Scope::department( $this->sales ) ) );
		$may     = Capabilities::may_grant();
		$results = array(
			Editor::add( $this->ann, 'editor', Scope::location( $this->hamburg ), '2020-01-01', '', $may ),
			Editor::add( $this->ann, 'editor', Scope::location( 987654 ), '2020-01-01', '', $may ),
			Editor::add( 987654, 'editor', Scope::department( 987654 ), '2020-01-01', '', $may ),
			Editor::change( $other->id, '2020-01-01', '2020-01-02', 'x', $may ),
			Editor::delete( $other->id, 'x', $may ),
		);
		$this->assertCount( 1, array_unique( array_map( static fn ( WP_Error $error ): string => wp_json_encode( array( $error->get_error_codes(), $error->get_error_messages(), $error->get_error_data() ) ), $results ) ) );
	}

	public function test_a_change_of_somebody_else_is_noticed(): void {
		$grant = Grants::add( $this->ann, 'editor' );
		$this->assertNotSame( $grant->state(), $grant->with_days( '2020-01-01', '2020-01-02' )->state() );
		Editor::change( $grant->id, '2020-01-01', Assignments::day( 5 ) );
		foreach ( array( Editor::change( $grant->id, '2020-01-01', '', $grant->state() ), Editor::delete( $grant->id, $grant->state() ) ) as $result ) {
			$this->assertSame( array( 'intrapress_grant_changed', 409 ), array( $result->get_error_code(), $result->get_error_data()['status'] ) );
		}
		$this->assertInstanceOf( Grant::class, Editor::delete( $grant->id, Reader::get( $grant->id )->state() ) );
		$this->assertSame( 'intrapress_grant_missing', Editor::delete( $grant->id )->get_error_code() );
	}

	/**
	 * The right is asked for after the lock was taken and everything was read again. Here somebody else withdraws it, or moves the department, at the moment
	 * at which this request has the lock, and past the caches of WordPress.
	 */
	public function test_a_right_that_ended_while_the_request_waited_does_not_count(): void {
		$head = Grants::person( 'head_of_department', Scope::department( $this->sales ) );
		wp_set_current_user( $head );
		$scope = Scope::department( $this->field );
		$wpdb  = $GLOBALS['wpdb'];
		foreach ( array(
			'withdrawn' => array(
				static fn () => $wpdb->update( Schema::table( 'grants' ), array( 'ends_at' => '2020-01-02 00:00:00' ), array( 'user_id' => $head ) ),
				static fn () => $wpdb->update( Schema::table( 'grants' ), array( 'ends_at' => null ), array( 'user_id' => $head ) ),
			),
			'moved'     => array(
				fn () => $wpdb->update( $wpdb->term_taxonomy, array( 'parent' => 0 ), array( 'term_id' => $this->field ) ),
				fn () => $wpdb->update( $wpdb->term_taxonomy, array( 'parent' => $this->sales ), array( 'term_id' => $this->field ) ),
			),
		) as $what => list( $change, $back ) ) {
			$is_done   = false;
			$meanwhile = static function ( string $query ) use ( &$is_done, $change ): string {
				if ( ! $is_done && str_contains( $query, 'intrapress_organization.lock' ) && 1 === preg_match( '/^\s*(INSERT|REPLACE|UPDATE)/i', $query ) ) {
					$is_done = true;
					$change();
				}

				return $query;
			};
			$this->assertTrue( user_can( $head, Capabilities::EDIT_GRANTS, Grant::make( $this->ann, 'editor', $scope, '2020-01-01', '', 0 ) ) );
			add_filter( 'query', $meanwhile );
			$added = Editor::add( $this->ann, 'editor', $scope, '2020-01-01', '', Capabilities::may_grant() );
			remove_filter( 'query', $meanwhile );
			$this->assertTrue( $is_done, 'The lock was taken.' );
			$this->assertInstanceOf( WP_Error::class, $added, $what );
			$this->assertSame( 'intrapress_grant_forbidden', $added->get_error_code() );
			$back();
			Access::forget();
		}
		$this->assertInstanceOf( Grant::class, Editor::add( $this->ann, 'editor', $scope, '2020-01-01', '', Capabilities::may_grant() ) );
	}

	public function test_the_editor_is_told_what_is_given_and_what_is_taken_away(): void {
		$asked = array();
		$may   = static function ( Grant $grant, Right $right ) use ( &$asked ): bool {
			$asked[] = "$right->value $grant->first_day-$grant->last_day";

			return true;
		};
		$grant = Editor::add( $this->ann, 'editor', Scope::organization(), '2020-01-01', '2020-12-31', $may );
		Editor::change( $grant->id, '2020-02-01', '2020-11-30', '', $may );
		Editor::change( $grant->id, '2020-01-01', '2020-11-30', '', $may );
		Editor::delete( $grant->id, '', $may );
		$this->assertSame(
			array(
				'edit 2020-01-01-2020-12-31',
				'delete 2020-01-01-2020-12-31',
				'delete 2020-02-01-2020-11-30',
				'edit 2020-01-01-2020-11-30',
				'delete 2020-01-01-2020-11-30',
			),
			$asked
		);
	}

	public function test_who_may_read_which_roles(): void {
		$here  = Grants::add( $this->ann, 'editor', Scope::team( $this->field, $this->hamburg ) );
		$there = Grants::add( $this->ann, 'editor', Scope::department( Departments::add( 'Other' ) ) );
		$all   = Grants::add( $this->ann, 'auditor' );
		$reads = static fn ( int $user_id ): array => array_map( static fn ( mixed $about ): bool => user_can( $user_id, Capabilities::READ_GRANTS, ...( null === $about ? array() : array( $about ) ) ), array( $here, $there, $all, null ) );

		$this->assertSame( array( true, true, true, true ), $reads( Grants::person( Roles::ADMINISTRATOR ) ) );
		$this->assertSame( array( true, false, false, false ), $reads( Grants::person( 'head_of_department', Scope::department( $this->sales ) ) ) );
		$this->assertSame( array( true, false, false, false ), $reads( Grants::person( 'head_of_location', Scope::location( $this->hamburg ) ) ) );
		$this->assertSame( array( true, true, true, false ), $reads( $this->ann ), 'Their own.' );
		$this->assertTrue( user_can( $this->ann, Capabilities::READ_GRANTS, $this->ann ) );
		$this->assertSame( array( false, false, false, false ), $reads( Grants::person( 'human_resources' ) ) );

		$somewhere = static fn ( int $user_id ): array => array( user_can( $user_id, Capabilities::READ_SOME_GRANTS ), user_can( $user_id, Capabilities::EDIT_SOME_ASSIGNMENTS ) );
		$this->assertSame( array( false, false ), $somewhere( $this->ann ), 'What is their own opens no screen.' );
		$this->assertSame( array( true, true ), $somewhere( Grants::person( 'head_of_department', Scope::department( $this->sales ) ) ) );
		$this->assertSame( array( true, false ), $somewhere( Grants::person( 'head_of_location', Scope::location( $this->hamburg ) ) ) );
		$this->assertSame( array( false, true ), $somewhere( Grants::person( 'team_lead', Scope::team( $this->sales, $this->hamburg ) ) ) );
		$this->assertSame( array( false, true ), $somewhere( Grants::person( 'human_resources' ) ) );
	}

	/**
	 * An area this version does not know may be a protected one.
	 */
	public function test_nobody_decides_about_an_area_that_is_not_known(): void {
		$GLOBALS['wpdb']->insert(
			Schema::table( 'grants' ),
			array(
				'user_id'   => $this->ann,
				'role'      => 'editor',
				'scope'     => 'project_group',
				'first_day' => '2020-01-01',
				'starts_at' => '2020-01-01 00:00:00',
			)
		);
		$unknown = Reader::get( $GLOBALS['wpdb']->insert_id );
		$admin   = Grants::administrator();
		foreach ( array( Capabilities::READ_GRANTS, Capabilities::EDIT_GRANTS, Capabilities::DELETE_GRANTS ) as $capability ) {
			$this->assertFalse( user_can( $admin, $capability, $unknown ), $capability );
		}
		$this->assertTrue( user_can( $this->ann, Capabilities::READ_GRANTS, $unknown ), 'It is about them.' );

		$chair = Grant::make( $this->ann, 'committee_chair', Scope::committee( $this->sales ), '2020-01-01', '', 0 );
		$this->assertFalse( user_can( $admin, Capabilities::READ_GRANTS, $chair ), 'Nor through the person.' );
		$this->assertTrue( user_can( $this->ann, Capabilities::READ_GRANTS, $chair ) );
	}

	public function test_a_role_without_the_right_to_grant_gives_nothing_by_its_list(): void {
		$this->assertFalse( user_can( Grants::person( 'team_lead', Scope::department( $this->sales ) ), Capabilities::EDIT_GRANTS, Scope::department( $this->sales ) ) );
		$this->assertTrue( user_can( Grants::person( 'head_of_department', Scope::department( $this->sales ) ), Capabilities::EDIT_GRANTS, Scope::department( $this->field ) ), 'Whether there is anything to give in an area.' );
	}

	public function test_if_the_database_does_not_answer_nobody_gives_anything(): void {
		$admin    = Grants::administrator();
		$grant    = Grant::make( $this->ann, 'editor', Scope::organization(), '2020-01-01', '', 0 );
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		foreach ( array( 'grants', 'assignments' ) as $table ) {
			Access::forget();
			$break   = static fn ( string $query ): string => str_contains( $query, "intrapress_$table" ) ? 'SELECT NOTHING FROM' : $query;
			add_filter( 'query', $break );
			$answers = array( user_can( $admin, Capabilities::EDIT_GRANTS, $grant ), user_can( $admin, Capabilities::DELETE_GRANTS, $grant ), user_can( $admin, Capabilities::READ_SOME_GRANTS ), user_can( $admin, Capabilities::READ_GRANTS ) );
			remove_filter( 'query', $break );
			$this->assertSame( array( false, false, false, false ), $answers, $table );
		}
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		$this->assertTrue( user_can( $admin, Capabilities::EDIT_GRANTS, $grant ) );
	}

	public function test_a_refused_change_leaves_no_trace(): void {
		wp_set_current_user( Grants::person( 'team_lead', Scope::department( $this->sales ) ) );
		$grant = Grants::add( $this->ann, 'editor', Scope::department( $this->sales ) );
		Log_Data::clear();
		Editor::add( $this->ann, 'team_lead', Scope::department( $this->sales ), '2020-01-01', '', Capabilities::may_grant() );
		Editor::change( $grant->id, '2020-01-01', '2020-01-02', '', Capabilities::may_grant() );
		Editor::delete( $grant->id, '', Capabilities::may_grant() );
		$this->assertEquals( array( $grant ), Reader::read( $this->ann ) );
		$this->assertSame( array(), Log_Data::lines() );
	}
}
