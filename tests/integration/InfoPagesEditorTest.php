<?php
/**
 * Tests for what the block editor asks about an info page.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Rule;
use IntraPress\Info_Pages\More_Readers;
use IntraPress\Info_Pages\New_Page;
use IntraPress\Options;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Holds that the panel offers what saving takes, and tells nobody of a page, an audience or an assignment they do not see.
 *
 * @covers \IntraPress\Info_Pages\New_Page
 * @covers \IntraPress\Info_Pages\Places
 * @covers \IntraPress\REST\Info_Page_Editor_Controller
 */
final class InfoPagesEditorTest extends WP_UnitTestCase {

	/**
	 * ID of a department.
	 *
	 * @var int
	 */
	private int $sales;

	/**
	 * ID of another one.
	 *
	 * @var int
	 */
	private int $support;

	public function set_up(): void {
		parent::set_up();
		$this->sales   = Departments::add( 'Sales' );
		$this->support = Departments::add( 'Support' );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test does not know the type.
	}

	/**
	 * Logs in the head of a department who works there.
	 *
	 * @return int ID.
	 */
	private function log_in(): int {
		$user_id = Grants::person( 'head_of_department', Scope::department( $this->sales ), array( 'display_name' => 'Robin Head' ) );
		Assignments::add( $user_id, array( 'department' => $this->sales ) );
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Adds a page.
	 *
	 * @param string               $title Title.
	 * @param int                  $above ID of the page above.
	 * @param string[]|null        $rules Audience, or null for the department.
	 * @param array<string, mixed> $post Data of the post.
	 * @param int|null             $area  ID of another department.
	 * @return int ID.
	 */
	private function page( string $title, int $above = 0, ?array $rules = null, array $post = array(), ?int $area = null ): int {
		$area ??= $this->sales;

		return Info_Pages::add( "department-$area", $rules ?? array( "departments-$area" ), $post + array( 'post_title' => $title, 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
	}

	/**
	 * Asks for the places or the audiences.
	 *
	 * @param string               $route  What stands behind `info-page-`.
	 * @param array<string, mixed> $values Parameters.
	 * @return array{int, array<mixed>}
	 */
	private function ask( string $route, array $values = array() ): array {
		$request = new WP_REST_Request( 'places' === $route ? 'GET' : 'POST', "/intrapress/v1/info-page-$route" );
		foreach ( $values + array( 'area' => "department-$this->sales" ) as $name => $value ) {
			$request->set_param( $name, $value );
		}
		$answer = rest_do_request( $request );

		return array( $answer->get_status(), $answer->get_data() );
	}

	/**
	 * Returns the audiences as texts.
	 *
	 * @param array<string, mixed> $values Parameters.
	 * @return array{?list<string>, ?list<string>, bool} Of the area, of the page above, and whether that one is known.
	 */
	private function audiences( array $values = array() ): array {
		list( $status, $answer ) = $this->ask( 'audience', $values );
		$this->assertSame( 200, $status );
		$labels = static fn ( ?array $rules ): ?array => null === $rules ? null : array_column( $rules, 'label' );

		return array( $labels( $answer['of_area'] ), $labels( $answer['of_above'] ), $answer['is_above_known'] );
	}

	public function test_the_places_are_the_pages_somebody_sees_in_the_area(): void {
		$first  = $this->page( 'Tools & <em>Keys</em>' );
		$own    = $this->page( 'Own', $first );
		$hidden = $this->page( 'Hidden', $first, array( "departments-$this->support" ), array( 'post_status' => 'draft' ), $this->support );
		$shown  = $this->page( 'Shown', $first, null, array( 'post_status' => 'draft' ) );
		$this->page( 'Below own', $own );
		$this->log_in();
		$expected = array(
			array(
				'id'    => $first,
				'title' => 'Tools &amp; Keys',
				'path'  => 'Tools &amp; Keys',
				'level' => 0,
			),
			array(
				'id'    => $shown,
				'title' => 'Shown (Draft)',
				'path'  => 'Tools &amp; Keys › Shown (Draft)',
				'level' => 1,
			),
		);

		$this->assertSame( array( 200, $expected ), $this->ask( 'places', array( 'page' => $own ) ) );
		$this->assertNotContains( $hidden, array_column( $this->ask( 'places' )[1], 'id' ) );
		$this->assertCount( 4, $this->ask( 'places' )[1] );
	}

	/**
	 * A draft without an area is offered to the page below it only. Where it stands must not say that something hidden is in between.
	 */
	public function test_a_page_above_without_an_area_stands_where_somebody_sees_it(): void {
		$user    = $this->log_in();
		$top     = $this->page( 'Top' );
		$hidden  = $this->page( 'Hidden', $top, array( "departments-$this->support" ) );
		$without = Info_Pages::add( '', array(), array( 'post_title' => 'Without', 'post_status' => 'draft', 'post_author' => $user, 'post_parent' => $hidden, 'menu_order' => 1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->page( 'Behind', $top, null, array( 'menu_order' => 2 ) );
		$page = $this->page( 'Page', $without );

		$this->assertSame( array( 'Top', 'Top › Without (Draft)', 'Top › Behind' ), array_column( $this->ask( 'places', compact( 'page' ) )[1], 'path' ) );
		$this->assertSame( array( 'Page', 'Top', 'Top › Behind' ), array_column( $this->ask( 'places' )[1], 'path' ) );

		// A page that is hidden is answered for as one that does not exist.
		$unknown = $this->page( 'Unknown', $without, array( "departments-$this->support" ) );
		$this->assertFalse( current_user_can( 'read_post', $unknown ) );
		$this->assertSame( $this->ask( 'places', array( 'page' => PHP_INT_MAX ) ), $this->ask( 'places', array( 'page' => $unknown ) ) );

		// Another area has none of the pages of this one.
		Grants::add( $user, 'head_of_department', Scope::department( $this->support ) );
		$below = $this->page( 'Below', $top );
		$this->assertNotContains( 'Top', array_column( $this->ask( 'places', array( 'page' => $below, 'area' => "department-$this->support" ) )[1], 'title' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
	}

	/**
	 * A page without an area is in no list, and what stands below it can have one already.
	 */
	public function test_nothing_below_a_page_without_an_area_is_offered(): void {
		$user   = $this->log_in();
		$draft  = array( 'post_status' => 'draft', 'post_author' => $user ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$page   = Info_Pages::add( '', array(), array( 'post_title' => 'Page' ) + $draft );
		$child  = Info_Pages::add( '', array(), array( 'post_title' => 'Child', 'post_parent' => $page ) + $draft ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$hidden = $this->page( 'Hidden', $page, array( "departments-$this->support" ) );
		$this->page( 'Below', $page );
		$this->page( 'Below the child', $child );
		$this->page( 'Below the hidden one', $hidden );
		$this->page( 'Other' );

		$this->assertSame( array( 'Other' ), array_column( $this->ask( 'places', compact( 'page' ) )[1], 'path' ) );
		$this->assertCount( 4, $this->ask( 'places' )[1] );
	}

	/**
	 * A plugin can have a state of its own that WordPress leaves out of `any`.
	 */
	public function test_the_page_above_is_offered_whatever_its_state_is(): void {
		register_post_status( 'resting', array( 'label' => 'Resting', 'exclude_from_search' => true, 'protected' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One status.
		$user  = $this->log_in();
		$above = Info_Pages::add( '', array(), array( 'post_title' => 'Above', 'post_status' => 'draft', 'post_author' => $user ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$page  = $this->page( 'Page', $above );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => 'resting' ), array( 'ID' => $above ) );
		clean_post_cache( $above );
		$titles = array_column( $this->ask( 'places', compact( 'page' ) )[1], 'title' );
		unset( $GLOBALS['wp_post_statuses']['resting'] );
		$this->assertSame( array( 'Above (Resting)' ), $titles );
	}

	/**
	 * What is offered is what a new page gets if nobody chooses.
	 */
	public function test_the_audiences_are_those_a_new_page_gets(): void {
		$user   = $this->log_in();
		$above  = $this->page( 'Above', 0, array( "department-$this->sales" ) );
		$nobody = $this->page( 'For nobody', 0, array(), array( 'post_author' => $user ) );
		$area   = Scope::department( $this->sales );

		$this->assertSame( array( array( 'Sales with sub-departments' ), null, true ), $this->audiences() );
		$this->assertSame( array( array( 'Sales with sub-departments' ), array( 'Sales without sub-departments' ), true ), $this->audiences( array( 'parent' => $above ) ) );
		$this->assertSame( array( array( 'Sales with sub-departments' ), array(), true ), $this->audiences( array( 'parent' => $nobody ) ) );
		foreach ( array( 0, $above, $nobody ) as $parent ) {
			$given = $this->audiences( array( 'parent' => $parent ) );
			$this->assertSame( array_map( static fn ( Rule $rule ): string => $rule->label(), New_Page::audience( $area, $parent ) ), $given[1] ?? $given[0] );
		}
	}

	/**
	 * A page that cannot stand there counts as none, whatever the reason is.
	 */
	public function test_a_page_nobody_can_choose_is_no_page_above(): void {
		$other   = $this->page( 'Other area', 0, array( 'organization' ), array(), $this->support );
		$hidden  = $this->page( 'Hidden', 0, array( "departments-$this->support" ), array( 'post_status' => 'draft' ), $this->support );
		$news    = self::factory()->post->create();
		$nothing = PHP_INT_MAX;
		$this->log_in();

		foreach ( compact( 'other', 'hidden', 'news', 'nothing' ) as $name => $parent ) {
			$this->assertSame( array( array( 'Sales with sub-departments' ), null, true ), $this->audiences( compact( 'parent' ) ), $name );
		}
	}

	/**
	 * Whoever sees a page and may not edit it knows that they are among its readers, and no more.
	 */
	public function test_the_audience_of_a_page_somebody_may_not_edit_is_not_told(): void {
		$above = $this->page( 'Above', 0, array( "departments-$this->sales", "departments-$this->support" ) );
		$this->log_in();
		$this->assertTrue( current_user_can( 'read_post', $above ) );
		$this->assertSame( array( array( 'Sales with sub-departments' ), null, false ), $this->audiences( array( 'parent' => $above ) ) );
		// Also if they could write to all of them.
		$above  = $this->page( 'Another one', 0, array( "department-$this->sales" ) );
		$refuse = static fn ( array $caps, string $cap, int $user_id, array $about ): array => 'edit_post' === $cap && array( $above ) === $about ? array( 'do_not_allow' ) : $caps;
		$this->assertSame( array( 'Sales without sub-departments' ), $this->audiences( array( 'parent' => $above ) )[1] );
		add_filter( 'map_meta_cap', $refuse, 10, 4 );
		$this->assertSame( array( array( 'Sales with sub-departments' ), null, false ), $this->audiences( array( 'parent' => $above ) ) );
	}

	/**
	 * It is about what is in the form, and not about what is stored.
	 */
	public function test_more_readers_are_told_before_the_page_is_saved(): void {
		Departments::add( 'Field Sales', $this->sales );
		$rule   = fn ( bool $is_deep ): array => array( array( 'type' => 'place', 'department' => $this->sales, 'sub_departments' => $is_deep ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
		$above  = $this->page( 'Above', 0, array( "department-$this->sales" ) );
		$page   = $this->page( 'Page', $above );
		$lower  = $this->page( 'Lower &amp; <em>last</em>', $page );
		$hidden = $this->page( 'Of others', $page, array( "departments-$this->support" ) );
		$this->log_in();
		$ask  = function ( array $audience, int $above, array $values = array() ) use ( $page ): array {
			$answer = $this->ask( 'audience', $values + compact( 'audience', 'page' ) + array( 'parent' => $above ) )[1];
			return array( $answer['more_readers'], array_column( $answer['below'], 'title', 'id' ) );
		};
		$text = 'This page reaches people who do not see the one above it: Sales with sub-departments.';
		$this->assertSame( array( $text, array() ), $ask( $rule( true ), $above ) );
		$this->assertSame( array( '', array( $lower => 'Lower &amp; last' ) ), $ask( $rule( false ), $above ) );
		$this->assertSame( array( '', array() ), $ask( $rule( true ), 0 ) );
		$this->assertSame( array( '', array() ), $ask( array(), $above, array( 'page' => 0 ) ) );
		$this->assertStringContainsString( "post=$lower&action=edit", $this->ask( 'audience', compact( 'page' ) + array( 'audience' => $rule( false ) ) )[1]['below'][0]['link'] );

		// With another area the pages below stay where they are.
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( array( $hidden, $lower ), $this->sorted( array_keys( $ask( $rule( false ), 0 )[1] ) ) );
		$this->assertSame( array(), $ask( $rule( false ), 0, array( 'area' => "department-$this->support" ) )[1] );
	}

	/**
	 * The sentences name rules. Otherwise they would tell which departments there are to somebody who may not list them.
	 */
	public function test_a_rule_somebody_may_not_write_to_is_not_named(): void {
		$above = $this->page( 'Above' );
		$page  = $this->page( 'Page', $above );
		$lower = $this->page( 'Lower', $page );
		$this->log_in();
		$rule   = static fn ( int $id ): array => array( array( 'type' => 'place', 'department' => $id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
		$ask    = function ( array $audience, int $page_id ) use ( $above ): array {
			$answer = $this->ask( 'audience', compact( 'audience' ) + array( 'page' => $page_id, 'parent' => $above, 'responsible' => get_current_user_id() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One request.
			return array( $answer[0], $answer[1]['more_readers'], array_column( $answer[1]['below'], 'id' ), $answer[1]['outsider'], array_column( $answer[1]['of_area'], 'label' ) );
		};
		$text   = 'This page reaches people who do not see the one above it: Support with sub-departments.';
		$silent = array( 200, '', array(), '', array( 'Sales with sub-departments' ) );
		$this->assertSame( $silent, $ask( $rule( $this->support ), $page ) );
		$this->assertSame( $silent, $ask( $rule( 999999 ), $page ), 'The same for one that does not exist.' );
		$this->assertSame( $silent, $ask( array( ...$rule( $this->sales ), ...$rule( $this->support ) ), 0 ) );
		// Whoever may write to all of them may know them, and also those the page has: a location in the Trash cannot be chosen any more.
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( array( $text, array( $lower ) ), array_slice( $ask( $rule( $this->support ), $page ), 1, 2 ) );
		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$place   = array( array( 'type' => 'place', 'location' => $hamburg ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
		Editor::set( $page, Audiences::rules( array( "location-$hamburg" ) ) );
		wp_trash_post( $hamburg );
		$this->assertStringEndsWith( ': Hamburg.', $ask( $place, $page )[1] );
		$this->assertSame( $silent, $ask( $place, $lower ), 'Not of another page.' );
		$refuse = static fn ( array $caps, string $cap, int $user_id, array $about ): array => 'edit_post' === $cap && array( $page ) === $about ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $refuse, 10, 4 );
		$this->assertSame( $silent, $ask( $place, $page ) );
	}

	/**
	 * An administrator of one site does not know who has an account on the others.
	 */
	public function test_an_account_of_another_site_is_not_named(): void {
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Only on a network.' );
		}
		$person = Grants::person( '', null, array( 'display_name' => 'Kim Stranger' ) );
		$values = array(
			'responsible' => $person,
			'audience'    => array( array( 'type' => 'place', 'department' => $this->sales ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
		);
		wp_set_current_user( Grants::administrator() );
		$this->assertStringStartsWith( 'Kim Stranger does not belong to the audience.', $this->ask( 'audience', $values )[1]['outsider'] );
		remove_user_from_blog( $person, get_current_blog_id() );
		$this->assertSame( '', $this->ask( 'audience', $values )[1]['outsider'] );
	}

	/**
	 * Nobody reads a page in the Trash, and nobody can choose it.
	 */
	public function test_a_page_above_in_the_trash_counts_as_none(): void {
		Departments::add( 'Field Sales', $this->sales );
		$above = $this->page( 'Above', 0, array( "department-$this->sales" ) );
		$page  = $this->page( 'Page', $above );
		$this->log_in();
		$this->assertCount( 1, More_Readers::of_page( get_post( $page ) ) );
		wp_trash_post( $above );
		$this->assertSame( array( array( 'Sales with sub-departments' ), null, true ), $this->audiences( array( 'parent' => $above ) ) );
		$this->assertSame( array(), More_Readers::of_page( get_post( $page ) ) );
		$this->assertSame( $above, get_post( $page )->post_parent, 'It comes back with the page.' );
	}

	public function test_the_state_of_a_page_is_said_once(): void {
		$this->page( 'Own', 0, null, array( 'post_status' => 'private' ) );
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( 'Own (Private)', $this->ask( 'places' )[1][0]['title'] );
	}

	/**
	 * Returns IDs, the highest first.
	 *
	 * @param int[] $ids IDs.
	 * @return int[]
	 */
	private function sorted( array $ids ): array {
		rsort( $ids );

		return $ids;
	}

	public function test_only_whoever_writes_there_gets_an_answer(): void {
		$page = $this->page( 'Page' );
		$this->log_in();
		foreach ( array( "department-$this->support", 'organization', 'department-999999', 'department-0', 'nothing', '' ) as $area ) {
			$this->assertSame( 403, $this->ask( 'places', compact( 'area' ) )[0], $area );
			$this->assertSame( 403, $this->ask( 'audience', compact( 'area' ) )[0], $area );
			// Also not with a page they may edit, but in another area.
			$this->assertSame( 403, $this->ask( 'places', compact( 'area', 'page' ) )[0], $area );
		}
		wp_set_current_user( Grants::person() );
		$this->assertSame( 403, $this->ask( 'places', compact( 'page' ) )[0] );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $this->ask( 'audience' )[0] );
		$this->log_in();
		$this->assertSame( 200, $this->ask( 'places' )[0] );
		update_option( Options::MODULE_INFO_PAGES, '0' );
		$this->assertSame( 403, $this->ask( 'places', compact( 'page' ) )[0] );
	}

	/**
	 * Whether somebody belongs to an audience tells of their assignments.
	 */
	public function test_an_outsider_is_named_to_those_who_see_their_assignments(): void {
		$person = Grants::person( '', null, array( 'display_name' => 'Kim Colleague' ) );
		Assignments::add( $person, array( 'department' => $this->sales ) );
		$rule   = array(
			'type'       => 'place',
			'department' => $this->support,
		);
		$values = array(
			'responsible' => $person,
			'audience'    => array( $rule ),
		);
		$head   = $this->log_in();
		$this->assertSame( '', $this->ask( 'audience', $values )[1]['outsider'], 'A head sees the assignments in their department only.' );
		$leads = array( array( 'department' => $this->sales, 'position' => Departments::add_position( 'Lead' ) ) + $rule ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
		$this->assertStringStartsWith( 'Robin Head does not belong to the audience.', $this->ask( 'audience', array( 'responsible' => $head, 'audience' => $leads ) )[1]['outsider'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( '', $this->ask( 'audience', array( 'responsible' => $head, 'audience' => array() ) )[1]['outsider'], 'Nobody has been chosen yet.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		wp_set_current_user( Grants::administrator() );
		$this->assertStringStartsWith( 'Kim Colleague does not belong to the audience.', $this->ask( 'audience', $values )[1]['outsider'] );
		$this->assertSame( '', $this->ask( 'audience', array( 'responsible' => 999999 ) + $values )[1]['outsider'] );
		$this->assertSame( '', $this->ask( 'audience', array( 'audience' => array( array( 'department' => $this->sales ) + $rule ) ) + $values )[1]['outsider'] );
	}
}
