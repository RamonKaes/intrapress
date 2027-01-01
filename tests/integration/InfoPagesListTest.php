<?php
/**
 * Tests for the list of the info pages in the admin.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Info_Page_List;
use IntraPress\Info_Pages\Field;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Query_Count;
use WP_Query;
use WP_UnitTestCase;

/**
 * Holds that the list tells whoever edits a page what to look at, tells nobody of a hidden page, and asks the database once for all rows.
 *
 * @covers \IntraPress\Admin\Content_List
 * @covers \IntraPress\Admin\Contents_List_Table
 * @covers \IntraPress\Admin\Info_Page_List
 * @covers \IntraPress\Info_Pages\Places
 */
final class InfoPagesListTest extends WP_UnitTestCase {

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
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->sales   = Departments::add( 'Sales' );
		$this->support = Departments::add( 'Support' );
		Departments::add( 'Field Sales', $this->sales );
	}

	public function tear_down(): void {
		$_GET = array();
		unset( $_REQUEST['post_type'], $_REQUEST['s'] );
		parent::tear_down();
	}

	/**
	 * Logs in the head of Sales who works there.
	 */
	private function log_in_head(): void {
		$user_id = Grants::person( 'head_of_department', Scope::department( $this->sales ), array( 'display_name' => 'Robin Head' ) );
		Assignments::add( $user_id, array( 'department' => $this->sales ) );
		wp_set_current_user( $user_id );
	}

	/**
	 * Adds a page of Sales.
	 *
	 * @param string               $title  Title.
	 * @param int                  $above  ID of the page above.
	 * @param string[]|null        $rules  Audience, or null for the department without those below it.
	 * @param array<string, mixed> $post   Data of the post.
	 * @param string|null          $area   Key of another area.
	 * @return int ID.
	 */
	private function page( string $title, int $above = 0, ?array $rules = null, array $post = array(), ?string $area = null ): int {
		return Info_Pages::add( $area ?? "department-$this->sales", $rules ?? array( "department-$this->sales" ), $post + array( 'post_title' => $title, 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
	}

	/**
	 * Shows the list.
	 *
	 * @param array<string, string> $query Parameters of the address.
	 * @return string HTML.
	 */
	private function show( array $query = array() ): string {
		$_GET                = $query + array( 'post_type' => Post_Type::NAME );
		$GLOBALS['wp_query'] = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The same.
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
		set_current_screen( 'edit-' . Post_Type::NAME );
		$_REQUEST['post_type'] = Post_Type::NAME;
		$table                 = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => get_current_screen() ) );
		$table->prepare_items();
		ob_start();
		$table->display();

		return (string) ob_get_clean();
	}

	/**
	 * Returns something of each row by the title of the page.
	 *
	 * @param string $html    HTML of the list.
	 * @param string $pattern Regular expression with one group.
	 * @return array<string, string> Texts, several of them separated by `|`.
	 */
	private static function rows( string $html, string $pattern ): array {
		preg_match_all( '~<tr id="post-(\d+).*?</tr>~s', $html, $rows );
		$texts = array();
		foreach ( $rows[0] as $index => $row ) {
			preg_match_all( $pattern, $row, $found );
			$text = static fn ( string $part ): string => trim( html_entity_decode( wp_strip_all_tags( $part ), ENT_QUOTES ), " ,\u{2014}\n\t" );

			$texts[ get_post( (int) $rows[1][ $index ] )->post_title ] = implode( '|', array_map( $text, $found[1] ) );
		}

		return $texts;
	}

	/**
	 * Returns the cells of a column.
	 *
	 * @param string $html   HTML of the list.
	 * @param string $column Column, without the prefix.
	 * @return array<string, string>
	 */
	private static function cells( string $html, string $column ): array {
		return self::rows( $html, "~<td class='[^']*column-intrapress_{$column}[' ][^>]*>(.*?)</td>~s" );
	}

	/**
	 * Returns the areas of the filter.
	 *
	 * @param string $html HTML of the list.
	 * @return array{list<string>, string}|null Names, and the chosen one. Null without a filter.
	 */
	private static function areas( string $html ): ?array {
		if ( 1 !== preg_match( '~<select name="intrapress_area".*?</select>~s', $html, $list ) ) {
			return null;
		}
		preg_match_all( '~<option value="[^"]*"([^>]*)>([^<]*)</option>~', $list[0], $options );
		$chosen = array_filter( $options[1], static fn ( string $marks ): bool => str_contains( $marks, 'selected' ) );

		return array( $options[2], $options[2][ array_key_first( $chosen ) ] ?? '' );
	}

	public function test_the_list_says_who_is_responsible_and_what_to_look_at(): void {
		$person = Grants::person( '', null, array( 'display_name' => 'Kim Colleague & Co' ) );
		$care   = static fn ( int $responsible, string $day ): array => array( 'meta_input' => array( Field::Responsible->key() => (string) $responsible, Field::Review->key() => $day ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$above  = $this->page( 'Above', 0, null, $care( $person, Assignments::day( 0 ) ) );
		$this->page( 'Same', $above, null, $care( 999999, Assignments::day( 1 ) ) );
		$this->page( 'More', $above, array( "departments-$this->sales" ), $care( $person, Assignments::day( -1 ) ) );
		$others = $this->page( 'Of others as well', 0, array( "departments-$this->sales", "departments-$this->support" ), $care( $person, Assignments::day( -1 ) ) );
		$this->page( 'Below it', $others, array( 'organization' ) );
		$this->log_in_head();
		$html = $this->show();

		$this->assertSame(
			array(
				'Above'             => 'Due for review',
				'More'              => 'Due for review|More readers than above',
				'Same'              => '',
				'Below it'          => '',
				'Of others as well' => '',
			),
			$this->sorted( self::rows( $html, "~<span class='post-state'>(.*?)</span>~" ) )
		);
		$people = self::cells( $html, 'responsible' );
		$this->assertSame( array( 'Kim Colleague & Co', 'None', 'Kim Colleague & Co' ), array( $people['Above'], $people['Same'], $people['Of others as well'] ) );
		$days = self::cells( $html, 'review' );
		$this->assertSame( wp_date( get_option( 'date_format' ) ), $days['Above'] );
		$this->assertSame( 'Only shown to those who can edit it', $days['Of others as well'] );
		$this->assertSame( array( 'Sales', 'Sales without sub-departments' ), array( self::cells( $html, 'sender' )['Above'], self::cells( $html, 'audience' )['Above'] ) );
		$this->assertSame( array( 'title', 'intrapress_sender', 'intrapress_audience', 'intrapress_responsible', 'intrapress_review', 'date' ), array_values( array_diff( array_keys( get_column_headers( get_current_screen() ) ), array( 'cb' ) ) ) );

		wp_set_current_user( Grants::administrator() );
		$states = self::rows( $this->show(), "~<span class='post-state'>(.*?)</span>~" );
		$this->assertSame( array( 'More readers than above', 'Due for review' ), array( $states['Below it'], $states['Of others as well'] ) );
	}

	/**
	 * Returns the rows in an order that does not depend on their titles.
	 *
	 * @param array<string, string> $rows Rows.
	 * @return array<string, string>
	 */
	private function sorted( array $rows ): array {
		return array_replace( array_flip( array( 'Above', 'More', 'Same', 'Below it', 'Of others as well' ) ), $rows );
	}

	/**
	 * WordPress shows the tree of every hierarchical type, but says for its own pages only that it does.
	 */
	public function test_the_list_says_in_which_order_it_stands(): void {
		$above = $this->page( 'Second', 0, null, array( 'menu_order' => 2 ) );
		$this->page( 'Below it', $above );
		$this->page( 'First', 0, null, array( 'menu_order' => 1 ) );
		$this->log_in_head();
		$said = static function ( string $html ): array {
			preg_match( '~<caption[^>]*>(.*?)</caption>~s', $html, $caption );
			preg_match_all( "~<th scope=\"col\" id='(title|date)' class='[^']*(sorted asc|sorted desc|sortable asc|sortable desc)'~", $html, $columns );
			return array( trim( wp_strip_all_tags( $caption[1] ) ), array_combine( $columns[1], $columns[2] ) );
		};

		$html = $this->show();
		$this->assertSame( array( 'First', 'Second', 'Below it' ), array_keys( self::rows( $html, '~(<th)~' ) ) );
		$this->assertSame( array( 'Table ordered by page above, order and title. Ascending.', array( 'title' => 'sorted asc', 'date' => 'sortable asc' ) ), $said( $html ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two columns.
		$this->assertSame( array( 'Table ordered by Title. Descending.', array( 'title' => 'sorted desc', 'date' => 'sortable asc' ) ), $said( $this->show( array( 'orderby' => 'title', 'order' => 'desc' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- The same.
		// The order the list begins with stands with one column only, wherever another plugin puts them.
		$columns = Info_Page_List::sortable_columns( array( 'date' => array( 'date', true, 'Date', 'By date.', 'desc' ), 'title' => array( 'title', false, 'Title', 'By title.' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two columns.
		$this->assertSame( array( null, 'asc' ), array( $columns['date'][4] ?? null, $columns['title'][4] ?? null ) );
		foreach ( array( null, array(), array( 'title' => 'title', 'date' => 'date' ) ) as $other ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- What other plugins may leave.
			$this->assertSame( $other, Info_Page_List::sortable_columns( $other ) );
		}
	}

	public function test_the_link_to_the_trash_says_what_stays(): void {
		$above  = $this->page( 'Above <i>two</i>' );
		$hidden = $this->page( 'Hidden', $above, array( "departments-$this->support" ) );
		$links  = '~<span class=.trash.>(.*?</a>)~';
		$this->log_in_head();
		$this->assertSame( 'Trash', self::rows( $this->show(), $links )['Above <i>two</i>'] );
		$this->page( 'One', $hidden );
		$this->page( 'In the Trash', $above, null, array( 'post_status' => 'trash' ) );
		$this->assertSame( 'Trash (1 page below stays)', self::rows( $this->show(), $links )['Above <i>two</i>'] );
		$this->page( 'Two', $above, null, array( 'post_status' => 'draft' ) );
		$html = $this->show();
		$this->assertSame(
			array(
				'Above <i>two</i>' => 'Trash (2 pages below stay)',
				'One'              => 'Trash',
				'Two'              => 'Trash',
			),
			self::rows( $html, $links )
		);
		$this->assertStringContainsString( 'aria-label="Page “Above &lt;i&gt;two&lt;/i&gt;”: Trash (2 pages below stay)"', $html );
		$this->assertStringContainsString( esc_url( get_delete_post_link( $above ) ), $html );

		// Without a Trash the link deletes.
		$link = Info_Page_List::actions( array( 'delete' => 'WordPress' ), get_post( $above ) )['delete'];
		$this->assertStringContainsString( '>Delete permanently (2 pages below stay)</a>', $link );
		$this->assertStringContainsString( esc_url( get_delete_post_link( $above, '', true ) ), $link );
		$this->assertSame( array( 'view' => 'WordPress' ), Info_Page_List::actions( array( 'view' => 'WordPress' ), get_post( $above ) ) );

		// After Quick Edit a row comes alone.
		$table = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => 'edit-' . Post_Type::NAME ) );
		$other = $this->page( 'Another one' );
		$this->page( 'Below it', $other );
		ob_start();
		$table->display_rows( array( get_post( $other ) ), 0 );
		$this->assertStringContainsString( 'Trash (1 page below stays)', (string) ob_get_clean() );

		// For an administrator the hidden one stands there, and the other below it.
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( array( 'Trash (2 pages below stay)', 'Trash (1 page below stays)' ), array_values( array_intersect_key( self::rows( $this->show(), $links ), array_flip( array( 'Above <i>two</i>', 'Hidden' ) ) ) ) );
	}

	public function test_the_filter_has_the_areas_of_the_pages_somebody_sees(): void {
		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$sales   = "department-$this->sales";
		$above   = $this->page( 'Above' );
		$this->page( 'Below', $above );
		$this->log_in_head();
		$this->assertNull( self::areas( $this->show() ), 'There is nothing to choose.' );
		$this->page( 'Hidden', 0, array( "departments-$this->support" ), array(), "department-$this->support" );
		$this->assertNull( self::areas( $this->show() ), 'Nobody is told that another area has pages.' );
		$this->page( 'At Hamburg', 0, array( $sales ), array(), "location-$hamburg" );
		$this->page( 'For all', 0, array( 'organization' ), array(), 'organization' );
		$this->page( 'Of a team', 0, array( $sales ), array(), "$sales-location-$hamburg" );
		$html = $this->show();
		$this->assertSame( array( array( 'All areas', 'Organization', 'Hamburg', 'Sales', 'Sales, Hamburg' ), 'All areas' ), self::areas( $html ) );
		$this->assertCount( 5, self::rows( $html, '~(x)~' ) );

		$filtered = fn ( string $area ): array => array_keys( self::rows( $this->show( array( 'intrapress_area' => $area ) ), '~(x)~' ) );
		$this->assertSame( array( 'Above', 'Below' ), $filtered( $sales ) );
		$this->assertSame( array( 'At Hamburg' ), $filtered( "location-$hamburg" ) );
		$this->assertSame( 'Sales', self::areas( $this->show( array( 'intrapress_area' => $sales ) ) )[1] );
		// The same for hidden pages as for none.
		foreach ( array( "department-$this->support", 'department-999999' ) as $area ) {
			$html = $this->show( array( 'intrapress_area' => $area ) );
			$this->assertSame( array(), self::rows( $html, '~(x)~' ) );
			$this->assertStringNotContainsString( 'Support', $html );
			$this->assertSame( 'An area without info pages for you', self::areas( $html )[1], 'The list is filtered, so it does not say "All areas".' );
		}
		$this->assertCount( 5, $filtered( 'nothing' ) );
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( array( 'Hidden' ), $filtered( "department-$this->support" ) );
		$this->assertContains( 'Support', self::areas( $this->show() )[0] );
	}

	/**
	 * The Trash is a list of its own, and so are the areas in it.
	 */
	public function test_the_filter_of_the_trash_has_the_areas_of_the_pages_there(): void {
		$trash = array( 'post_status' => 'trash' );
		$this->page( 'Here' );
		$this->page( 'Gone', 0, array( "department-$this->sales" ), $trash );
		$this->page( 'Gone as well', 0, array( "department-$this->sales" ), $trash, 'organization' );
		$this->page( 'Of others', 0, array( "department-$this->support" ), $trash, "department-$this->support" );
		$this->log_in_head();
		$this->assertNull( self::areas( $this->show() ) );
		wp_set_current_user( Grants::administrator() );
		$this->assertNull( self::areas( $this->show() ) );
		$this->assertSame( array( 'All areas', 'Organization', 'Sales', 'Support' ), self::areas( $this->show( $trash ) )[0] );
		$this->assertSame( array( 'Gone as well' ), array_keys( self::rows( $this->show( $trash + array( 'intrapress_area' => 'organization' ) ), '~(x)~' ) ) );
	}

	/**
	 * Another plugin can have a condition of its own, and other queries of the page are not concerned.
	 */
	public function test_the_filter_leaves_other_conditions_and_other_queries_alone(): void {
		wp_set_current_user( Grants::administrator() );
		$tag = self::factory()->category->create();
		$add = static function ( WP_Query $query ) use ( $tag ): void {
			if ( $query->is_main_query() ) {
				$query->set( 'tax_query', array( array( 'taxonomy' => 'category', 'terms' => $tag ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB.SlowDBQuery -- One condition.
			}
		};
		$this->page( 'One' );
		wp_set_object_terms( $this->page( 'Two' ), $tag, 'category' );
		wp_set_object_terms( $this->page( 'Three', 0, null, array(), "department-$this->support" ), $tag, 'category' );
		add_action( 'pre_get_posts', $add, 5 );
		$this->assertSame( array( 'Two' ), array_keys( self::rows( $this->show( array( 'intrapress_area' => "department-$this->sales" ) ), '~(x)~' ) ) );
		remove_action( 'pre_get_posts', $add, 5 );
		$this->assertCount( 3, get_posts( array( 'post_type' => Post_Type::NAME ) ) );
		set_current_screen( 'front' );
	}

	public function test_the_number_of_queries_does_not_grow_with_the_rows(): void {
		$people = self::factory()->user->create_many( 8 );
		$add    = function ( int $number ) use ( $people ): void {
			$department = Departments::add( "Department $number" );
			$location   = Locations::add( array(), array( 'post_title' => "Location $number" ) );
			$area       = "department-$department-location-$location";
			$above      = $this->page( "Page $number", 0, array( "department-$department-location-$location" ), array( 'meta_input' => array( Field::Responsible->key() => (string) $people[ $number ], Field::Review->key() => '2020-01-01' ) ), $area ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			// The filter loads the names of the areas.
			$other = Departments::add( "Other $number" );
			$this->page( "Below $number", $above, array( "departments-$other" ), array(), $area );
			// Somebody has begun it, and has not chosen anything yet.
			$this->page( "Begun $number", 0, array(), array( 'post_status' => 'draft' ), '' );
		};
		wp_set_current_user( Grants::administrator() );
		$add( 0 );
		$add( 1 );
		$html = '';
		$show = function () use ( &$html ): void {
			$html = $this->show();
		};
		$show();
		$few = Query_Count::of( $show );
		// All of them fit on the first page of the list.
		array_map( $add, range( 2, 5 ) );
		$many = Query_Count::of( $show );
		$this->assertCount( 6, array_filter( self::rows( $html, "~<span class='post-state'>(.*?)</span>~" ), static fn ( string $states ): bool => 'More readers than above' === $states ) );
		$this->assertSame( array(), Query_Count::grown( $few, $many ) );
	}
}
