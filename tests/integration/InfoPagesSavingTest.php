<?php
/**
 * Tests for saving info pages: the area, the page above, and what a new page begins with.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Database\Lock;
use IntraPress\Info_Pages\Place;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Department_Field;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Meanwhile;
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
		$later = $this->page( $this->sales );
		wp_set_object_terms( $later, array( 'project_group-4' ), Senders::TAXONOMY );
		$unknown = array(
			$two   => array( 409, 'intrapress_sender_several' ),
			$later => array( 409, 'intrapress_sender_unclear' ),
		);

		foreach ( array( $other, $news, $two, $later ) as $above ) {
			list( $status, $answer ) = $this->send( array( 'parent' => $above ), "/$page" );
			$this->assertSame( $unknown[ $above ] ?? array( 400, 'intrapress_parent_refused' ), array( $status, $answer['code'] ) );
			$this->assertSame( isset( $unknown[ $above ] ), str_contains( $answer['message'], 'Nothing can be put below it' ), $answer['message'] );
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
		$this->assertSame( 0, $this->above( $page ) );
	}

	/**
	 * Without an area a page can stand anywhere, and anything below it. With the first one that has to fit, whoever stores it.
	 */
	public function test_with_its_first_area_a_page_and_those_below_it_go_where_they_belong(): void {
		$this->log_in();
		// Those below it, also if the area comes from the page above.
		$sales = $this->page( $this->sales );
		foreach ( array( array( 'sender' => "department-$this->sales" ), array( 'parent' => $sales ) ) as $values ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two requests.
			$page  = Info_Pages::add( '', array() );
			$same  = $this->page( $this->sales );
			$other = $this->page( $this->it );
			wp_update_post( array( 'ID' => $same, 'post_parent' => $page ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			wp_update_post( array( 'ID' => $other, 'post_parent' => $page ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->assertSame( array( $page, $page ), array( $this->above( $same ), $this->above( $other ) ) );
			$this->assertSame( 200, $this->send( $values, "/$page" )[0] );
			$this->assertSame( array( $values['parent'] ?? 0, $page, 0 ), array( $this->above( $page ), $this->above( $same ), $this->above( $other ) ) );
			$this->assertSame( array( "department-$this->sales" ), $this->stored( $page )[0] );
		}

		// The classic form sends area and page above in one step.
		$it   = $this->page( $this->it );
		$page = Info_Pages::add( '', array(), array( 'post_status' => 'auto-draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->fill_in( $page, array( 'sender' => "department-$this->sales" ), array( 'parent_id' => $it, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		$this->assertSame( array( 0, array( "department-$this->sales" ) ), array( $this->above( $page ), $this->stored( $page )[0] ) );

		// Another plugin chooses the page above after everything was checked.
		$choose = static function ( object $post ) use ( $it ): object {
			$post->post_parent = $it;

			return $post;
		};
		add_filter( 'rest_pre_insert_intrapress_page', $choose );
		list( $status, $answer ) = $this->send( array( 'title' => 'Beta', 'sender' => "department-$this->sales" ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		remove_filter( 'rest_pre_insert_intrapress_page', $choose );
		$this->assertSame( array( 201, 0, 0 ), array( $status, $answer['parent'], $this->above( $answer['id'] ) ) );
	}

	/**
	 * What a page gets by itself is read while nobody else can change it.
	 */
	public function test_a_colleague_who_was_first_counts(): void {
		$this->log_in();
		$above  = $this->page( $this->sales, 0, array(), array( 'organization' ) );
		$change = function () use ( $above ): void {
			Editor::address( $above, Senders::from_key( "department-$this->it" ), array( Rule::from_key( "department-$this->it" ) ) );
		};
		// The page above gets another area. The new page belongs to that one, or it is refused.
		$answer = Meanwhile::change( $change, fn (): array => $this->send( array( 'title' => 'Beta', 'parent' => $above ) ) )[1]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( $above, array( "department-$this->it" ), array( "department-$this->it" ) ), array( $this->above( $answer['id'] ), ...array_slice( $this->stored( $answer['id'] ), 0, 2 ) ) );
		Editor::send_as( $above, Senders::from_key( "department-$this->sales" ) );
		$answer = Meanwhile::change( $change, fn (): array => $this->send( array( 'title' => 'Beta', 'parent' => $above, 'sender' => "department-$this->sales" ) ) )[1]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( 'intrapress_parent_refused', $answer['code'] ?? '' );

		// Somebody else gives the page its first area. It is no longer new.
		$page   = Info_Pages::add( '', array(), array( 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$change = function () use ( $page ): void {
			Editor::address( $page, Senders::from_key( "department-$this->sales" ), array( Rule::from_key( "department-$this->it" ) ) );
		};
		$this->assertSame( 200, Meanwhile::change( $change, fn (): array => $this->send( array( 'sender' => "department-$this->sales" ), "/$page" ) )[0] );
		$this->assertSame( array( array( "department-$this->sales" ), array( "department-$this->it" ) ), array_slice( $this->stored( $page ), 0, 2 ) );
		$this->assertTrue( Lock::take(), 'Nothing is left.' );
		Lock::release();
	}

	public function test_what_can_no_longer_be_chosen_is_not_copied(): void {
		$this->log_in();
		$gone  = Departments::add( 'Gone' );
		$above = $this->page( $this->sales, 0, array(), array( "department-$gone", "department-$this->it" ) );
		$other = $this->page( $this->sales, 0, array(), array( "department-$gone" ) );
		update_term_meta( $gone, Archive::KEY, '1' );
		foreach ( array( $above => "department-$this->it", $other => "departments-$this->sales" ) as $id => $rule ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two pairs.
			list( $status, $answer ) = $this->send( array( 'title' => 'Beta', 'parent' => $id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->assertSame( array( 201, array( $rule ) ), array( $status, $this->stored( $answer['id'] )[1] ) );
		}
	}

	public function test_the_request_is_the_same_afterwards(): void {
		$this->log_in();
		$request = new WP_REST_Request( 'POST', '/intrapress/v1/info-pages' );
		$request->set_header( 'content-type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'title' => 'Beta', 'parent' => $this->page( $this->sales ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$request->set_query_params( array( 'sender' => "department-$this->sales" ) );
		$before = array( $request->get_params(), $request->get_json_params(), $request->get_query_params() );
		$answer = rest_do_request( $request );
		$this->assertSame( 201, $answer->get_status() );
		$this->assertSame( array( "department-$this->sales" ), $this->stored( $answer->get_data()['id'] )[1] );
		// WordPress asks itself for everything whoever edits may see.
		$context = array( 'context' => 'edit' );
		$this->assertEquals( array( $before[0] + $context, $before[1] + $context, $before[2] ), array( $request->get_params(), $request->get_json_params(), $request->get_query_params() ) );
		$this->assertFalse( $request->has_param( 'audience' ) );

		// What another plugin puts there stays.
		$note = static function ( mixed $post, WP_REST_Request $request ): mixed {
			$request->set_param( 'note', 'Of another plugin.' );
			return $post;
		};
		add_filter( 'rest_pre_insert_' . Post_Type::NAME, $note, 10, 2 );
		$this->assertSame( 201, rest_do_request( $request )->get_status() );
		$this->assertSame( 'Of another plugin.', $request['note'] );
	}

	/**
	 * Plants a page with one above it, two pages below it and one below these, all of the first department.
	 *
	 * @return array{above: int, page: int, below: int, trashed: int, deep: int}
	 */
	private function plant(): array {
		$above = $this->page( $this->sales, 0, array( 'post_title' => 'Alpha' ), array( 'organization' ) );
		$page  = $this->page( $this->sales, $above, array( 'post_title' => 'Beta' ), array( 'organization' ) );
		$below = $this->page( $this->sales, $page, array( 'post_title' => 'Gamma' ), array( 'organization' ) );

		return array(
			'above'   => $above,
			'page'    => $page,
			'below'   => $below,
			'trashed' => $this->page( $this->sales, $page, array( 'post_status' => 'trash' ) ),
			'deep'    => $this->page( $this->sales, $below, array( 'post_title' => 'Delta' ), array( 'organization' ) ),
		);
	}

	/**
	 * Returns what the database has above each page of a tree.
	 *
	 * @param array<string, int> $tree IDs by their names.
	 * @return array<string, string|int> Names, and the ID of one that is not in the tree.
	 */
	private function places( array $tree ): array {
		$names = array_flip( $tree ) + array( 0 => '' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One pair.

		return array_map(
			function ( int $post_id ) use ( $names ): string|int {
				$above = $this->above( $post_id );
				$this->assertSame( $above, get_post( $post_id )->post_parent, 'The cache has the same.' );

				return $names[ $above ] ?? $above;
			},
			$tree
		);
	}

	/**
	 * Gives a page another area, on each way somebody can.
	 *
	 * @return array<string, array{callable(self, int): void}>
	 */
	public function data_ways_to_another_area(): array {
		return array(
			'REST API'        => array( static fn ( self $test, int $page ): mixed => $test->assertSame( 200, $test->send( array( 'sender' => "department-$test->it" ), "/$page" )[0] ) ),
			'with the shown'  => array( static fn ( self $test, int $page ): mixed => $test->assertSame( 0, $test->send( array( 'sender' => "department-$test->it", 'parent' => $test->above( $page ) ), "/$page" )[1]['parent'] ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			'form'            => array( static fn ( self $test, int $page ): mixed => $test->fill_in( $page, array( 'sender' => "department-$test->it" ) ) ),
			'another program' => array( static fn ( self $test, int $page ): mixed => $test->assertInstanceOf( Scope::class, Editor::send_as( $page, Senders::from_key( "department-$test->it" ) ) ) ),
		);
	}

	/**
	 * Sends the form of the classic editor.
	 *
	 * @param int                  $page     ID of the page.
	 * @param array<string, mixed> $audience Fields of the box for sender and audience.
	 * @param array<string, mixed> $post     Fields of WordPress.
	 */
	private function fill_in( int $page, array $audience, array $post = array() ): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$old   = get_post( $page );
		$_POST = wp_slash(
			$post + array(
				'action'                    => 'editpost',
				'post_ID'                   => $page,
				'post_type'                 => Post_Type::NAME,
				'post_title'                => $old->post_title,
				'content'                   => $old->post_content,
				'original_post_status'      => $old->post_status,
				'post_status'               => $old->post_status,
				'intrapress_audience'       => $audience,
				'intrapress_audience_nonce' => wp_create_nonce( "intrapress_audience_$page" ),
			)
		);
		edit_post();
		$_POST = array();
	}

	/**
	 * What is below a page belongs to its old area, and moves up as if the page had been deleted.
	 *
	 * @dataProvider data_ways_to_another_area
	 *
	 * @param callable(self, int): void $change Gives a page another area.
	 */
	public function test_a_page_with_another_area_goes_to_the_top_and_those_below_it_stay( callable $change ): void {
		$this->log_in();
		$tree  = $this->plant();
		$dates = array_map( static fn ( int $id ): string => get_post( $id )->post_modified_gmt, $tree );
		$change( $this, $tree['page'] );
		$this->assertSame( array( 'above' => '', 'page' => '', 'below' => 'above', 'trashed' => 'above', 'deep' => 'below' ), $this->places( $tree ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One tree.
		$this->assertSame( "department-$this->it", $this->stored( $tree['page'] )[0][0] );
		unset( $dates['page'], $tree['page'] );
		$this->assertSame( $dates, array_map( static fn ( int $id ): string => get_post( $id )->post_modified_gmt, $tree ), 'Nobody has changed the others.' );
	}

	public function test_a_page_with_another_area_can_stand_below_a_page_there(): void {
		$this->log_in();
		$tree  = $this->plant();
		$there = $this->page( $this->it );
		$new   = array( 'sender' => "department-$this->it", 'parent' => $there ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.

		list( $status, $answer ) = $this->send( $new, "/{$tree['page']}" );
		$this->assertSame( array( 200, $there ), array( $status, $answer['parent'] ) );
		$this->assertSame( array( 'above' => '', 'page' => $there, 'below' => 'above', 'trashed' => 'above', 'deep' => 'below' ), $this->places( $tree ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One tree.

		$tree = $this->plant();
		$this->fill_in( $tree['page'], array( 'sender' => "department-$this->it" ), array( 'parent_id' => $there ) );
		$this->assertSame( $there, $this->places( $tree )['page'] );

		// One of the old area is refused. So is one that would stand below the page itself.
		$tree = $this->plant();
		$none = Info_Pages::add( '', array( 'organization' ), array( 'post_parent' => $tree['page'] ) );
		foreach ( array( $tree['below'] => 'intrapress_parent_refused', $none => 'intrapress_below_itself' ) as $above => $code ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two pairs.
			list( $status, $answer ) = $this->send( array( 'parent' => $above ) + $new, "/{$tree['page']}" );
			$this->assertSame( array( 400, $code ), array( $status, $answer['code'] ) );
		}
		$this->assertSame( array( 'above', "department-$this->sales" ), array( $this->places( $tree )['page'], $this->stored( $tree['page'] )[0][0] ) );
		$this->fill_in( $tree['page'], array( 'sender' => "department-$this->it" ), array( 'parent_id' => $none ) );
		$this->assertSame( array( '', $tree['page'] ), array( $this->places( $tree )['page'], $this->above( $none ) ), 'The form has no place for a reason. The page goes to the top.' );
		// Nor is it put there first and taken away again.
		remove_action( 'wp_after_insert_post', array( Place::class, 'repair' ) );
		$tree = $this->plant();
		$this->fill_in( $tree['page'], array( 'sender' => "department-$this->it" ), array( 'parent_id' => $this->page( $this->sales ) ) );
		$this->assertSame( '', $this->places( $tree )['page'] );
	}

	/**
	 * What is above a page somebody does not see is no reason to refuse another area, or the refusal would tell of it.
	 */
	public function test_another_area_is_never_refused_because_of_what_is_hidden_above(): void {
		$this->log_in( 'editor' );
		$tree = $this->plant();
		Editor::set( $tree['above'], array( Rule::from_key( "department-$this->it" ) ) );
		$this->assertFalse( user_can( $this->log_in( 'head_of_department', Scope::department( $this->sales ) ), 'read_post', $tree['above'] ) );
		$this->assertSame( 0, $this->send( array(), "/{$tree['page']}", 'GET' )[1]['parent'] );
		$this->log_in( 'editor' );
		list( $status, $answer ) = $this->send( array( 'sender' => "department-$this->it", 'parent' => 0 ), "/{$tree['page']}" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( 200, 0 ), array( $status, $answer['parent'] ) );
		$this->assertSame( array( '', 'above' ), array_slice( array_values( $this->places( $tree ) ), 1, 2 ) );
	}

	/**
	 * Holds the page and those below it, on both ways, also if the area was stored already when the audience is refused.
	 *
	 * @testWith ["area"]
	 *           ["audience"]
	 *           ["area", 0]
	 *           ["audience", 1]
	 *
	 * @param string   $what   What is refused.
	 * @param int|null $broken Which one of the terms the database does not store, or null if whoever saves has no right.
	 */
	public function test_a_page_keeps_its_place_if_area_or_audience_is_refused( string $what, ?int $broken = null ): void {
		global $wpdb;
		$position = Departments::add_position();
		// Below a page of the new area, and at the top, where nothing could be refused.
		foreach ( array( 'REST API, below', 'REST API, top', 'form, below', 'form, top' ) as $way ) {
			$this->log_in();
			$tree  = $this->plant();
			$there = str_ends_with( $way, 'top' ) ? 0 : $this->page( $this->it, 0, array(), array( 'organization' ) );
			$area  = null === $broken && 'audience' === $what ? "department-$this->sales" : "department-$this->it";
			if ( null === $broken && 'audience' === $what && 0 === $there ) {
				// Without another area the place is a change of its own.
				continue;
			}
			if ( null === $broken ) {
				$this->log_in( 'head_of_department', Scope::department( $this->sales ) );
				Editor::set( $tree['page'], array( Rule::from_key( "department-$this->sales" ) ) );
			}
			$before = array( $this->places( $tree ), $this->stored( $tree['page'] ) );
			$count  = 0;
			$break  = static function ( string $query ) use ( &$count, $broken, $wpdb ): string {
				return 1 === preg_match( "/^INSERT[A-Z ]* INTO `$wpdb->term_relationships`/", $query ) && $count++ === $broken ? 'SELECT NOTHING FROM' : $query;
			};
			$quiet  = $wpdb->suppress_errors();
			add_filter( 'query', $break );
			if ( str_starts_with( $way, 'REST' ) ) {
				$audience = array( array( 'type' => 'place', 'department' => $this->it, 'position' => $position ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
				$this->assertGreaterThanOrEqual( 400, $this->send( array( 'parent' => $there, 'sender' => $area, 'audience' => $audience ), "/{$tree['page']}" )[0] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			} else {
				$audience = array( 'sender' => $area, 'position' => (string) $position, 'department' => (string) $this->it, 'shown' => $before[1][1] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
				$this->fill_in( $tree['page'], $audience, array( 'parent_id' => $there ) );
			}
			remove_filter( 'query', $break );
			$wpdb->suppress_errors( $quiet );
			$this->assertSame( $before, array( $this->places( $tree ), $this->stored( $tree['page'] ) ), "$what, $way" );
			$this->assertTrue( null === $broken || $count > $broken, 'It was refused where it should.' );
		}
	}

	/**
	 * A request can die at any moment. Whatever is left behind is put right when the page is saved the next time.
	 */
	public function test_what_a_request_has_left_behind_is_put_right_by_the_next_one(): void {
		$this->log_in();
		$whole = array( 'above' => '', 'page' => '', 'below' => 'above', 'trashed' => 'above', 'deep' => 'below' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One tree.
		foreach ( array( 'nothing', 'one below', 'all below' ) as $done ) {
			$tree = $this->plant();
			wp_set_object_terms( $tree['page'], array( "department-$this->it" ), Senders::TAXONOMY );
			foreach ( array( 'nothing' => array(), 'one below' => array( 'below' ), 'all below' => array( 'below', 'trashed' ) )[ $done ] as $name ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Three cases.
				$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $tree['above'] ), array( 'ID' => $tree[ $name ] ) );
				clean_post_cache( $tree[ $name ] );
			}
			$this->assertNotSame( $whole, $this->places( $tree ) );
			if ( 'nothing' === $done ) {
				$this->send( array( 'title' => 'Beta 2' ), "/{$tree['page']}" );
			} else {
				wp_update_post( array( 'ID' => $tree['page'], 'post_title' => 'Beta 2' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			}
			$this->assertSame( $whole, $this->places( $tree ), $done );
		}
	}

	/**
	 * A page of another area between two others is left behind by a request that died, or by a program that writes the areas itself. Whoever does not see it must not find a page somewhere else after saving, as if it had been deleted.
	 *
	 * @testWith [["sales", "hidden it", "sales"], 2, {}, 0]
	 *           [["sales", "hidden it", "sales"], 0, {}, 0]
	 *           [["sales", "hidden it", "hidden it", "sales"], 3, {}, 0]
	 *           [["sales", "hidden it", "hidden it", "sales"], 0, {}, 0]
	 *           [["it", "hidden it", "sales"], 2, {}, null]
	 *           [["sales", "it", "hidden it", "sales"], 3, {}, 0]
	 *           [["sales", "sales", "hidden it", "sales"], 1, {"parent": 0}, 1]
	 *           [["sales", "sales", "hidden it", "sales"], 1, {"sender": "it"}, 0]
	 *           [["sales", "sales", "hidden sales", "sales"], 1, {"sender": "it"}, 0]
	 *           [["none", "sales", "sales"], 2, {"sender": "it"}, null]
	 *           [["none", "hidden sales", "sales"], 2, {"sender": "it"}, 0]
	 *
	 * @param string[]             $areas  Areas from the top down, each page below the one before. Whoever saves does not see a hidden one.
	 * @param int                  $saved  Which one is saved.
	 * @param array<string, mixed> $values What is changed.
	 * @param int|null             $place  Below which one the last page is shown then, or null for the top.
	 */
	public function test_a_page_below_a_hidden_one_of_another_area_goes_where_it_is_shown( array $areas, int $saved, array $values, ?int $place ): void {
		$this->log_in();
		if ( isset( $values['sender'] ) ) {
			$values['sender'] = "department-$this->it";
		}
		foreach ( array( 'REST API', 'WordPress' ) as $way ) {
			if ( 'WordPress' === $way && array() !== $values ) {
				continue;
			}
			$ids = array();
			foreach ( $areas as $area ) {
				$id = $this->page( str_ends_with( $area, 'it' ) ? $this->it : $this->sales, 0, array(), array( 'organization' ) );
				if ( 'none' === $area ) {
					wp_set_object_terms( $id, array(), Senders::TAXONOMY );
				}
				if ( str_starts_with( $area, 'hidden' ) ) {
					wp_set_object_terms( $id, 'committee-4', Audiences::TAXONOMY );
					$this->assertFalse( current_user_can( 'read_post', $id ) );
				}
				$ids[] = $id;
			}
			// Saving would put them right at once.
			foreach ( array_slice( $ids, 1 ) as $level => $id ) {
				$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $ids[ $level ] ), array( 'ID' => $id ) );
				clean_post_cache( $id );
			}
			if ( 'REST API' === $way ) {
				$this->assertSame( 200, $this->send( array( 'title' => 'Beta 2' ) + $values, "/$ids[$saved]" )[0] );
			} else {
				wp_update_post( array( 'ID' => $ids[ $saved ], 'post_title' => 'Beta 2' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			}
			$this->assertSame( null === $place ? 0 : $ids[ $place ], Tree::above( get_post( end( $ids ) ) ), $way );
		}
	}

	public function test_a_preview_gives_no_other_area_and_moves_nothing(): void {
		$user_id = $this->log_in();
		$tree    = $this->plant();
		foreach ( array( 'page', 'above' ) as $name ) {
			wp_update_post( array( 'ID' => $tree[ $name ], 'post_status' => 'draft', 'post_author' => $user_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		}
		$before = array( $this->places( $tree ), $this->stored( $tree['page'] ) );
		$new    = array( 'sender' => "department-$this->it", 'shown' => array( 'organization' ), 'department' => (string) $this->it ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		$this->fill_in( $tree['page'], $new, array( 'wp-preview' => 'dopreview', 'post_title' => 'Preview' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		$this->assertSame( array( ...$before, 'Preview' ), array( $this->places( $tree ), $this->stored( $tree['page'] ), get_post( $tree['page'] )->post_title ) );
		$this->fill_in( $tree['page'], $new );
		$this->assertSame( array( '', array( "department-$this->it" ) ), array( $this->places( $tree )['page'], $this->stored( $tree['page'] )[0] ) );

		// The first area waits as well: what the form suggests must not look as if somebody had chosen it.
		$page = Info_Pages::add( '', array(), array( 'post_status' => 'draft', 'post_author' => $user_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->fill_in( $page, $new, array( 'wp-preview' => 'dopreview' ) );
		$this->assertSame( array(), $this->stored( $page )[0] );
		$this->fill_in( $page, $new );
		$this->assertSame( array( "department-$this->it" ), $this->stored( $page )[0] );
	}

	public function test_the_first_area_leaves_alone_what_has_none(): void {
		$this->log_in();
		$top   = Info_Pages::add( '', array() );
		$page  = Info_Pages::add( '', array(), array( 'post_parent' => $top ) );
		$none  = Info_Pages::add( '', array(), array( 'post_parent' => $page ) );
		$other = $this->page( $this->sales );
		wp_update_post( array( 'ID' => $other, 'post_parent' => $page ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		Editor::send_as( $page, Senders::from_key( "department-$this->it" ) );
		$this->assertSame( array( $top, $page, $top ), array( $this->above( $page ), $this->above( $none ), $this->above( $other ) ) );
	}

	public function test_what_fits_nowhere_goes_to_the_top_and_what_is_unclear_stays(): void {
		$this->log_in();
		$above   = $this->page( Departments::add( 'Legal' ) );
		$page    = Info_Pages::add( '', array(), array( 'post_parent' => $above ) );
		$below   = $this->page( $this->sales );
		$unclear = $this->page( $this->sales );
		wp_update_post( array( 'ID' => $below, 'post_parent' => $page ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		wp_update_post( array( 'ID' => $unclear, 'post_parent' => $page ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		wp_set_object_terms( $unclear, array( "department-$this->it" ), Senders::TAXONOMY, true );
		Editor::send_as( $page, Senders::from_key( "department-$this->it" ) );
		$this->assertSame( array( 0, 0, $page ), array( $this->above( $page ), $this->above( $below ), $this->above( $unclear ) ) );
	}

	public function test_a_refused_area_leaves_nothing_behind_for_the_next_move(): void {
		// What was chosen for another area belongs to that one save.
		$this->log_in( 'head_of_department', Scope::department( $this->sales ) );
		$tree  = $this->plant();
		$other = $this->page( $this->sales );
		Editor::set( $tree['page'], array( Rule::from_key( "department-$this->sales" ) ) );
		foreach ( array( $other, $tree['above'] ) as $number => $place ) {
			if ( 0 === $number ) {
				$this->assertSame( 403, $this->send( array( 'sender' => "department-$this->it" ), "/{$tree['page']}" )[0] );
			} else {
				$this->fill_in( $tree['page'], array( 'sender' => "department-$this->it", 'sender_shown' => "department-$this->sales" ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
			}
			$this->assertSame( array( "department-$this->sales" ), $this->stored( $tree['page'] )[0] );
			wp_update_post( array( 'ID' => $tree['page'], 'post_parent' => $place ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->assertSame( $place, $this->above( $tree['page'] ) );
		}
	}

	/**
	 * Makes the database refuse one of its statements.
	 *
	 * @param string   $statement Regular expression for the statement.
	 * @param int      $number    Number of the statement among those that match, from 0 on.
	 * @param callable $change    Changes something meanwhile.
	 * @return mixed What the change returns.
	 */
	private function without_answer( string $statement, int $number, callable $change ): mixed {
		global $wpdb;
		$count = 0;
		$break = static function ( string $query ) use ( &$count, $statement, $number ): string {
			return 1 === preg_match( $statement, $query ) && $number === $count++ ? 'SELECT NOTHING FROM' : $query;
		};
		$quiet = $wpdb->suppress_errors();
		add_filter( 'query', $break );
		$result = $change();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $quiet );
		$this->assertGreaterThan( $number, $count, 'It was refused.' );

		return $result;
	}

	/**
	 * A request inside of another one ends before that has stored the area.
	 *
	 * @param string $hook Hook in which the other plugin saves the title.
	 *
	 * @testWith ["rest_pre_insert_intrapress_page"]
	 *           ["pre_post_update"]
	 *           ["post_updated"]
	 */
	public function test_what_was_chosen_counts_if_another_plugin_saves_meanwhile( string $hook ): void {
		foreach ( array( 'REST API', 'form' ) as $way ) {
			if ( 'form' === $way && 'rest_pre_insert_intrapress_page' === $hook ) {
				continue;
			}
			$this->log_in();
			$tree  = $this->plant();
			$there = $this->page( $this->it );
			$count = 0;
			$save  = function ( mixed $value ) use ( &$count, $tree ): mixed {
				if ( 0 === $count++ ) {
					$this->assertSame( 200, $this->send( array( 'title' => 'Gamma' ), "/{$tree['page']}" )[0] );
				}
				return $value;
			};
			add_filter( $hook, $save );
			if ( 'form' === $way ) {
				$this->fill_in( $tree['page'], array( 'sender' => "department-$this->it", 'sender_shown' => "department-$this->sales" ), array( 'parent_id' => $there ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
			} else {
				$this->assertSame( 200, $this->send( array( 'sender' => "department-$this->it", 'parent' => $there ), "/{$tree['page']}" )[0] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			}
			remove_filter( $hook, $save );
			$this->assertSame( array( "department-$this->it" ), $this->stored( $tree['page'] )[0], $way );
			$this->assertSame( $there, $this->above( $tree['page'] ), $way );
		}
	}

	public function test_a_first_area_is_taken_back_if_the_audience_is_not_stored(): void {
		global $wpdb;
		foreach ( array( 'REST API', 'form' ) as $way ) {
			$this->log_in();
			$above  = $this->page( $this->it );
			$page   = Info_Pages::add( '', array(), array( 'post_parent' => $above, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$before = array( $this->above( $page ), ...array_slice( $this->stored( $page ), 0, 2 ) );
			$this->without_answer(
				// After the one for the area.
				"/^INSERT[A-Z ]* INTO `$wpdb->term_relationships`/",
				1,
				function () use ( $way, $page ): void {
					if ( 'form' === $way ) {
						$this->fill_in( $page, array( 'sender' => "department-$this->sales", 'department' => (string) $this->sales ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
					} else {
						$this->assertSame( 500, $this->send( array( 'sender' => "department-$this->sales" ), "/$page" )[0] );
					}
				}
			);
			$this->assertSame( $before, array( $this->above( $page ), ...array_slice( $this->stored( $page ), 0, 2 ) ), $way );
			// It is as new as before.
			$this->assertSame( 200, $this->send( array( 'sender' => "department-$this->sales" ), "/$page" )[0] );
			$this->assertSame( array( 0, array( "department-$this->sales" ), array( "departments-$this->sales" ) ), array( $this->above( $page ), ...array_slice( $this->stored( $page ), 0, 2 ) ) );
		}
	}

	public function test_a_program_whose_audience_is_not_stored_leaves_no_wrong_place(): void {
		global $wpdb;
		$this->log_in();
		$tree   = $this->plant();
		$result = $this->without_answer(
			"/^INSERT[A-Z ]* INTO `$wpdb->term_relationships`/",
			1,
			fn (): mixed => Editor::address( $tree['page'], Senders::from_key( "department-$this->it" ), array( Rule::from_key( "department-$this->sales" ) ) )
		);
		$this->assertWPError( $result );
		$this->assertSame( array( "department-$this->it" ), $this->stored( $tree['page'] )[0] );
		$this->assertSame( array( 0, $tree['above'] ), array( $this->above( $tree['page'] ), $this->above( $tree['below'] ) ) );
	}

	public function test_a_page_keeps_its_place_if_an_exception_stops_the_move(): void {
		$this->log_in();
		$tree   = $this->plant();
		$before = array( $this->above( $tree['page'] ), $this->stored( $tree['page'] ) );
		$count  = 0;
		$throw  = static function ( mixed $post_id ) use ( &$count, $tree ): void {
			if ( $tree['below'] === $post_id && 0 === $count++ ) {
				throw new \RuntimeException( 'Of another plugin.' );
			}
		};
		add_action( 'clean_post_cache', $throw );
		try {
			$this->send( array( 'sender' => "department-$this->it", 'audience' => array( array( 'type' => 'organization' ) ) ), "/{$tree['page']}" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->fail( 'The exception was swallowed.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'Of another plugin.', $exception->getMessage() );
		} finally {
			remove_action( 'clean_post_cache', $throw );
		}
		$this->assertSame( $before, array( $this->above( $tree['page'] ), $this->stored( $tree['page'] ) ) );
	}

	public function test_a_deleted_page_without_an_area_joins_no_two_areas(): void {
		$this->log_in();
		$above  = $this->page( $this->it );
		$middle = Info_Pages::add( '', array(), array( 'post_parent' => $above ) );
		$other  = $this->page( $this->sales, 0 );
		$same   = $this->page( $this->it, 0 );
		foreach ( array( $other, $same ) as $page ) {
			wp_update_post( array( 'ID' => $page, 'post_parent' => $middle ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->assertSame( $middle, $this->above( $page ) );
		}
		wp_delete_post( $middle, true );
		$this->assertSame( array( 0, $above ), array( $this->above( $other ), $this->above( $same ) ) );
	}

	public function test_nobody_waits_for_a_lock_after_an_exception(): void {
		$this->log_in();
		$above = $this->page( $this->sales );
		$page  = $this->page( $this->sales );
		$type  = get_post_type_object( Post_Type::NAME );
		$check = $type->intrapress_parent;

		$type->intrapress_parent = static function (): void {
			throw new \RuntimeException( 'Of another plugin.' );
		};
		try {
			wp_update_post( array( 'ID' => $page, 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->fail( 'The exception was swallowed.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'Of another plugin.', $exception->getMessage() );
		} finally {
			$type->intrapress_parent = $check;
		}
		$this->assertSame( array(), array_filter( array_column( ( new \ReflectionClass( Lock::class ) )->getStaticPropertyValue( 'held' ), 'depth' ) ) );
	}

	public function test_an_audience_that_cannot_be_read_leaves_nothing_behind_for_the_next_move(): void {
		global $wpdb;
		$this->log_in();
		$above = $this->page( $this->sales );
		$page  = Info_Pages::add( '', array(), array( 'post_status' => 'draft' ) );
		$this->without_answer(
			"/^SELECT term\.slug .* WHERE relation\.object_id = $above AND kind\.taxonomy = 'intrapress_audience'/",
			// Those before are for the right to edit that page.
			2,
			fn () => $this->assertSame( 500, $this->send( array( 'sender' => "department-$this->sales", 'parent' => $above ), "/$page" )[0] ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		);
		$this->assertSame( array(), $this->stored( $page )[0] );
		wp_update_post( array( 'ID' => $page, 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( $above, $this->above( $page ) );
	}

	public function test_nothing_moves_below_a_page_that_is_not_there(): void {
		$this->log_in();
		$tree    = $this->plant();
		$missing = $tree['deep'] + 100000;
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $missing ), array( 'ID' => $tree['page'] ) );
		clean_post_cache( $tree['page'] );
		Editor::send_as( $tree['page'], Senders::from_key( "department-$this->it" ) );
		$this->assertSame( array( $missing, 0 ), array( $this->above( $tree['page'] ), $this->above( $tree['below'] ) ) );
	}
}
