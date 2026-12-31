<?php
/**
 * Tests for the form of an info page in the classic editor.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Audience_Box;
use IntraPress\Admin\Content_Form;
use IntraPress\Admin\Info_Page_Form;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Senders;
use IntraPress\Database\Lock;
use IntraPress\Info_Pages\Details;
use IntraPress\Info_Pages\Field;
use IntraPress\Info_Pages\Places;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Locations\Post_Type as Location_Type;
use IntraPress\News\Post_Type as News_Type;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\News;
use IntraPress\Visibility\Tree_Queries;
use WP_REST_Request;
use WP_Screen;
use WP_UnitTestCase;

/**
 * Holds that the form offers only what somebody sees, that a form nobody has touched stores what it shows, and that an old one takes nothing back.
 *
 * The forms are sent as a browser sends them: with every field they show, and its value.
 *
 * @covers \IntraPress\Admin\Audience_Box
 * @covers \IntraPress\Admin\Content_Form
 * @covers \IntraPress\Admin\Info_Page_Form
 * @covers \IntraPress\Info_Pages\New_Page
 * @covers \IntraPress\Info_Pages\Places
 * @covers \IntraPress\Info_Pages\Responsible
 */
final class InfoPagesFormTest extends WP_UnitTestCase {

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

	/**
	 * What was stored about a page each time it went live.
	 *
	 * @var list<array{string[], string[], int, string}>
	 */
	private array $published = array();

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
		Departments::restore_fields();
		Field::register_all();
		$this->sales = Departments::add( 'Sales' );
		$this->it    = Departments::add( 'IT' );
		add_action(
			'transition_post_status',
			function ( string $now, string $before, \WP_Post $post ): void {
				if ( 'publish' === $now && $now !== $before && Post_Type::NAME === $post->post_type ) {
					$this->published[] = $this->stored( $post->ID );
				}
			},
			10,
			3
		);
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		unset( $GLOBALS['post'], $GLOBALS['wp_meta_boxes'] );
		parent::tear_down();
	}

	/**
	 * Logs in somebody who works in the first department.
	 *
	 * @param string|null $role  Key of the role, or null for an administrator.
	 * @param Scope|null  $scope Area, or null for the first department.
	 * @return int ID.
	 */
	private function log_in( ?string $role = null, ?Scope $scope = null ): int {
		$user_id = null === $role ? Grants::administrator() : Grants::person( $role, $scope ?? Scope::department( $this->sales ) );
		Assignments::add( $user_id, array( 'department' => $this->sales ) );
		wp_set_current_user( $user_id );

		return $user_id;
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
	 * Returns area, rules, the page above as the database has it, number in the order, responsible person and review date.
	 *
	 * @param int $post_id ID of the page.
	 * @return array{string[], string[], int, int, int, string}
	 */
	private function stored( int $post_id ): array {
		global $wpdb;
		$row     = $wpdb->get_row( $wpdb->prepare( 'SELECT post_parent, menu_order FROM %i WHERE ID = %d', $wpdb->posts, $post_id ) );
		$details = Details::of( $post_id );

		return array( ...array_slice( News::stored( $post_id ), 1 ), (int) $row->post_parent, (int) $row->menu_order, $details->responsible, $details->review_date );
	}

	/**
	 * Creates the empty page with which WordPress opens the form.
	 *
	 * @return int ID.
	 */
	private function open(): int {
		return get_default_post_to_edit( Post_Type::NAME, true )->ID;
	}

	/**
	 * Returns what a box shows.
	 *
	 * @param int      $post_id ID of the page.
	 * @param callable $box     Box, or null for that of the pages.
	 * @return string
	 */
	private function box( int $post_id, ?callable $box = null ): string {
		ob_start();
		( $box ?? array( Info_Page_Form::class, 'show' ) )( get_post( $post_id ) );

		return (string) ob_get_clean();
	}

	/**
	 * Returns the fields of both boxes as a browser sends them if nobody touches them.
	 *
	 * @param int $post_id ID of the page.
	 * @return array<string, mixed>
	 */
	private function untouched( int $post_id ): array {
		$page = new \DOMDocument();
		$page->loadHTML( '<?xml encoding="UTF-8"><form>' . $this->box( $post_id, array( Audience_Box::class, 'show' ) ) . $this->box( $post_id ) . '</form>', LIBXML_NOERROR );
		$pairs = array();
		foreach ( ( new \DOMXPath( $page ) )->query( '//input[not(@type="checkbox") or @checked] | //select//option[@selected] | //select[not(.//option[@selected])]//option[1]' ) as $field ) {
			$list = $field;
			while ( ! $list->hasAttribute( 'name' ) ) {
				$list = $list->parentNode; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- A name of PHP.
			}
			$pairs[] = rawurlencode( $list->getAttribute( 'name' ) ) . '=' . rawurlencode( $field->getAttribute( 'value' ) );
		}
		parse_str( implode( '&', $pairs ), $fields );

		return $fields;
	}

	/**
	 * Sends the form and returns what the next page says.
	 *
	 * @param int                  $post_id ID of the page.
	 * @param array<string, mixed> $fields  Fields of the form, those of the boxes included.
	 * @param array<string, mixed> $changes Fields somebody has changed, by the name of the box or of the field.
	 * @return string
	 */
	private function send( int $post_id, array $fields, array $changes = array() ): string {
		$old   = get_post( $post_id );
		$_POST = wp_slash(
			array_replace_recursive( $fields, $changes ) + array(
				'action'               => 'editpost',
				'post_ID'              => $post_id,
				'post_type'            => Post_Type::NAME,
				'post_title'           => '' === $old->post_title || 'Auto Draft' === $old->post_title ? 'A page' : $old->post_title,
				'content'              => $old->post_content,
				'excerpt'              => $old->post_excerpt,
				'original_post_status' => $old->post_status,
				'post_status'          => 'auto-draft' === $old->post_status ? 'draft' : $old->post_status,
			)
		);
		edit_post();
		$location = apply_filters( 'redirect_post_location', 'http://example.org/?message=6', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$_POST    = array();
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The address of the next page.
		$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		set_current_screen( Post_Type::NAME );
		ob_start();
		Content_Form::show_refused();

		return trim( wp_strip_all_tags( str_replace( '</p><p>', ' ', (string) ob_get_clean() ) ) );
	}

	/**
	 * Returns the titles that are offered as the page above, with a dash for each level, and the one that is chosen.
	 *
	 * @param int $post_id ID of the page.
	 * @return array{list<string>, string}|null Null without a choice.
	 */
	private function offered( int $post_id ): ?array {
		$html = $this->box( $post_id );
		if ( ! str_contains( $html, 'name="parent_id"' ) ) {
			return null;
		}
		$list = substr( $html, strpos( $html, 'name="parent_id"' ), strpos( $html, '</select>' ) - strpos( $html, 'name="parent_id"' ) );
		preg_match_all( '#<option value="(\d+)"([^>]*)>([^<]*)</option>#', $list, $found, PREG_SET_ORDER );
		$chosen = array_values( array_filter( $found, static fn ( array $one ): bool => str_contains( $one[2], 'selected' ) ) );
		$text   = static fn ( array $one ): string => str_replace( "\u{00A0}\u{00A0}\u{00A0}", '-', $one[3] );

		return array( array_map( $text, array_slice( $found, 1 ) ), $text( $chosen[0] ) );
	}

	public function test_a_new_page_nobody_has_touched_stores_what_the_form_shows(): void {
		$user_id = $this->log_in( 'head_of_department' );
		$this->page( $this->sales, 0, array( 'menu_order' => 4 ) );
		$id     = $this->open();
		$fields = $this->untouched( $id );
		$this->assertSame( array( "department-$this->sales", '1', '', (string) $user_id, Details::first_review() ), array( $fields['intrapress_audience']['sender'], $fields['intrapress_audience']['given'], $fields['menu_order'], $fields['intrapress_info_page']['responsible'], $fields['intrapress_info_page']['review'] ) );
		$this->assertSame( '', $this->send( $id, $fields ) );
		$expected = array( array( "department-$this->sales" ), array( "departments-$this->sales" ), 0, 5, $user_id, Details::first_review() );
		$this->assertSame( $expected, $this->stored( $id ) );
		$this->assertSame( 'draft', get_post_status( $id ) );
		$this->assertSame( '', $this->send( $id, $this->untouched( $id ) ), 'Once more.' );
		$this->assertSame( $expected, $this->stored( $id ) );

		// Whoever writes a number means it, also the smallest.
		$id = $this->open();
		$this->send( $id, $this->untouched( $id ), array( 'menu_order' => '0' ) );
		$this->assertSame( 0, $this->stored( $id )[3] );
		// Without an area only the page itself is stored, and the area can still come.
		$id = $this->open();
		$this->send( $id, $this->untouched( $id ), array( 'intrapress_audience' => array( 'sender' => '' ) ) );
		$this->assertSame( array( array(), array(), 0, 0, $user_id, Details::first_review() ), $this->stored( $id ) );
		$this->assertSame( '', $this->send( $id, $this->untouched( $id ), array( 'intrapress_audience' => array( 'sender' => "department-$this->sales" ) ) ) );
		$expected[3] = 6;
		$this->assertSame( $expected, $this->stored( $id ) );

		// Published at once, all of it is there before anybody hears of the page.
		$id = $this->open();
		$this->assertSame( '', $this->send( $id, $this->untouched( $id ), array( 'post_status' => 'publish' ) ) );
		$this->assertSame( 'publish', get_post_status( $id ) );
		$expected[3] = 7;
		$this->assertSame( $expected, end( $this->published ) );
	}

	public function test_a_new_page_below_another_one_gets_the_audience_of_that(): void {
		$this->log_in( 'head_of_department' );
		$team     = "department-$this->sales";
		$above    = $this->page( $this->sales );
		$audience = static fn ( array $stored ): array => array_slice( $stored, 1, 3 );
		$id       = $this->open();
		$fields   = $this->untouched( $id );
		$this->assertSame( '', $this->send( $id, $fields, array( 'parent_id' => $above ) ) );
		$this->assertSame( array( array( $team ), $above, 1 ), $audience( $this->stored( $id ) ) );

		// What is added comes on top, and is there once.
		foreach ( array( '1' => array( $team, "departments-$this->sales" ), '' => array( $team ) ) as $with_sub_departments => $rules ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two cases.
			$id = $this->open();
			$this->send(
				$id,
				$this->untouched( $id ),
				array(
					'parent_id'           => $above,
					'intrapress_audience' => array(
						'department'      => (string) $this->sales,
						'sub_departments' => (string) $with_sub_departments,
					),
				)
			);
			$this->assertEqualsCanonicalizing( $rules, $this->stored( $id )[1] );
		}

		// Without the mark it is for nobody, and stays so.
		$id = $this->open();
		$this->assertSame( '', $this->send( $id, $this->untouched( $id ), array( 'intrapress_audience' => array( 'given' => '' ) ) ) );
		$this->assertSame( array( array( $team ), array() ), array_slice( $this->stored( $id ), 0, 2 ) );
		$this->assertArrayNotHasKey( 'given', $this->untouched( $id )['intrapress_audience'] );
		$this->send( $id, $this->untouched( $id ) );
		$this->assertSame( array(), $this->stored( $id )[1] );
	}

	/**
	 * Returns the choice to take over an audience, with its explanation.
	 *
	 * @param int $post_id ID of the page.
	 * @return string Empty without one.
	 */
	private function offer( int $post_id ): string {
		return 1 === preg_match( '#<p><label><input type="checkbox" name="intrapress_audience\[given\]" value="offered".*?</p>\s*<p.*?</p>#s', $this->box( $post_id, array( Audience_Box::class, 'show' ) ), $found ) ? trim( wp_strip_all_tags( str_replace( '</p>', '. ', $found[0] ) ), ' .' ) . '.' : '';
	}

	public function test_the_audience_of_the_page_above_can_be_taken_over(): void {
		$this->log_in( 'head_of_department' );
		Departments::add( 'Field Sales', $this->sales );
		$team  = "department-$this->sales";
		$all   = "departments-$this->sales";
		$above = $this->page( $this->sales, 0, array(), array( $team ) );
		$page  = $this->page( $this->sales, $above, array(), array( $all ) );
		$take  = array( 'intrapress_audience' => array( 'given' => 'offered' ) );
		$this->assertSame( 'Take over the audience of the page above. It is: Sales without sub-departments. This page reaches people who do not see the one above it: Sales with sub-departments.', $this->offer( $page ) );
		$this->assertArrayNotHasKey( 'given', $this->untouched( $page )['intrapress_audience'], 'Nobody has marked it yet.' );
		$old   = $this->untouched( $page );
		$depth = array();
		add_action(
			'save_post',
			static function () use ( &$depth ): void {
				$depth[] = array_sum( array_column( ( new \ReflectionClass( Lock::class ) )->getStaticPropertyValue( 'held' ), 'depth' ) );
			}
		);
		$this->assertSame( '', $this->send( $page, $old, $take ) );
		$this->assertSame( array( $team ), $this->stored( $page )[1] );
		$this->assertSame( '', $this->offer( $page ) );
		// Once more with the same form: there is nothing to do, and nobody is locked out.
		$this->assertSame( '', $this->send( $page, $old, $take + array( 'post_title' => 'New title' ) ) );
		$this->assertSame( array( 'New title', array( $team ) ), array( get_post( $page )->post_title, $this->stored( $page )[1] ) );
		$this->assertSame( array( 0 ), array_values( array_unique( $depth ) ), 'Other plugins do their work after the lock is free.' );

		// What is added beside it comes on top, and what is marked as chosen goes all the same.
		$this->with( $page, array( $all ) );
		$this->with( $above, array( "$team-position-" . Departments::add_position( 'Lead' ) ) );
		$added                         = $take;
		$added['intrapress_audience'] += array( 'department' => (string) $this->sales, 'sub_departments' => '' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One rule.
		$this->assertSame( '', $this->send( $page, $this->untouched( $page ), $added ) );
		$this->assertEqualsCanonicalizing( array( $team, ...$this->stored( $above )[1] ), $this->stored( $page )[1] );
	}

	public function test_an_audience_is_taken_over_only_from_a_page_that_gives_one(): void {
		$this->log_in( 'head_of_department' );
		$all    = "departments-$this->sales";
		$others = $this->page( $this->sales, 0, array(), array( $all, "departments-$this->it" ) );
		$narrow = $this->page( $this->sales );
		$page   = $this->page( $this->sales, $others, array(), array( $all ) );
		$take   = array( 'intrapress_audience' => array( 'given' => 'offered' ) );
		$this->assertSame( '', $this->offer( $page ) );
		$this->assertStringContainsString( 'so nothing is said here about whether this page has more readers.', $this->box( $page ) );
		$this->assertSame( 'No audience was taken over: there is no page above, or you may not write to all its readers.', $this->send( $page, $this->untouched( $page ), $take ) );
		$this->assertSame( array( $all ), $this->stored( $page )[1] );
		// The page above is the one that was chosen with the same form.
		$this->assertSame( '', $this->send( $page, $this->untouched( $page ), $take + array( 'parent_id' => $narrow ) ) );
		$this->assertSame( array( array( "department-$this->sales" ), $narrow ), array_slice( $this->stored( $page ), 1, 2 ) );
		$this->assertStringNotContainsString( 'nothing is said here', $this->box( $page ) );
		$this->assertSame( '', $this->offer( $narrow ), 'Nothing stands above it.' );
		// A form that was opened when the page was new takes over nothing.
		$this->with( $page, array( $all ) );
		$this->assertSame( '', $this->send( $page, $this->untouched( $page ), array( 'intrapress_audience' => array( 'given' => '1' ) ) ) );
		$this->assertSame( array( $all ), $this->stored( $page )[1] );
	}

	/**
	 * A page can have an area and no audience, such as one of an import.
	 */
	public function test_a_page_for_nobody_is_offered_the_audience_of_the_page_above(): void {
		$this->log_in();
		$team  = "department-$this->sales";
		$above = $this->page( $this->sales );
		$page  = $this->page( $this->sales, $above, array( 'post_status' => 'draft' ), array() );
		$take  = array( 'intrapress_audience' => array( 'given' => 'offered' ) );
		$this->assertStringEndsWith( 'It is: Sales without sub-departments.', $this->offer( $page ) );
		$this->assertSame( '', $this->send( $page, $this->untouched( $page ), $take ) );
		$this->assertSame( array( $team ), $this->stored( $page )[1] );

		// A draft can be for nobody again. A page that is out cannot, so it is not offered there.
		wp_update_post( array( 'ID' => $above, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One post.
		$this->with( $above, array() );
		$this->assertStringContainsString( 'It is: Nobody.', $this->offer( $page ) );
		wp_publish_post( $page );
		$this->assertSame( 'publish', get_post_status( $page ) );
		$this->assertSame( '', $this->offer( $page ) );
	}

	/**
	 * What is taken over is the audience of the page that stands above after the form was stored.
	 */
	public function test_the_audience_comes_from_the_page_that_really_stands_above(): void {
		$this->log_in();
		$team  = "department-$this->sales";
		$all   = "departments-$this->sales";
		$first = $this->page( $this->sales, 0, array(), array( "department-$this->it" ) );
		$other = $this->page( $this->sales, 0, array(), array( $team ) );
		$page  = $this->page( $this->sales, $first, array(), array( $all ) );
		$below = $this->page( $this->sales, $page, array(), array( 'organization' ) );
		$take  = array( 'intrapress_audience' => array( 'given' => 'offered' ) );
		$old   = $this->untouched( $page );
		// Below one of its own it cannot stand.
		$this->assertStringContainsString( 'No audience was taken over', $this->send( $page, $old, $take + array( 'parent_id' => $below ) ) );
		$this->assertSame( array( array( $all ), $first ), array_slice( $this->stored( $page ), 1, 2 ) );
		// Somebody else moves it, in a request of their own. The old form does not move it back.
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $other ), array( 'ID' => $page ) );
		clean_post_cache( $page );
		$this->assertSame( '', $this->send( $page, $old, $take ) );
		$this->assertSame( array( array( $team ), $other ), array_slice( $this->stored( $page ), 1, 2 ) );
		// One in the Trash gives nothing.
		$this->with( $page, array( $all ) );
		$this->assertNotSame( '', $this->offer( $page ) );
		wp_trash_post( $other );
		$this->assertSame( '', $this->offer( $page ) );
		$this->assertStringContainsString( 'No audience was taken over', $this->send( $page, $this->untouched( $page ), $take ) );
		$this->assertSame( array( $all ), $this->stored( $page )[1] );
	}

	/**
	 * What is stored above a page can be hidden from whoever saves it. They see the page further up, and nobody has moved anything.
	 */
	public function test_a_hidden_page_above_counts_as_the_one_somebody_sees(): void {
		$legal = Departments::add( 'Legal' );
		$user  = Grants::person( 'head_of_department', Scope::department( $this->sales ) );
		Grants::add( $user, 'head_of_department', Scope::department( $legal ) );
		Assignments::add( $user, array( 'department' => $this->sales ) );
		$team   = "department-$this->sales";
		$top    = $this->page( $this->sales, 0, array( 'post_title' => 'Top' ), array( $team ) );
		$hidden = $this->page( $this->sales, $top, array(), array( "department-$this->it" ) );
		wp_set_current_user( $user );
		// A draft without an area. Its form offers no page above, since the area is not chosen yet.
		$new    = Info_Pages::add( '', array(), array( 'post_status' => 'draft', 'post_author' => $user, 'post_parent' => $hidden ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$fields = $this->untouched( $new );
		$this->assertArrayNotHasKey( 'parent_id', $fields );
		$this->assertSame( '', $this->send( $new, $fields, array( 'intrapress_audience' => array( 'sender' => $team ) ) ) );
		$this->assertSame( array( array( $team ), array( $team ), $hidden, 1 ), array_slice( $this->stored( $new ), 0, 4 ) );

		// With another area the page cannot stay below the hidden one. It can below the one further up, which has no area, and the form says nothing else.
		wp_set_object_terms( $top, array(), Senders::TAXONOMY );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => 'draft', 'post_author' => $user ), array( 'ID' => $top ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One post.
		clean_post_cache( $top );
		$page = $this->page( $this->sales, $hidden, array(), array( "departments-$this->sales" ) );
		$this->assertNotSame( '', $this->offer( $page ) );
		$this->assertStringNotContainsString( 'With another area it goes to the top there.', $this->box( $page ) );
		$this->assertSame( '', $this->send( $page, $this->untouched( $page ), array( 'intrapress_audience' => array( 'sender' => "department-$legal", 'given' => 'offered' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two fields.
		$this->assertSame( array( array( "department-$legal" ), array( $team ), $top ), array_slice( $this->stored( $page ), 0, 3 ) );
	}

	/**
	 * A draft that has no area yet can stand above a page all the same.
	 */
	public function test_the_page_above_is_shown_also_without_an_area(): void {
		$user  = $this->log_in( 'head_of_department' );
		$above = Info_Pages::add( '', array(), array( 'post_status' => 'draft', 'post_author' => $user, 'post_title' => 'Without an area' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$page  = $this->page( $this->sales, $above );
		$this->page( $this->sales, 0, array( 'post_title' => 'Other' ) );
		$this->assertSame( array( array( 'Other', 'Without an area (Draft)' ), 'Without an area (Draft)' ), $this->offered( $page ) );
		$this->assertSame( '', $this->send( $page, $this->untouched( $page ) ) );
		$this->assertSame( $above, $this->stored( $page )[2] );
		$this->assertStringNotContainsString( 'With another area it goes to the top there.', $this->box( $page ), 'It can stay there.' );
		// It is no choice for other pages.
		$other = $this->page( $this->sales );
		$this->assertNotContains( 'Without an area (Draft)', $this->offered( $other )[0] );
	}

	public function test_a_scheduled_page_can_be_saved_after_the_account_is_gone(): void {
		$this->log_in();
		$plan = static fn ( int $year ): array => array( 'post_status' => 'future', 'post_date' => "$year-01-01 10:00:00", 'post_date_gmt' => "$year-01-01 10:00:00" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One date.
		$page = $this->page( $this->sales, 0, $plan( 2040 ) );
		( new Details( Grants::person(), '2041-01-01' ) )->store( $page );
		$person = Details::of( $page )->responsible;
		is_multisite() ? remove_user_from_blog( $person ) : wp_delete_user( $person );
		$this->assertNull( Details::of( $page )->person() );

		$this->assertSame( '', $this->send( $page, $this->untouched( $page ), array( 'post_title' => 'Another title' ) ) );
		$this->assertSame( array( 'future', 'Another title', '2040-01-01 10:00:00' ), array( get_post_status( $page ), get_post( $page )->post_title, get_post( $page )->post_date_gmt ) );

		// Another time is a new decision.
		$date = array( 'aa' => '2042', 'mm' => '01', 'jj' => '01', 'hh' => '10', 'mn' => '00', 'ss' => '00', 'edit_date' => '1' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One date.
		$text = $this->send( $page, $this->untouched( $page ), $date );
		$this->assertStringContainsString( 'Choose who is responsible for the page before you publish.', $text );
		$this->assertStringContainsString( 'It is a draft now.', $text );
		$this->assertSame( 'draft', get_post_status( $page ) );
	}

	/**
	 * WordPress publishes what is due in less than a minute, or was due already.
	 */
	public function test_a_scheduled_page_that_is_due_goes_out_after_the_account_is_gone(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->log_in();
		foreach ( array( 30, -300 ) as $seconds ) {
			foreach ( array( false, true ) as $is_wrong ) {
				$date = gmdate( 'Y-m-d H:i:s', time() + 600 );
				$page = $this->page( $this->sales, 0, array( 'post_status' => 'future', 'post_date' => get_date_from_gmt( $date ), 'post_date_gmt' => $date ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
				( new Details( Grants::person(), '2041-01-01' ) )->store( $page );
				$person = Details::of( $page )->responsible;
				is_multisite() ? remove_user_from_blog( $person ) : wp_delete_user( $person );
				$date = gmdate( 'Y-m-d H:i:s', time() + $seconds );
				$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_date' => get_date_from_gmt( $date ), 'post_date_gmt' => $date ), array( 'ID' => $page ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
				clean_post_cache( $page );
				$wrong = $is_wrong ? array( 'intrapress_info_page' => array( 'person' => 'nobody' ) ) : array();
				$text  = $this->send( $page, $this->untouched( $page ), array( 'post_title' => 'Another title' ) + $wrong );
				$this->assertStringNotContainsString( 'draft', $text, "$seconds" );
				$this->assertSame( array( 'publish', 'Another title', $date ), array( get_post_status( $page ), get_post( $page )->post_title, get_post( $page )->post_date_gmt ), "$seconds" );
			}
		}
	}

	/**
	 * WordPress shows a page by one of its two dates and publishes it by the other. Only one that is due by both goes out.
	 */
	public function test_a_scheduled_page_without_a_person_does_not_go_out_early_by_one_date(): void {
		$this->log_in();
		foreach ( array( array( 'post_date_gmt' => '2020-01-01 00:00:00' ), array( 'post_date_gmt' => '2020-01-01 00:00:00', 'post_status' => 'publish' ) ) as $sent ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form each.
			$page = $this->page( $this->sales, 0, array( 'post_status' => 'future', 'post_date' => '2040-05-05 12:00:00', 'post_date_gmt' => '2040-05-05 12:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			( new Details( Grants::person(), '2041-01-01' ) )->store( $page );
			$person = Details::of( $page )->responsible;
			is_multisite() ? remove_user_from_blog( $person ) : wp_delete_user( $person );
			$text = $this->send( $page, $this->untouched( $page ), $sent );
			$this->assertNotSame( 'publish', get_post_status( $page ) );
			$this->assertStringContainsString( 'responsible', $text );
		}
	}

	public function test_a_draft_whose_area_is_refused_says_that_it_was_not_published(): void {
		$this->log_in( 'head_of_department' );
		$page   = $this->page( $this->sales, 0, array( 'post_status' => 'draft' ) );
		$fields = $this->untouched( $page );
		$rule   = array( 'post_status' => 'publish', 'intrapress_audience' => array( 'sender' => 'organization' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two fields.
		$text   = $this->send( $page, $fields, $rule );
		$this->assertSame( 'draft', get_post_status( $page ) );
		$this->assertStringStartsWith( 'Area and audience were not changed.', $text );
		$this->assertStringEndsWith( 'It was not published.', $text );
		// Whoever saves the draft has not asked for it.
		$this->assertStringNotContainsString( 'It was not published.', $this->send( $page, $fields, array( 'post_status' => 'draft' ) + $rule ) );
	}

	/**
	 * What is taken back is the page as it was, with a moment that is the same in both time zones.
	 */
	public function test_a_page_that_is_held_is_scheduled_as_before(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$this->log_in();
		$page = $this->page( $this->sales, 0, array( 'post_status' => 'future', 'post_date' => '2040-05-05 12:00:00', 'post_date_gmt' => '2040-05-05 10:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		( new Details( Grants::person(), '2041-01-01' ) )->store( $page );
		$person = Details::of( $page )->responsible;
		is_multisite() ? remove_user_from_blog( $person ) : wp_delete_user( $person );
		$now  = array( 'aa' => '2020', 'mm' => '01', 'jj' => '01', 'hh' => '10', 'mn' => '00', 'ss' => '00', 'edit_date' => '1' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One date.
		$text = $this->send( $page, $this->untouched( $page ), $now + array( 'post_status' => 'publish', 'intrapress_info_page' => array( 'person' => 'nobody' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two fields.
		$this->assertStringEndsWith( 'It was not published.', $text );
		$this->assertSame( array( 'future', '2040-05-05 12:00:00', '2040-05-05 10:00:00' ), array( get_post_status( $page ), get_post( $page )->post_date, get_post( $page )->post_date_gmt ) );
		$this->assertSame( strtotime( '2040-05-05 10:00:00 UTC' ), wp_next_scheduled( 'publish_future_post', array( $page ) ) );
	}

	public function test_that_it_was_not_published_is_said_once(): void {
		$this->log_in();
		$page = $this->page( $this->sales, 0, array( 'post_status' => 'private' ) );
		$text = $this->send( $page, $this->untouched( $page ), array( 'post_title' => '', 'post_status' => 'publish', 'visibility' => 'public', 'intrapress_info_page' => array( 'person' => 'nobody' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Three fields.
		$this->assertSame( 1, substr_count( $text, 'It was not published.' ), $text );
		$this->assertStringContainsString( 'Add a title before you publish.', $text );
	}

	/**
	 * Those a page is meant for do not see a private or a scheduled one yet.
	 */
	public function test_no_page_goes_live_with_a_field_that_was_refused(): void {
		$own    = $this->log_in();
		$wrong  = array( 'intrapress_info_page' => array( 'person' => 'nobody' ) );
		$now    = array( 'aa' => '2020', 'mm' => '01', 'jj' => '01', 'hh' => '10', 'mn' => '00', 'ss' => '00', 'edit_date' => '1' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One date.
		$later  = array( 'aa' => '2042' ) + $now;
		$refuse = 'The responsible person was not changed. You can choose yourself, or somebody whose assignments you see.';
		foreach ( array(
			'private to published'   => array( 'private', 'publish', array(), 'private', '2019', " $refuse It was not published." ),
			'private to scheduled'   => array( 'private', 'publish', $later, 'private', '2019', " $refuse It was not published." ),
			'scheduled to published' => array( 'future', 'publish', $now, 'future', '2040', " $refuse It was not published." ),
			'another time'           => array( 'future', 'publish', $later, 'future', '2042', " $refuse" ),
			'scheduled to private'   => array( 'future', 'private', array(), 'private', '2040', " $refuse" ),
			'published to private'   => array( 'publish', 'private', array(), 'private', '2019', " $refuse" ),
		) as $case => list( $was, $wanted, $date, $status, $year, $said ) ) {
			$old  = 'future' === $was ? '2040' : '2019';
			$page = $this->page( $this->sales, 0, array( 'post_status' => $was, 'post_date' => "$old-05-05 10:00:00", 'post_date_gmt' => "$old-05-05 10:00:00" ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			( new Details( $own, '2050-01-01' ) )->store( $page );
			$this->published = array();
			$visibility      = array( 'visibility' => 'private' === $wanted ? 'private' : 'public', 'publish' => 'Publish' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two fields.
			$this->assertSame( trim( $said ), $this->send( $page, $this->untouched( $page ), array( 'post_status' => $wanted, 'post_title' => $case ) + $visibility + $date + $wrong ), $case ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two fields.
			$this->assertSame( array( $status, $case, $year ), array( get_post_status( $page ), get_post( $page )->post_title, substr( get_post( $page )->post_date_gmt, 0, 4 ) ), $case );
			$this->assertSame( array(), $this->published, $case );
			$this->assertSame( array( $own, '2050-01-01' ), array_slice( $this->stored( $page ), 4 ), $case );
		}
	}

	public function test_a_page_that_becomes_a_draft_can_lose_its_review_date(): void {
		$own  = $this->log_in();
		$page = $this->page( $this->sales );
		( new Details( $own, '2050-01-01' ) )->store( $page );
		$this->assertSame( '', $this->send( $page, $this->untouched( $page ), array( 'post_status' => 'draft', 'intrapress_info_page' => array( 'review' => '' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two fields.
		$this->assertSame( array( 'draft', '' ), array( get_post_status( $page ), $this->stored( $page )[5] ) );
	}

	/**
	 * The first of the rules is allowed, and the last one is not.
	 */
	public function test_the_reason_is_also_told_with_many_rules(): void {
		$this->log_in( 'head_of_department' );
		$page            = $this->page( $this->sales );
		$rules           = array_map( fn ( int $number ): string => "department-$this->sales-position-" . Departments::add_position( "Position $number" ), range( 1, 5 ) );
		$_GET            = array( 'intrapress_audience_refused' => implode( ',', array( '0', ...$rules, "department-$this->it" ) ) );
		$GLOBALS['post'] = get_post( $page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		set_current_screen( Post_Type::NAME );
		ob_start();
		Content_Form::show_refused();
		$this->assertStringContainsString( 'You are not allowed to write to everybody this rule reaches.', (string) ob_get_clean() );
	}

	public function test_more_readers_are_told_after_saving(): void {
		$this->log_in( 'head_of_department' );
		Departments::add( 'Field Sales', $this->sales );
		$team  = array( "department-$this->sales" );
		$above = $this->page( $this->sales, 0, array(), $team );
		$page  = $this->page( $this->sales, $above, array( 'post_title' => 'Shoes &amp; <i>more</i>' ), array( "departments-$this->sales" ) );
		$this->page( $this->sales, $above, array( 'post_title' => 'Of others' ), array( "departments-$this->it" ) );
		$say = function ( int $post_id, array $changes = array() ): string {
			$this->send( $post_id, $this->untouched( $post_id ), $changes );
			get_current_screen()->is_block_editor( false );
			ob_start();
			Info_Page_Form::show_more_readers();
			return (string) ob_get_clean();
		};
		$this->assertStringContainsString( '<p>This page reaches people who do not see the one above it: Sales with sub-departments.</p>', $say( $page ) );
		$html = $say( $above );
		$this->assertStringContainsString( '<p>1 page directly below this one reaches people who do not see this one.</p>', $html );
		$this->assertStringContainsString( sprintf( '<li><a href="%s">Shoes & more</a></li>', get_edit_post_link( $page, 'raw' ) ), html_entity_decode( $html ) );
		$this->assertStringContainsString( 'Shoes &amp; more', $html );
		$this->assertStringNotContainsString( 'Of others', $html );

		// Not in the block editor, not before anything is saved, and not for whoever may not edit it.
		get_current_screen()->is_block_editor( true );
		$show = static function (): string {
			ob_start();
			Info_Page_Form::show_more_readers();
			return (string) ob_get_clean();
		};
		$this->assertSame( '', $show() );
		get_current_screen()->is_block_editor( false );
		$this->assertSame( $html, $show() );
		$message = $_GET; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The address of this page.
		$_GET    = array();
		$this->assertSame( '', $show() );
		$_GET = $message;
		wp_set_current_user( Grants::person() );
		$this->assertSame( '', $show() );

		$this->log_in( 'head_of_department' );
		$this->assertSame( '', $say( $page, array( 'intrapress_audience' => array( 'given' => 'offered' ) ) ) );
		$this->assertSame( '', $say( $above ) );
	}

	public function test_the_page_above_is_chosen_from_what_somebody_sees_of_the_area(): void {
		$this->log_in();
		$first  = $this->page( $this->sales, 0, array( 'post_title' => 'Work <i>clothes</i> & more', 'menu_order' => 1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$hidden = $this->page( $this->sales, $first, array( 'post_title' => 'Hidden' ), array( "department-$this->it" ) );
		$below  = $this->page( $this->sales, $hidden, array( 'post_title' => 'Shoes' ) );
		$draft  = $this->page( $this->sales, 0, array( 'post_title' => 'Canteen', 'menu_order' => 2, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->page( $this->sales, $draft, array( 'post_title' => '' ) );
		$this->page( $this->sales, 0, array( 'post_title' => 'Gone', 'post_status' => 'trash' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->page( $this->it, 0, array( 'post_title' => 'Of another area' ) );
		$all = array( 'Work clothes &amp; more', '-Hidden', '--Shoes', 'Canteen (Draft)', '-(no title)' );
		$this->assertSame( array( array_slice( $all, 0, 3 ), 'None, it stands at the top level' ), $this->offered( $draft ) );
		$this->assertSame( array( array( $all[0], $all[3], $all[4] ), 'Work clothes &amp; more' ), $this->offered( $hidden ) );
		$this->assertNull( $this->offered( $this->open() ), 'An administrator has no area until they choose one.' );

		$this->log_in( 'head_of_department' );
		$this->assertSame( array( $all[0], '-Shoes', $all[3], $all[4] ), $this->offered( $this->open() )[0] );
		$fields = $this->untouched( $below );
		$this->assertSame( array( (string) $first, (string) $first ), array( $fields['parent_id'], $fields[ Tree_Queries::SHOWN ] ) );
		$this->assertStringNotContainsString( 'Hidden', $this->box( $below ) );
		$this->send( $below, $fields );
		$this->assertSame( $hidden, $this->stored( $below )[2], 'It was not moved.' );

		// Somebody publishes the page in between for them as well. That is no move either.
		Editor::set( $hidden, \IntraPress\Audience\Audiences::rules( array( "department-$this->sales" ) ) );
		$this->send( $below, $fields );
		$this->assertSame( $hidden, $this->stored( $below )[2] );
		$this->send( $below, $fields, array( 'parent_id' => $draft ) );
		$this->assertSame( $draft, $this->stored( $below )[2] );
	}

	public function test_the_form_says_what_becomes_of_the_pages_below(): void {
		$this->log_in( 'head_of_department' );
		$page = $this->page( $this->sales );
		$this->assertStringNotContainsString( 'move up', $this->box( $page ) );
		$hidden = $this->page( $this->sales, $page, array( 'post_title' => 'Hidden' ), array( "department-$this->it" ) );
		$this->page( $this->sales, $hidden, array( 'post_title' => 'Shoes & more', 'menu_order' => 3 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertStringContainsString( 'move up one level: Shoes &amp; more.', $this->box( $page ) );
		foreach ( range( 1, 6 ) as $number ) {
			$this->page( $this->sales, $page, array( 'post_title' => "Page $number" ) );
		}
		$this->assertStringContainsString( 'move up one level: Page 1, Page 2, Page 3, Page 4, Page 5, 2 more.', $this->box( $page ) );
	}

	/**
	 * An import brings pages without an area. Whoever gives them one has to know that this can move them.
	 */
	public function test_a_page_without_an_area_says_below_which_page_it_stands(): void {
		$hidden_area = Departments::add( 'Hidden area' );
		$user        = Grants::person( 'head_of_department', Scope::department( $this->sales ) );
		Grants::add( $user, 'head_of_department', Scope::department( Departments::add( 'Legal' ) ) );
		Assignments::add( $user, array( 'department' => $this->sales ) );
		$top      = $this->page( $this->it, 0, array( 'post_title' => 'Tools & more' ), array( 'organization' ) );
		$hidden   = $this->page( $hidden_area, 0, array( 'post_title' => 'Hidden' ), array( "department-$hidden_area" ) );
		$draft    = array( 'post_status' => 'draft', 'post_author' => $user ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$add      = static fn ( int $above, string $title = 'New' ): int => Info_Pages::add( '', array(), $draft + array( 'post_parent' => $above, 'post_title' => $title ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$settings = function ( int $page ): string {
			$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh list.
			$GLOBALS['post']       = get_post( $page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
			set_current_screen( Post_Type::NAME );
			Info_Page_Form::enqueue();

			return json_decode( substr( implode( '', array_filter( (array) wp_scripts()->registered[ Info_Page_Form::SCRIPT ]->extra['before'] ) ), strlen( 'window.intrapressInfoPage = ' ), -1 ), true )['standing'];
		};
		wp_set_current_user( $user );
		$says = 'It stands below “Tools & more” (area: IT). With another area it goes to the top there.';
		$page = $add( $top );
		$this->assertStringContainsString( esc_html( $says ) . ' Choose an area and save.', $this->box( $page ) );
		$this->assertSame( $says, $settings( $page ) );
		// What it says is what happens.
		$this->assertSame( '', $this->send( $page, $this->untouched( $page ), array( 'intrapress_audience' => array( 'sender' => "department-$this->sales" ) ) ) );
		$this->assertSame( 0, $this->stored( $page )[2] );
		$this->assertStringNotContainsString( 'It stands below', $this->box( $page ) );
		$this->assertSame( array( '', '' ), array( $settings( $page ), $settings( $this->page( $this->sales, $page ) ) ), 'Both have an area.' );

		// Below a page without an area it stays, whatever area it gets.
		$above = $add( 0, 'Above' );
		$page  = $add( $above );
		$this->assertStringContainsString( 'It stands below “Above”. Choose an area and save.', $this->box( $page ) );
		$this->assertSame( 'It stands below “Above”.', $settings( $page ) );

		// Never a word about a hidden one: with nothing above it, and with something further up.
		$page  = $add( $hidden );
		$other = $add( $add( 0 ) );
		$this->assertSame( array( '', '' ), array( $settings( $page ), $settings( $add( 0 ) ) ) );
		$this->assertStringNotContainsString( 'It stands below', $this->box( $page ) );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $hidden ), array( 'ID' => $other ) );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $top ), array( 'ID' => $hidden ) );
		clean_post_cache( $other );
		clean_post_cache( $hidden );
		$this->assertSame( $says, $settings( $other ) );
		// One in the Trash is none.
		wp_trash_post( $above );
		$this->assertSame( '', $settings( $add( $above ) ) );
	}

	/**
	 * A hidden page can stand between a page and the one somebody sees above it. What they are told and see is what happens, or the page would go to the top for no reason they know.
	 *
	 * @testWith ["form"]
	 *           ["rest"]
	 *
	 * @param string $way Way.
	 */
	public function test_with_a_hidden_page_in_between_a_first_area_does_what_the_form_says( string $way ): void {
		$user    = $this->log_in( 'head_of_department' );
		$board   = Departments::add( 'Board' );
		$prices  = $this->page( $this->sales, 0, array( 'post_title' => 'Prices' ) );
		$tools   = $this->page( $this->it, 0, array( 'post_title' => 'Tools' ), array( 'organization' ) );
		$loose   = Info_Pages::add( '', array(), array( 'post_status' => 'draft', 'post_author' => $user ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$hidden  = fn ( int $area, int $above ): int => 0 === $area
			? Info_Pages::add( '', array(), array( 'post_status' => 'draft', 'post_author' => self::factory()->user->create(), 'post_parent' => $above ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			: $this->page( $area, $above, array(), array( "department-$area" ) );
		$gone    = $this->page( $this->it, 0, array( 'post_title' => 'Gone', 'post_status' => 'trash', 'post_author' => $user ), array( 'organization' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$between = array(
			'of another area, below one without'    => array( $hidden( $board, $loose ), $loose, $loose ),
			'without an area, below one that fits'  => array( $hidden( 0, $prices ), $prices, null ),
			'without an area, below one of another' => array( $hidden( 0, $tools ), $tools, 0 ),
			'without an area, below one in Trash'   => array( $hidden( 0, $gone ), 0, null ),
			'of another area, below none'           => array( $hidden( $board, 0 ), 0, 0 ),
			'without an area, below none'           => array( $hidden( 0, 0 ), 0, null ),
		);
		$this->assertTrue( current_user_can( 'read_post', $gone ) );
		foreach ( $between as $name => list( $above, $shown, $expected ) ) {
			$page = Info_Pages::add( '', array(), array( 'post_status' => 'draft', 'post_author' => $user, 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->assertSame( $shown, Places::above( get_post( $page ) ), $name );
			if ( 'form' === $way ) {
				$this->assertSame( '', $this->send( $page, $this->untouched( $page ), array( 'intrapress_audience' => array( 'sender' => "department-$this->sales" ) ) ), $name );
			} else {
				$request = new WP_REST_Request( 'POST', "/intrapress/v1/info-pages/$page" );
				$request->set_param( 'sender', "department-$this->sales" );
				$this->assertSame( 200, rest_do_request( $request )->get_status(), $name );
			}
			$this->assertSame( "department-$this->sales", Senders::key( Senders::of( $page ) ), $name );
			$this->assertSame( $expected ?? $above, $this->stored( $page )[2], $name );
			$this->assertSame( $shown === $tools ? 0 : $shown, Places::above( get_post( $page ) ), "$name: as the form said." );
		}

		// Whoever only saves a page does not move it, also if that puts right what a request has left behind below it.
		$above = $hidden( 0, $tools );
		$page  = $this->page( $this->sales, $above );
		$below = $this->page( $board );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $page ), array( 'ID' => $below ) );
		clean_post_cache( $below );
		$this->assertSame( $tools, Places::above( get_post( $page ) ) );
		if ( 'form' === $way ) {
			$this->assertSame( '', $this->send( $page, $this->untouched( $page ), array( 'post_title' => 'Another title' ) ) );
		} else {
			$request = new WP_REST_Request( 'POST', "/intrapress/v1/info-pages/$page" );
			$request->set_param( 'title', 'Another title' );
			$this->assertSame( 200, rest_do_request( $request )->get_status() );
		}
		$this->assertSame( 'Another title', get_post( $page )->post_title );
		$this->assertSame( array( $above, $above ), array( $this->stored( $page )[2], $this->stored( $below )[2] ) );
	}

	/**
	 * Whoever has one area gets the choice at once. It does not have a page of another area.
	 */
	public function test_the_form_for_the_only_area_says_that_the_page_will_move(): void {
		$user = $this->log_in( 'head_of_department' );
		$add  = static fn ( int $above ): int => Info_Pages::add( '', array(), array( 'post_status' => 'draft', 'post_author' => $user, 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$goes = 'With another area it goes to the top there.';
		$page = $add( $this->page( $this->it, 0, array( 'post_title' => 'Tools' ), array( 'organization' ) ) );
		$html = $this->box( $page );
		$this->assertSame( 'None, it stands at the top level', $this->offered( $page )[1] );
		$this->assertStringContainsString( "It stands below “Tools” (area: IT). $goes", $html );
		$this->assertSame( 1, substr_count( $html, $goes ) );
		// With its own area it is in the choice.
		$page = $add( $this->page( $this->sales, 0, array( 'post_title' => 'Prices' ) ) );
		$this->assertSame( 'Prices', $this->offered( $page )[1] );
		$this->assertStringNotContainsString( 'It stands below', $this->box( $page ) );
		$this->assertStringContainsString( $goes, $this->box( $page ) );
	}

	public function test_a_page_that_was_not_taken_as_the_one_above_is_told(): void {
		$this->log_in();
		$above = $this->page( $this->sales );
		$page  = $this->page( $this->sales );
		$old   = $this->untouched( $page );
		Editor::send_as( $above, Senders::from_key( "department-$this->it" ) );
		$this->assertStringStartsWith( 'The page does not stand below the one you chose', $this->send( $page, $old, array( 'parent_id' => $above ) ) );
		$this->assertSame( 0, $this->stored( $page )[2] );
		$this->assertSame( '', $this->send( $page, $old ) );
		// The same for a page that gets its area here.
		$id = $this->open();
		$this->assertStringStartsWith( 'The page does not stand below the one you chose', $this->send( $id, $this->untouched( $id ), array( 'intrapress_audience' => array( 'sender' => "department-$this->sales" ), 'parent_id' => $above ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		$this->assertSame( array( array( "department-$this->sales" ), array( "departments-$this->sales" ), 0 ), array_slice( $this->stored( $id ), 0, 3 ) );
	}

	public function test_an_old_form_takes_neither_person_nor_date_back(): void {
		$user_id = $this->log_in();
		$other   = Grants::person();
		$page    = $this->page( $this->sales );
		( new Details( $user_id, '2030-01-01' ) )->store( $page );
		$old = $this->untouched( $page );
		( new Details( $other, '2031-01-01' ) )->store( $page );
		$this->assertSame( '', $this->send( $page, $old ) );
		$this->assertSame( array( $other, '2031-01-01' ), array_slice( $this->stored( $page ), 4 ) );
		$this->assertSame( '', $this->send( $page, $old, array( 'intrapress_info_page' => array( 'review' => '2032-01-01' ) ) ) );
		$this->assertSame( array( $other, '2032-01-01' ), array_slice( $this->stored( $page ), 4 ) );
		wp_delete_user( $other );
		$this->assertStringStartsWith( 'The responsible person was not changed.', $this->send( $page, $this->untouched( $page ), array( 'intrapress_info_page' => array( 'person' => 'nobody' ) ) ) );
		$this->assertSame( 0, $this->stored( $page )[4] );
		// If nobody is responsible any more, whoever is shown counts.
		$this->assertSame( '', $this->send( $page, $old ) );
		$this->assertSame( $user_id, $this->stored( $page )[4] );
	}

	/**
	 * For a preview WordPress stores the form of one's own draft, and the form stays open. What it shows would be older than what is stored then.
	 */
	public function test_person_and_day_chosen_for_a_preview_wait_until_somebody_saves(): void {
		$user_id = $this->log_in();
		$other   = Grants::person();
		$page    = $this->page( $this->sales, 0, array( 'post_status' => 'draft', 'post_author' => $user_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		( new Details( $other, '2030-01-01' ) )->store( $page );
		$old = $this->untouched( $page );
		$new = array(
			'intrapress_info_page' => array(
				'responsible' => (string) $user_id,
				'review'      => '2031-01-01',
			),
		);
		$this->assertSame( '', $this->send( $page, $old, $new + array( 'wp-preview' => 'dopreview', 'post_title' => 'For a preview' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		$this->assertSame( array( 'For a preview', $other, '2030-01-01' ), array( get_post( $page )->post_title, ...array_slice( $this->stored( $page ), 4 ) ) );
		// Taken back in the same form, and chosen in it again.
		$this->assertSame( '', $this->send( $page, $old ) );
		$this->assertSame( array( $other, '2030-01-01' ), array_slice( $this->stored( $page ), 4 ) );
		$this->assertSame( '', $this->send( $page, $old, $new ) );
		$this->assertSame( array( $user_id, '2031-01-01' ), array_slice( $this->stored( $page ), 4 ) );
	}

	/**
	 * Whoever sees the name of the responsible person does not know their username or address.
	 */
	public function test_a_typed_name_does_not_confirm_who_is_responsible(): void {
		$this->log_in( 'head_of_department' );
		$stranger = Grants::person( '', null, array( 'user_login' => 'berta' ) );
		Assignments::add( $stranger, array( 'department' => $this->it ) );
		$page = $this->page( $this->sales );
		( new Details( $stranger, '2030-01-01' ) )->store( $page );
		$type = fn ( string $person ): string => $this->send( $page, $this->untouched( $page ), array( 'intrapress_info_page' => array( 'person' => $person ) ) );
		$this->assertStringStartsWith( 'The responsible person was not changed.', $type( 'nobody' ) );
		$this->assertSame( $type( 'nobody' ), $type( 'berta' ) );
		$this->assertSame( '', $this->send( $page, $this->untouched( $page ) ) );
		$this->assertSame( $stranger, $this->stored( $page )[4] );
	}

	public function test_only_people_whose_assignments_somebody_sees_become_responsible(): void {
		$own      = $this->log_in( 'head_of_department' );
		$known    = Grants::person( '', null, array( 'user_login' => 'anna', 'user_email' => 'anna@example.org', 'display_name' => 'Anna Beck' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One account.
		$stranger = Grants::person( '', null, array( 'user_login' => 'berta' ) );
		Assignments::add( $known, array( 'department' => $this->sales ) );
		Assignments::add( $stranger, array( 'department' => $this->it ) );
		$page     = $this->page( $this->sales, 0, array( 'post_status' => 'draft' ) );
		$choose   = fn ( string $name ): string => $this->send( $page, $this->untouched( $page ), array( 'post_status' => 'publish', 'post_title' => "By $name", 'intrapress_info_page' => array( 'person' => $name ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		( new Details( $own, '2030-01-01' ) )->store( $page );
		$refusals = array( $choose( 'berta' ), $choose( 'nobody' ), $choose( 'nobody@example.org' ) );
		$this->assertStringStartsWith( 'The responsible person was not changed.', $refusals[0] );
		$this->assertStringEndsWith( ' It was not published.', $refusals[0] );
		$this->assertCount( 1, array_unique( $refusals ), 'It does not say whether there is an account.' );
		$this->assertSame( array( 'draft', 'By nobody@example.org', $own ), array( get_post_status( $page ), get_post( $page )->post_title, $this->stored( $page )[4] ) );
		$this->send( $page, $this->untouched( $page ), array( 'intrapress_info_page' => array( 'responsible' => (string) $stranger ) ) );
		$this->assertSame( $own, $this->stored( $page )[4] );

		$this->assertSame( '', $choose( ' Anna@example.org ' ) );
		$this->assertSame( array( 'publish', $known ), array( get_post_status( $page ), $this->stored( $page )[4] ) );
		$this->assertStringContainsString( 'Anna Beck</option>', $this->box( $page ) );
		$this->send( $page, $this->untouched( $page ), array( 'intrapress_info_page' => array( 'responsible' => (string) $own ) ) );
		$this->assertSame( $own, $this->stored( $page )[4] );
	}

	public function test_the_form_says_if_the_responsible_person_is_no_reader(): void {
		$person = Grants::person( '', null, array( 'display_name' => 'Anna Beck' ) );
		Assignments::add( $person, array( 'department' => $this->sales ) );
		Assignments::add( $person, array( 'department' => $this->it, 'is_primary' => false ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One assignment.
		$legal = Departments::add( 'Legal' );
		$page  = $this->page( $this->sales, 0, array(), array( "department-$legal" ) );
		( new Details( $person, '2030-01-01' ) )->store( $page );
		$text = 'Anna Beck does not belong to the audience.';
		$this->log_in();
		$this->assertStringContainsString( $text, $this->box( $page ) );
		$this->assertStringNotContainsString( $text, $this->box( $this->with( $page, array( "department-$legal", "department-$this->it" ) ) ) );
		// A head who sees one of the assignments only is told nothing, as they could be wrong or learn of the other.
		$this->with( $page, array( "department-$legal" ) );
		$this->log_in( 'head_of_department' );
		$this->assertStringContainsString( 'Anna Beck', $this->box( $page ) );
		$this->assertStringNotContainsString( $text, $this->box( $page ) );
	}

	/**
	 * Gives a page another audience.
	 *
	 * @param int      $post_id ID of the page.
	 * @param string[] $rules   Keys of the rules.
	 * @return int The ID again.
	 */
	private function with( int $post_id, array $rules ): int {
		Editor::set( $post_id, \IntraPress\Audience\Audiences::rules( $rules ) );

		return $post_id;
	}

	public function test_a_page_that_is_out_keeps_a_review_date(): void {
		$user_id = $this->log_in();
		$page    = $this->page( $this->sales );
		( new Details( $user_id, Assignments::day( 1 ) ) )->store( $page );
		$this->assertStringNotContainsString( 'Due for review', $this->box( $page ) );
		foreach ( array( '', '2030-02-30', 'soon' ) as $value ) {
			$this->assertSame( 'The review date was not changed. A page that is published needs one.', $this->send( $page, $this->untouched( $page ), array( 'post_title' => "Title $value", 'intrapress_info_page' => array( 'review' => $value ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
			$this->assertSame( array( 'publish', trim( "Title $value" ), Assignments::day( 1 ) ), array( get_post_status( $page ), get_post( $page )->post_title, $this->stored( $page )[5] ) );
		}
		$this->assertSame( '', $this->send( $page, $this->untouched( $page ), array( 'intrapress_info_page' => array( 'review' => Assignments::day( 0 ) ) ) ) );
		$this->assertStringContainsString( 'Due for review', $this->box( $page ) );

		// WordPress stores it as a draft for a moment if the status changes. It does not go offline for a day that was refused.
		$this->assertSame( 'The review date was not changed. A page that is published needs one.', $this->send( $page, $this->untouched( $page ), array( 'visibility' => 'private', 'intrapress_info_page' => array( 'review' => '' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
		$this->assertSame( array( 'private', Assignments::day( 0 ) ), array( get_post_status( $page ), $this->stored( $page )[5] ) );

		// A draft can lose it, and does not go live without one.
		$draft = $this->page( $this->sales, 0, array( 'post_status' => 'draft' ) );
		( new Details( $user_id, '2030-01-01' ) )->store( $draft );
		$this->assertSame( '', $this->send( $draft, $this->untouched( $draft ), array( 'intrapress_info_page' => array( 'review' => '' ) ) ) );
		$this->assertStringContainsString( 'Choose a day for the next review', $this->send( $draft, $this->untouched( $draft ), array( 'post_status' => 'publish' ) ) );
		$this->assertSame( 'draft', get_post_status( $draft ) );
	}

	public function test_the_box_with_custom_fields_waits_until_somebody_asks_for_it(): void {
		$user_id = $this->log_in();
		$hidden  = static fn ( string $type ): bool => in_array( 'postcustom', get_hidden_meta_boxes( WP_Screen::get( $type ) ), true );
		foreach ( array( 'page', Post_Type::NAME, News_Type::NAME ) as $type ) {
			$this->assertTrue( $hidden( $type ), $type );
		}
		$this->assertFalse( $hidden( Location_Type::NAME ), 'Types without a form of their own stay as they are.' );
		update_user_option( $user_id, 'metaboxhidden_' . Post_Type::NAME, array( 'slugdiv' ), true );
		$this->assertFalse( $hidden( Post_Type::NAME ) );
		$this->assertNull( Content_Form::hide_boxes( null ) );
	}

	public function test_the_block_editor_gets_the_panel_for_info_pages_only(): void {
		$user_id = $this->log_in( 'head_of_department' );
		$load    = static function ( string $screen ): ?array {
			$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh list.
			set_current_screen( $screen );
			Info_Page_Form::enqueue();
			$script = wp_script_is( Info_Page_Form::SCRIPT ) ? implode( '', array_filter( (array) wp_scripts()->registered[ Info_Page_Form::SCRIPT ]->extra['before'] ) ) : null;
			return null === $script ? null : json_decode( substr( $script, strlen( 'window.intrapressInfoPage = ' ), -1 ), true );
		};
		$this->assertSame( array( null, null ), array( $load( 'post' ), $load( 'edit-' . Post_Type::NAME ) ) );

		$page = $this->page( $this->sales );
		$this->page( $this->sales, $page, array( 'post_title' => 'Shoes' ) );
		$GLOBALS['post'] = get_post( $page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		$settings        = $load( Post_Type::NAME );
		$this->assertSame( array( Post_Type::NAME, $page, $user_id, true, "department-$this->sales" ), array( $settings['type'], $settings['id'], $settings['me']['id'], $settings['canSearch'], $settings['only'] ) );
		$this->assertStringContainsString( 'Shoes', $settings['staying'] );
		$script = wp_scripts()->registered[ Info_Page_Form::SCRIPT ];
		$this->assertFileExists( str_replace( plugins_url( '', \IntraPress\PLUGIN_FILE ), \IntraPress\PLUGIN_DIR, $script->src ) );
		foreach ( $script->deps as $handle ) {
			$this->assertTrue( wp_script_is( $handle, 'registered' ), $handle );
		}
	}

	/**
	 * A screen reader reads with a field what its description says.
	 */
	public function test_hints_belong_to_their_fields(): void {
		$person = $this->log_in();
		$legal  = Departments::add( 'Legal' );
		$page   = $this->page( $this->sales, 0, array(), array( "department-$legal" ) );
		$read   = function ( string $name ) use ( $page ): string {
			$html = new \DOMDocument();
			$html->loadHTML( '<?xml encoding="UTF-8">' . $this->box( $page ), LIBXML_NOERROR );
			$field = ( new \DOMXPath( $html ) )->query( "//*[@name='intrapress_info_page[$name]']" )->item( 0 );
			$texts = array_map( static fn ( string $id ): string => (string) $html->getElementById( $id )?->textContent, explode( ' ', $field->getAttribute( 'aria-describedby' ) ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- A name of PHP.
			return implode( ' ', $texts );
		};
		( new Details( $person, Assignments::day( 1 ) ) )->store( $page );
		$this->assertStringContainsString( 'does not belong to the audience. Being responsible does not let anybody see the page. Readers see the name', $read( 'responsible' ) );
		$this->assertStringStartsWith( 'From this day on', $read( 'review' ) );
		( new Details( $person, Assignments::day( 0 ) ) )->store( $page );
		$this->assertStringStartsWith( 'Due for review From this day on', $read( 'review' ) );
		$this->with( $page, array( "department-$this->sales" ) );
		$this->assertStringStartsWith( 'Readers see the name', $read( 'responsible' ) );
	}

	/**
	 * Labels, titles of groups and hints are named by an ID. One that is not there says nothing, and nobody sees that.
	 */
	public function test_every_field_and_group_has_its_name(): void {
		$this->log_in();
		Locations::add();
		$page = $this->page( $this->sales, $this->page( $this->sales ) );
		ob_start();
		Audience_Box::show( get_post( $page ) );
		$html = new \DOMDocument();
		$html->loadHTML( '<?xml encoding="UTF-8"><body>' . ob_get_clean() . $this->box( $page ) . '</body>', LIBXML_NOERROR );
		$path  = new \DOMXPath( $html );
		$names = array();
		foreach ( $path->query( '//*[@aria-labelledby or @aria-describedby]' ) as $element ) {
			foreach ( explode( ' ', trim( $element->getAttribute( 'aria-labelledby' ) . ' ' . $element->getAttribute( 'aria-describedby' ) ) ) as $id ) {
				$this->assertSame( 1, $path->query( "//*[@id='$id']" )->length, $id );
			}
		}
		foreach ( $path->query( '//select | //fieldset | //input[not(@type="hidden")]' ) as $element ) {
			$label   = $path->query( "//label[@for='{$element->getAttribute( 'id' )}'] | ancestor::label | legend | //*[@id='{$element->getAttribute( 'aria-labelledby' )}']", $element );
			$names[] = trim( (string) $label->item( 0 )?->textContent ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- A name of PHP.
		}
		$this->assertNotContains( '', $names );
		$this->assertSame( array(), array_diff( array( 'Area', 'Location of the department', 'Chosen audience', 'Add people by their work', 'Parent', 'Order', 'Responsible person', 'Review date' ), $names ) );
	}

	/**
	 * If the theme has templates for info pages, WordPress shows a choice of the parent beside them, with the same name.
	 */
	public function test_the_form_has_one_choice_of_the_page_above(): void {
		$this->log_in();
		$page = $this->page( $this->sales, $this->page( $this->sales ) );
		add_filter( 'theme_' . Post_Type::NAME . '_templates', static fn (): array => array( 'wide.php' => 'Wide' ) );
		add_filter( 'use_block_editor_for_post_type', '__return_false' );
		$GLOBALS['wp_meta_boxes'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
		$GLOBALS['post']          = get_post( $page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		set_current_screen( Post_Type::NAME );
		register_and_do_post_meta_boxes( get_post( $page ) );
		ob_start();
		do_meta_boxes( null, 'side', get_post( $page ) );
		$html = (string) ob_get_clean();
		$this->assertStringContainsString( 'name="page_template"', $html );
		foreach ( array( 'parent_id', 'menu_order', Tree_Queries::SHOWN ) as $name ) {
			$this->assertSame( 1, substr_count( $html, "name=\"$name\"" ), $name );
		}
	}

	public function test_messages_speak_of_info_pages(): void {
		$this->log_in();
		$page            = $this->page( $this->sales );
		$GLOBALS['post'] = get_post( $page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		$messages        = apply_filters( 'post_updated_messages', array( 'post' => array() ) )[ Post_Type::NAME ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertStringStartsWith( 'Info page published. <a href="', $messages[6] );
		$this->assertStringContainsString( esc_url( get_permalink( $page ) ), $messages[6] );
		$counts = array_fill_keys( array( 'updated', 'locked', 'deleted', 'trashed', 'untrashed' ), 2 );
		$bulk   = apply_filters( 'bulk_post_updated_messages', array( 'post' => array() ), $counts )[ Post_Type::NAME ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertSame( array_keys( $counts ), array_keys( $bulk ) );
		$this->assertSame( '%s info pages moved to the Trash.', $bulk['trashed'] );
	}
}
