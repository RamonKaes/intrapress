<?php
/**
 * Tests for departments and positions.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audit\Organization_Changes;
use IntraPress\Locations\Deletion;
use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments as Type;
use IntraPress\Organization\Hidden_Terms;
use IntraPress\Organization\Position_Role;
use IntraPress\Organization\Positions;
use IntraPress\Organization\Term_Deletion;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers what is stored, what is refused and what is recorded, whoever does it.
 *
 * @covers \IntraPress\Organization\Departments
 * @covers \IntraPress\Organization\Department_Field
 * @covers \IntraPress\Organization\Positions
 * @covers \IntraPress\Organization\Term_Deletion
 * @covers \IntraPress\Organization\Obstacle
 * @covers \IntraPress\Organization\Hidden_Terms
 * @covers \IntraPress\Audit\Organization_Changes
 */
final class DepartmentsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Departments::restore_fields();
	}

	/**
	 * Returns the parent as the database has it.
	 *
	 * @param int $term_id ID.
	 * @return int
	 */
	private function parent_of( int $term_id ): int {
		clean_term_cache( $term_id, Type::NAME );

		return get_term( $term_id, Type::NAME )->parent;
	}

	public function test_where_a_department_exists_is_stored_in_one_form(): void {
		$one     = Locations::add();
		$two     = Locations::add( array(), array( 'post_status' => 'draft' ) );
		$post    = self::factory()->post->create();
		$field   = Department_Field::Locations;
		$term_id = Departments::add();
		$this->assertSame( array(), $field->of( $term_id ), 'Not stated yet.' );

		foreach ( array(
			array( array(), array() ),
			array( array( 0 ), array( 0 ) ),
			array( array( '0', (string) $one ), array( 0 ) ),
			array( array( (string) $one, $two, $one ), array( $one, $two ) ),
		) as list( $value, $expected ) ) {
			$this->assertSame( $expected, $field->normalize( $value ) );
			update_term_meta( $term_id, $field->key(), $value );
			$this->assertSame( $expected, $field->of( $term_id ) );
		}
		// Nothing that is no location may come to mean all of them.
		foreach ( array( null, '', 0, '0', true, array( '' ), array( null ), array( false ), array( 'x' ), array( -1 ), array( '1.0' ), array( array() ), array( $post ), array( PHP_INT_MAX ) ) as $value ) {
			$this->assertNull( $field->normalize( $value ), (string) wp_json_encode( $value ) );
		}
	}

	public function test_a_broken_stored_value_means_not_stated(): void {
		$term_id = Departments::add();
		foreach ( array( 'x', '', '0', array( 'x' ) ) as $value ) {
			remove_all_filters( 'sanitize_term_meta_' . Department_Field::Locations->key() . '_for_' . Type::NAME );
			remove_all_filters( 'sanitize_term_meta_' . Department_Field::Locations->key() );
			update_term_meta( $term_id, Department_Field::Locations->key(), $value );
			$this->assertSame( array(), Department_Field::Locations->of( $term_id ) );
		}
	}

	public function test_inheritance_is_on_until_it_is_switched_off(): void {
		$term_id = Departments::add();
		$field   = Department_Field::Inheritance;
		$this->assertTrue( $field->of( $term_id ) );
		update_term_meta( $term_id, $field->key(), false );
		wp_cache_flush();
		$this->assertFalse( $field->of( $term_id ) );
		update_term_meta( $term_id, $field->key(), '1' );
		$this->assertTrue( $field->of( $term_id ) );
		foreach ( array( 'yes', array(), 2, null ) as $value ) {
			$this->assertNull( $field->normalize( $value ) );
		}
	}

	public function test_a_department_is_not_moved_under_itself_or_its_own(): void {
		$sales  = Departments::add( 'Sales' );
		$field  = Departments::add( 'Field Sales', $sales );
		$team   = Departments::add( 'Key Accounts', $field );
		$it     = Departments::add( 'IT' );
		$region = self::factory()->term->create( array( 'taxonomy' => \IntraPress\Locations\Post_Type::REGION ) );

		foreach ( array( $field, $team, $region, 999999 ) as $wrong ) {
			wp_update_term( $field, Type::NAME, array( 'parent' => $wrong ) );
			$this->assertSame( $sales, $this->parent_of( $field ), "Parent $wrong" );
		}
		wp_update_term( $field, Type::NAME, array( 'parent' => $it ) );
		$this->assertSame( $it, $this->parent_of( $field ) );
		$this->assertSame( $field, $this->parent_of( $team ), 'What is below goes with it.' );
		wp_update_term( $field, Type::NAME, array( 'parent' => 0 ) );
		$this->assertSame( 0, $this->parent_of( $field ) );

		foreach ( array( $region, 999999 ) as $wrong ) {
			$this->assertInstanceOf( WP_Error::class, wp_insert_term( 'Lost', Type::NAME, array( 'parent' => $wrong ) ) );
		}
		$this->assertNull( term_exists( 'Lost', Type::NAME ) );
	}

	public function test_names_repeat_under_different_parents_only(): void {
		$sales = Departments::add( 'Sales' );
		$it    = Departments::add( 'IT' );
		$one   = Departments::add( 'Support', $sales );
		$two   = Departments::add( 'Support', $it );

		$this->assertNotSame( get_term( $one )->slug, get_term( $two )->slug );
		$this->assertInstanceOf( WP_Error::class, wp_insert_term( 'Support', Type::NAME, array( 'parent' => $it ) ) );
		$this->assertInstanceOf( WP_Error::class, wp_insert_term( 'Team Lead', Positions::NAME, array( 'slug' => get_term( Departments::add_position() )->slug ) ) );
	}

	/**
	 * Deletes a term and returns the message if that is refused.
	 *
	 * @param int    $term_id  ID.
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	private function refusal( int $term_id, string $taxonomy ): string {
		try {
			wp_delete_term( $term_id, $taxonomy );
		} catch ( \WPDieException $e ) {
			$this->assertNotNull( get_term( $term_id, $taxonomy ) );
			return $e->getMessage();
		}
		$this->assertNull( get_term( $term_id, $taxonomy ) );

		return '';
	}

	public function test_what_is_in_use_is_not_deleted(): void {
		global $wpdb;
		wp_set_current_user( Grants::administrator() );
		$sales    = Departments::add( 'Sales' );
		$field    = Departments::add( 'Field Sales', $sales );
		$it       = Departments::add( 'IT' );
		$position = Departments::add_position();
		$free     = Departments::add_position( 'Deputy' );
		Departments::assign( $it, $position );

		$this->assertSame( array( false, true, false, false, true ), array_map( static fn ( int $id ): bool => current_user_can( 'delete_term', $id ), array( $sales, $field, $it, $position, $free ) ) );
		$this->assertSame( 'Sales: A department with sub-departments cannot be deleted. Move or delete them first.', $this->refusal( $sales, Type::NAME ) );
		$this->assertSame( 'IT: A department cannot be deleted while people are or were assigned to it.', $this->refusal( $it, Type::NAME ) );
		$this->assertSame( 'Team Lead: A position cannot be deleted while people are or were assigned to it.', $this->refusal( $position, Positions::NAME ) );

		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$this->assertFalse( Term_Deletion::prime( Positions::NAME ) );
		$this->assertStringContainsString( 'nothing was deleted', $this->refusal( $free, Positions::NAME ) );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( array( '', '', '' ), array( $this->refusal( $field, Type::NAME ), $this->refusal( $sales, Type::NAME ), $this->refusal( $free, Positions::NAME ) ) );
		$this->assertSame( array(), $wpdb->get_col( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE term_id IN ( %d, %d )', $wpdb->termmeta, $field, $sales ) ) );
	}

	public function test_a_list_that_was_looked_up_deletes_nothing_in_use(): void {
		$department = Departments::add();
		$this->assertTrue( Term_Deletion::prime( Type::NAME ) );
		Departments::assign( $department );

		$this->assertNull( Term_Deletion::obstacle( $department, Type::NAME ) );
		$this->assertNotSame( '', $this->refusal( $department, Type::NAME ), 'The deletion asks again.' );
	}

	public function test_a_location_stays_as_long_as_a_department_exists_there(): void {
		// So many that the place of an entry in the list equals an ID.
		$locations = array_map( static fn (): int => Locations::add(), range( 1, 3 ) );
		$term_id   = Departments::add( 'Warehouse', 0, array( 'locations' => $locations ) );
		$all       = Departments::add( 'IT', 0, array( 'locations' => array( 0 ) ) );

		$this->assertTrue( Deletion::is_used( $locations[2] ) );
		$this->assertFalse( Deletion::is_used( 2 ), 'A place in the list is no ID.' );
		$this->assertFalse( wp_delete_post( $locations[2], true ) );
		wp_trash_post( $locations[2] );
		$this->assertSame( $locations, Department_Field::Locations->of( $term_id ), 'The Trash changes nothing.' );

		update_term_meta( $term_id, Department_Field::Locations->key(), array( $locations[0] ) );
		$this->assertFalse( Deletion::is_used( $locations[2] ) );
		$this->assertInstanceOf( \WP_Post::class, wp_delete_post( $locations[2], true ) );
		$this->assertSame( array( 0 ), Department_Field::Locations->of( $all ) );
	}

	public function test_changes_are_recorded_that_can_change_rights(): void {
		Log_Data::clear();
		$sales = Departments::add( 'Sales' );
		$field = Departments::add( 'Field Sales', $sales, array( 'locations' => array( 0 ) ) );
		wp_update_term(
			$field,
			Type::NAME,
			array(
				'name'        => 'Outside Sales',
				'description' => 'Private note',
			)
		);
		update_term_meta( $field, Department_Field::Inheritance->key(), true );
		update_term_meta( $field, Department_Field::Inheritance->key(), false );
		wp_update_term( $field, Type::NAME, array( 'parent' => 0 ) );
		delete_term_meta( $field, Department_Field::Inheritance->key() );
		wp_delete_term( $field, Type::NAME );
		wp_delete_term( Departments::add_position(), Positions::NAME );
		$position = Departments::add_position( 'Editor in chief' );
		add_term_meta( $position, Position_Role::KEY, 'editor' );
		update_term_meta( $position, Position_Role::KEY, 'editor' );
		update_term_meta( $position, Position_Role::KEY, 'team_lead' );
		update_term_meta( $position, Position_Role::KEY, 'administrator' );
		update_term_meta( $position, Position_Role::KEY, 'editor' );
		wp_update_term( $position, Positions::NAME, array( 'name' => 'Head of news' ) );
		wp_delete_term( $position, Positions::NAME );

		$this->assertSame(
			array(
				'department_added 0 >{"parent_department":0,"inheritance":true}',
				'department_added 0 >{"parent_department":' . $sales . ',"inheritance":true}',
				'department_changed 0 {"inheritance":true}>{"inheritance":false}',
				'department_changed 0 {"parent_department":' . $sales . '}>{"parent_department":0}',
				'department_changed 0 {"inheritance":false}>{"inheritance":true}',
				'department_deleted 0 {"parent_department":0,"inheritance":true}>',
				'position_added 0 >',
				'position_deleted 0 {"granted_role":""}>',
				'position_added 0 >',
				'position_changed 0 {"granted_role":""}>{"granted_role":"editor"}',
				'position_changed 0 {"granted_role":"editor"}>{"granted_role":"team_lead"}',
				'position_changed 0 {"granted_role":"team_lead"}>{"granted_role":""}',
				'position_changed 0 {"granted_role":""}>{"granted_role":"editor"}',
				'position_deleted 0 {"granted_role":"editor"}>',
			),
			Log_Data::lines()
		);

		Log_Data::clear();
		$category = self::factory()->category->create();
		add_term_meta( $category, Department_Field::Inheritance->key(), '0' );
		add_term_meta( $category, Position_Role::KEY, 'editor' );
		wp_update_term( $category, 'category', array( 'name' => 'New' ) );
		wp_delete_term( $category, 'category' );
		Organization_Changes::department_changed( $sales );
		$this->assertSame( array(), Log_Data::lines(), 'Nothing of other terms, and nothing without a change.' );
	}

	public function test_blocks_of_others_are_left_alone(): void {
		self::factory()->category->create( array( 'name' => 'Public News' ) );
		$this->assertStringContainsString( 'Public News', do_blocks( '<!-- wp:categories {"taxonomy":"category","showEmpty":true} /-->' ) );
		$this->assertSame( 'x', Hidden_Terms::hide( 'x', array( 'attrs' => array( 'taxonomy' => 'intrapress_not_there' ) ) ) );
		foreach ( array( null, array(), array( 'attrs' => null ), array( 'attrs' => array( 'termQuery' => array( 'taxonomy' => 'category' ) ) ) ) as $block ) {
			$this->assertNull( Hidden_Terms::hide( null, $block ) );
		}
	}

	public function test_broken_values_of_other_plugins_do_no_harm(): void {
		$this->assertNull( Term_Deletion::refuse( null, 'delete_term', 1, array( 1 ) ) );
		$this->assertSame( array( 'x' ), Term_Deletion::refuse( array( 'x' ), 'delete_term', 1, null ) );
		$this->assertSame( array( 'x' ), Term_Deletion::refuse( array( 'x' ), 'delete_term', 1, array( 999999 ) ) );
		$error = new WP_Error( 'x' );
		$this->assertSame( $error, Type::refuse_parent( $error, Type::NAME ) );
		$this->assertSame( 'x', Type::refuse_parent( 'x', Type::NAME, 'parent' ) );
		$this->assertNull( Term_Deletion::obstacle( 1, 'category' ) );
	}
}
