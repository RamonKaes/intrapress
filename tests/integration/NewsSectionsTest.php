<?php
/**
 * Tests of the sections of a page with news.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Senders;
use IntraPress\Blocks\Variations;
use IntraPress\News\Channels;
use IntraPress\News\Details;
use IntraPress\News\Lists;
use IntraPress\News\Post_Type;
use IntraPress\News\Section;
use IntraPress\News\Sections;
use IntraPress\Options;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\News;
use WP_Block;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Holds what stands in which section, for a page and for the preview in the editor.
 *
 * @covers \IntraPress\News\Section
 * @covers \IntraPress\News\Sections
 * @covers \IntraPress\REST\News_Controller
 */
final class NewsSectionsTest extends WP_UnitTestCase {

	/**
	 * IDs of items by a name, from the newest to the oldest.
	 *
	 * @var array<string, int>
	 */
	private array $items = array();

	/**
	 * ID of somebody who works in Sales in Hamburg and has no right.
	 *
	 * @var int
	 */
	private int $reader;

	/**
	 * Areas by name.
	 *
	 * @var array<string, int>
	 */
	private array $areas = array();

	public function set_up(): void {
		parent::set_up();
		Sections::forget();
		$sales        = Departments::add( 'Sales' );
		$this->areas  = array(
			'sales'   => $sales,
			'field'   => Departments::add( 'Field Sales', $sales ),
			'it'      => Departments::add( 'IT' ),
			'hamburg' => Locations::add( array(), array( 'post_title' => 'Hamburg' ) ),
		);
		$this->reader = self::factory()->user->create();
		Assignments::add( $this->reader, array( 'department' => $this->areas['field'], 'location' => $this->areas['hamburg'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One assignment.
		$soon  = Details::moment( time() + DAY_IN_SECONDS );
		$items = array(
			'all'           => array( 'organization' ),
			'sales'         => array( "departments-$sales" ),
			'hamburg'       => array( "location-{$this->areas['hamburg']}" ),
			'all and sales' => array( 'organization', "departments-$sales" ),
			'it'            => array( "department-{$this->areas['it']}" ),
			'it, own'       => array( "department-{$this->areas['it']}" ),
			'all, urgent'   => array( 'organization' ),
			'sales, urgent' => array( "departments-$sales" ),
			'it, urgent'    => array( "department-{$this->areas['it']}" ),
			'all, over'     => array( 'organization' ),
		);
		$day   = 28;
		foreach ( $items as $name => $rules ) {
			$details              = str_ends_with( $name, 'urgent' ) ? new Details( true, false, $soon ) : new Details();
			$this->items[ $name ] = News::add( 'organization', $rules, array( 'post_title' => $name, 'post_author' => 'it, own' === $name ? $this->reader : 1, 'post_date' => sprintf( '2024-02-%02d 12:00:00', $day ) ), $details ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
			--$day;
		}
		( new Details( false, false, Details::moment( time() - DAY_IN_SECONDS ) ) )->store( $this->items['all, over'] );
		wp_set_current_user( $this->reader );
		$GLOBALS['wp_rest_server'] = null;
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		Sections::forget();
		parent::tear_down();
		wp_cache_flush();
		Post_Type::register_type();
	}

	/**
	 * Returns a block with a list of news.
	 *
	 * @param array<string, mixed> $query Values of its query.
	 * @param string               $after Blocks behind the list.
	 * @return string
	 */
	private static function block( array $query, string $after = '' ): string {
		$query += array(
			'postType' => Post_Type::NAME,
			'perPage'  => 20,
			'inherit'  => false,
		);

		return '<!-- wp:query ' . wp_json_encode( array( 'queryId' => 1, 'query' => $query ) ) . ' --><div class="wp-block-query"><!-- wp:heading --><h2 class="wp-block-heading">Heading</h2><!-- /wp:heading --><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->' . $after . '</div><!-- /wp:query -->'; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
	}

	/**
	 * Returns the names of the items on a page.
	 *
	 * @param string $html Page.
	 * @return string[]
	 */
	private static function names( string $html ): array {
		preg_match_all( '~<h([23]) class="wp-block-post-title">(.*?)</h\1>~', $html, $found );

		return array_map( 'wp_strip_all_tags', $found[2] );
	}

	/**
	 * Returns the names of the items that the REST API has, as the editor asks for its preview.
	 *
	 * @param array<string, mixed> $query Parameters.
	 * @return string[]
	 */
	private static function preview( array $query ): array {
		$request = new WP_REST_Request( 'GET', '/intrapress/v1/news' );
		$request->set_query_params( $query + array( 'per_page' => 20 ) );
		$response = rest_do_request( $request );
		self::assertSame( 200, $response->get_status() );

		return array_map( static fn ( array $item ): string => $item['title']['rendered'], $response->get_data() );
	}

	public function test_each_section_has_its_items_and_no_item_is_in_both_columns(): void {
		$expected = array(
			'urgent'       => array( 'all, urgent', 'sales, urgent' ),
			'organization' => array( 'all, urgent', 'all', 'all and sales' ),
			'own_area'     => array( 'sales, urgent', 'sales', 'hamburg' ),
		);
		foreach ( $expected as $section => $names ) {
			Sections::forget();
			$this->assertSame( $names, self::names( do_blocks( self::block( array( 'section' => $section ) ) ) ), $section );
			$this->assertSame( $names, self::preview( array( 'section' => $section ) ), "Preview of $section" );
		}
	}

	/**
	 * An intranet administrator sees every item. Their own area is where they work all the same.
	 */
	public function test_a_right_puts_nothing_into_the_own_area_or_under_urgent(): void {
		wp_set_current_user( Grants::administrator() );
		$this->assertContains( 'it', self::names( do_blocks( self::block( array() ) ) ) );
		$this->assertSame( array(), self::names( do_blocks( self::block( array( 'section' => 'own_area' ) ) ) ) );
		$this->assertSame( array(), self::preview( array( 'section' => 'urgent' ) ), 'Nor into what they have to know now.' );
		$this->assertSame( '', do_blocks( self::block( array( 'section' => 'urgent' ) ) ) );
		Sections::forget();
		Assignments::add( get_current_user_id(), array( 'department' => $this->areas['it'] ) );
		$this->assertSame( array( 'it, urgent', 'it', 'it, own' ), self::names( do_blocks( self::block( array( 'section' => 'own_area' ) ) ) ) );
		$this->assertSame( array( 'all, urgent', 'it, urgent' ), self::preview( array( 'section' => 'urgent' ) ) );

		// Nor do a head of the department and whoever wrote it.
		wp_set_current_user( Grants::person( 'head_of_department', Scope::department( $this->areas['it'] ) ) );
		$this->assertContains( 'it', self::names( do_blocks( self::block( array() ) ) ) );
		$this->assertSame( array(), self::preview( array( 'section' => 'own_area' ) ) );
	}

	public function test_a_visitor_sees_nothing(): void {
		wp_set_current_user( 0 );
		foreach ( Section::cases() as $section ) {
			$this->assertSame( array(), self::names( do_blocks( self::block( array( 'section' => $section->value, 'channels' => array( 'terms' => array( 1 ) ) ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		}
	}

	public function test_what_the_urgent_block_shows_is_left_out_below_it(): void {
		$others = self::block( array( 'section' => 'organization' ) ) . self::block( array( 'section' => 'own_area' ) ) . self::block( array( 'exclude' => array( $this->items['hamburg'] ) ) );
		$this->assertSame(
			array( 'all, urgent', 'sales, urgent', 'all', 'all and sales', 'sales', 'hamburg', 'all', 'sales', 'all and sales', 'it, own' ),
			self::names( do_blocks( self::block( array( 'section' => 'urgent' ) ) . $others ) )
		);

		// What it has no place for stands in front in the others.
		Sections::forget();
		$this->assertSame(
			array( 'all, urgent', 'all', 'all and sales', 'sales, urgent', 'sales', 'hamburg', 'sales, urgent', 'all', 'sales', 'all and sales', 'it, own' ),
			self::names( do_blocks( self::block( array( 'section' => 'urgent', 'perPage' => 1 ) ) . $others ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		);
	}

	/**
	 * What nobody has seen has to stand in the other lists.
	 */
	public function test_what_a_hidden_urgent_block_would_show_stays_in_the_other_lists(): void {
		// WordPress hides blocks since 6.9, and plugins did so before.
		add_filter( 'render_block', static fn ( string $html, array $block ): string => false === ( $block['attrs']['metadata']['blockVisibility'] ?? null ) ? '' : $html, 10, 2 );
		$urgent = self::block( array( 'section' => 'urgent' ) );
		$all    = self::block( array( 'section' => 'organization' ) );
		$this->assertNotContains( 'all, urgent', self::names( str_replace( do_blocks( $urgent ), '', do_blocks( $all ) ) ) );
		foreach ( array( 'false', '{"viewport":{"mobile":false}}' ) as $hidden ) {
			$group = "<!-- wp:group {\"metadata\":{\"blockVisibility\":$hidden}} --><div class=\"wp-block-group\">";
			foreach ( array( str_replace( '{"queryId"', "{\"metadata\":{\"blockVisibility\":$hidden},\"queryId\"", $urgent ), "$group$urgent</div><!-- /wp:group -->" ) as $blocks ) {
				Sections::forget();
				$html = do_blocks( $blocks );
				$this->assertSame( 'false' === $hidden, ! str_contains( $html, 'all, urgent' ), $blocks );
				$this->assertContains( 'all, urgent', self::names( do_blocks( $all ) ), $blocks );
			}
			// A visible one before it still counts.
			Sections::forget();
			do_blocks( $urgent . "$group$urgent</div><!-- /wp:group -->" );
			$this->assertNotContains( 'all, urgent', self::names( do_blocks( $all ) ) );
		}
	}

	/**
	 * A plugin hides blocks on whatever hook it likes. The blocks for synced patterns get what is in them only while they are rendered, and those for groups of widgets render it themselves.
	 */
	public function test_a_block_another_plugin_hides_leaves_nothing_out(): void {
		$urgent  = self::block( array( 'section' => 'urgent' ) );
		$all     = self::block( array( 'section' => 'organization' ) );
		$pattern = self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_content' => $urgent ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One pattern.
		$plain   = '<!-- wp:group --><div class="wp-block-group">%s</div><!-- /wp:group -->';
		$blocks  = array(
			'core/group'        => sprintf( str_replace( 'group -->', 'group {"hidden":true} -->', $plain ), $urgent ),
			'core/block'        => "<!-- wp:block {\"ref\":$pattern,\"hidden\":true} /-->",
			'core/widget-group' => '<!-- wp:widget-group {"hidden":true} -->' . sprintf( $plain, $urgent ) . '<!-- /wp:widget-group -->',
			'core/query'        => str_replace( '{"queryId"', '{"hidden":true,"queryId"', $urgent ),
			// The ID is replaced before the block is rendered.
			'core/navigation'   => sprintf( '<!-- wp:navigation {"ref":%d,"hidden":true} -->%s<!-- /wp:navigation -->', Locations::add(), $urgent ),
		);
		$hide    = static fn ( string $html, array $block ): string => isset( $block['attrs']['hidden'] ) ? '' : $html;
		foreach ( $blocks as $name => $block ) {
			foreach ( array( 'render_block', "render_block_$name" ) as $hook ) {
				add_filter( $hook, $hide, 10, 2 );
				foreach ( array( '%s', $plain ) as $around ) {
					Sections::forget();
					$html = do_blocks( sprintf( $around, $block ) );
					$this->assertStringNotContainsString( 'all, urgent', $html, "$hook, $name" );
					$this->assertContains( 'all, urgent', self::names( do_blocks( $all ) ), "$hook, $name" );
				}
				remove_filter( $hook, $hide, 10 );
			}
			Sections::forget();
			do_blocks( $block );
			$this->assertNotContains( 'all, urgent', self::names( do_blocks( $all ) ), "$name, not hidden" );
		}

		// The same hidden block before and after the visible list. The block for a menu renders those in it as here, without the hook before it.
		add_filter( 'render_block', $hide, 10, 2 );
		Sections::forget();
		$hidden = str_replace( $urgent, '', $blocks['core/group'] );
		do_blocks( $hidden . $urgent );
		( new WP_Block( parse_blocks( $hidden )[0] ) )->render();
		$this->assertNotContains( 'all, urgent', self::names( do_blocks( $all ) ) );
		// A hidden pattern in a menu in a visible one.
		Sections::forget();
		$make   = static fn ( string $text ): int => self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_content' => $text ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One pattern.
		$around = $make( "$urgent<!-- wp:navigation --><!-- wp:block {\"ref\":{$make( 'Text' )},\"hidden\":true} /--><!-- /wp:navigation -->" );
		do_blocks( "<!-- wp:block {\"ref\":$around} /-->" );
		$this->assertNotContains( 'all, urgent', self::names( do_blocks( $all ) ) );
		remove_filter( 'render_block', $hide, 10 );

		// A block that ended with an error leaves nothing behind.
		$fail = static function (): never {
			throw new \RuntimeException( 'Broken' );
		};
		add_filter( 'render_block_core/post-title', $fail );
		try {
			do_blocks( $blocks['core/group'] );
			$this->fail( 'No error.' );
		} catch ( \RuntimeException ) {
			remove_filter( 'render_block_core/post-title', $fail );
		}
		add_filter( 'render_block', $hide, 10, 2 );
		Sections::forget();
		do_blocks( $blocks['core/group'] );
		$this->assertContains( 'all, urgent', self::names( do_blocks( $all ) ) );
	}

	/**
	 * A block can ask the REST API while it is rendered. What that shows is an answer of its own.
	 */
	public function test_an_answer_of_the_rest_api_changes_nothing_on_the_page_around_it(): void {
		$urgent = self::block( array( 'section' => 'urgent' ) );
		$all    = self::block( array( 'section' => 'organization' ) );
		$page   = self::factory()->post->create( array( 'post_type' => 'page', 'post_content' => $all . $urgent . $all ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$ask    = static fn (): string => (string) rest_do_request( new \WP_REST_Request( 'GET', "/wp/v2/pages/$page" ) )->get_data()['content']['rendered'];
		do_blocks( $urgent );
		$names  = self::names( $ask() );
		$this->assertSame( array( 'all, urgent', 'all', 'all and sales' ), array_slice( $names, 0, 3 ), 'It does not know what the page has shown.' );
		$this->assertNotContains( 'all, urgent', self::names( do_blocks( $all ) ), 'The page still knows it.' );
		rest_do_request( new \WP_REST_Request( 'GET', '/wp/v2/pages/999999' ) );
		$this->assertNotContains( 'all, urgent', self::names( do_blocks( $all ) ), 'Also after an answer with an error.' );
	}

	/**
	 * One process can make several pages, for several people and on several sites.
	 */
	public function test_what_was_shown_counts_for_this_page_this_person_and_this_site_only(): void {
		$urgent = self::block( array( 'section' => 'urgent' ) );
		$all    = self::block( array( 'section' => 'organization' ) );

		$other = self::factory()->user->create();
		Assignments::add( $other, array( 'department' => $this->areas['it'] ) );
		do_blocks( $urgent );
		wp_set_current_user( $other );
		$this->assertContains( 'all, urgent', self::names( do_blocks( $all ) ) );
		wp_set_current_user( $this->reader );
		$this->assertNotContains( 'all, urgent', self::names( do_blocks( $all ) ) );
		$this->go_to( home_url( '/' ) );
		$this->assertContains( 'all, urgent', self::names( do_blocks( $all ) ), 'Another page.' );

		self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'A', 'post_content' => $urgent ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'B', 'post_content' => $all ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$request = new \WP_REST_Request( 'GET', '/wp/v2/pages' );
		$request->set_param( 'orderby', 'title' );
		$request->set_param( 'order', 'asc' );
		$pages = array_column( array_column( rest_do_request( $request )->get_data(), 'content' ), 'rendered' );
		$this->assertCount( 2, $pages );
		$this->assertContains( 'all, urgent', self::names( $pages[0] ) );
		$this->assertContains( 'all, urgent', self::names( $pages[1] ) );

		if ( is_multisite() ) {
			do_blocks( $urgent );
			$excluded = array();
			add_filter(
				'posts_request',
				static function ( string $sql, WP_Query $query ) use ( &$excluded ): string {
					$excluded[] = $query->get( 'post__not_in' );
					return $sql;
				},
				10,
				2
			);
			$site = self::factory()->blog->create();
			switch_to_blog( $site );
			$excluded = array();
			do_blocks( $all );
			restore_current_blog();
			$this->assertNotEmpty( $excluded );
			$this->assertSame( array(), array_merge( ...array_map( static fn ( mixed $ids ): array => (array) $ids, $excluded ) ) );
		}
	}

	/**
	 * A list that takes over the query of the page would show all news under the heading of a section.
	 */
	public function test_a_section_never_shows_the_news_of_the_page(): void {
		$this->go_to( home_url( '/?post_type=' . Post_Type::NAME ) );
		$this->assertSame( array( 'all, urgent', 'sales, urgent' ), self::names( do_blocks( self::block( array( 'section' => 'urgent', 'inherit' => true ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		$this->assertSame( array(), self::names( do_blocks( self::block( array( 'section' => 'else', 'inherit' => true ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		$this->assertCount( 7, self::names( do_blocks( self::block( array( 'inherit' => true ) ) ) ) );

		// WordPress hands the values of a block in another one on to the list before a hook can change them.
		$ways = array(
			'group'     => '<!-- wp:group --><div class="wp-block-group">%s</div><!-- /wp:group -->',
			'columns'   => '<!-- wp:columns --><div class="wp-block-columns"><!-- wp:column --><div class="wp-block-column">%s</div><!-- /wp:column --></div><!-- /wp:columns -->',
			'widgets'   => '<!-- wp:group --><div class="wp-block-group"><!-- wp:widget-group -->%s<!-- /wp:widget-group --></div><!-- /wp:group -->',
			'something' => '<!-- wp:test/unknown -->%s<!-- /wp:test/unknown -->',
		);
		foreach ( $ways as $way => $around ) {
			Sections::forget();
			$show = static fn ( array $query, string $after = '' ): string => do_blocks( sprintf( $around, self::block( array( 'inherit' => true ) + $query, $after ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
			$this->assertSame( array( 'all, urgent', 'sales, urgent' ), self::names( $show( array( 'section' => 'urgent' ) ) ), $way );
			$this->assertSame( array(), self::names( $show( array( 'section' => 'else' ) ) ), $way );
			Sections::forget();
			$this->assertCount( 7, self::names( $show( array() ) ), $way );
			$html = $show( array( 'section' => 'organization', 'perPage' => 1 ), '<!-- wp:query-pagination --><!-- wp:query-pagination-numbers /--><!-- /wp:query-pagination -->' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
			$this->assertSame( array( 'all, urgent' ), self::names( $html ), $way );
			$this->assertStringContainsString( 'query-1-page=3', $html, "$way: the page numbers are those of the list." );
			$this->assertStringNotContainsString( 'query-1-page=4', $html, $way );
		}
	}

	public function test_without_urgent_news_the_block_and_its_heading_are_gone(): void {
		$urgent = self::block( array( 'section' => 'urgent' ) );
		$this->assertStringContainsString( 'Heading', do_blocks( $urgent ) );
		foreach ( array( 'all, urgent', 'sales, urgent' ) as $name ) {
			( new Details() )->store( $this->items[ $name ] );
		}
		Sections::forget();
		$this->assertSame( '', do_blocks( $urgent ) );
		// Another list says that there is nothing.
		$none = '<!-- wp:query-no-results --><!-- wp:paragraph --><p>Nothing</p><!-- /wp:paragraph --><!-- /wp:query-no-results -->';
		wp_set_current_user( Grants::person() );
		$html = do_blocks( self::block( array( 'section' => 'own_area' ), $none ) );
		$this->assertStringContainsString( 'Heading', $html );
		$this->assertStringContainsString( 'Nothing', $html );
		// Without a list in it nobody knows whether there are any.
		$this->assertStringContainsString( 'Heading', do_blocks( str_replace( '<!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template -->', '', $urgent ) ) );
	}

	public function test_a_channel_has_its_items_and_those_of_the_channels_below_it(): void {
		$magazine = self::factory()->term->create( array( 'taxonomy' => Channels::NAME ) );
		$sports   = self::factory()->term->create( array( 'taxonomy' => Channels::NAME, 'parent' => $magazine ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One channel.
		foreach ( array( 'all' => $magazine, 'hamburg' => $sports, 'it' => $sports ) as $name => $channel ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			wp_set_object_terms( $this->items[ $name ], array( $channel ), Channels::NAME );
		}
		$query = static fn ( mixed $channels ): array => array(
			'section'  => 'channel',
			'channels' => $channels,
		);
		$of    = static fn ( int $id ): array => $query( array( 'terms' => array( $id ), 'include_children' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 'all', 'hamburg' ), self::names( do_blocks( self::block( $of( $magazine ) ) ) ) );
		$this->assertSame( array( 'all', 'hamburg' ), self::preview( $of( $magazine ) ) );
		$this->assertSame( array( 'hamburg' ), self::names( do_blocks( self::block( $of( $sports ) ) ) ) );
		// A page reads the channels as the REST API does.
		foreach ( array( array( $magazine ), array( 'terms' => array( $magazine ) ), array( 'terms' => array( $magazine ), 'include_children' => false ) ) as $alone ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( array( 'all' ), self::preview( $query( $alone ) ) );
			$this->assertSame( array( 'all' ), self::names( do_blocks( self::block( $query( $alone ) ) ) ) );
		}
		foreach ( array( $magazine, "$magazine,$sports", array( 'terms' => "$magazine,$sports" ), array( 'terms' => $magazine, 'include_children' => 'false' ) ) as $text ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$shown = self::preview( $query( $text ) );
			$this->assertContains( 'all', $shown );
			$this->assertSame( $shown, self::names( do_blocks( self::block( $query( $text ) ) ) ) );
		}
		// In both of them.
		wp_set_object_terms( $this->items['sales'], array( $magazine, $sports ), Channels::NAME );
		$both = array( 'terms' => array( $magazine, $sports ), 'operator' => 'AND' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 'sales' ), self::preview( array( 'channels' => $both ) ) );
		$this->assertSame( array( 'sales' ), self::preview( $query( $both ) ) );
		wp_set_object_terms( $this->items['sales'], array(), Channels::NAME );
		// None is chosen yet, or something else stands there.
		foreach ( array( null, 'x', array(), array( 'terms' => array() ), array( 'terms' => array( array(), 'x', 0 ) ) ) as $broken ) {
			$this->assertSame( array(), self::names( do_blocks( self::block( $query( $broken ) ) ) ) );
		}
		$this->assertSame( array(), self::preview( array( 'section' => 'channel' ) ) );
		// The other ways the REST API and a plugin have to name channels.
		$this->assertSame( array( 'all' ), self::preview( $query( array( 'terms' => array( $magazine ), 'include_children' => false ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 'all' ), self::preview( $of( $magazine ) + array( 'channels_exclude' => array( $sports ) ) ) );
		$this->assertSame( array( 'all', 'hamburg' ), self::preview( $of( $magazine ) + array( 'tax_relation' => 'OR' ) ), 'One of one.' );
		foreach ( array( false, 0, 'no' ) as $below ) {
			$condition = array( 'taxonomy' => Channels::NAME, 'terms' => array( $magazine ), 'include_children' => $below ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$list      = new WP_Query( array( 'post_type' => Post_Type::NAME, Lists::VARIABLE => true, Sections::VARIABLE => 'channel', 'tax_query' => array( $condition ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB.SlowDBQuery -- One line.
			$this->assertSame( 'no' === $below ? array( 'all', 'hamburg' ) : array( 'all' ), wp_list_pluck( $list->posts, 'post_title' ), 'As WordPress reads it.' );
		}
		$this->assertSame( array(), self::preview( array( 'section' => 'channel', 'channels_exclude' => array( $sports ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$slug = get_term( $magazine )->slug;
		wp_update_term( $sports, Channels::NAME, array( 'slug' => (string) $magazine ) );
		$this->assertSame( array(), $this->section( 'channel', array( 'taxonomy' => Channels::NAME, 'field' => 'slug', 'terms' => $slug ) )->posts ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One condition.
		$this->assertSame( array(), $this->section( 'channel', array( 'taxonomy' => Channels::NAME, 'field' => 'slug', 'terms' => (string) $magazine ) )->posts ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One condition.
		$this->assertCount( 2, $this->section( 'channel', array( 'taxonomy' => Channels::NAME, 'terms' => $magazine ) )->posts ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One condition.

		wp_delete_term( $sports, Channels::NAME );
		$this->assertSame( array(), self::names( do_blocks( self::block( $of( $sports ) ) ) ) );
		$this->assertSame( array(), self::preview( $of( $sports ) ) );

		update_option( Options::NEWS_CHANNELS, '0' );
		Post_Type::register_type();
		$GLOBALS['wp_rest_server'] = null;
		$this->assertSame( array(), self::names( do_blocks( self::block( $of( $magazine ) ) ) ) );
		$this->assertSame( array(), self::preview( $of( $magazine ) ) );
	}

	/**
	 * Another plugin can ask for a section in the order of WordPress, or give a list this order.
	 */
	public function test_a_section_holds_without_the_order_of_a_list(): void {
		$channel = self::factory()->term->create( array( 'taxonomy' => Channels::NAME ) );
		wp_set_object_terms( $this->items['all'], array( $channel ), Channels::NAME );
		$plain = static fn ( array $vars ): array => array_diff_key( $vars, array( Lists::VARIABLE => true ) );
		foreach ( Section::cases() as $section ) {
			$query = array( 'section' => $section->value, 'channels' => array( $channel ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$list  = self::names( do_blocks( self::block( $query ) ) );
			Sections::forget();
			add_filter( 'query_loop_block_query_vars', $plain, 11 );
			$this->assertEqualsCanonicalizing( $list, array_values( array_diff( self::names( do_blocks( self::block( $query ) ) ), array( 'all, over' ) ) ), $section->value );
			remove_filter( 'query_loop_block_query_vars', $plain, 11 );
			Sections::forget();
		}
		$asked = new WP_Query( array( 'post_type' => Post_Type::NAME, Sections::VARIABLE => 'channel', 'tax_query' => array( array( 'taxonomy' => Channels::NAME, 'terms' => $channel ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB.SlowDBQuery -- One line.
		$this->assertSame( array( 'all' ), wp_list_pluck( $asked->posts, 'post_title' ) );
	}

	/**
	 * WordPress keeps the result of a query until a post changes, and only one with `tax_query` until a term does.
	 */
	public function test_a_section_holds_for_what_another_plugin_adds(): void {
		$ids   = $GLOBALS['wpdb']->posts . '.ID IN ( ' . implode( ', ', $this->items ) . ' )';
		$lists = static fn (): array => array_map(
			static function ( Section $section ): array {
				// Otherwise WordPress is asked to leave out what stands above.
				Sections::forget();
				return self::names( do_blocks( self::block( array( 'section' => $section->value ) ) ) );
			},
			Section::cases()
		);
		// Without the order of a list as well.
		$plain = static fn (): array => wp_list_pluck( ( new WP_Query( array( 'post_type' => Post_Type::NAME, Sections::VARIABLE => Section::Urgent->value ) ) )->posts, 'post_title' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$alone = array( $lists(), $plain() );
		add_filter( 'posts_where_paged', static fn ( string $where ): string => "$where OR $ids" );
		$this->assertSame( $alone, array( $lists(), $plain() ) );
	}

	public function test_a_channel_shows_at_once_which_items_were_put_into_it_or_taken_out(): void {
		$channel = self::factory()->term->create( array( 'taxonomy' => Channels::NAME ) );
		$list    = static fn (): array => self::names( do_blocks( self::block( array( 'section' => 'channel', 'channels' => array( $channel ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array(), $list() );
		wp_set_object_terms( $this->items['all'], array( $channel ), Channels::NAME );
		$this->assertSame( array( 'all' ), $list() );
		wp_remove_object_terms( $this->items['all'], array( $channel ), Channels::NAME );
		$this->assertSame( array(), $list() );
	}

	/**
	 * Asks for a section as another plugin does it.
	 *
	 * @param string               $name    Section.
	 * @param array<string, mixed> $channel Condition for the channels, or empty for none.
	 * @return WP_Query
	 */
	private function section( string $name, array $channel = array() ): WP_Query {
		$arguments = array(
			'post_type'        => Post_Type::NAME,
			Lists::VARIABLE    => true,
			Sections::VARIABLE => $name,
		);

		return new WP_Query( $arguments + ( array() === $channel ? array() : array( 'tax_query' => array( $channel ) ) ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- Three items.
	}

	/**
	 * With 50,000 contents a join took 780 ms, and a condition MariaDB can begin with up to 565 ms. Few items show no difference, so this asks for the form.
	 */
	public function test_the_database_does_not_begin_with_a_section(): void {
		global $wpdb;
		$channel = self::factory()->term->create( array( 'taxonomy' => Channels::NAME ) );
		foreach ( array( 'organization', 'own_area', 'channel' ) as $name ) {
			$sql = $this->section( $name, 'channel' === $name ? array( 'taxonomy' => Channels::NAME, 'terms' => array( $channel ) ) : array() )->request; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One condition.
			$this->assertDoesNotMatchRegularExpression( "~FROM $wpdb->posts\s+LEFT JOIN|GROUP BY~", $sql, $name );
			$without_or = preg_match_all( "~AND \( `$wpdb->posts`.ID IN \( SELECT object_id [^()]+\( [-0-9, ]+ \) \) \)~", $sql );
			$this->assertSame( 0, $without_or, $name );
			$this->assertStringContainsString( " ) ) OR `$wpdb->posts`.ID IN ( SELECT ID FROM `$wpdb->posts` WHERE ID = 0 ) )", $sql, $name );
		}
	}

	/**
	 * With 50,000 contents an area with few of them took 1 to 12 ms if the database begins with them and 45 to 237 if not, and the whole organization up to 550 ms if it does.
	 */
	public function test_the_database_begins_with_an_area_that_has_few_contents(): void {
		global $wpdb;
		$key    = $this->news_of_areas()['hamburg'];
		$second = "OR `$wpdb->posts`.ID IN ( SELECT ID FROM `$wpdb->posts` WHERE ID = 0 ) )";
		$ask    = static fn (): string => ( new WP_Query( array( 'post_type' => Post_Type::NAME, 'no_found_rows' => true, Sections::VARIABLE => 'area', Sections::AREA => $key ) ) )->request; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
		$few    = $ask();
		$term   = get_term_by( 'slug', $key, Senders::TAXONOMY );
		$this->assertStringContainsString( "WHERE term_taxonomy_id IN ( -1, $term->term_taxonomy_id ) ) ) )", $few );
		$this->assertSame( 2, $term->count, 'WordPress counts its contents.' );
		$wpdb->update( $wpdb->term_taxonomy, array( 'count' => 2001 ), array( 'term_id' => $term->term_id ) );
		clean_term_cache( $term->term_id, Senders::TAXONOMY );
		$this->assertStringContainsString( "WHERE term_taxonomy_id IN ( -1, $term->term_taxonomy_id ) ) $second", $ask() );
	}

	/**
	 * A page can come from a later version, or from somebody who typed it.
	 */
	public function test_an_unknown_section_is_empty(): void {
		foreach ( array( 'committee', 'URGENT', 7, array( 'urgent' ), false ) as $section ) {
			$this->assertSame( array(), self::names( do_blocks( self::block( array( 'section' => $section ) ) ) ), (string) wp_json_encode( $section ) );
		}
		$request = new WP_REST_Request( 'GET', '/intrapress/v1/news' );
		$request->set_query_params( array( 'section' => 'committee' ) );
		$this->assertSame( 400, rest_do_request( $request )->get_status() );
	}

	public function test_no_address_chooses_a_section(): void {
		$this->go_to( add_query_arg( array( 'post_type' => Post_Type::NAME, Sections::VARIABLE => 'urgent' ), home_url( '/' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
		$this->assertSame( '', get_query_var( Sections::VARIABLE ) );
		$this->assertCount( 7, $GLOBALS['wp_query']->posts );
	}

	/**
	 * WordPress shows posts in place of a type it has no page for.
	 */
	public function test_while_the_module_is_off_the_lists_are_empty(): void {
		self::factory()->post->create( array( 'post_title' => 'Post' ) );
		$this->assertStringContainsString( '>Post<', do_blocks( self::block( array( 'postType' => 'post' ) ) ) );
		update_option( Options::MODULE_NEWS, '0' );
		Post_Type::register_type();
		foreach ( array( array(), array( 'section' => 'organization' ), array( 'section' => 'urgent' ) ) as $query ) {
			$this->assertSame( '', do_blocks( self::block( $query ) ) );
		}
		// Also if another plugin renders the list by itself.
		remove_filter( 'render_block_core/query', array( Sections::class, 'leave_out_block' ) );
		$this->assertStringNotContainsString( '>Post<', do_blocks( self::block( array() ) ) );
		$this->assertStringContainsString( '>Post<', do_blocks( self::block( array( 'postType' => 'post' ) ) ) );
		delete_option( Options::MODULE_NEWS );
	}

	/**
	 * A list that was saved in a page stays there if the plugin is deactivated. WordPress does not know the type then, and shows posts under "Urgent" and "News for Everybody".
	 */
	public function test_without_the_plugin_a_saved_list_shows_no_posts(): void {
		self::factory()->post->create( array( 'post_title' => 'Post' ) );
		$lists = array( 'all news' => array( Variations::query( null ), array( 'all', 'sales', 'hamburg' ) ) );
		foreach ( Section::cases() as $section ) {
			$lists[ $section->value ] = array(
				Variations::query( $section ),
				(array) ( array(
					'urgent'       => 'all, urgent',
					'organization' => 'all',
					'own_area'     => 'sales',
				)[ $section->value ] ?? array() ),
			);
		}
		// The editor writes the filter in another form since WordPress 7.0.
		if ( is_wp_version_compatible( '7.0' ) ) {
			foreach ( $lists as $name => list( $query, $names ) ) {
				$lists[ "$name, saved again" ] = array( array( 'taxQuery' => array( 'include' => $query['taxQuery'] ) ) + $query, $names );
			}
		}
		foreach ( $lists as $name => list( $query, $names ) ) {
			Sections::forget();
			$found = self::names( do_blocks( self::block( $query ) ) );
			$this->assertSame( array(), array_diff( $names, $found ), $name );
			$this->assertNotContains( 'Post', $found, $name );
		}
		foreach ( array( 'query_loop_block_query_vars', 'render_block_core/query', 'render_block_context' ) as $hook ) {
			remove_all_filters( $hook );
		}
		unregister_post_type( Post_Type::NAME );
		foreach ( $lists as $name => list( $query ) ) {
			$this->assertStringContainsString( '>Post<', do_blocks( self::block( array( 'taxQuery' => null ) + $query ) ), "$name without the filter." );
			$this->assertSame( array(), self::names( do_blocks( self::block( $query ) ) ), $name );
		}
	}

	/**
	 * A site can give news a taxonomy of its own, and whoever builds a page filters by it. A filter that finds nothing is no reason to show everything.
	 */
	public function test_filters_of_somebody_else_stay(): void {
		register_taxonomy( 'topic', Post_Type::NAME, array( 'show_in_rest' => true ) );
		$topic   = self::factory()->term->create( array( 'taxonomy' => 'topic' ) );
		$channel = self::factory()->term->create( array( 'taxonomy' => Channels::NAME ) );
		foreach ( array( 'all', 'all and sales' ) as $name ) {
			wp_set_object_terms( $this->items[ $name ], array( $channel ), Channels::NAME );
		}
		wp_set_object_terms( $this->items['all'], array( $topic ), 'topic' );
		$other = self::factory()->term->create( array( 'taxonomy' => Channels::NAME ) );
		$third = self::factory()->term->create( array( 'taxonomy' => Channels::NAME ) );
		wp_set_object_terms( $this->items['all'], array( $third ), Channels::NAME, true );
		wp_set_object_terms( $this->items['hamburg'], array( $third ), Channels::NAME );
		$lists = array(
			Variations::query( Section::Organization ),
			array( 'channels' => array( 'terms' => array( $channel ), 'include_children' => true ) ) + Variations::query( Section::Channel ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		);
		foreach ( $lists as $list ) {
			$shown = static function ( array $query = array(), ?callable $add = null, int $when = 9 ) use ( $list ): array {
				Sections::forget();
				$filter = static fn ( array $vars ): array => array( 'tax_query' => null === $add ? $vars['tax_query'] : $add( $vars['tax_query'] ) ) + $vars; // phpcs:ignore WordPress.DB.SlowDBQuery -- A test.
				add_filter( 'query_loop_block_query_vars', $filter, $when );
				$names  = self::names( do_blocks( self::block( $query + $list ) ) );
				remove_filter( 'query_loop_block_query_vars', $filter, $when );
				return $names;
			};
			$name  = $list['section'];
			$whole = $shown();
			$this->assertContains( 'all', $whole );
			$this->assertGreaterThan( 1, count( $whole ), $name );
			$by_topic = array( 'taxQuery' => array( 'topic' => array( $topic ) ) );
			$this->assertSame( array( 'all' ), $shown( $by_topic ), $name );
			$this->assertSame( array( 'all' ), $shown( array( 'taxQuery' => $by_topic['taxQuery'] + $list['taxQuery'] ) ), "$name, beside ours" );
			$this->assertSame( array( 'all' ), self::preview( array_diff_key( $list, array( 'taxQuery' => 0 ) ) + array( 'topic' => array( $topic ) ) ), "$name, in the editor" );
			$this->assertSame( array(), $shown( array( 'taxQuery' => array( 'topic' => array( 'by-its-slug' ) ) ) ), $name );
			// WordPress puts the other filters one level deeper beside a filter for formats, or joins the formats with OR at the top.
			$this->assertSame( $whole, $shown( array( 'format' => array( 'standard' ) ) ), $name );
			$this->assertSame( array(), $shown( array( 'format' => array( 'aside' ) ) ), $name );
			$this->assertSame( $whole, $shown( array( 'format' => array( 'standard', 'aside' ), 'taxQuery' => null ) ), $name ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			// From another plugin. WordPress finds nothing for an empty condition.
			$condition = static fn ( mixed $terms ): array => array( 'taxonomy' => 'topic', 'terms' => $terms ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertSame( array( 'all' ), $shown( array(), static fn ( array $before ): array => array( ...$before, $condition( $topic ) ) ), $name );
			$this->assertSame( $whole, $shown( array(), static fn ( array $before ): array => array( 'relation' => 'AND' ) + $before ), $name );
			$either = array( 'relation' => 'OR', $condition( $topic ), array( 'taxonomy' => Channels::NAME, 'terms' => array( $other ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( array( 'all' ), $shown( array(), static fn (): array => $either ), "$name: with one of two." );
			// One that comes later can put all of them into a group.
			foreach ( array( $condition( $topic ), array( $condition( $topic ) ) ) as $one ) {
				$group = static fn ( string $relation ): \Closure => static fn ( array $before ): array => array( 'relation' => $relation, ...array_filter( array( $before ) ), ...array( $one ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
				$this->assertSame( array( 'all' ), $shown( array(), $group( 'AND' ), 11 ), "$name: in a group." );
			}
			// Or put a group with another channel in front.
			$this->assertSame( array( 'all' ), $shown( array(), static fn ( array $before ): array => array( $either, ...array_filter( array( $before ) ) ), 11 ), "$name: beside one of two." );
			$this->assertSame( array( 'all' ), $shown( array(), $group( 'or' ), 11 ), "$name: one of two." );
			// Or replace them. The heading still names the channel.
			$this->assertSame( array( 'all' ), $shown( array(), static fn (): array => array( $condition( $topic ) ), 11 ), "$name: replaced." );
			$this->assertSame( array( 'all' ), $shown( array(), static fn (): array => array( array( 'taxonomy' => Channels::NAME, 'terms' => array( $third ) ) ), 11 ), "$name: replaced by another channel." ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			// Other filters for formats, and ours as another plugin may write it.
			$format = static fn ( array $more ): \Closure => static fn (): array => array( $more + array( 'taxonomy' => 'post_format', 'terms' => array() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( array(), $shown( array(), $format( array( 'operator' => 'EXISTS' ) ) ), "$name: a format." );
			$this->assertSame( $whole, $shown( array(), $format( array( 'operator' => 'NOT EXISTS' ) ) ), "$name: no format." );
			foreach ( array( array( 0 ), '0', '' ) as $nothing ) {
				$this->assertSame( $whole, $shown( array(), $format( array( 'terms' => $nothing, 'operator' => 'in' ) ) ), "$name: ours." ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			}
			$this->assertSame( array( 'all' ), $shown( $by_topic, static fn ( array $before ): array => array( array( $before ) ), 11 ), "$name: two groups deep." );
			foreach ( array( $condition( array() ), array(), array( array() ) ) as $nothing ) {
				$this->assertSame( array(), $shown( array(), static fn ( array $before ): array => array( ...$before, $nothing ) ), "$name: " . wp_json_encode( $nothing ) );
			}
		}
		// The same with the parameters of the REST API.
		$either = array( 'topic' => array( $topic ), 'tax_relation' => 'OR' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( $whole, self::preview( array_diff_key( $list, array( 'taxQuery' => 0 ) ) + $either ) );
		$filter = static fn ( array $vars ): array => array( 'tax_query' => array( $condition( $topic ) ) ) + $vars; // phpcs:ignore WordPress.DB.SlowDBQuery -- A test.
		add_filter( 'rest_' . Post_Type::NAME . '_query', $filter );
		$this->assertSame( array( 'all' ), self::preview( array_diff_key( $list, array( 'taxQuery' => 0 ) ) ) );
		remove_filter( 'rest_' . Post_Type::NAME . '_query', $filter );
		unregister_taxonomy( 'topic' );
	}

	/**
	 * WordPress takes IDs as numbers and as texts.
	 */
	public function test_items_that_somebody_else_leaves_out_stay_out(): void {
		foreach ( array( $this->items['all'], (string) $this->items['all'] ) as $left_out ) {
			$filter = static fn ( array $vars ): array => array( 'post__not_in' => array( $left_out ) ) + $vars; // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- A test.
			add_filter( 'query_loop_block_query_vars', $filter, 9 );
			$names  = self::names( do_blocks( self::block( array( 'section' => 'organization' ) ) ) );
			remove_filter( 'query_loop_block_query_vars', $filter, 9 );
			$this->assertContains( 'all and sales', $names );
			$this->assertNotContains( 'all', $names );
		}
	}

	/**
	 * To count all items takes several times as long as the list. Only page numbers need it.
	 */
	public function test_only_page_numbers_count_the_items(): void {
		$counted = array();
		add_filter(
			'posts_request',
			static function ( string $sql, \WP_Query $query ) use ( &$counted ): string {
				// The first block in a process lets WordPress look for the styles of the theme with a query as well.
				if ( Post_Type::NAME === $query->get( 'post_type' ) ) {
					$counted[] = str_contains( $sql, 'SQL_CALC_FOUND_ROWS' ) || ! $query->get( 'no_found_rows' );
				}

				return $sql;
			},
			10,
			2
		);
		$none = '<!-- wp:query-no-results --><!-- wp:paragraph --><p>Nothing</p><!-- /wp:paragraph --><!-- /wp:query-no-results -->';
		do_blocks( self::block( array( 'section' => 'own_area' ), $none ) );
		$this->assertSame( array( false, false ), $counted );
		$html = do_blocks( self::block( array( 'section' => 'own_area', 'perPage' => 2 ), '<!-- wp:query-pagination --><!-- wp:query-pagination-numbers /--><!-- /wp:query-pagination -->' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		$this->assertContains( true, $counted );
		$this->assertStringContainsString( 'query-1-page=2', $html );
		$this->assertStringNotContainsString( 'query-1-page=3', $html );
	}

	/**
	 * The two columns of a page together have everything that is meant for a person, whatever the rules are.
	 */
	public function test_the_two_columns_together_have_what_is_meant_for_somebody(): void {
		mt_srand( 12 );
		$rules = array( 'organization', "departments-{$this->areas['sales']}", "department-{$this->areas['sales']}", "department-{$this->areas['field']}", "department-{$this->areas['it']}", "location-{$this->areas['hamburg']}", "department-{$this->areas['field']}-location-{$this->areas['hamburg']}" );
		for ( $i = 0; $i < 15; $i++ ) {
			$some = (array) array_rand( array_flip( $rules ), mt_rand( 1, 3 ) );
			News::add( 'organization', array_map( 'strval', $some ), array( 'post_title' => "item $i" ) );
		}
		$all      = array_diff( self::names( do_blocks( self::block( array( 'perPage' => 50 ) ) ) ), array( 'it, own' ) );
		$everyone = self::names( do_blocks( self::block( array( 'perPage' => 50, 'section' => 'organization' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		$own      = self::names( do_blocks( self::block( array( 'perPage' => 50, 'section' => 'own_area' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		$this->assertGreaterThan( 3, min( count( $everyone ), count( $own ) ) );
		$this->assertSame( array(), array_intersect( $everyone, $own ) );
		$this->assertEqualSets( $all, array( ...$everyone, ...$own ) );
	}

	/**
	 * Adds news of several areas, all of 2025, the first one the newest. The numbers of the areas are those of `$areas`.
	 *
	 * @return array<string, string> Keys of the areas by a name.
	 */
	private function news_of_areas(): array {
		$keys = array(
			'hamburg'        => "location-{$this->areas['hamburg']}",
			'sales'          => "department-{$this->areas['sales']}",
			'field'          => "department-{$this->areas['field']}",
			'sales, hamburg' => "department-{$this->areas['sales']}-location-{$this->areas['hamburg']}",
			'hr'             => 'human_resources',
		);
		$hour = 20;
		foreach ( $keys as $name => $key ) {
			// With the same date the database puts them in any order.
			--$hour;
			$this->items[ "from $name" ]     = News::add( $key, array( 'organization' ), array( 'post_title' => "from $name", 'post_date' => "2025-02-02 $hour:00:00" ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
			$this->items[ "from $name, it" ] = News::add( $key, array( "department-{$this->areas['it']}" ), array( 'post_title' => "from $name, it", 'post_date' => "2025-02-01 $hour:00:00" ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		}

		return $keys;
	}

	/**
	 * Returns an info page for everybody with a text.
	 *
	 * @param string   $area  Key of the area, or empty for none.
	 * @param string   $text  Text.
	 * @param string[] $rules Keys of the rules.
	 * @return WP_Post
	 */
	private static function page( string $area, string $text = 'Text', array $rules = array( 'organization' ) ): WP_Post {
		return get_post( Info_Pages::add( $area, $rules, array( 'post_title' => "Page of $area", 'post_content' => $text ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
	}

	/**
	 * Returns the names of the items in the text of a page, as WordPress shows it.
	 *
	 * @param WP_Post     $page Page.
	 * @param string|null $text Text in place of its own.
	 * @return string[]
	 */
	private static function on( WP_Post $page, ?string $text = null ): array {
		$GLOBALS['post'] = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
		setup_postdata( $page );
		$html = apply_filters( 'the_content', $text ?? $page->post_content );
		wp_reset_postdata();
		unset( $GLOBALS['post'] );

		return self::names( $html );
	}

	/**
	 * The overview of a location in another town would show the news of the reader otherwise.
	 */
	public function test_a_page_shows_the_news_of_its_area_whoever_reads_it(): void {
		$keys  = $this->news_of_areas();
		$other = self::factory()->user->create();
		Assignments::add( $other, array( 'department' => $this->areas['it'] ) );
		$list = self::block( array( 'section' => 'area' ) );
		foreach ( $keys as $name => $key ) {
			$page = self::page( $key, $list );
			wp_set_current_user( $this->reader );
			$this->assertSame( array( "from $name" ), self::on( $page ), $name );
			$this->assertSame( array( "from $name" ), self::on( $page, '[intrapress_news section="area"]' ), "$name, shortcode" );
			$this->assertSame( array( "from $name" ), self::preview( array( 'section' => 'area', 'area' => $key ) ), "$name, preview" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			wp_set_current_user( $other );
			$this->assertSame( array( "from $name", "from $name, it" ), self::on( $page ), "$name, somebody in IT" );
			$this->assertSame( array( "from $name", "from $name, it" ), self::preview( array( 'section' => 'area', 'area' => $key ) ), "$name, preview of somebody in IT" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			wp_set_current_user( 0 );
			$this->assertSame( array(), self::on( $page ), "$name, a visitor" );
		}

		// A news item can have such a list as well.
		wp_set_current_user( $this->reader );
		$this->assertSame( array( 'from hamburg' ), self::on( get_post( $this->items['from hamburg'] ), $list ) );
	}

	public function test_without_an_area_there_is_no_news_of_one(): void {
		$keys   = $this->news_of_areas();
		$list   = self::block( array( 'section' => 'area' ) );
		$hidden = self::page( $keys['hamburg'], $list, array( "department-{$this->areas['it']}" ) );
		$places = array(
			'a page without an area'         => self::page( '', $list ),
			'a page of WordPress'            => self::factory()->post->create_and_get( array( 'post_type' => 'page' ) ),
			'a page the reader does not see' => $hidden,
		);
		foreach ( $places as $place => $page ) {
			$this->assertSame( array(), self::on( $page, $list ), $place );
		}
		$this->assertSame( array(), self::names( do_blocks( $list ) ), 'No page at all.' );
		$typed = self::block( array( 'section' => 'area', 'area' => $keys['hamburg'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array(), self::on( $places['a page without an area'], $typed ), 'The page decides, as in the preview.' );

		// One with several areas, or one this version does not know, belongs to none.
		wp_set_object_terms( $hidden->ID, array( 'organization' ), Audiences::TAXONOMY );
		$this->assertSame( array( 'from hamburg' ), self::on( $hidden ), 'Now the reader sees it.' );
		wp_set_object_terms( $hidden->ID, array( $keys['hamburg'], $keys['sales'] ), Senders::TAXONOMY );
		$this->assertSame( array(), self::on( $hidden ), 'Two areas.' );
		wp_set_object_terms( $hidden->ID, array( 'project-7' ), Senders::TAXONOMY );
		$this->assertSame( array(), self::on( $hidden ), 'Of a later version.' );
	}

	/**
	 * What nobody has written for, what there is not and what the reader does not see all look the same.
	 */
	public function test_an_area_without_news_says_the_same_as_an_unknown_one(): void {
		$keys = $this->news_of_areas();
		News::add( "department-{$this->areas['it']}", array( "department-{$this->areas['it']}" ) );
		wp_insert_term( 'committee-9', Senders::TAXONOMY, array( 'slug' => 'committee-9' ) );
		wp_set_object_terms( $this->items['from hr'], array( 'committee-9' ), Senders::TAXONOMY );
		$areas = array( "department-{$this->areas['it']}", 'department-999999', 'location-0', 'committee-8', 'no area', strtoupper( $keys['hamburg'] ), " {$keys['hamburg']}", '', null );
		foreach ( $areas as $area ) {
			$request = new WP_REST_Request( 'GET', '/intrapress/v1/news' );
			$request->set_query_params( array( 'section' => 'area' ) + ( null === $area ? array() : array( 'area' => $area ) ) );
			$answer = rest_do_request( $request );
			$this->assertSame( array( 200, array(), 0, 0 ), array( $answer->get_status(), $answer->get_data(), ...array_values( array_intersect_key( $answer->get_headers(), array_flip( array( 'X-WP-Total', 'X-WP-TotalPages' ) ) ) ) ), (string) wp_json_encode( $area ) );
		}
		$query = new WP_Query( array( 'post_type' => Post_Type::NAME, Sections::VARIABLE => 'area', Sections::AREA => array( $keys['hamburg'] ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
		$this->assertSame( array(), $query->posts );
		$this->go_to( add_query_arg( array( 'post_type' => Post_Type::NAME, Sections::VARIABLE => 'area', Sections::AREA => $keys['hamburg'] ), home_url( '/' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
		$this->assertSame( '', get_query_var( Sections::AREA ), 'No address chooses one.' );
	}

	/**
	 * The blocks that ask are not the list itself, and before WordPress 6.8 they do not know on which page they stand.
	 */
	public function test_every_block_of_a_list_asks_for_the_area_of_the_page_around_it(): void {
		$keys = $this->news_of_areas();
		News::add( $keys['hamburg'], array( 'organization' ), array( 'post_title' => 'from hamburg, old' ) + array( 'post_date' => '2025-01-01 12:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$pages = '<!-- wp:query-pagination --><!-- wp:query-pagination-next /--><!-- wp:query-pagination-numbers /--><!-- /wp:query-pagination --><!-- wp:query-no-results --><p>Nothing</p><!-- /wp:query-no-results -->';
		$list  = self::block( array( 'section' => 'area', 'perPage' => 1 ), $pages ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$group = "<!-- wp:group --><div class=\"wp-block-group\">$list</div><!-- /wp:group -->";
		$show  = static function ( WP_Post $page ): string {
			$GLOBALS['post'] = $page; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
			$html            = do_blocks( $page->post_content );
			unset( $GLOBALS['post'] );
			return $html;
		};
		$html  = $show( self::page( $keys['hamburg'], $group ) );
		$this->assertSame( array( 'from hamburg' ), self::names( $html ) );
		$this->assertStringContainsString( 'query-1-page=2', $html );
		$this->assertStringNotContainsString( 'query-1-page=3', $html );
		$this->assertStringNotContainsString( 'Nothing', $html );
		$html = $show( self::page( "department-{$this->areas['it']}", $group ) );
		$this->assertStringContainsString( 'Nothing', $html );

		// In a list of pages each has the news of its own area.
		$sales = self::page( $keys['sales'] );
		$items = self::block( array( 'section' => 'area' ) );
		$outer = '<!-- wp:query {"queryId":2,"query":{"postType":"intrapress_page","perPage":20,"order":"asc","orderBy":"date","inherit":false}} --><div class="wp-block-query"><!-- wp:post-template -->' . $items . '<!-- /wp:post-template --></div><!-- /wp:query -->';
		$names = self::on( $sales, $outer );
		$this->assertSame( array( 'from hamburg', 'from hamburg, old' ), array_slice( $names, 0, 2 ) );
		$this->assertSame( 'from sales', end( $names ) );
	}

	/**
	 * In the template of an archive and in a widget beside it, WordPress tells a block the ID of the first item. The heading would stand above the news of whatever area that is from.
	 */
	public function test_an_archive_has_no_area(): void {
		$keys  = $this->news_of_areas();
		$pages = array( $keys['hamburg'] => self::page( $keys['hamburg'] ), $keys['sales'] => self::page( $keys['sales'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$list  = self::block( array( 'section' => 'area' ) );
		$show  = static fn (): array => self::names( do_blocks( $list ) );
		foreach ( array( '?post_type=intrapress_page', '?s=Page+of&post_type=intrapress_page', '?post_type=intrapress_news' ) as $address ) {
			$this->go_to( home_url( "/$address" ) );
			$this->assertGreaterThan( 1, count( $GLOBALS['wp_query']->posts ), $address );
			$this->assertNotNull( get_post(), "$address: WordPress has one of them at hand." );
			// Whoever shows the list for another page says so in the block, and has the area of that one.
			foreach ( array_diff( array_map( static fn ( mixed $page ): int => get_post( $page )->ID, $pages ), array( get_the_ID() ) ) as $key => $other ) {
				$shown = ( new WP_Block( parse_blocks( $list )[0], array( 'postId' => $other ) ) )->render(); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
				$this->assertSame( array( $keys['sales'] === $key ? 'from sales' : 'from hamburg' ), self::names( $shown ), "$address, for another page" );
			}
			$this->assertSame( array(), $show(), "$address, before the loop" );
			$found = array();
			while ( have_posts() ) {
				the_post();
				$found[] = $show();
			}
			$this->assertContains( array( 'from hamburg' ), $found, "$address, at each item" );
			$this->assertContains( array( 'from sales' ), $found, "$address, at each item" );
			$this->assertSame( array(), $show(), "$address, after the loop" );
			// A list of pages beside it has the areas of its own items, also of one that is in the archive as well.
			$outer = '<!-- wp:query {"queryId":2,"query":{"postType":"intrapress_page","perPage":20,"order":"asc","orderBy":"date","inherit":false}} --><div class="wp-block-query"><!-- wp:post-template -->' . $list . '<!-- /wp:post-template --></div><!-- /wp:query -->';
			$this->assertEqualSets( array( 'from hamburg', 'from sales' ), self::names( do_blocks( $outer ) ), "$address, a list of pages" );
		}
		foreach ( $pages as $page ) {
			$this->go_to( get_permalink( $page ) );
			$this->assertCount( 1, $show(), 'A widget on the page of an area.' );
		}
	}

	public function test_the_news_of_an_area_follow_the_sender_at_once(): void {
		$keys = $this->news_of_areas();
		$page = self::page( $keys['hamburg'], self::block( array( 'section' => 'area' ) ) );
		$this->assertSame( array( 'from hamburg' ), self::on( $page ) );
		$this->assertNotWPError( Editor::send_as( $this->items['from sales'], Senders::from_key( $keys['hamburg'] ) ) );
		$this->assertSame( array( 'from hamburg', 'from sales' ), self::on( $page ) );
		$this->assertNotWPError( Editor::send_as( $page->ID, Senders::from_key( 'human_resources' ) ) );
		$this->assertSame( array( 'from hr' ), self::on( $page ) );
	}

	/**
	 * What is urgent stands in front, is not said twice on a page, and is gone once it has ended.
	 */
	public function test_the_news_of_an_area_are_a_list_as_every_other(): void {
		$keys   = $this->news_of_areas();
		$urgent = News::add( $keys['hamburg'], array( 'organization' ), array( 'post_title' => 'urgent', 'post_date' => '2023-02-02 12:00:00' ), new Details( true, false, Details::moment( time() + DAY_IN_SECONDS ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$list   = self::block( array( 'section' => 'area' ) );
		$page   = self::page( $keys['hamburg'], $list );
		$this->assertSame( array( 'urgent', 'from hamburg' ), self::on( $page ) );
		$this->assertSame( array( 'from hamburg' ), array_slice( self::on( $page, self::block( array( 'section' => 'urgent' ) ) . $list ), -1 ) );
		$this->assertCount( 1, array_keys( self::on( $page, self::block( array( 'section' => 'urgent' ) ) . $list ), 'urgent', true ) );
		( new Details( true, false, Details::moment( time() - DAY_IN_SECONDS ) ) )->store( $urgent );
		Sections::forget();
		$this->assertSame( array( 'from hamburg' ), self::on( $page ) );
	}
}
