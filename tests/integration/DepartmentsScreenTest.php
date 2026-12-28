<?php
/**
 * Tests for the screens of departments and positions.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Departments_Screen;
use IntraPress\Admin\Positions_Screen;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments as Type;
use IntraPress\Organization\Positions;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\User_Options;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification -- The tests fill in what a browser sends.

/**
 * Covers the lists and the forms.
 *
 * @covers \IntraPress\Admin\Departments_Screen
 * @covers \IntraPress\Admin\Positions_Screen
 */
final class DepartmentsScreenTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Departments::restore_fields();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		wp_set_current_user( Grants::administrator() );
	}

	public function tear_down(): void {
		$_GET     = array();
		$_POST    = array();
		$_REQUEST = array();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Opens the screen of a taxonomy.
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	private function open( string $taxonomy ): void {
		$GLOBALS['taxnow']   = $taxonomy; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		$GLOBALS['taxonomy'] = $taxonomy; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		$_REQUEST            = $_GET;
		set_current_screen( "edit-$taxonomy" );
		get_current_screen()->post_type = Post_Type::NAME;
	}

	/**
	 * Shows a list as `wp-admin/edit-tags.php` does.
	 *
	 * @param string               $taxonomy Taxonomy.
	 * @param array<string, mixed> $query    Parameters of the address.
	 * @return string HTML.
	 */
	private function show_list( string $taxonomy = Type::NAME, array $query = array() ): string {
		$_GET = $query;
		$this->open( $taxonomy );
		do_action( 'load-edit-tags.php' ); // phpcs:ignore WordPress.NamingConventions -- A hook of WordPress.
		$list = _get_list_table( 'WP_Terms_List_Table', array( 'screen' => "edit-$taxonomy" ) );
		$list->prepare_items();
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$list->display();
		do_action( "after-$taxonomy-table", $taxonomy ); // phpcs:ignore WordPress.NamingConventions -- A hook of WordPress.

		return (string) ob_get_clean();
	}

	/**
	 * Returns the row of a term, without tags.
	 *
	 * @param string $html    List.
	 * @param int    $term_id ID.
	 * @return string
	 */
	private function row( string $html, int $term_id ): string {
		$this->assertSame( 1, preg_match( "#<tr id=\"tag-$term_id\".*?</tr>#s", $html, $row ) );

		return (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_replace( '<', ' <', $row[0] ) ) );
	}

	/**
	 * Fills in the form, as a browser sends it.
	 *
	 * @param int                  $term_id ID, 0 for a new one.
	 * @param array<string, mixed> $fields  Our fields.
	 * @param int                  $parent_id  Parent.
	 */
	private function fill_in( int $term_id, array $fields, int $parent_id = 0 ): void {
		$_POST = array(
			'parent'                      => (string) $parent_id,
			'intrapress_department'       => $fields,
			'intrapress_department_nonce' => wp_create_nonce( "intrapress_department_$term_id" ),
		);
	}

	/**
	 * Returns the address after saving.
	 *
	 * @return string
	 */
	private function next_address(): string {
		return apply_filters( 'redirect_term_location', 'edit-tags.php?message=3', get_taxonomy( Type::NAME ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
	}

	public function test_what_is_chosen_is_stored_and_shown_again(): void {
		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg <b>1</b>' ) );
		$munich  = Locations::add( array(), array( 'post_title' => 'Munich' ) );
		$this->fill_in( 0, array( 'locations' => array( (string) $hamburg ) ) );
		$term_id = wp_insert_term( 'Warehouse', Type::NAME, $_POST )['term_id'];
		$this->assertSame( array( array( $hamburg ), false ), array( Department_Field::Locations->of( $term_id ), Department_Field::Inheritance->of( $term_id ) ) );

		ob_start();
		Departments_Screen::show_fields( get_term( $term_id ) );
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( "/value=\"$hamburg\" checked='checked' \/> Hamburg &lt;b&gt;1&lt;\/b&gt;/", $html );
		$this->assertMatchesRegularExpression( "/value=\"$munich\" \/> Munich/", $html );
		$this->assertSame( 1, substr_count( $html, 'checked=' ) );

		$this->fill_in(
			$term_id,
			array(
				'locations'   => array( '0', (string) $munich ),
				'inheritance' => '1',
			)
		);
		wp_update_term( $term_id, Type::NAME, $_POST );
		$this->assertSame( array( array( 0 ), true ), array( Department_Field::Locations->of( $term_id ), Department_Field::Inheritance->of( $term_id ) ) );
		$this->assertSame( 'edit-tags.php?message=3', $this->next_address() );

		// All boxes empty.
		$this->fill_in( $term_id, array() );
		unset( $_POST['intrapress_department'] );
		wp_update_term( $term_id, Type::NAME, $_POST );
		$this->assertSame( array( array(), false ), array( Department_Field::Locations->of( $term_id ), Department_Field::Inheritance->of( $term_id ) ) );
	}

	public function test_wrong_values_keep_the_old_ones_and_say_so(): void {
		$parent  = Departments::add( 'Sales' );
		$term_id = Departments::add( 'Field Sales', $parent, array( 'locations' => array( 0 ) ) );
		$child   = Departments::add( 'Key Accounts', $term_id );
		$this->fill_in(
			$term_id,
			array(
				'locations'   => array( '999999' ),
				'inheritance' => array( 'x' ),
			),
			$child
		);
		wp_update_term( $term_id, Type::NAME, $_POST );
		$this->assertSame( array( $parent, array( 0 ), true ), array( get_term( $term_id )->parent, Department_Field::Locations->of( $term_id ), Department_Field::Inheritance->of( $term_id ) ) );

		wp_parse_str( (string) wp_parse_url( $this->next_address(), PHP_URL_QUERY ), $query );
		$html = $this->show_list( Type::NAME, $query );
		$this->assertSame( 3, substr_count( $html, 'notice-error' ) );
		$this->assertStringContainsString( 'A department cannot be put under itself, one of its sub-departments or a department that does not exist. The old value was kept.', $html );
		$this->assertContains( 'intrapress_refused', wp_removable_query_args() );

		// As if WordPress had kept the old parent, although the new one is possible.
		$other = Departments::add( 'Other' );
		$this->fill_in( $term_id, array( 'locations' => array( '0' ) ), $other );
		do_action( 'edited_' . Type::NAME, $term_id, 0, array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		wp_parse_str( (string) wp_parse_url( $this->next_address(), PHP_URL_QUERY ), $query );
		$this->assertStringContainsString( 'The department was not moved, because somebody else is changing the organization right now.', $this->show_list( Type::NAME, $query ) );

		foreach ( array( '<script>', array( 'parent' ) ) as $value ) {
			$this->assertStringNotContainsString( 'notice-error', $this->show_list( Type::NAME, array( 'intrapress_refused' => $value ) ) );
		}
	}

	public function test_only_the_form_stores_the_fields(): void {
		$term_id = Departments::add( 'Sales', 0, array( 'locations' => array( 0 ) ) );
		// Quick Edit and code send no fields.
		wp_update_term( $term_id, Type::NAME, array( 'name' => 'Sales 2' ) );
		$this->assertSame( array( 0 ), Department_Field::Locations->of( $term_id ) );
		// Another department that is saved in the same request.
		$this->fill_in( $term_id, array( 'locations' => array( '0' ) ) );
		$this->assertSame( array(), Department_Field::Locations->of( Departments::add( 'IT' ) ) );
		// Somebody who may not edit it.
		$this->fill_in( $term_id, array() );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$_POST['intrapress_department_nonce'] = wp_create_nonce( "intrapress_department_$term_id" );
		Departments_Screen::save( $term_id );
		$this->assertSame( array( 0 ), Department_Field::Locations->of( $term_id ) );
	}

	public function test_every_field_has_a_label(): void {
		$location = Locations::add( array(), array( 'post_status' => 'draft' ) );
		ob_start();
		Departments_Screen::show_new_fields();
		Departments_Screen::show_fields( get_term( Departments::add( 'Sales', 0, array( 'locations' => array( $location ) ) ) ) );
		$html = (string) ob_get_clean();
		preg_match_all( '/<input type="checkbox"[^>]* id="([^"]*)"/', $html, $fields );
		$this->assertCount( 5, $fields[1] );
		foreach ( $fields[1] as $id ) {
			$this->assertStringContainsString( "<label for=\"$id\">", $html );
		}
		$this->assertSame( 2, substr_count( $html, '<legend' ) );
		$this->assertStringContainsString( 'Test Location (Draft)', $html, 'A chosen location is shown whatever its status, others only if they are active.' );
	}

	public function test_the_list_says_where_a_department_is_and_why_it_stays(): void {
		$old     = Locations::add( array(), array( 'post_title' => 'Old <b>' ) );
		$parent  = Departments::add( 'Sales', 0, array( 'locations' => array( 0 ) ) );
		$child   = Departments::add( 'Field Sales', $parent, array( 'inheritance' => false ) );
		$at_old  = Departments::add( 'Warehouse', 0, array( 'locations' => array( $old ) ) );
		$removed = Departments::add( 'Gone' );
		$GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->termmeta,
			array(
				'term_id'    => $removed,
				'meta_key'   => Department_Field::Locations->key(), // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
				'meta_value' => 'a:1:{i:0;i:999999;}', // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
			)
		);
		wp_cache_flush();
		wp_trash_post( $old );
		Departments::assign( $child );

		$html = $this->show_list();
		$this->assertMatchesRegularExpression( '/Has sub-departments.* All locations On/', $this->row( $html, $parent ) );
		$this->assertMatchesRegularExpression( '/People are or were assigned.* Not stated yet Off/', $this->row( $html, $child ) );
		$this->assertStringContainsString( 'Old &lt;b&gt; (Trash)', $html );
		$this->assertStringContainsString( 'Deleted location (ID 999999)', $this->row( $html, $removed ) );
		$this->assertSame( array( 2, 2 ), array( substr_count( $html, 'class="delete-tag' ), substr_count( $html, 'name="delete_tags[]"' ) ) );
		$this->assertStringNotContainsString( 'column-slug', $html );
		$this->assertStringNotContainsString( 'column-posts', $html );
		$this->assertMatchesRegularExpression( "/tag_ID=$at_old&#038;post_type=intrapress_location|post_type=intrapress_location[^\"]*tag_ID=$at_old|tag_ID=$at_old&amp;post_type=intrapress_location/", $html );
	}

	public function test_the_form_says_why_there_is_no_link_to_delete(): void {
		$parent = Departments::add();
		$child  = Departments::add( 'Field Sales', $parent );
		ob_start();
		Departments_Screen::explain_obstacle( get_term( $parent ) );
		$html = (string) ob_get_clean();
		Departments_Screen::explain_obstacle( get_term( $child ) );
		$this->assertStringContainsString( 'Move or delete them first.', $html );
	}

	public function test_positions_have_their_own_list(): void {
		$lead   = Departments::add_position();
		$deputy = Departments::add_position( 'Deputy' );
		Departments::assign( 0, $lead );
		$html = $this->show_list( Positions::NAME );
		$this->assertStringContainsString( 'People are or were assigned', $this->row( $html, $lead ) );
		$this->assertStringNotContainsString( 'assigned', $this->row( $html, $deputy ) );
		$this->assertStringNotContainsString( 'column-posts', $html );
	}

	public function test_help_columns_and_the_names_of_the_options_are_there(): void {
		foreach ( array(
			Type::NAME      => array( 3, array( 'cb', 'name', 'description', 'intrapress_department_locations', 'intrapress_department_inheritance', 'intrapress_archived' ) ),
			Positions::NAME => array( 2, array( 'cb', 'name', 'description', 'intrapress_position_role', 'intrapress_archived' ) ),
		) as $taxonomy => list( $tabs, $columns ) ) {
			$this->show_list( $taxonomy );
			$screen = get_current_screen();
			$this->assertCount( $tabs, $screen->get_help_tabs() );
			$this->assertStringContainsString( 'departments.md', $screen->get_help_sidebar() );
			$this->assertSame( $columns, array_keys( get_column_headers( $screen ) ) );
			$this->assertSame( array(), array_diff( array( "manage{$screen->id}columnshidden", "edit_{$taxonomy}_per_page" ), User_Options::names() ), 'The names the uninstall removes.' );
			$messages = apply_filters( 'term_updated_messages', array( '_item' => array_fill( 0, 7, 'Item.' ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
			$this->assertCount( 7, $messages[ $taxonomy ] );
		}
		set_current_screen( 'edit-' . Type::NAME );
		Departments_Screen::load_form();
		$this->assertCount( 3, get_current_screen()->get_help_tabs() );
	}

	/**
	 * Returns what is asked for in the list: all, or a search, which shows the rows without the tree.
	 *
	 * @return array<string, array{array<string, string>}>
	 */
	public function data_lists(): array {
		return array(
			'all'    => array( array() ),
			'search' => array( array( 's' => 'n' ) ),
		);
	}

	/**
	 * 200 departments on three levels, with 5,000 people and 20 locations, need the queries of three.
	 *
	 * @dataProvider data_lists
	 *
	 * @param array<string, string> $query Parameters of the address.
	 */
	public function test_200_departments_and_5000_people_need_no_more_queries( array $query ): void {
		update_user_meta( get_current_user_id(), 'edit_intrapress_department_per_page', 200 );
		$run    = fn (): string => $this->show_list( Type::NAME, $query );
		$first  = Locations::add();
		$parent = Departments::add( 'Division 0', 0, array( 'locations' => array( $first ) ) );
		$middle = Departments::add( 'Department 0', $parent, array( 'locations' => array( $first ) ) );
		Departments::add( 'Unit 0', $middle, array( 'locations' => array( $first ) ) );
		Departments::assign( $middle );
		$few = Query_Count::of( $run );

		$locations = array_map( static fn ( int $i ): int => Locations::add( array(), array( 'post_title' => "L$i" ) ), range( 1, 20 ) );
		Departments::assign( Departments::add_many( $locations )[9], 0, 5000 );
		$this->assertGreaterThan( 150, substr_count( $run(), '<tr id="tag-' ) );
		$this->assertSame( array(), Query_Count::grown( $few, Query_Count::of( $run ) ) );
	}

	public function test_other_types_and_broken_values_of_other_plugins_stay_as_they_are(): void {
		foreach ( array( 'columns', 'sortable_columns', 'add_messages', 'add_removable' ) as $filter ) {
			$this->assertNull( Departments_Screen::$filter( null ) );
		}
		$this->assertNull( Positions_Screen::columns( null ) );
		$this->assertNull( Positions_Screen::add_messages( null ) );
		$this->assertNull( Departments_Screen::row_actions( null, get_term( Departments::add() ) ) );
		$this->assertSame( 'x', Departments_Screen::add_refused( 'x', get_taxonomy( 'category' ) ) );
		$this->assertSame( 'x', Departments_Screen::show_column( 'x', 'other', 1 ) );
	}

	public function test_somebody_who_may_only_edit_cannot_move_a_department(): void {
		$top   = Departments::add( 'Top' );
		$sales = Departments::add( 'Sales', $top );
		$other = Departments::add( 'Other' );
		$offer = static fn ( int $parent_id ): string => wp_dropdown_categories(
			apply_filters( // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
				'taxonomy_parent_dropdown_args',
				array(
					'hide_empty'       => 0,
					'hide_if_empty'    => false,
					'taxonomy'         => Type::NAME,
					'name'             => 'parent',
					'selected'         => $parent_id,
					'hierarchical'     => true,
					'show_option_none' => 'None',
					'echo'             => 0,
				),
				Type::NAME,
				'edit'
			)
		);
		$this->assertStringContainsString( '>Other<', $offer( $top ) );

		wp_set_current_user( Grants::person( 'head_of_department', Scope::department( $sales ) ) );
		$this->assertSame( 1, substr_count( $offer( $top ), '<option' ), 'Only the one it has.' );
		$this->assertStringContainsString( '>Top<', $offer( $top ) );
		$this->assertMatchesRegularExpression( '#<option[^>]*>None</option>\s*</select>#', $offer( 0 ) );

		$this->fill_in( $sales, array( 'locations' => array( '0' ) ), $other );
		wp_update_term( $sales, Type::NAME, array( 'parent' => $other ) );
		$this->assertStringContainsString( 'intrapress_refused=right', $this->next_address() );
		$this->assertSame( array( $top, array( 0 ), true ), array( get_term( $sales )->parent, Department_Field::Locations->of( $sales ), Department_Field::Inheritance->of( $sales ) ) );
		$_POST = array();

		wp_set_current_user( 0 );
		wp_update_term( $sales, Type::NAME, array( 'parent' => $other ) );
		$this->assertSame( $other, get_term( $sales )->parent, 'Code of the system decides itself.' );
		$this->assertNull( Departments_Screen::limit_parents( null, Type::NAME, 'edit' ), 'Another plugin may break the arguments.' );
	}

	/**
	 * The form was opened with the right, which has ended since then. WordPress refuses to save it, but other code can still store the term.
	 */
	public function test_a_form_without_the_right_stores_nothing(): void {
		$sales = Departments::add( 'Sales', 0, array( 'inheritance' => true ) );
		wp_set_current_user( Grants::person() );
		$this->fill_in( $sales, array( 'locations' => array() ) );
		$_POST += array(
			'intrapress_archived'       => '1',
			'intrapress_archived_nonce' => wp_create_nonce( "intrapress_archived_$sales" ),
		);
		wp_update_term( $sales, Type::NAME, array( 'description' => 'Changed' ) );
		$_POST = array();
		$this->assertSame( 'Changed', get_term( $sales )->description );
		$this->assertFalse( Archive::has( $sales ) );
		$this->assertTrue( Department_Field::Inheritance->of( $sales ) );
	}
}
