<?php
/**
 * Tests for the roles that come with a position.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments as Reader;
use IntraPress\Assignments\Editor;
use IntraPress\Capabilities;
use IntraPress\Database\Schema;
use IntraPress\Organization\Position_Role;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Editor as Grants_Editor;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Permission;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Role_Status;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Source;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers when a role counts that comes with a position, who confirms it, and what ends that. The rules stand in docs/permissions.md.
 *
 * @covers \IntraPress\Permissions\Role_By_Position
 * @covers \IntraPress\Permissions\Role_Status
 * @covers \IntraPress\Permissions\Access
 * @covers \IntraPress\Assignments\Decision
 * @covers \IntraPress\Assignments\Editor
 * @covers \IntraPress\Audit\Role_Decisions
 * @covers \IntraPress\Organization\Position_Role
 */
final class RolesByPositionTest extends WP_UnitTestCase {

	/**
	 * Person who is assigned.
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
	 * Location.
	 *
	 * @var int
	 */
	private int $hamburg;

	/**
	 * Position with the role Team Lead.
	 *
	 * @var int
	 */
	private int $lead;

	/**
	 * People who assign: `admin`, `hr`, `head` of Sales and `team_lead` of Sales.
	 *
	 * @var array<string, int>
	 */
	private array $people;

	public function set_up(): void {
		parent::set_up();
		$this->ann     = Grants::person();
		$this->sales   = Departments::add( 'Sales' );
		$this->hamburg = Locations::add();
		$this->lead    = Departments::add_position( 'Leads a team', 'team_lead' );
		$this->people  = array(
			'admin'     => Grants::administrator(),
			'hr'        => Grants::person( 'human_resources' ),
			'head'      => Grants::person( 'head_of_department', Scope::department( $this->sales ) ),
			'team_lead' => Grants::person( 'team_lead', Scope::department( $this->sales ) ),
		);
	}

	/**
	 * Assigns somebody as somebody.
	 *
	 * @param string               $who     Name of whoever does it.
	 * @param array<string, mixed> $values  Values that differ from Ann leading Sales in Hamburg.
	 * @return Assignment
	 */
	private function assign( string $who, array $values = array() ): Assignment {
		wp_set_current_user( $this->people[ $who ] );
		$added = Editor::add( $values + $this->place(), Capabilities::may_assign( Capabilities::EDIT_ASSIGNMENTS ) );
		$this->assertInstanceOf( Assignment::class, $added );

		return $added;
	}

	/**
	 * Changes or transfers an assignment as somebody.
	 *
	 * @param string               $who    Name of whoever does it.
	 * @param Assignment           $it     Assignment.
	 * @param array<string, mixed> $values New values.
	 * @param string               $method `change` or `transfer`.
	 * @return Assignment
	 */
	private function change( string $who, Assignment $it, array $values, string $method = 'change' ): Assignment {
		wp_set_current_user( $this->people[ $who ] );
		$changed = Editor::$method( $it->id, $values, '', Capabilities::may_assign( Capabilities::EDIT_ASSIGNMENTS ) );
		$this->assertInstanceOf( Assignment::class, $changed );

		return $changed;
	}

	/**
	 * Returns the values of Ann leading Sales in Hamburg.
	 *
	 * @return array<string, mixed>
	 */
	private function place(): array {
		return array(
			'user'       => $this->ann,
			'department' => $this->sales,
			'location'   => $this->hamburg,
			'position'   => $this->lead,
			'first_day'  => '2020-01-01',
		);
	}

	/**
	 * Returns the status and the confirmed days as they are in the database.
	 *
	 * @param Assignment $it Assignment.
	 * @return string Such as "confirmed 2020-01-01-", or "none" without a role.
	 */
	private function status( Assignment $it ): string {
		$role      = Role_By_Position::of( Reader::get( $it->id ) );
		$confirmed = $role?->confirmed();

		return null === $role ? 'none' : trim( $role->status()->value . ( null === $confirmed ? '' : " $confirmed->first_day-$confirmed->last_day" ) );
	}

	/**
	 * Tells whether Ann has the role in Hamburg now.
	 *
	 * @return bool
	 */
	private function leads(): bool {
		return user_can( $this->ann, Capabilities::EDIT_ASSIGNMENTS, Scope::team( $this->sales, $this->hamburg ) );
	}

	public function test_a_role_counts_only_after_somebody_entitled_has_confirmed_it(): void {
		$waiting = $this->assign( 'hr' );
		$this->assertSame( array( 'waiting', false ), array( $this->status( $waiting ), $this->leads() ) );

		foreach ( array( 'hr', 'team_lead' ) as $who ) {
			wp_set_current_user( $this->people[ $who ] );
			foreach ( array( 'confirm', 'decline', 'withdraw' ) as $method ) {
				$this->assertSame( 'intrapress_grant_forbidden', Editor::$method( $waiting->id, '', Capabilities::may_grant() )->get_error_code(), "$who $method" );
			}
		}
		$this->assertFalse( $this->leads() );

		wp_set_current_user( $this->people['head'] );
		$this->assertInstanceOf( Assignment::class, Editor::confirm( $waiting->id, '', Capabilities::may_grant() ) );
		$this->assertSame( array( 'confirmed 2020-01-01-', true ), array( $this->status( $waiting ), $this->leads() ) );
	}

	public function test_whoever_assigns_and_may_give_the_role_confirms_it_with_that(): void {
		foreach ( array(
			'admin'     => 'confirmed 2020-01-01-',
			'head'      => 'confirmed 2020-01-01-',
			'hr'        => 'waiting',
			'team_lead' => 'waiting',
		) as $who => $expected ) {
			$this->assertSame( $expected, $this->status( $this->assign( $who, array( 'user' => Grants::person() ) ) ), $who );
		}
		$this->assertSame( 'waiting', $this->status( Assignments::add( $this->ann, $this->place() ) ), 'A change by the system decides nothing.' );
	}

	public function test_nobody_confirms_their_own(): void {
		foreach ( array( 'admin', 'head' ) as $who ) {
			$own = $this->assign( $who, array( 'user' => $this->people[ $who ] ) );
			$this->assertSame( 'waiting', $this->status( $own ), $who );
			$this->assertSame( 'intrapress_grant_forbidden', Editor::confirm( $own->id, '', Capabilities::may_grant() )->get_error_code() );
		}
		$own = $this->assign(
			'admin',
			array(
				'user'       => $this->people['head'],
				'department' => $this->sales,
				'location'   => 0,
			)
		);
		$this->assertSame( 'confirmed 2020-01-01-', $this->status( $own ) );
		wp_set_current_user( $this->people['head'] );
		$this->assertInstanceOf( Assignment::class, Editor::withdraw( $own->id, '', Capabilities::may_grant() ), 'They may give it up.' );
		$this->assertSame( 'intrapress_grant_forbidden', Editor::confirm( $own->id, '', Capabilities::may_grant() )->get_error_code(), 'But not take it back.' );
	}

	/**
	 * Returns the role of a position with the kind of area it has at each place: a team, a department at all locations, a main location.
	 *
	 * @return array<string, array{string, array{?string, ?string, ?string}}>
	 */
	public function data_places(): array {
		return array(
			'Editor'                  => array( 'editor', array( 'team', 'department', null ) ),
			'Team Lead'               => array( 'team_lead', array( 'team', 'department', null ) ),
			'Head of Department'      => array( 'head_of_department', array( 'team', 'department', null ) ),
			'Head of Location'        => array( 'head_of_location', array( 'location', null, null ) ),
			'for the organization'    => array( 'human_resources', array( null, null, null ) ),
			'for a committee'         => array( 'committee_chair', array( null, null, null ) ),
			'for everybody'           => array( 'employee', array( null, null, null ) ),
			'one that does not exist' => array( 'invented', array( null, null, null ) ),
			'none'                    => array( '', array( null, null, null ) ),
		);
	}

	/**
	 * The place of the assignment is the area. A position is only possible in a department, so a main location has none.
	 *
	 * @dataProvider data_places
	 *
	 * @param string    $role     Key of the role.
	 * @param ?string[] $expected Kind of area at each place.
	 */
	public function test_the_place_of_the_assignment_is_the_area( string $role, array $expected ): void {
		$position = Departments::add_position( 'With a role' );
		// Past every check, as an older version or another plugin could have stored it.
		$GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->termmeta,
			array(
				'term_id'    => $position,
				'meta_key'   => Position_Role::KEY, // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
				'meta_value' => $role, // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
			)
		);
		wp_cache_flush();
		$found = array();
		foreach ( array( array( $this->sales, $this->hamburg, $position ), array( $this->sales, 0, $position ), array( 0, $this->hamburg, 0 ) ) as list( $department, $location, $its_position ) ) {
			$it      = Assignment::make(
				array(
					'department' => $department,
					'location'   => $location,
					'position'   => $its_position,
				) + $this->place() + array(
					'last_day'  => '',
					'main_task' => false,
				)
			);
			$its     = Role_By_Position::of( $it );
			$found[] = $its?->scope->type->value;
		}
		$this->assertSame( $expected, $found );
	}

	public function test_a_role_stays_if_another_assignment_becomes_the_main_task(): void {
		$it   = $this->assign( 'admin', array( 'main_task' => true ) );
		$next = $this->assign(
			'hr',
			array(
				'department' => Departments::add( 'IT' ),
				'position'   => 0,
				'main_task'  => true,
			)
		);
		$this->assertSame( array( false, true ), array( Reader::get( $it->id )->is_primary, Reader::get( $next->id )->is_primary ), 'The mark moves.' );
		$this->assertSame( array( 'confirmed 2020-01-01-', true ), array( $this->status( $it ), $this->leads() ) );
	}

	public function test_role_and_rights_follow_the_days_of_the_assignment(): void {
		$it   = $this->assign(
			'head',
			array(
				'first_day' => Assignments::day( 5 ),
				'last_day'  => Assignments::day( 10 ),
			)
		);
		$may  = fn ( string $moment, int $seconds = 0 ): bool => Access::may( $this->ann, Module::Assignments, Right::Edit, array( Scope::team( $this->sales, $this->hamburg ) ), strtotime( "$moment UTC" ) + $seconds );
		$role = Role_By_Position::of( $it )->confirmed();
		$this->assertSame( array( false, true, true, false ), array( $may( $role->starts_at, -1 ), $may( $role->starts_at ), $may( $role->ends_at, -1 ), $may( $role->ends_at ) ) );

		$this->change( 'hr', $it, array( 'last_day' => Assignments::day( 7 ) ) );
		$shorter = Role_By_Position::of( Reader::get( $it->id ) );
		$this->assertSame( Role_Status::Confirmed, $shorter->status(), 'Fewer days need no decision.' );
		$this->assertSame( array( true, false ), array( $may( $shorter->confirmed()->ends_at, -1 ), $may( $shorter->confirmed()->ends_at ) ) );
	}

	/**
	 * Returns what is changed by whom, and what is left of the confirmation. `{…}` stands for something that is made by the test.
	 *
	 * @return array<string, array{string, array<string, string|int|bool>, string, bool}>
	 */
	public function data_changes(): array {
		// The change, what is left after human resources made it, and whether Ann leads Sales in Hamburg then, after human resources and after an administrator made it.
		$both = array(
			'another department'   => array( array( 'department' => '{other}' ), 'waiting', false, false ),
			'another location'     => array( array( 'location' => '{munich}' ), 'waiting', false, false ),
			'all locations'        => array( array( 'location' => 0 ), 'waiting', false, true ),
			'another position'     => array( array( 'position' => '{editor}' ), 'waiting', false, false ),
			'one without a role'   => array( array( 'position' => 0 ), 'none', false, false ),
			'an earlier first day' => array( array( 'first_day' => '2019-01-01' ), 'waiting 2020-01-01-2030-12-31', true, true ),
			'a later last day'     => array( array( 'last_day' => '2031-12-31' ), 'waiting 2020-01-01-2030-12-31', true, true ),
			'an open end'          => array( array( 'last_day' => '' ), 'waiting 2020-01-01-2030-12-31', true, true ),
			'fewer days'           => array(
				array(
					'first_day' => '2020-02-01',
					'last_day'  => '2030-11-30',
				),
				'confirmed 2020-02-01-2030-11-30',
				true,
				true,
			),
			'the main task'        => array( array( 'main_task' => true ), 'confirmed 2020-01-01-2030-12-31', true, true ),
			'later in all'         => array(
				array(
					'first_day' => '2021-01-01',
					'last_day'  => '2031-12-31',
				),
				'waiting 2021-01-01-2030-12-31',
				true,
				true,
			),
			'other days in all'    => array(
				array(
					'first_day' => '2031-01-01',
					'last_day'  => '2031-12-31',
				),
				'waiting',
				false,
				false,
			),
		);
		$sets = array();
		foreach ( $both as $what => list( $values, $expected, $leads, $leads_by_admin ) ) {
			$sets[ "$what, by human resources" ] = array( 'hr', $values, $expected, $leads );
			// Whoever may give the role confirms with the change, on all days the assignment has then.
			$days = $values + array(
				'first_day' => '2020-01-01',
				'last_day'  => '2030-12-31',
			);

			$sets[ "$what, by an administrator" ] = array( 'admin', $values, 'none' === $expected ? 'none' : "confirmed {$days['first_day']}-{$days['last_day']}", $leads_by_admin );
		}

		return $sets;
	}

	/**
	 * What ends a confirmation.
	 *
	 * @dataProvider data_changes
	 *
	 * @param string               $who      Whoever changes it.
	 * @param array<string, mixed> $values   New values.
	 * @param string               $expected Status and confirmed days after it.
	 * @param bool                 $leads    Whether Ann leads Sales in Hamburg after it.
	 */
	public function test_what_ends_a_confirmation( string $who, array $values, string $expected, bool $leads ): void {
		$make = array(
			'{other}'  => static fn (): int => Departments::add( 'Other' ),
			'{munich}' => static fn (): int => Locations::add(),
			'{editor}' => static fn (): int => Departments::add_position( 'Editor in chief', 'editor' ),
		);
		$it   = $this->assign( 'admin', array( 'last_day' => '2030-12-31' ) );
		$this->change( $who, $it, array_map( static fn ( mixed $value ): mixed => is_string( $value ) && isset( $make[ $value ] ) ? $make[ $value ]() : $value, $values ) );
		$this->assertSame( $expected, $this->status( $it ) );
		$this->assertSame( $leads, $this->leads() );
	}

	public function test_days_that_were_taken_away_do_not_come_back_with_the_assignment(): void {
		$it = $this->assign( 'admin' );
		$this->change( 'admin', $it, array( 'last_day' => Assignments::day( -1 ) ) );
		$this->assertFalse( $this->leads() );
		$this->change( 'hr', $it, array( 'last_day' => '' ) );
		$this->assertSame( 'waiting 2020-01-01-' . Assignments::day( -1 ), $this->status( $it ) );
		$this->assertFalse( $this->leads() );
	}

	/**
	 * Whoever has the role may change the assignments of the team, and with them their own.
	 */
	public function test_a_team_lead_cannot_make_their_own_role_longer_or_larger(): void {
		$it                  = $this->assign( 'admin', array( 'last_day' => Assignments::day( 5 ) ) );
		$this->people['ann'] = $this->ann;
		$this->change( 'ann', $it, array( 'last_day' => '' ) );
		$this->assertSame( 'waiting 2020-01-01-' . Assignments::day( 5 ), $this->status( $it ) );
		$this->assertTrue( $this->leads(), 'What was confirmed stays.' );

		wp_set_current_user( $this->ann );
		$larger = Editor::change( $it->id, array( 'location' => 0 ), '', Capabilities::may_assign( Capabilities::EDIT_ASSIGNMENTS ) );
		$this->assertSame( 'intrapress_assignment_forbidden', $larger->get_error_code() );
		$this->assertSame( 'intrapress_grant_forbidden', Editor::confirm( $it->id, '', Capabilities::may_grant() )->get_error_code() );
	}

	public function test_a_transfer_begins_without_the_old_confirmation(): void {
		foreach ( array(
			'hr'    => 'waiting',
			'admin' => 'confirmed ' . Assignments::day( 1 ) . '-',
		) as $who => $expected ) {
			$it  = $this->assign( 'admin', array( 'user' => Grants::person() ) );
			$new = $this->change(
				$who,
				$it,
				array(
					'location'  => Locations::add(),
					'first_day' => Assignments::day( 1 ),
				),
				'transfer'
			);
			$this->assertSame( array( 'confirmed 2020-01-01-' . Assignments::day( 0 ), $expected ), array( $this->status( $it ), $this->status( $new ) ), 'The old one keeps what was, until its last day.' );
		}
	}

	public function test_another_role_of_the_position_waits_for_everybody_in_it(): void {
		$it = $this->assign( 'admin' );
		$this->assertTrue( $this->leads() );
		update_term_meta( $this->lead, Position_Role::KEY, 'head_of_department' );
		$this->assertSame( array( 'waiting', false ), array( $this->status( $it ), $this->leads() ), 'Also if an administrator changed it: that is no decision about each person.' );
		delete_term_meta( $this->lead, Position_Role::KEY );
		$this->assertSame( array( 'none', false ), array( $this->status( $it ), $this->leads() ) );
		update_term_meta( $this->lead, Position_Role::KEY, 'team_lead' );
		$this->assertSame( array( 'confirmed 2020-01-01-', true ), array( $this->status( $it ), $this->leads() ), 'What was confirmed for this role counts again.' );
	}

	/**
	 * A new role must not count at once because somebody corrects something else in the assignment.
	 */
	public function test_a_role_that_waits_is_not_confirmed_by_the_way(): void {
		$it = $this->assign( 'hr' );
		$this->change( 'admin', $it, array( 'last_day' => '2030-12-31' ) );
		$this->assertSame( 'waiting', $this->status( $it ) );
		wp_set_current_user( $this->people['admin'] );
		Editor::decline( $it->id );
		$this->change( 'admin', $it, array( 'last_day' => '' ) );
		$this->assertSame( 'waiting', $this->status( $it ), 'Nobody declined the new days.' );
		Editor::decline( $it->id );
		$this->change( 'admin', $it, array( 'last_day' => '2030-12-31' ) );
		$this->assertSame( 'declined', $this->status( $it ) );
	}

	public function test_what_can_be_decided(): void {
		wp_set_current_user( $this->people['admin'] );
		$it     = $this->assign( 'hr' );
		$decide = static function ( string $method ) use ( $it ): string {
			$result = Editor::$method( $it->id );

			return $result instanceof WP_Error ? $result->get_error_code() . ' ' . $result->get_error_data()['status'] : 'ok';
		};
		$steps  = array();
		foreach ( array( 'withdraw', 'decline', 'decline', 'withdraw', 'confirm', 'confirm', 'decline', 'withdraw', 'withdraw' ) as $method ) {
			$steps[] = "$method: " . $decide( $method ) . ', ' . $this->status( $it );
		}
		$settled = 'intrapress_role_settled 409';
		$this->assertSame(
			array(
				"withdraw: $settled, waiting",
				'decline: ok, declined',
				"decline: $settled, declined",
				"withdraw: $settled, declined",
				'confirm: ok, confirmed 2020-01-01-',
				"confirm: $settled, confirmed 2020-01-01-",
				"decline: $settled, confirmed 2020-01-01-",
				'withdraw: ok, declined',
				"withdraw: $settled, declined",
			),
			$steps
		);

		// Some days are confirmed, others wait.
		$part = $this->assign(
			'admin',
			array(
				'user'     => Grants::person(),
				'last_day' => '2030-12-31',
			)
		);
		$this->change( 'hr', $part, array( 'last_day' => '' ) );
		Editor::decline( $part->id );
		$this->assertSame( 'declined 2020-01-01-2030-12-31', $this->status( $part ), 'What was confirmed stays.' );
		Editor::confirm( $part->id );
		$this->assertSame( 'confirmed 2020-01-01-', $this->status( $part ) );

		$past = Assignments::add( Grants::person(), array( 'last_day' => '2020-12-31' ) + $this->place() );
		$none = Assignments::add( Grants::person(), array( 'position' => 0 ) + $this->place() );
		foreach ( array( 'confirm', 'decline', 'withdraw' ) as $method ) {
			$this->assertSame( 'intrapress_role_settled', Editor::$method( $past->id )->get_error_code(), 'It is over.' );
			$this->assertSame( 'intrapress_role_missing', Editor::$method( $none->id )->get_error_code() );
			$this->assertSame( 404, Editor::$method( 987654 )->get_error_data()['status'] );
		}
	}

	public function test_a_change_of_somebody_else_is_noticed(): void {
		$it    = $this->assign( 'hr' );
		$state = static fn (): string => Role_By_Position::of( Reader::get( $it->id ) )->state();
		$old   = $state();
		$ways  = array(
			'the days'     => fn () => $this->change( 'hr', $it, array( 'last_day' => '2030-12-31' ) ),
			'the role'     => fn () => update_term_meta( $this->lead, Position_Role::KEY, 'editor' ),
			'the decision' => static fn () => Editor::decline( $it->id ),
		);
		foreach ( $ways as $what => $change ) {
			$change();
			$result = Editor::confirm( $it->id, $old );
			$this->assertInstanceOf( WP_Error::class, $result, $what );
			$this->assertSame( array( 'intrapress_assignment_changed', 409 ), array( $result->get_error_code(), $result->get_error_data()['status'] ) );
			$old = $state();
		}
		wp_set_current_user( $this->people['hr'] );
		$this->assertSame( 'intrapress_grant_forbidden', Editor::confirm( $it->id, 'x', Capabilities::may_grant() )->get_error_code(), 'Without the right the answer does not tell of a change.' );
		$this->assertInstanceOf( Assignment::class, Editor::confirm( $it->id, $old ) );
	}

	public function test_the_core_names_the_assignment_behind_a_right(): void {
		$below = Departments::add( 'Field Sales', $this->sales );
		$it    = $this->assign( 'head' );
		$found = Access::reasons( $this->ann, Module::Assignments, Right::Edit, array( Scope::team( $below, $this->hamburg ) ) );
		$this->assertCount( 1, $found );
		$this->assertInstanceOf( Permission::class, $found[0] );
		$this->assertSame( array( Source::Position, 'team_lead', $it->id, $this->people['head'], array( $this->sales, $below ) ), array( $found[0]->source, $found[0]->role->key, $found[0]->assignment->id, $found[0]->grant->granted_by, $found[0]->path ) );
	}

	/**
	 * A head by position gives roles as any head does, but not beyond their own last day, also if more days wait.
	 */
	public function test_who_has_the_role_by_position_grants_with_it(): void {
		$head = Departments::add_position( 'Head', 'head_of_department' );
		$it   = $this->assign(
			'admin',
			array(
				'position' => $head,
				'last_day' => Assignments::day( 30 ),
			)
		);
		$this->change( 'hr', $it, array( 'last_day' => '' ) );
		wp_set_current_user( $this->ann );
		$add = fn ( string $last_day ): Grant|WP_Error => Grants_Editor::add( Grants::person(), 'editor', Scope::team( $this->sales, $this->hamburg ), '2020-01-01', $last_day, Capabilities::may_grant() );
		$this->assertInstanceOf( Grant::class, $add( Assignments::day( 30 ) ) );
		$this->assertInstanceOf( WP_Error::class, $add( Assignments::day( 31 ) ) );
		$this->assertInstanceOf( WP_Error::class, $add( '' ) );

		$this->people['ann'] = $this->ann;
		$this->assertSame( 'waiting', $this->status( $this->assign( 'ann', array( 'user' => Grants::person() ) ) ), 'The assignment lasts longer than their right to give the role.' );
		$this->assertSame(
			'confirmed 2020-01-01-' . Assignments::day( 30 ),
			$this->status(
				$this->assign(
					'ann',
					array(
						'user'     => Grants::person(),
						'last_day' => Assignments::day( 30 ),
					)
				)
			)
		);
	}

	/**
	 * Rows somebody has written into the table give nothing beyond the assignment.
	 */
	public function test_a_row_that_was_changed_in_the_database_gives_nothing_more(): void {
		$it = $this->assign( 'admin', array( 'last_day' => '2030-12-31' ) );
		foreach ( array(
			array( 'role_last_day' => null ),
			array( 'role_last_day' => '2031-01-01' ),
			array( 'role_first_day' => '2019-12-31' ),
			array( 'role' => 'administrator' ),
			array( 'role' => '' ),
			array( 'role_first_day' => null ),
		) as $columns ) {
			$GLOBALS['wpdb']->update( Schema::table( 'assignments' ), $columns + $it->to_row(), array( 'id' => $it->id ) );
			Access::forget();
			$this->assertSame( array( 'waiting', false ), array( $this->status( $it ), $this->leads() ), wp_json_encode( $columns ) );
		}
	}

	public function test_if_the_database_does_not_answer_no_role_counts(): void {
		$it       = $this->assign( 'admin' );
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		foreach ( array( 'break_reading', 'break_terms' ) as $break ) {
			Access::forget();
			add_filter( 'query', array( Table_Audit::class, $break ) );
			$answers = array( $this->leads(), Access::permissions( $this->ann ) instanceof WP_Error, Access::unreadable( $this->ann ) instanceof WP_Error, Editor::confirm( $it->id ) );
			remove_filter( 'query', array( Table_Audit::class, $break ) );
			$this->assertSame( array( false, true, true ), array_slice( $answers, 0, 3 ), $break );
			$this->assertSame( 500, $answers[3]->get_error_data()['status'] );
		}

		// Without the positions an assignment is still possible, and its role waits.
		wp_set_current_user( $this->people['hr'] );
		$place = array( 'user' => Grants::person() ) + $this->place();
		add_filter( 'query', array( Table_Audit::class, 'break_terms' ) );
		$added = Editor::add( $place, Capabilities::may_assign( Capabilities::EDIT_ASSIGNMENTS ) );
		remove_filter( 'query', array( Table_Audit::class, 'break_terms' ) );
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		$this->assertSame( array( 'waiting', true ), array( $this->status( $added ), $this->leads() ) );

		Access::forget();
		$break    = static fn ( string $query ): string => 1 === preg_match( '/^\s*UPDATE\b.*intrapress_assignments/s', $query ) ? 'SELECT NOTHING FROM' : $query;
		add_filter( 'query', $break );
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		$failed   = Editor::confirm( $added->id );
		remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		$this->assertSame( 'intrapress_assignment_not_written', $failed->get_error_code() );
	}

	public function test_every_decision_is_recorded(): void {
		$teams = '"scope":"team","department":' . $this->sales . ',"location":' . $this->hamburg;
		$role  = static fn ( string $first, string $last = '', string $key = 'team_lead' ): string => "{\"granted_role\":\"$key\",$teams,\"first_day\":\"$first\",\"last_day\":\"$last\"}";
		$lines = static function (): array {
			$lines = array_values( preg_grep( '/^position_role/', Log_Data::lines() ) );
			Log_Data::clear();

			return $lines;
		};
		Log_Data::clear();
		$it = $this->assign( 'hr' );
		$this->assertSame( array(), $lines(), 'Nobody has decided anything.' );
		wp_set_current_user( $this->people['head'] );
		Editor::decline( $it->id );
		$this->assertSame( array( "position_role_declined $this->ann >" . $role( '2020-01-01' ) ), $lines() );
		Editor::confirm( $it->id );
		$row = array_values( array_filter( Log_Data::rows(), static fn ( array $row ): bool => 'position_role_confirmed' === $row['action'] ) )[0];
		$this->assertSame( array( (string) $this->people['head'], (string) $this->ann, (string) $it->id ), array( $row['actor_id'], $row['user_id'], $row['object_id'] ) );
		$this->assertSame( array( "position_role_confirmed $this->ann >" . $role( '2020-01-01' ) ), $lines() );
		$this->change( 'hr', $it, array( 'last_day' => '2030-12-31' ) );
		$this->assertSame( array(), $lines(), 'The entry about the assignment says it.' );
		$this->change( 'admin', $it, array( 'last_day' => '2031-12-31' ) );
		$this->assertCount( 1, $lines(), 'More days were confirmed.' );
		$this->change( 'hr', $it, array( 'location' => 0 ) );
		$this->assertSame( array( "position_role_withdrawn $this->ann " . $role( '2020-01-01', '2031-12-31' ) . '>' ), $lines() );
		$this->change( 'admin', $it, array( 'location' => $this->hamburg ) );
		$this->assertCount( 1, $lines() );
		Editor::withdraw( $it->id );
		$this->assertSame( array( "position_role_withdrawn $this->ann " . $role( '2020-01-01', '2031-12-31' ) . '>' ), $lines() );
		Editor::confirm( $it->id );
		$lines();
		Editor::delete( $it->id );
		$this->assertCount( 1, $lines(), 'Lost with the assignment.' );
		$this->assign( 'admin' );
		$lines();
		wp_delete_user( $this->ann );
		$this->assertCount( 1, $lines(), 'And with the account.' );
	}

	public function test_only_certain_roles_come_with_a_position(): void {
		$this->assertSame( array( 'editor', 'team_lead', 'head_of_department', 'head_of_location' ), array_keys( Position_Role::choices() ) );
		foreach ( array( 'administrator', 'human_resources', 'auditor', 'committee_chair', 'employee', 'invented', array( 'editor' ), 5, null ) as $value ) {
			update_term_meta( $this->lead, Position_Role::KEY, 'editor' );
			update_term_meta( $this->lead, Position_Role::KEY, $value );
			$this->assertSame( '', get_term_meta( $this->lead, Position_Role::KEY, true ), wp_json_encode( $value ) );
			$this->assertNull( Position_Role::of( $this->lead ) );
		}
	}

	public function test_only_who_manages_positions_chooses_their_role(): void {
		foreach ( array(
			'admin' => true,
			'hr'    => false,
			'head'  => false,
		) as $who => $may ) {
			$this->assertSame( $may, user_can( $this->people[ $who ], 'edit_term_meta', $this->lead, Position_Role::KEY ), $who );
			wp_set_current_user( $this->people[ $who ] );
			$request = new \WP_REST_Request( 'POST', "/intrapress/v1/positions/$this->lead" );
			$request->set_body_params( array( 'meta' => array( 'role' => 'editor' ) ) );
			$response = rest_do_request( $request );
			$this->assertSame( $may ? 200 : 403, $response->get_status(), $who );
			$this->assertSame( 'editor', get_term_meta( $this->lead, Position_Role::KEY, true ) );
		}
		wp_set_current_user( $this->people['admin'] );
		$request = new \WP_REST_Request( 'POST', "/intrapress/v1/positions/$this->lead" );
		$request->set_body_params( array( 'meta' => array( 'role' => 'administrator' ) ) );
		$this->assertSame( 400, rest_do_request( $request )->get_status() );
	}
}
