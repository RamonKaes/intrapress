<?php
/**
 * Suggestions for info pages.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Info_Pages\Page_Set;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Info_Pages\Suggestion;
use IntraPress\Info_Pages\Suggestions;
use IntraPress\News\Section;
use IntraPress\Options;
use IntraPress\Permissions\Scope;
use WP_Block_Pattern_Categories_Registry;
use WP_Block_Patterns_Registry;
use WP_Block_Type_Registry;
use WP_UnitTestCase;

/**
 * Checks what an area can begin with.
 */
final class InfoPagesSuggestionsTest extends WP_UnitTestCase {

	public function tear_down(): void {
		delete_option( Options::MODULE_NEWS );
		delete_option( Options::MODULE_INFO_PAGES );
		$this->reset();
		parent::tear_down();
	}

	/**
	 * Registers the patterns again, as in another request.
	 */
	private function reset(): void {
		foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
			if ( str_starts_with( $pattern['name'], 'intrapress/page-' ) || str_starts_with( $pattern['name'], 'theme/' ) ) {
				unregister_block_pattern( $pattern['name'] );
			}
		}
		foreach ( Page_Set::cases() as $set ) {
			if ( WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( $set->category() ) ) {
				unregister_block_pattern_category( $set->category() );
			}
		}
		Suggestions::add();
	}

	/**
	 * Returns the titles of the suggestions for a kind of area.
	 *
	 * @param Page_Set $set Kind of area.
	 * @return string[]
	 */
	private static function titles( Page_Set $set ): array {
		return array_map( static fn ( Suggestion $suggestion ): string => $suggestion->title, Suggestions::of( $set ) );
	}

	/**
	 * Returns all suggestions by their keys.
	 *
	 * @return array<string, Suggestion>
	 */
	private static function all(): array {
		return array_column( array_merge( ...array_map( array( Suggestions::class, 'of' ), Page_Set::cases() ) ), null, 'key' );
	}

	/**
	 * Returns all blocks of a text, those in others included.
	 *
	 * @param string $content Blocks as they are stored.
	 * @return array<mixed>[]
	 */
	private static function blocks( string $content ): array {
		$found = array();
		$left  = parse_blocks( $content );
		while ( array() !== $left ) {
			$block   = array_shift( $left );
			$found[] = $block;
			array_unshift( $left, ...$block['innerBlocks'] );
		}

		return $found;
	}

	public function test_each_kind_of_area_has_its_pages(): void {
		$this->assertSame( array( 'About Us', 'Rules', 'Work Equipment', 'First Steps' ), self::titles( Page_Set::Organization ) );
		$this->assertSame( array( 'Overview', 'Getting Here and Parking', 'Canteen', 'Opening Hours' ), self::titles( Page_Set::Location ) );
		$this->assertSame( array( 'Overview', 'Tasks', 'Instructions' ), self::titles( Page_Set::Department ) );
		$this->assertSame(
			array( Page_Set::Organization, Page_Set::Organization, Page_Set::Location, Page_Set::Department, Page_Set::Department ),
			array_map( array( Page_Set::class, 'of' ), array( Scope::organization(), Scope::human_resources(), Scope::location( 3 ), Scope::department( 4 ), Scope::team( 4, 3 ) ) )
		);
	}

	/**
	 * A block or a section that is renamed later would leave a hole in each page made from a suggestion.
	 */
	public function test_no_suggestion_names_a_block_or_a_section_that_does_not_exist(): void {
		$sections = array();
		$all      = self::all();
		$this->assertCount( 11, $all );
		foreach ( $all as $key => $suggestion ) {
			foreach ( self::blocks( $suggestion->content ) as $block ) {
				$this->assertNotNull( $block['blockName'], "$key: text outside of a block." );
				$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( $block['blockName'] ), "$key: {$block['blockName']}" );
				$unknown = array_diff_key( $block['attrs'], WP_Block_Type_Registry::get_instance()->get_registered( $block['blockName'] )->attributes );
				$this->assertSame( array(), $unknown, "$key: {$block['blockName']} has no such attributes." );
				if ( 'core/query' === $block['blockName'] ) {
					$this->assertIsInt( $block['attrs']['queryId'] ?? null, "$key: the editor would add a number, and the page would count as changed as soon as somebody opens it." );
					$sections[ $key ] = Section::tryFrom( $block['attrs']['query']['section'] ?? '' );
					$this->assertContains( $block['attrs']['namespace'], array_column( WP_Block_Type_Registry::get_instance()->get_registered( 'core/query' )->get_variations(), 'name' ) );
				}
			}
		}
		$this->assertSame(
			array(
				'intrapress/page-location-overview'   => Section::Area,
				'intrapress/page-department-overview' => Section::Area,
			),
			$sections,
			'An overview has the news of its own area, and not those of the reader.'
		);
	}

	/**
	 * Somebody publishes a page and leaves half of it as it was. Readers must not find a text of ours there.
	 */
	public function test_readers_see_no_text_of_ours_but_headings(): void {
		foreach ( self::all() as $key => $suggestion ) {
			$questions = 0;
			foreach ( self::blocks( $suggestion->content ) as $block ) {
				if ( 'core/query' === $block['blockName'] ) {
					break;
				}
				$text = trim( wp_strip_all_tags( $block['innerHTML'] ) );
				$this->assertSame( 'core/heading' === $block['blockName'], '' !== $text, "$key: $text" );
				if ( in_array( $block['blockName'], array( 'core/paragraph', 'core/list-item' ), true ) ) {
					$this->assertStringEndsWith( '?', $block['attrs']['placeholder'], $key );
					++$questions;
				}
			}
			$this->assertGreaterThan( 1, $questions, $key );
			$this->assertNotSame( '', $suggestion->description, $key );
		}
	}

	/**
	 * The editor offers what has the block type for the text of a page and names the post type.
	 */
	public function test_wordpress_offers_them_for_every_new_info_page(): void {
		$titles = array();
		foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
			if ( str_starts_with( $pattern['name'], 'intrapress/page-' ) ) {
				$this->assertSame( array( array( 'core/post-content' ), array( Post_Type::NAME ) ), array( $pattern['blockTypes'], $pattern['postTypes'] ) );
				$this->assertTrue( WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( $pattern['categories'][0] ) );
				$titles[] = $pattern['title'];
			}
		}
		$this->assertCount( 11, $titles );
		$this->assertSame( array_unique( $titles ), $titles, 'All of them stand in one choice there.' );
	}

	public function test_while_a_module_is_off_nothing_of_it_is_suggested(): void {
		update_option( Options::MODULE_NEWS, '0' );
		$this->reset();
		$this->assertCount( 11, self::all() );
		foreach ( self::all() as $key => $suggestion ) {
			$this->assertStringNotContainsString( 'wp:query', $suggestion->content, $key );
		}
		update_option( Options::MODULE_INFO_PAGES, '0' );
		$this->reset();
		$this->assertSame( array(), self::all() );
		$this->assertFalse( WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( Page_Set::Location->category() ) );
	}

	/**
	 * Adds a pattern as the editor does.
	 *
	 * @param string               $role     Role of whoever makes it.
	 * @param string               $title    Title.
	 * @param array<string, mixed> $post     More about the post.
	 * @param string               $category Category.
	 * @return int ID.
	 */
	private function pattern( string $role, string $title, array $post = array(), string $category = 'intrapress-info-location' ): int {
		$id = self::factory()->post->create(
			$post + array(
				'post_type'    => 'wp_block',
				'post_title'   => $title,
				'post_content' => '<!-- wp:paragraph --><p>Of this site</p><!-- /wp:paragraph -->',
				'post_author'  => self::factory()->user->create( array( 'role' => $role ) ),
			)
		);
		wp_set_object_terms( $id, $category, 'wp_pattern_category' );

		return $id;
	}

	public function test_patterns_of_this_site_are_suggested_as_well(): void {
		$this->pattern( 'administrator', 'Meeting Rooms' );
		$this->pattern( 'editor', 'First Aid', array( 'post_excerpt' => 'Who helps, and where.' ) );
		$this->pattern( 'editor', 'Of a department', array(), 'intrapress-info-department' );
		$this->pattern( 'editor', 'Of another category', array(), 'text' );
		$this->pattern( 'editor', 'A draft', array( 'post_status' => 'draft' ) );
		$this->pattern( 'editor', 'With a password', array( 'post_password' => 'secret' ) );
		$this->pattern( 'editor', '' );
		$this->assertSame( array( 'Overview', 'Getting Here and Parking', 'Canteen', 'Opening Hours', 'First Aid', 'Meeting Rooms' ), self::titles( Page_Set::Location ) );
		$first_aid = self::all()['wp_block/first-aid'];
		$this->assertSame( array( 'Who helps, and where.', '<!-- wp:paragraph --><p>Of this site</p><!-- /wp:paragraph -->' ), array( $first_aid->description, $first_aid->content ) );
	}

	/**
	 * An author may publish patterns in WordPress and choose any category for them.
	 */
	public function test_authors_suggest_nothing_to_others(): void {
		$own = $this->pattern( 'author', 'Of an author' );
		$this->assertTrue( user_can( (int) get_post( $own )->post_author, 'publish_posts' ) );
		$this->pattern( 'contributor', 'Of a contributor' );
		$this->pattern( 'subscriber', 'Of a subscriber' );
		$gone = $this->pattern( 'editor', 'Of an account that is gone' );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_author' => 0 ), array( 'ID' => $gone ) );
		clean_post_cache( $gone );
		$this->assertCount( 4, self::titles( Page_Set::Location ) );
	}

	public function test_a_theme_can_add_and_take_away_some(): void {
		$pattern = array(
			'title'      => 'Fire Safety',
			'categories' => array( 'text', Page_Set::Location->category() ),
			'content'    => '<!-- wp:paragraph --><p></p><!-- /wp:paragraph -->',
		);
		register_block_pattern( 'theme/fire-safety', $pattern + array( 'blockTypes' => array( 'core/post-content' ) ) );
		register_block_pattern( 'theme/part-of-a-page', $pattern );
		register_block_pattern( 'theme/for-posts', $pattern + array( 'blockTypes' => array( 'core/post-content' ), 'postTypes' => array( 'post' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		// One that WordPress does not offer either, and one that could not be told from others.
		register_block_pattern( 'theme/hidden', array( 'inserter' => false ) + $pattern + array( 'blockTypes' => array( 'core/post-content' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		register_block_pattern( 'theme/without-a-title', array( 'title' => ' ' ) + $pattern + array( 'blockTypes' => array( 'core/post-content' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		unregister_block_pattern( 'intrapress/page-canteen' );
		$this->assertSame( array( 'Overview', 'Getting Here and Parking', 'Opening Hours', 'Fire Safety' ), self::titles( Page_Set::Location ) );
	}
}
