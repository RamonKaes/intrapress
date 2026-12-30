<?php
/**
 * Tests for saving info pages: the area, the page above, and what a new page begins with.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Senders;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Organization\Department_Field;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\News;
use IntraPress\Visibility\Tree;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Holds that a page and the page above it have the same area, whichever way somebody saves, that a new page gets an audience and a place, and that nothing of it tells of a page somebody does not see.
 *
 * @covers \IntraPress\Info_Pages\New_Page
 * @covers \IntraPress\Info_Pages\Place
 * @covers \IntraPress\REST\Contents_Controller
 * @covers \IntraPress\REST\Info_Pages_Controller
 * @covers \IntraPress\Visibility\Tree_Changes
 */
final class InfoPagesSavingTest extends WP_UnitTestCase {

	/**
	 * ID of a department.
	 *
	 * @var int
	 */
	private int $sales;

	/**
	 * ID of another department.
	 *
	 * @var int
	 */
	private int $it;

	public function set_up(): void {
		parent::set_up();
		$this->sales = Departments::add( 'Sales' );
		$this->it    = Departments::add( 'IT' );
		Departments::add( 'Field Sales', $this->sales );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test does not know the type.
	}

	/**
	 * Logs in somebody who works in a department, so that they read what is meant for it.
	 *
	 * @param string|null $role  Key of the role, empty for none, or null for an administrator.
	 * @param Scope|null  $scope Area of the role, or null for the whole organization.
	 * @return int ID.
	 */
	private function log_in( ?string $role = null, ?Scope $scope = null ): int {
		$user_id = null === $role ? Grants::administrator() : Grants::person( $role, $scope );
		Assignments::add( $user_id, array( 'department' => $this->sales ) );
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Sends a request for info pages.
	 *
	 * @param array<string, mixed> $values Values.
	 * @param string               $route  What stands behind the address of the pages.
	 * @param string               $method Method.
	 * @return array{int, array<string, mixed>} Status and answer.
	 */
	private function send( array $values, string $route = '', string $method = 'POST' ): array {
		$request = new WP_REST_Request( $method, "/intrapress/v1/info-pages$route" );
		foreach ( $values as $name => $value ) {
			$request->set_param( $name, $value );
		}
		$answer = rest_do_request( $request );

		return array( $answer->get_status(), $answer->get_data() );
	}

	/**
	 * Adds a page of a department for the people who work there.
	 *
	 * @param int                  $department_id ID of the department.
	 * @param int                  $above         ID of the page above, 0 for none.
	 * @param array<string, mixed> $post          Data of the post.
	 * @param string[]|null        $rules         Keys of other rules.
	 * @return int ID.
	 */
	private function page( int $department_id, int $above = 0, array $post = array(), ?array $rules = null ): int {
		return Info_Pages::add( "department-$department_id", $rules ?? array( "department-$department_id" ), array( 'post_parent' => $above ) + $post );
	}

	/**
	 * Returns what the database has above a page.
	 *
	 * @param int $post_id ID of the page.
	 * @return int
	 */
	private function above( int $post_id ): int {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT post_parent FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) );
	}

	/**
	 * Returns area, rules and number in the order of a page, as they are stored.
	 *
	 * @param int $post_id ID of the page.
	 * @return array{string[], string[], int}
	 */
	private function stored( int $post_id ): array {
		list( , $area, $rules ) = News::stored( $post_id );

		return array( $area, $rules, get_post( $post_id )->menu_order );
	}

	/**
	 * Returns how many pages there are, those that were only opened included.
	 *
	 * @return int
	 */
	private function count_pages(): int {
		return (int) array_sum( (array) wp_count_posts( Post_Type::NAME ) );
	}

	public function test_a_page_moves_only_below_one_of_its_area(): void {
		$this->log_in();
		$page  = $this->page( $this->sales );
		$same  = $this->page( $this->sales );
		$other = $this->page( $this->it );
		$news  = News::add( "department-$this->sales" );
		$two   = $this->page( $this->sales );
		wp_set_object_terms( $two, array( "department-$this->it" ), Senders::TAXONOMY, true );

		foreach ( array( $other, $news, $two ) as $above ) {
			list( $status, $answer ) = $this->send( array( 'parent' => $above ), "/$page" );
			$this->assertSame( array( 400, 'intrapress_parent_refused' ), array( $status, $answer['code'] ) );
			$this->assertSame( 0, $this->above( $page ) );
			// Any other way cannot say why. The page stays where it is, and the rest is stored.
			$this->assertSame( $page, wp_update_post( array( 'ID' => $page, 'post_parent' => $above, 'post_title' => "Not below $above" ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->assertSame( array( 0, "Not below $above" ), array( $this->above( $page ), get_post( $page )->post_title ) );
		}
		$new = Info_Pages::add( '', array(), array( 'post_parent' => $news ) );
		$this->assertSame( 0, $this->above( $new ), 'No new page stands below something else than a page.' );
		$this->assertSame( 'intrapress_parent_refused', $this->send( array( 'title' => 'Prices', 'parent' => $news ) )[1]['code'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( 200, $this->send( array( 'parent' => $same ), "/$page" )[0] );
		$this->assertSame( $same, $this->above( $page ) );
		wp_update_post( array( 'ID' => $page, 'post_parent' => 0 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( 0, $this->above( $page ) );
		wp_update_post( array( 'ID' => $page, 'post_parent' => $same ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( $same, $this->above( $page ) );
	}

	public function test_a_page_without_an_area_is_no_page_of_another_area(): void {
		// An import has the pages and no areas. The tree has to stay while they get one after the other.
		$this->log_in();
		$top  = Info_Pages::add( '', array() );
		$page = $this->page( $this->sales );
		$none = Info_Pages::add( '', array() );
		wp_update_post( array( 'ID' => $page, 'post_parent' => $top ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( $top, $this->above( $page ), 'The one above has none.' );
		wp_update_post( array( 'ID' => $none, 'post_parent' => $page ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( $page, $this->above( $none ), 'The one below has none.' );
	}

	public function test_a_new_page_of_another_area_is_refused_before_anything_is_stored(): void {
		$this->log_in();
		$other = $this->page( $this->it );
		$draft = Info_Pages::add( '', array(), array( 'post_status' => 'draft' ) );
		$count = $this->count_pages();
		$new   = array( 'title' => 'Prices', 'sender' => "department-$this->sales", 'parent' => $other ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		foreach ( array( '', "/$draft" ) as $route ) {
			list( $status, $answer ) = $this->send( $new, $route );
			$this->assertSame( array( 400, 'intrapress_parent_refused', array( 'parent' ) ), array( $status, $answer['code'], array_keys( $answer['data']['params'] ) ) );
		}
		$this->assertSame( array( $count, 'Info page', array( array(), array(), 0 ) ), array( $this->count_pages(), get_post( $draft )->post_title, $this->stored( $draft ) ) );
	}

	public function test_a_hidden_page_above_answers_as_one_that_is_not_there(): void {
		$this->log_in( 'head_of_department', Scope::department( $this->sales ) );
		$page = $this->page( $this->sales );
		$gone = $this->page( $this->sales );
		wp_delete_post( $gone, true );
		$hidden = array( $this->page( $this->it ), $this->page( $this->sales, 0, array(), array( "department-$this->it" ) ), $this->page( $this->it, 0, array( 'post_status' => 'draft' ) ) );
		foreach ( array( "/$page", '' ) as $route ) {
			foreach ( array( array(), array( 'sender' => "department-$this->sales" ), array( 'sender' => "department-$this->it" ) ) as $values ) {
				$nothing = $this->send( array( 'title' => 'Prices', 'parent' => $gone ) + $values, $route ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
				$this->assertSame( array( 400, 'rest_post_invalid_id' ), array( $nothing[0], $nothing[1]['code'] ) );
				foreach ( $hidden as $above ) {
					$this->assertFalse( current_user_can( 'read_post', $above ) );
					$this->assertSame( $nothing, $this->send( array( 'title' => 'Prices', 'parent' => $above ) + $values, $route ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
				}
			}
		}
	}

	public function test_a_new_page_has_the_audience_its_area_gives(): void {
		$this->log_in();
		$munich = Locations::add( post: array( 'post_title' => 'Munich' ) );
		$given  = array(
			'organization'                             => array( 'organization' ),
			'human_resources'                          => array( 'organization' ),
			"location-$munich"                         => array( "location-$munich" ),
			"department-$this->sales"                  => array( "departments-$this->sales" ),
			"department-$this->sales-location-$munich" => array( "departments-$this->sales-location-$munich" ),
		);
		foreach ( $given as $area => $rules ) {
			list( $status, $page ) = $this->send( array( 'title' => 'Prices', 'sender' => $area, 'status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->assertSame( array( 201, 'publish' ), array( $status, $page['status'] ), $area );
			$this->assertSame( array( array( $area ), $rules, 1 ), $this->stored( $page['id'] ), $area );
			$this->assertSame( array( $area, count( $rules ), 1 ), array( $page['sender'], count( $page['audience'] ), $page['menu_order'] ), 'The answer has what was stored.' );
		}
	}

	public function test_nobody_writes_to_sub_departments_without_the_right_for_them(): void {
		$this->log_in( 'head_of_department', Scope::department( $this->sales ) );
		$rules = fn (): array => $this->stored( $this->send( array( 'title' => 'Prices', 'sender' => "department-$this->sales" ) )[1]['id'] )[1]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( "departments-$this->sales" ), $rules() );
		update_term_meta( $this->sales, Department_Field::Inheritance->key(), '0' );
		$this->assertSame( array( "department-$this->sales" ), $rules() );

		// Human resources writes to everybody in its own name only.
		$this->log_in( 'human_resources', Scope::organization() );
		$this->assertSame( array( 'organization' ), $this->stored( $this->send( array( 'title' => 'Holidays', 'sender' => 'human_resources' ) )[1]['id'] )[1] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
	}

	public function test_a_page_below_another_one_has_its_area_and_its_audience(): void {
		$this->log_in();
		$above = $this->page( $this->sales, 0, array(), array( "department-$this->sales", "departments-$this->it" ) );
		$page  = $this->send( array( 'title' => 'Prices', 'parent' => $above ) )[1]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( array( "department-$this->sales" ), array( "department-$this->sales", "departments-$this->it" ), 1 ), $this->stored( $page['id'] ) );
		$this->assertSame( $above, $this->above( $page['id'] ) );
		$nobody = $this->page( $this->sales, 0, array( 'post_status' => 'draft' ), array() );
		$this->assertSame( array(), $this->stored( $this->send( array( 'title' => 'Prices', 'parent' => $nobody ) )[1]['id'] )[1], 'Never more people than above.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.

		// Who may not edit the one above is not told for whom else it is meant, also if they could write to them.
		$refuse = static fn ( array $caps, string $cap, int $user_id, array $about ): array => 'edit_post' === $cap && array( $above ) === $about ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $refuse, 10, 4 );
		$page   = $this->send( array( 'title' => 'Prices', 'parent' => $above ) )[1]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		remove_filter( 'map_meta_cap', $refuse );
		$this->assertSame( array( "departments-$this->sales" ), $this->stored( $page['id'] )[1] );
		wp_delete_post( $page['id'], true );
		$this->log_in( 'head_of_department', Scope::department( $this->sales ) );
		$this->assertTrue( current_user_can( 'read_post', $above ) );
		$this->assertFalse( current_user_can( 'edit_post', $above ) );
		$page = $this->send( array( 'title' => 'Prices', 'parent' => $above ) )[1]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( array( "department-$this->sales" ), array( "departments-$this->sales" ), 1 ), $this->stored( $page['id'] ), 'They do not see the draft that is there already, and its number would tell of it.' );
	}

	public function test_what_somebody_says_about_a_new_page_counts(): void {
		$this->log_in();
		$above  = $this->page( $this->sales );
		$values = array(
			'title'      => 'Prices',
			'parent'     => $above,
			'sender'     => "department-$this->sales",
			'audience'   => array( array( 'type' => 'organization' ) ),
			'menu_order' => 7,
		);
		$this->assertSame( array( array( "department-$this->sales" ), array( 'organization' ), 7 ), $this->stored( $this->send( $values )[1]['id'] ) );
		$this->assertSame( array(), $this->stored( $this->send( array( 'audience' => array() ) + $values )[1]['id'] )[1], 'Nobody is meant as well.' );
		// A program sends back what it has read. Empty is no area.
		$this->assertSame( array( "department-$this->sales" ), $this->stored( $this->send( array( 'sender' => '' ) + $values )[1]['id'] )[0] );
		$request = new WP_REST_Request( 'POST', '/intrapress/v1/info-pages' );
		$request->set_body_params( array( 'title' => 'Prices', 'sender' => '', 'parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		rest_do_request( $request );
		$this->assertSame( array( '', null, null ), array( $request['sender'], $request['audience'], $request['menu_order'] ), 'The request is as it was sent.' );
	}

	public function test_a_page_is_new_until_it_has_an_area(): void {
		$this->log_in();
		$above = $this->page( $this->sales );
		$page  = get_default_post_to_edit( Post_Type::NAME, true )->ID;
		// The block editor saves by itself before anybody has chosen anything.
		$this->assertSame( 200, $this->send( array( 'title' => 'Prices', 'content' => 'Text' ), "/$page/autosaves" )[0] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->send( array( 'title' => 'New prices', 'status' => 'draft' ), "/$page" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( array(), array(), 0 ), $this->stored( $page ) );
		$this->assertSame( 200, $this->send( array( 'sender' => "department-$this->sales" ), "/$page" )[0] );
		$this->assertSame( array( array( "department-$this->sales" ), array( "departments-$this->sales" ), 1 ), $this->stored( $page ) );
		// From now on nothing comes by itself.
		$this->assertSame( 200, $this->send( array( 'parent' => $above, 'audience' => array() ), "/$page" )[0] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( 200, $this->send( array( 'parent' => 0, 'sender' => "department-$this->sales" ), "/$page" )[0] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( array( "department-$this->sales" ), array(), 1 ), $this->stored( $page ) );

		// The audience can come first. It stays, and the rest is still missing.
		foreach ( array( 0 => 2, 9 => 9 ) as $order => $expected ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two numbers.
			$page = Info_Pages::add( '', array( 'organization' ), array( 'post_status' => 'draft', 'menu_order' => $order ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->send( array( 'sender' => "department-$this->sales" ), "/$page" );
			$this->assertSame( array( array( "department-$this->sales" ), array( 'organization' ), $expected ), $this->stored( $page ) );
		}
	}

	public function test_a_new_page_stands_last_among_those_somebody_sees(): void {
		$head = $this->log_in( 'head_of_department', Scope::department( $this->sales ) );
		$top  = $this->page( $this->sales, 0, array( 'menu_order' => 4 ) );
		$this->page( $this->sales, 0, array( 'menu_order' => 3 ) );
		$this->page( $this->it, 0, array( 'menu_order' => 50 ), array( 'organization' ) );
		$hidden = $this->page( $this->sales, 0, array( 'menu_order' => 90 ), array( "department-$this->it" ) );
		$this->page( $this->sales, $hidden, array( 'menu_order' => 6 ) );
		$new = fn ( array $values ): int => $this->send( $values + array( 'title' => 'Prices', 'sender' => "department-$this->sales" ) )[1]['menu_order']; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( 7, $new( array() ), 'The one below the hidden page stands at the top for them. Its number tells nothing, and that of the hidden page would.' );
		$this->assertSame( 1, $new( array( 'parent' => $top ) ) );
		$this->assertSame( 2, $new( array( 'parent' => $top ) ) );
		$this->log_in();
		$this->assertSame( 91, $new( array( 'audience' => array( array( 'type' => 'place', 'department' => $this->it ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
		wp_set_current_user( $head );
		$this->assertSame( 8, $new( array() ) );
	}

	public function test_the_number_in_the_order_is_for_those_who_edit(): void {
		$editor = $this->log_in();
		$ids    = array();
		foreach ( array( 5, 2, 9 ) as $order ) {
			$ids[ $order ] = $this->page( $this->sales, 0, array( 'menu_order' => $order ) );
		}
		$list = fn ( array $values ): array => $this->send( $values + array( 'orderby' => 'menu_order', 'order' => 'asc' ), '', 'GET' )[1]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( 2, 5, 9 ), array_column( $list( array( 'context' => 'edit' ) ), 'menu_order' ) );
		$this->log_in( '' );
		$this->assertSame( array( $ids[2], $ids[5], $ids[9] ), array_column( $list( array() ), 'id' ), 'Everybody can ask for the order.' );
		foreach ( array( array(), array( '_fields' => 'id,menu_order' ) ) as $values ) {
			$this->assertSame( array(), array_column( $list( $values ), 'menu_order' ) );
			$this->assertArrayNotHasKey( 'menu_order', $this->send( $values, "/{$ids[5]}", 'GET' )[1] );
		}
		$this->assertCount( 3, $list( array( 'menu_order' => 5 ) ), 'A list with one number only would tell it.' );
		wp_set_current_user( $editor );
		$this->assertSame( 3, $this->send( array( 'menu_order' => 3 ), "/{$ids[9]}" )[1]['menu_order'] );
	}

	public function test_a_move_changes_neither_audience_nor_number(): void {
		$this->log_in();
		$above = $this->page( $this->sales, 0, array( 'menu_order' => 1 ), array( 'organization' ) );
		$page  = $this->page( $this->sales, 0, array( 'menu_order' => 2 ) );
		$this->assertSame( 200, $this->send( array( 'parent' => $above ), "/$page" )[0] );
		$this->assertSame( array( array( "department-$this->sales" ), array( "department-$this->sales" ), 2 ), $this->stored( $page ) );
	}

	public function test_the_shown_page_above_is_no_choice_for_the_first_area(): void {
		// It was put there while it had no area. Sent back with the first area, it says only what was shown.
		$this->log_in();
		$other = $this->page( $this->it, 0, array( 'menu_order' => 8 ), array( 'organization' ) );
		$page  = Info_Pages::add( '', array(), array( 'post_status' => 'draft', 'post_parent' => $other ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( $other, Tree::above( get_post( $page ) ) );
		$this->assertSame( 200, $this->send( array( 'sender' => "department-$this->sales", 'parent' => $other ), "/$page" )[0] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( array( "department-$this->sales" ), array( "departments-$this->sales" ), 1 ), $this->stored( $page ) );
	}
}
