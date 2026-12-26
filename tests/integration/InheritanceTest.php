<?php
/**
 * Tests for the inheritance between departments.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Capabilities;
use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments as Type;
use IntraPress\Organization\Inheritance;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers which rights come down from a department to those below it. The rules stand in docs/permissions.md.
 *
 * @covers \IntraPress\Organization\Inheritance
 * @covers \IntraPress\Database\Term_Map
 * @covers \IntraPress\Permissions\Access
 */
final class InheritanceTest extends WP_UnitTestCase {

	/**
	 * Departments by name, each below the one before: company, sales, field, north.
	 *
	 * @var array<string, int>
	 */
	private array $tree = array();

	public function set_up(): void {
		parent::set_up();
		$parent = 0;
		foreach ( array( 'company', 'sales', 'field', 'north' ) as $name ) {
			$parent              = Departments::add( ucfirst( $name ), $parent );
			$this->tree[ $name ] = $parent;
		}
	}

	/**
	 * Switches the inheritance of a department.
	 *
	 * @param string $name  Name.
	 * @param bool   $is_on Whether it hands down.
	 */
	private function turn( string $name, bool $is_on ): void {
		update_term_meta( $this->tree[ $name ], Department_Field::Inheritance->key(), $is_on );
	}

	/**
	 * Returns the names of the departments that somebody may edit.
	 *
	 * @param int $user_id ID of the person.
	 * @return string[]
	 */
	private function reached( int $user_id ): array {
		return array_keys( array_filter( $this->tree, static fn ( int $id ): bool => user_can( $user_id, 'edit_term', $id ) ) );
	}

	/**
	 * Returns which departments are off, and whom the heads of company, sales and field reach then.
	 *
	 * @return array<string, array{string[], string[], string[], string[]}>
	 */
	public function data_switches(): array {
		return array(
			'all on'           => array( array(), array( 'company', 'sales', 'field', 'north' ), array( 'sales', 'field', 'north' ), array( 'field', 'north' ) ),
			// The example of the document.
			'one in between'   => array( array( 'sales' ), array( 'company', 'sales' ), array( 'sales' ), array( 'field', 'north' ) ),
			'the top'          => array( array( 'company' ), array( 'company' ), array( 'sales', 'field', 'north' ), array( 'field', 'north' ) ),
			'one further down' => array( array( 'field' ), array( 'company', 'sales', 'field' ), array( 'sales', 'field' ), array( 'field' ) ),
			'the last one'     => array( array( 'north' ), array( 'company', 'sales', 'field', 'north' ), array( 'sales', 'field', 'north' ), array( 'field', 'north' ) ),
			'two'              => array( array( 'company', 'field' ), array( 'company' ), array( 'sales', 'field' ), array( 'field' ) ),
		);
	}

	/**
	 * A department that is off hands nothing down, neither its own rights nor those from above.
	 *
	 * @dataProvider data_switches
	 *
	 * @param string[] $off     Departments that are off.
	 * @param string[] $company What the head of Company reaches.
	 * @param string[] $sales   What the head of Sales reaches.
	 * @param string[] $field   What the head of Field Sales reaches.
	 */
	public function test_what_is_switched_off_hands_nothing_down( array $off, array $company, array $sales, array $field ): void {
		$heads = array();
		foreach ( array( 'company', 'sales', 'field' ) as $name ) {
			$heads[ $name ] = Grants::person( 'head_of_department', Scope::department( $this->tree[ $name ] ) );
		}
		$this->assertSame( array( 'company', 'sales', 'field', 'north' ), $this->reached( $heads['company'] ), 'It is on as long as nobody has chosen.' );
		foreach ( $off as $name ) {
			$this->turn( $name, false );
		}
		$this->assertSame( array( $company, $sales, $field ), array_map( array( $this, 'reached' ), array_values( $heads ) ) );

		foreach ( array_keys( $heads ) as $name ) {
			$below = array_map( fn ( int $id ): string => (string) array_search( $id, $this->tree, true ), Inheritance::below( $this->tree[ $name ] ) );
			$this->assertSame( $this->reached( $heads[ $name ] ), array( $name, ...$below ), 'Up and down are the same tree.' );
		}
		foreach ( $off as $name ) {
			$this->turn( $name, true );
		}
		$this->assertSame( array( 'company', 'sales', 'field', 'north' ), $this->reached( $heads['company'] ) );
	}

	public function test_a_team_reaches_the_teams_below_it_at_its_location_only(): void {
		$hamburg = Locations::add();
		$munich  = Locations::add();
		$lead    = Grants::person( 'team_lead', Scope::team( $this->tree['sales'], $hamburg ) );
		$may     = static fn ( Scope $area ): bool => user_can( $lead, Capabilities::EDIT_ASSIGNMENTS, $area );
		$this->assertTrue( $may( Scope::team( $this->tree['north'], $hamburg ) ) );
		$this->assertFalse( $may( Scope::team( $this->tree['north'], $munich ) ) );
		$this->assertFalse( $may( Scope::department( $this->tree['north'] ) ), 'A team is not all of the department, also below.' );
		$this->assertFalse( $may( Scope::team( $this->tree['company'], $hamburg ) ), 'Nothing goes up.' );
		$this->assertFalse( $may( Scope::location( $hamburg ) ) );

		$head = Grants::person( 'team_lead', Scope::department( $this->tree['sales'] ) );
		$this->assertTrue( user_can( $head, Capabilities::EDIT_ASSIGNMENTS, Scope::team( $this->tree['north'], $munich ) ) );
		$this->assertFalse( user_can( $head, Capabilities::EDIT_ASSIGNMENTS, Scope::location( $munich ) ) );
	}

	public function test_the_answer_says_which_way_a_right_came_down(): void {
		$hamburg = Locations::add();
		$user_id = Grants::person( 'team_lead', Scope::department( $this->tree['company'] ) );
		Grants::add( $user_id, 'team_lead', Scope::team( $this->tree['field'], $hamburg ) );
		$path = fn ( string $name ): array => array_column( Access::reasons( $user_id, Module::Assignments, Right::Edit, array( Scope::team( $this->tree[ $name ], $hamburg ) ) ), 'path' );

		$this->assertSame( array( array() ), $path( 'company' ), 'Nothing was inherited.' );
		$this->assertSame( array( array( $this->tree['company'], $this->tree['sales'] ) ), $path( 'sales' ) );
		$this->assertSame( array( array( $this->tree['company'], $this->tree['sales'], $this->tree['field'] ), array() ), $path( 'field' ) );
		$this->assertSame( array( array_values( $this->tree ), array( $this->tree['field'], $this->tree['north'] ) ), $path( 'north' ) );
	}

	public function test_a_move_changes_the_rights_at_once(): void {
		wp_set_current_user( Grants::administrator() );
		$other = Departments::add( 'Other' );
		$head  = Grants::person( 'head_of_department', Scope::department( $this->tree['sales'] ) );
		$new   = Grants::person( 'head_of_department', Scope::department( $other ) );
		$own   = Grants::person( 'head_of_department', Scope::department( $this->tree['field'] ) );
		$this->assertSame( array( 'sales', 'field', 'north' ), $this->reached( $head ) );

		wp_update_term( $this->tree['field'], Type::NAME, array( 'parent' => $other ) );
		$this->assertSame( array( array( 'sales' ), array( 'field', 'north' ), array( 'field', 'north' ) ), array( $this->reached( $head ), $this->reached( $new ), $this->reached( $own ) ) );

		wp_update_term( $this->tree['field'], Type::NAME, array( 'parent' => 0 ) );
		$this->assertSame( array( array( 'sales' ), array(), array( 'field', 'north' ) ), array( $this->reached( $head ), $this->reached( $new ), $this->reached( $own ) ) );
	}

	public function test_a_department_with_others_below_or_a_role_is_not_deleted(): void {
		$admin = Grants::administrator();
		$this->assertFalse( user_can( $admin, 'delete_term', $this->tree['sales'] ) );
		$this->assertTrue( user_can( $admin, 'delete_term', $this->tree['north'] ) );
		Grants::person( 'editor', Scope::department( $this->tree['north'] ) );
		$this->assertFalse( user_can( $admin, 'delete_term', $this->tree['north'] ) );
	}

	/**
	 * WordPress prevents circles. The question has to end if somebody makes one in the database.
	 */
	public function test_a_circle_in_the_database_does_no_harm(): void {
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->term_taxonomy, array( 'parent' => $this->tree['north'] ), array( 'term_id' => $this->tree['company'] ) );
		clean_term_cache( $this->tree['company'], Type::NAME );
		$this->assertSame( array( $this->tree['company'], $this->tree['north'], $this->tree['field'] ), Inheritance::above( $this->tree['sales'] ) );
		$this->assertSame( array( $this->tree['field'], $this->tree['north'], $this->tree['company'] ), Inheritance::below( $this->tree['sales'] ) );
		$this->assertSame( array(), Inheritance::above( 987654 ) );
		$this->assertSame( array(), Inheritance::below( 987654 ) );
	}

	/**
	 * The oldest of two rows counts, as everywhere in WordPress, and what makes no sense is no choice.
	 */
	public function test_broken_values_mean_the_same_as_in_the_form(): void {
		$key  = Department_Field::Inheritance->key();
		$head = Grants::person( 'head_of_department', Scope::department( $this->tree['sales'] ) );
		foreach ( array( array( 'x', '0' ), array( '0', '1' ), array( '', '1' ), array( '1', '0' ) ) as $values ) {
			delete_term_meta( $this->tree['sales'], $key );
			foreach ( $values as $value ) {
				$GLOBALS['wpdb']->insert(
					$GLOBALS['wpdb']->termmeta,
					array(
						'term_id'    => $this->tree['sales'],
						'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
						'meta_value' => $value, // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
					)
				);
			}
			wp_cache_flush();
			$this->assertSame( Department_Field::Inheritance->of( $this->tree['sales'] ), in_array( 'field', $this->reached( $head ), true ), wp_json_encode( $values ) );
		}
	}

	public function test_without_the_tree_only_the_direct_right_holds(): void {
		$head      = Grants::person( 'head_of_department', Scope::department( $this->tree['sales'] ) );
		$suppress  = $GLOBALS['wpdb']->suppress_errors();
		$ask       = static fn ( int $id ): array|WP_Error => Access::reasons( $head, Module::Departments, Right::Edit, array( Scope::department( $id ) ) );
		add_filter( 'query', array( Table_Audit::class, 'break_terms' ) );
		$direct    = $ask( $this->tree['sales'] );
		$inherited = $ask( $this->tree['field'] );
		$may       = user_can( $head, 'edit_term', $this->tree['field'] );
		$reason    = Access::unreadable( $head );
		remove_filter( 'query', array( Table_Audit::class, 'break_terms' ) );
		$GLOBALS['wpdb']->suppress_errors( $suppress );

		$this->assertCount( 1, $direct );
		$this->assertInstanceOf( WP_Error::class, $inherited, 'It is not known, which is something else than no.' );
		$this->assertFalse( $may );
		$this->assertInstanceOf( WP_Error::class, $reason );
		$this->assertTrue( user_can( $head, 'edit_term', $this->tree['field'] ), 'The error was not kept.' );
		$this->assertNull( Access::unreadable( $head ) );
	}
}
