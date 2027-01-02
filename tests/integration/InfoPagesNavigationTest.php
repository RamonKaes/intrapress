<?php
/**
 * Tests for the navigation and the breadcrumbs of the info pages.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use DOMDocument;
use DOMElement;
use DOMXPath;
use IntraPress\Audience\Senders;
use IntraPress\Blocks\Info_Page_Blocks;
use IntraPress\Info_Pages\Area_Page;
use IntraPress\Info_Pages\Branches;
use IntraPress\Info_Pages\Breadcrumbs;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Options;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\News;
use IntraPress\Tests\Support\Query_Count;
use WP_Block_Type_Registry;
use WP_Post;
use WP_Query;
use WP_UnitTestCase;

/**
 * Holds that readers find every page that is meant for them, with the markup of WordPress, and never learn of another one.
 *
 * @covers \IntraPress\Audience\Place_Of_Block
 * @covers \IntraPress\Blocks\Info_Page_Blocks
 * @covers \IntraPress\Info_Pages\Branches
 * @covers \IntraPress\Info_Pages\Breadcrumbs
 * @covers \IntraPress\Info_Pages\Navigation
 * @covers \IntraPress\Info_Pages\Page_Areas
 */
final class InfoPagesNavigationTest extends WP_UnitTestCase {

	/**
	 * IDs of departments and locations by name.
	 *
	 * @var array<string, int>
	 */
	private array $places;

	/**
	 * ID of somebody who works in Sales at Hamburg.
	 *
	 * @var int
	 */
	private int $reader;

	public function set_up(): void {
		parent::set_up();
		$this->set_permalink_structure( '/%postname%/' );
		// The type makes its addresses only if there are any.
		Post_Type::register_type();
		flush_rewrite_rules( false );
		$this->places = array(
			'sales'   => Departments::add( 'Sales' ),
			'it'      => Departments::add( 'IT' ),
			'hamburg' => Locations::add( array(), array( 'post_title' => 'Hamburg' ) ),
			'munich'  => Locations::add( array(), array( 'post_title' => 'Munich' ) ),
		);
		$this->reader = self::factory()->user->create();
		Assignments::add( $this->reader, array( 'department' => $this->places['sales'], 'location' => $this->places['hamburg'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		wp_set_current_user( $this->reader );
	}

	public function tear_down(): void {
		parent::tear_down();
		// The options are back, and the blocks go by the module.
		$this->register_blocks();
	}

	/**
	 * Registers the blocks again, as the next request does it.
	 */
	private function register_blocks(): void {
		Post_Type::register_type();
		foreach ( array( 'info-pages', 'breadcrumbs' ) as $name ) {
			unregister_block_type( "intrapress/$name" );
		}
		Info_Page_Blocks::register_types();
	}

	/**
	 * Returns the key of an area.
	 *
	 * @param string $name Name of a department or location.
	 * @return string
	 */
	private function key( string $name ): string {
		return ( in_array( $name, array( 'hamburg', 'munich' ), true ) ? 'location-' : 'department-' ) . $this->places[ $name ];
	}

	/**
	 * Adds a page of Sales.
	 *
	 * @param string               $title Title.
	 * @param int                  $above ID of the page above.
	 * @param bool|string          $shown Whether it is meant for the reader, or the area it is meant for.
	 * @param array<string, mixed> $post  Data of the post.
	 * @param string               $area  Another area.
	 * @return int ID.
	 */
	private function page( string $title, int $above = 0, bool|string $shown = true, array $post = array(), string $area = 'sales' ): int {
		$rule = true === $shown ? 'organization' : $this->key( is_string( $shown ) ? $shown : 'it' );

		return Info_Pages::add( $this->key( $area ), array( $rule ), $post + array( 'post_title' => $title, 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
	}

	/**
	 * Shows a block on a page, as its text or a template does it.
	 *
	 * @param int                  $post_id    ID of the post, 0 to take what WordPress has at hand.
	 * @param array<string, mixed> $attributes Attributes.
	 * @param string               $name       Name of the block.
	 * @return string HTML.
	 */
	private static function show( int $post_id = 0, array $attributes = array(), string $name = 'intrapress/info-pages' ): string {
		if ( $post_id > 0 ) {
			$GLOBALS['post'] = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
		}
		$html = do_blocks( sprintf( '<!-- wp:%1$s %2$s /-->', str_replace( 'core/', '', $name ), wp_json_encode( (object) $attributes ) ) );
		if ( $post_id > 0 ) {
			unset( $GLOBALS['post'] );
		}

		return $html;
	}

	/**
	 * Reads HTML.
	 *
	 * @param string $html HTML.
	 * @return DOMXPath
	 */
	private static function read( string $html ): DOMXPath {
		// The parser does not know the element `nav`.
		libxml_use_internal_errors( true );
		$document = new DOMDocument();
		$document->loadHTML( "<?xml encoding=\"utf-8\"?><body>$html</body>" );

		return new DOMXPath( $document );
	}

	/**
	 * Returns the titles of a list with a dash for each level, `*` behind the current page and `+` behind one of which the list says that it has others below it.
	 *
	 * @param string $html HTML.
	 * @return list<string>
	 */
	private static function outline( string $html ): array {
		if ( '' === $html ) {
			return array();
		}
		$xpath = self::read( $html );
		$lines = array();
		foreach ( $xpath->query( '//li' ) as $item ) {
			$link    = $xpath->query( './a', $item )->item( 0 );
			$classes = preg_split( '/\s+/', $item->getAttribute( 'class' ) );
			$depth   = $xpath->query( 'ancestor::li', $item )->length;
			$lines[] = str_repeat( '-', $depth ) . $link->textContent . ( 'page' === $link->getAttribute( 'aria-current' ) ? '*' : '' ) . ( in_array( 'page_item_has_children', $classes, true ) ? '+' : '' ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- A property of PHP.
		}

		return $lines;
	}

	/**
	 * Returns the texts of breadcrumbs. One that is no link stands in brackets.
	 *
	 * @param string $html HTML.
	 * @return list<string>
	 */
	private static function way( string $html ): array {
		if ( '' === $html ) {
			return array();
		}

		return array_map( static fn ( DOMElement $part ): string => 'a' === $part->nodeName ? $part->textContent : "[$part->textContent]", iterator_to_array( self::read( $html )->query( '//a | //*[@aria-current]' ), false ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Properties of PHP.
	}

	/**
	 * Everything a reader can look at is the same as if the hidden pages had been deleted, to the last character.
	 */
	public function test_a_hidden_page_leaves_no_trace(): void {
		$first  = $this->page( 'First' );
		$hidden = $this->page( 'Hidden', $first, false );
		$deeper = $this->page( 'Hidden as well', $hidden, false );
		$below  = $this->page( 'Below two', $deeper );
		$last   = $this->page( 'Below below', $below );
		$top    = $this->page( 'Hidden at the top', 0, false );
		$moved  = $this->page( 'Below the top', $top );
		$end    = $this->page( 'Hidden at the end', $last, false );
		$pages  = array( $first, $below, $last, $moved );
		$look   = function () use ( $pages ): array {
			$seen = array();
			foreach ( $pages as $page ) {
				foreach ( array( array(), array( 'hasAllLevels' => true ), array( 'area' => 'own' ), array( 'area' => $this->key( 'sales' ) ) ) as $attributes ) {
					$seen[] = self::show( $page, $attributes );
				}
				$seen[] = self::show( $page, array(), 'intrapress/breadcrumbs' );
				if ( WP_Block_Type_Registry::get_instance()->is_registered( Breadcrumbs::CORE ) ) {
					$seen[] = self::show( $page, array(), Breadcrumbs::CORE );
				}
			}

			return $seen;
		};
		$before = $look();
		$this->assertSame( array( 'Below the top', 'First+', '-Below two+', '--Below below' ), self::outline( self::show( 0, array( 'area' => $this->key( 'sales' ), 'hasAllLevels' => true ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		$this->assertSame( array( 'Info Pages', 'Sales', 'First', 'Below two', '[Below below]' ), self::way( self::show( $last, array(), 'intrapress/breadcrumbs' ) ) );
		foreach ( array( $end, $top, $deeper, $hidden ) as $page ) {
			wp_delete_post( $page, true );
		}
		$this->assertSame( 0, get_post( $moved )->post_parent );
		$this->assertSame( $first, get_post( $below )->post_parent );
		$this->assertSame( $before, $look() );
	}

	/**
	 * Whoever edits sees the draft elsewhere. The navigation shows them what the others get.
	 */
	public function test_a_draft_between_two_pages_is_left_out_for_everybody(): void {
		$first = $this->page( 'First' );
		// The head of Sales may edit what is meant for Sales alone.
		$draft   = $this->page( 'Draft', $first, 'sales', array( 'post_status' => 'draft' ) );
		$other   = $this->page( 'Another draft', $draft, 'sales', array( 'post_status' => 'draft' ) );
		$below   = $this->page( 'Below', $other );
		$trash   = $this->page( 'Trash', $first, 'sales', array( 'post_status' => 'trash' ) );
		$later   = $this->page( 'Below the Trash', $trash );
		$private = $this->page( 'Private', 0, 'sales', array( 'post_status' => 'private' ) );
		$all     = array( 'hasAllLevels' => true );
		$names   = array( 'First+', '-Below', '-Below the Trash' );
		$look    = static fn (): array => array( self::outline( self::show( $first, $all ) ), self::show( $below ), self::show( $later, $all ), self::way( self::show( $below, array(), 'intrapress/breadcrumbs' ) ), self::way( self::show( $later, array(), 'intrapress/breadcrumbs' ) ) );
		$this->assertSame( array( 'First*+', '-Below', '-Below the Trash' ), $look()[0] );
		$this->assertStringContainsString( 'current_page_ancestor current_page_parent', $look()[1] );
		$reader = $look();
		$head   = Grants::person( 'head_of_department', Scope::department( $this->places['sales'] ) );
		// Without an assignment nobody belongs to the whole organization, and the head would not see the published pages.
		Assignments::add( $head, array( 'department' => $this->places['sales'] ) );
		foreach ( array( $head, Grants::person( 'administrator', Scope::organization() ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			foreach ( array( $draft, $other, $trash, $private ) as $page ) {
				$this->assertTrue( current_user_can( 'read_post', $page ), 'They see each of those that are left out.' );
			}
			$this->assertSame( $reader, $look() );
			$this->assertSame( $names, self::outline( self::show( $draft, $all ) ), 'On the draft itself no page is the current one.' );
			$this->assertSame( array( 'Info Pages', 'Sales', 'First', '[Another draft]' ), self::way( self::show( $other, array(), 'intrapress/breadcrumbs' ) ) );
		}
	}

	public function test_the_branch_of_the_page_is_open(): void {
		$first  = $this->page( 'A' );
		$second = $this->page( 'A 1', $first );
		$this->page( 'A 2', $first );
		$this->page( 'A 1 a', $second );
		$third = $this->page( 'A 1 b', $second );
		$this->page( 'A 1 b i', $third );
		$this->page( 'B' );
		$this->page( 'B 1', $this->page( 'C' ) );
		$on = static fn ( int $page ): array => self::outline( self::show( $page ) );
		$this->assertSame( array( 'A*+', '-A 1+', '-A 2', 'B', 'C+' ), $on( $first ) );
		$this->assertSame( array( 'A+', '-A 1*+', '--A 1 a', '--A 1 b+', '-A 2', 'B', 'C+' ), $on( $second ) );
		$this->assertSame( array( 'A+', '-A 1+', '--A 1 a', '--A 1 b*+', '---A 1 b i', '-A 2', 'B', 'C+' ), $on( $third ) );
		$news = News::add( $this->key( 'sales' ), array( 'organization' ) );
		$this->assertSame( array( 'A+', 'B', 'C+' ), $on( $news ), 'On a news item nothing is open.' );
	}

	/**
	 * A theme that styles the pages of WordPress styles these as well, and a plugin that changes them finds the same.
	 */
	public function test_the_list_is_that_of_wordpress(): void {
		$first = $this->page( 'B &amp; C', 0, true, array( 'menu_order' => 2 ) );
		$this->page( '', $first );
		$this->page( 'A', 0, true, array( 'menu_order' => 3 ) );
		$below = $this->page( 'Z', $first, true, array( 'menu_order' => -1 ) );
		$last  = $this->page( 'Y', $below );
		$this->page( 'Same' );
		$this->page( 'Same' );
		$this->go_to( get_permalink( $below ) );
		foreach ( array( $first, $below, $last ) as $page ) {
			$this->go_to( get_permalink( $page ) );
			$expected = wp_list_pages( array( 'post_type' => Post_Type::NAME, 'title_li' => '', 'echo' => false, 'item_spacing' => 'discard' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One call.
			$shown    = self::show( 0, array( 'hasAllLevels' => true ) );
			$this->assertSame( 1, preg_match( '~^<nav [^>]*aria-label="Info pages: Sales"[^>]*><ul>(.*)</ul></nav>$~sD', $shown, $found ), $shown );
			$this->assertSame( trim( $expected ), trim( $found[1] ) );
			$this->assertStringContainsString( 'current_page_item', $shown );
		}
		$names = static function ( mixed $classes, WP_Post $page ): array {
			return array( ...$classes, "my-$page->post_parent" );
		};
		add_filter( 'page_css_class', $names, 10, 2 );
		$this->assertStringContainsString( "my-$first\"", self::show( $below ) );
	}

	public function test_a_page_with_two_areas_is_in_none_of_them(): void {
		$first = $this->page( 'First' );
		$two   = $this->page( 'Two areas', $first );
		$below = $this->page( 'Below', $two );
		wp_set_object_terms( $two, $this->key( 'it' ), Senders::TAXONOMY, true );
		$this->assertSame( array( 'First+', '-Below*' ), self::outline( self::show( $below ) ) );
		$this->assertStringContainsString( 'current_page_parent', self::show( $below ) );
		$this->assertSame( array( 'Info Pages', 'Sales', 'First', '[Below]' ), self::way( self::show( $below, array(), 'intrapress/breadcrumbs' ) ) );
		$this->assertSame( '', self::show( $two ) );
		$this->assertSame( '', self::show( $two, array( 'area' => $this->key( 'it' ) ) ) );
		$this->assertSame( array( 'Info Pages', 'First', '[Two areas]' ), self::way( self::show( $two, array(), 'intrapress/breadcrumbs' ) ), 'No area is named.' );
	}

	/**
	 * Such pages come from an import, or from a program that writes the pages above by itself. Each of them is there once, and nobody waits for a list without an end.
	 */
	public function test_pages_in_a_circle_are_found(): void {
		$first = $this->page( 'First' );
		$a     = $this->page( 'A', $first );
		$b     = $this->page( 'B', $a );
		$c     = $this->page( 'C', $b );
		$self  = $this->page( 'Self' );
		$below = $this->page( 'Below self', $self );
		$this->page( '0 below', $c );
		foreach ( array( $a => $c, $self => $self ) as $id => $above ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $above ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
		$all = self::outline( self::show( 0, array( 'area' => $this->key( 'sales' ), 'hasAllLevels' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		$this->assertSame( array( 'C+', '-0 below', '-A+', '--B', 'First', 'Self+', '-Below self' ), $all );
		$this->assertCount( 7, Branches::of( Scope::department( $this->places['sales'] ) )->ids() );
		$this->assertContains( '-Below self*', self::outline( self::show( $below ) ) );
		$this->assertSame( array( 'Info Pages', 'Sales', 'Self', '[Below self]' ), self::way( self::show( $below, array(), 'intrapress/breadcrumbs' ) ) );
	}

	/**
	 * Nobody learns from the answer that an area has pages, or that it exists.
	 */
	public function test_an_area_without_a_page_for_somebody_says_the_same_as_an_unknown_one(): void {
		$this->page( 'Hidden', 0, false, array(), 'munich' );
		$this->page( 'Draft', 0, true, array( 'post_status' => 'draft' ), 'it' );
		$this->page( 'Shown' );
		foreach ( array( $this->key( 'munich' ), $this->key( 'it' ), $this->key( 'hamburg' ), 'location-999999', 'location-0', 'committee-7', 'person-1', 'no area', '<b>' ) as $area ) {
			$this->assertSame( '', self::show( 0, array( 'area' => $area ) ), $area );
			$this->assertSame( '', do_shortcode( sprintf( '[intrapress_info_pages area="%s"]', $area ) ), $area );
		}
		wp_set_current_user( 0 );
		$this->assertSame( '', self::show( 0, array( 'area' => $this->key( 'sales' ) ) ) );
		$this->assertSame( '', self::show( 0, array( 'area' => 'own' ) ) );
	}

	/**
	 * An area without an own page is missing, and so is one of others.
	 */
	public function test_the_areas_of_the_reader(): void {
		$sub = Departments::add( 'Field Sales', $this->places['sales'] );
		$key = "department-{$this->places['sales']}-location-{$this->places['hamburg']}";
		foreach ( array( 'organization', 'human_resources', "department-$sub", "department-$sub-location-{$this->places['hamburg']}", $key, $this->key( 'sales' ), $this->key( 'it' ), $this->key( 'hamburg' ), "location-{$this->places['munich']}" ) as $area ) {
			Info_Pages::add( $area, array( 'organization' ), array( 'post_title' => "Page of $area" ) );
		}
		$names   = static fn (): array => array_values( array_filter( self::outline( self::show( 0, array( 'area' => 'own' ) ) ), static fn ( string $line ): bool => ! str_starts_with( $line, '-' ) ) );
		$this->assertSame( array( 'Hamburg+', 'Sales+', 'Sales, Hamburg+' ), $names() );
		$user_id = self::factory()->user->create();
		wp_set_current_user( $user_id );
		$this->assertSame( array(), $names() );
		Assignments::add( $user_id, array( 'department' => $sub ) );
		Assignments::add( $user_id, array( 'location' => $this->places['munich'] ) );
		$this->assertSame( array( 'Field Sales (Sales)+', 'Munich+', 'Sales+' ), $names() );
		$page = $this->page( 'Below', (int) get_posts( array( 'post_type' => Post_Type::NAME, 'title' => "Page of department-{$this->places['sales']}", 'fields' => 'ids' ) )[0] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
		$html = self::show( $page, array( 'area' => 'own' ) );
		$this->assertSame( array( "-Page of department-{$this->places['sales']}+", '--Below*' ), array_slice( self::outline( $html ), -2 ), 'The branch of the page is open.' );
		$this->assertStringContainsString( 'href="' . Area_Page::link( $this->key( 'sales' ) ) . '">Sales</a><ul class="children">', $html );
		$this->assertStringContainsString( 'aria-label="Info pages of your areas"', $html );
		$this->assertStringNotContainsString( '" aria-current="page">Sales</a>', $html );
		$this->go_to( Area_Page::link( $this->key( 'sales' ) ) );
		$this->assertStringContainsString( '" aria-current="page">Sales</a>', self::show( 0, array( 'area' => 'own' ) ), 'The list of the area is open.' );
	}

	/**
	 * The area is that of the content around the block, and never that of a content which only happens to be the first of a list.
	 */
	public function test_the_area_of_the_place(): void {
		$sales = $this->page( 'From sales' );
		$this->page( 'From hamburg', 0, true, array(), 'hamburg' );
		$hidden = $this->page( 'Hidden', 0, false, array(), 'munich' );
		$news   = News::add( $this->key( 'hamburg' ), array( 'organization' ) );
		$other  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$show   = static fn (): array => self::outline( self::show() );
		$at     = function ( string $address ) use ( $show ): array {
			$this->go_to( $address );

			return $show();
		};
		$this->assertSame( array( 'From sales*' ), $at( get_permalink( $sales ) ) );
		$this->assertSame( array( 'From hamburg' ), $at( get_permalink( $news ) ) );
		$this->assertSame( array(), $at( get_permalink( $other ) ) );
		$this->assertSame( array(), $at( home_url( '/' ) ) );
		$this->assertSame( array(), $at( home_url( '/?s=from' ) ) );
		$this->assertSame( array(), $at( home_url( '/?post_type=intrapress_news' ) ) );
		$this->assertSame( array( 'From hamburg' ), $at( Area_Page::link( $this->key( 'hamburg' ) ) ) );
		$this->assertSame( array( 'Hamburg', 'Sales' ), $at( get_post_type_archive_link( Post_Type::NAME ) ) );
		$found = array();
		while ( have_posts() ) {
			the_post();
			$found[] = $show();
		}
		$this->assertEqualSets( array( array( 'From hamburg*' ), array( 'From sales*' ) ), $found, 'In the loop each page has the list of its own area.' );
		$this->assertSame( array( 'Hamburg', 'Sales' ), $show(), 'After the loop.' );
		$this->assertStringContainsString( 'aria-label="Areas with info pages"', self::show() );
		// Another list on the page of an area, and one with a page without an area.
		$none  = Info_Pages::add( '', array( 'organization' ), array( 'post_title' => 'No area' ) );
		$found = array();
		foreach ( array( Area_Page::link( $this->key( 'hamburg' ) ), get_post_type_archive_link( Post_Type::NAME ) ) as $address ) {
			$this->go_to( $address );
			$loop = new WP_Query( array( 'post_type' => Post_Type::NAME, 'post__in' => array( $none, $sales ), 'orderby' => 'post__in' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
			while ( $loop->have_posts() ) {
				$loop->the_post();
				$found[] = $show();
			}
			wp_reset_postdata();
		}
		$this->assertSame( array( array(), array( 'From sales*' ), array(), array( 'From sales*' ) ), $found );
		$this->go_to( Area_Page::link( $this->key( 'hamburg' ) ) );
		the_post();
		$this->assertSame( array( 'Hamburg+', '-From hamburg*', 'Sales+' ), array_slice( self::outline( self::show( 0, array( 'area' => 'own' ) ) ), 0, 3 ), 'A page is the current one, and not its area.' );
		$this->assertSame( array(), $at( Area_Page::link( $this->key( 'munich' ) ) ), 'Not found.' );
		// The page of a content somebody does not see names no area.
		$this->assertSame( '', self::show( $hidden ) );
	}

	public function test_the_shortcode_shows_what_the_block_shows(): void {
		$page = $this->page( 'A' );
		$this->page( 'A 1 a', $this->page( 'A 1', $page ) );
		$this->go_to( get_permalink( $page ) );
		$this->assertSame( self::show(), do_shortcode( '[intrapress_info_pages]' ) );
		$this->assertSame( self::show( 0, array( 'hasAllLevels' => true ) ), do_shortcode( '[intrapress_info_pages levels="all"]' ) );
		$this->assertSame( self::show( 0, array( 'area' => 'own' ) ), do_shortcode( '[intrapress_info_pages area="own" levels="2"]' ) );
		$this->assertNotSame( do_shortcode( '[intrapress_info_pages]' ), do_shortcode( '[intrapress_info_pages levels="all"]' ) );
	}

	/**
	 * While the module is off, nothing is shown and no name of a shortcode either.
	 */
	public function test_the_blocks_go_with_the_module(): void {
		$page = $this->page( 'A' );
		$type = static fn ( string $name ): mixed => WP_Block_Type_Registry::get_instance()->get_registered( "intrapress/$name" )->supports['inserter'] ?? true;
		$core = WP_Block_Type_Registry::get_instance()->is_registered( Breadcrumbs::CORE );
		$this->assertSame( array( true, ! $core ), array( $type( 'info-pages' ), $type( 'breadcrumbs' ) ) );
		update_option( Options::MODULE_INFO_PAGES, '0' );
		$this->register_blocks();
		$this->assertSame( array( false, false ), array( $type( 'info-pages' ), $type( 'breadcrumbs' ) ) );
		wp_set_current_user( 1 );
		foreach ( array( '', 'own', $this->key( 'sales' ) ) as $area ) {
			$this->assertSame( '', self::show( $page, array( 'area' => $area ) ) );
		}
		$this->assertSame( '', self::show( $page, array(), 'intrapress/breadcrumbs' ) );
		$this->assertSame( 'A  B', do_shortcode( 'A [intrapress_info_pages] B' ) );
	}

	/**
	 * The plugin asks WordPress for its block before it offers the own one, so it has to come later. WordPress registers its blocks with the usual priority. The environment of the tests takes these hooks away, so they cannot be asked.
	 */
	public function test_the_blocks_come_after_those_of_wordpress(): void {
		$this->assertGreaterThan( 10, has_action( 'init', array( Info_Page_Blocks::class, 'register_types' ) ) );
	}

	public function test_the_breadcrumbs_of_the_plugin(): void {
		$first = $this->page( 'First &lt;b&gt;' );
		$below = $this->page( 'Below', $first, true, array( 'post_content' => 'One<!--nextpage-->Two' ) );
		$html  = self::show( $below, array(), 'intrapress/breadcrumbs' );
		$this->assertStringStartsWith( '<nav class="wp-block-intrapress-breadcrumbs" aria-label="Breadcrumbs"><a href="' . home_url( '/info/' ) . '">Info Pages</a>', $html );
		$this->assertStringContainsString( '<a href="' . Area_Page::link( $this->key( 'sales' ) ) . '">Sales</a><span aria-hidden="true"> › </span><a href="' . get_permalink( $first ) . '">First &lt;b&gt;</a>', $html );
		$this->assertStringEndsWith( '<span aria-current="page">Below</span></nav>', $html );
		$this->go_to( get_permalink( $below ) . '2/' );
		$this->assertSame( array( 'Info Pages', 'Sales', 'First <b>', 'Below', '[Page 2]' ), self::way( self::show( 0, array(), 'intrapress/breadcrumbs' ) ) );
		$this->go_to( Area_Page::link( $this->key( 'sales' ) ) );
		$this->assertSame( array( 'Info Pages', '[Sales]' ), self::way( self::show( 0, array(), 'intrapress/breadcrumbs' ) ) );
		$news = News::add( $this->key( 'sales' ), array( 'organization' ) );
		foreach ( array( get_permalink( $news ), home_url( '/info/' ), home_url( '/' ), Area_Page::link( $this->key( 'munich' ) ) ) as $address ) {
			$this->go_to( $address );
			$this->assertSame( '', self::show( 0, array(), 'intrapress/breadcrumbs' ), $address );
		}
		$this->assertSame( '', self::show( $this->page( 'Hidden', 0, false ), array(), 'intrapress/breadcrumbs' ) );
	}

	/**
	 * As long as nobody else has a page there, the list of the area answers with 404.
	 */
	public function test_the_first_draft_of_an_area_has_no_link_to_it(): void {
		wp_set_current_user( 1 );
		$draft = $this->page( 'Draft', 0, true, array( 'post_status' => 'draft' ) );
		$this->assertSame( array( 'Info Pages', '[Draft]' ), self::way( self::show( $draft, array(), 'intrapress/breadcrumbs' ) ) );
		$this->page( 'Out' );
		$this->assertSame( array( 'Info Pages', 'Sales', '[Draft]' ), self::way( self::show( $draft, array(), 'intrapress/breadcrumbs' ) ) );
		$without = Info_Pages::add( '', array( 'organization' ), array( 'post_title' => 'No area', 'post_status' => 'draft', 'post_parent' => $draft ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( 'Info Pages', '[No area]' ), self::way( self::show( $without, array(), 'intrapress/breadcrumbs' ) ) );
	}

	/**
	 * WordPress has the archive and the pages above by itself. The area and the rest come from the plugin, with each setting of the block.
	 */
	public function test_the_breadcrumbs_of_wordpress(): void {
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( Breadcrumbs::CORE ) ) {
			$this->assertTrue( version_compare( get_bloginfo( 'version' ), '7.0-alpha', '<' ) );
			return;
		}
		wp_set_current_user( 1 );
		$first = $this->page( 'First' );
		$draft = $this->page( 'Draft', $first, true, array( 'post_status' => 'draft' ) );
		$below = $this->page( 'Below', $draft, true, array( 'post_content' => 'One<!--nextpage-->Two' ) );
		$way   = static fn ( array $attributes = array() ): array => self::way( self::show( 0, $attributes, Breadcrumbs::CORE ) );
		$this->go_to( get_permalink( $below ) );
		$this->assertSame( array( 'Home', 'Info Pages', 'Sales', 'First', '[Below]' ), $way() );
		$this->assertSame( array( 'Info Pages', 'Sales', 'First', '[Below]' ), $way( array( 'showHomeItem' => false ) ) );
		$this->assertSame( array( 'Home', 'Info Pages', 'Sales', 'First' ), $way( array( 'showCurrentItem' => false ) ) );
		$this->assertSame( array( 'Home', 'Info Pages', 'Sales', 'First', '[Below]' ), $way( array( 'prefersTaxonomy' => true ) ) );
		$this->go_to( get_permalink( $below ) . '2/' );
		$this->assertSame( array( 'Home', 'Info Pages', 'Sales', 'First', 'Below', '[Page 2]' ), $way() );
		$this->assertSame( array( 'Home', 'Info Pages', 'Sales', 'First', 'Below' ), $way( array( 'showCurrentItem' => false ) ) );
		// The number of a page of a list is none of a page. WordPress leads to another address then, but not if it was sent by a form.
		$this->go_to( add_query_arg( 'paged', 2, get_permalink( $below ) ) );
		$this->assertSame( array( 'Home', 'Info Pages', 'Sales', 'First', '[Below]' ), $way() );
		$this->assertSame( array( 'Info Pages', 'Sales', 'First' ), $way( array( 'showHomeItem' => false, 'showCurrentItem' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( 'Info Pages', 'Sales', 'First', '[Below]' ), self::way( self::show( 0, array(), 'intrapress/breadcrumbs' ) ) );
		$this->go_to( Area_Page::link( $this->key( 'sales' ) ) );
		$this->assertSame( array( 'Home', 'Info Pages', '[Sales]' ), $way() );
		$this->assertSame( array( 'Info Pages' ), $way( array( 'showHomeItem' => false, 'showCurrentItem' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->go_to( home_url( '/info/' ) );
		$this->assertSame( array( 'Home', '[Info Pages]' ), $way() );
		// Another plugin gets what is shown, and whoever asks that hook without the block gets its own items back.
		$this->go_to( get_permalink( $below ) );
		$last = static fn ( array $items ): array => array_slice( $items, -3, 1 );
		add_filter( 'block_core_breadcrumbs_items', $last, 1 );
		$this->assertSame( array( 'Sales' ), $way() );
		remove_filter( 'block_core_breadcrumbs_items', $last, 1 );
		$mine = array( array( 'label' => 'Mine' ), array( 'label' => 'Last' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two items.
		$this->assertSame( $mine, apply_filters( 'block_core_breadcrumbs_items', $mine ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$page  = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Page' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$child = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'Child', 'post_parent' => $page ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->go_to( get_permalink( $child ) );
		$this->assertSame( array( 'Home', 'Page', '[Child]' ), $way(), 'Pages of WordPress are left alone.' );
		$this->go_to( get_permalink( News::add( $this->key( 'sales' ), array( 'organization' ) ) ) );
		$this->assertNotContains( 'Sales', $way() );
		// A list tells each block the first of its items. It is no page that is open. The one of a month has the year above it.
		self::factory()->post->create( array( 'post_date' => '2026-05-04 10:00:00' ) );
		foreach ( array( '/?m=202605', '/?s=Below', '/?s=nothing', '/' ) as $address ) {
			$this->go_to( home_url( $address ) );
			$GLOBALS['post'] = get_post( $below ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As WordPress leaves it behind.
			$shown           = $way();
			remove_filter( 'block_core_breadcrumbs_items', array( Breadcrumbs::class, 'complete' ), PHP_INT_MIN );
			$this->assertSame( $way(), $shown, $address );
			add_filter( 'block_core_breadcrumbs_items', array( Breadcrumbs::class, 'complete' ), PHP_INT_MIN );
		}
	}

	/**
	 * Names are written by people, and titles too.
	 */
	public function test_names_are_escaped(): void {
		wp_update_post( array( 'ID' => $this->places['hamburg'], 'post_title' => 'Hafen <i>1</i> & "Co"' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$page = $this->page( 'A', 0, true, array(), 'hamburg' );
		$name = esc_html( get_post( $this->places['hamburg'] )->post_title );
		$this->assertStringContainsString( '&lt;i&gt;', $name );
		$this->assertStringContainsString( "aria-label=\"Info pages: $name\"", self::show( $page ) );
		$this->assertStringContainsString( ">$name</a>", self::show( $page, array( 'area' => 'own' ) ) );
		$this->assertStringContainsString( ">$name</a>", self::show( $page, array(), 'intrapress/breadcrumbs' ) );
	}

	/**
	 * The database is not asked for each page, neither for those that are shown nor for hidden ones above them.
	 */
	public function test_the_number_of_queries_does_not_grow(): void {
		$count = function (): array {
			// Everything about the reader is read before.
			wp_set_current_user( $this->reader );

			return Query_Count::of( fn (): string => self::show( 0, array( 'area' => $this->key( 'sales' ), 'hasAllLevels' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		};
		$this->page( 'One', $this->page( 'Above', $this->page( 'Top', 0, false ), false ) );
		$this->page( 'Two', $this->page( 'One more' ) );
		$before = $count();
		for ( $i = 0; $i < 5; $i++ ) {
			$this->page( "Next $i", $this->page( "Above $i", $this->page( "Top $i", 0, false ), false ) );
			$this->page( "Below $i", $this->page( "More $i" ) );
		}
		$this->assertSame( array(), Query_Count::grown( $before, $count() ) );
	}

	/**
	 * With more levels above a page only WordPress asks more often: it reads each of them on its own, by its ID.
	 *
	 * @testWith ["intrapress/info-pages"]
	 *           ["intrapress/breadcrumbs"]
	 *           ["core/breadcrumbs"]
	 *
	 * @param string $name Name of a block.
	 */
	public function test_more_levels_need_one_read_each( string $name ): void {
		if ( ! WP_Block_Type_Registry::get_instance()->is_registered( $name ) ) {
			$this->assertSame( Breadcrumbs::CORE, $name );
			return;
		}
		$pages = array();
		for ( $i = 0; $i < 9; $i++ ) {
			$pages[] = $this->page( "Level $i", $pages[ $i - 1 ] ?? 0 );
		}
		$count = function ( int $page ) use ( $name ): array {
			$this->go_to( get_permalink( $page ) );
			wp_set_current_user( $this->reader );

			return Query_Count::of( static fn (): string => self::show( 0, array(), $name ) );
		};
		$grown = Query_Count::grown( $count( $pages[3] ), $count( $pages[8] ) );
		$this->assertCount( 1, $grown, implode( "\n", $grown ) );
		$this->assertSame( 1, preg_match( "/^([0-9]+) to ([0-9]+): SELECT \* FROM {$GLOBALS['wpdb']->posts} WHERE ID = \? LIMIT \?$/", $grown[0], $found ), $grown[0] );
		$this->assertSame( 5, (int) $found[2] - (int) $found[1] );
	}

	/**
	 * Whether somebody sees the pages above one is asked once for all levels. WordPress itself reads each of them on its own, by its ID.
	 */
	public function test_the_way_up_is_asked_for_once(): void {
		$page = 0;
		for ( $i = 0; $i < 6; $i++ ) {
			$page = $this->page( "Level $i", $page, 2 !== $i );
		}
		wp_set_current_user( $this->reader );
		$found      = array();
		$statements = Query_Count::of(
			static function () use ( $page, &$found ): void {
				$found = Branches::above( get_post( $page ), null );
			}
		);
		$this->assertCount( 4, $found );
		$this->assertSame( 1, array_sum( array_filter( $statements, static fn ( string $statement ): bool => str_contains( $statement, 'AS is_seen' ), ARRAY_FILTER_USE_KEY ) ) );
	}
}
