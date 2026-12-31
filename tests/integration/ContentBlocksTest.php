<?php
/**
 * Tests of the blocks with what stands beside a news item.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Blocks\Content_Blocks;
use IntraPress\Blocks\Patterns;
use IntraPress\Blocks\Texts;
use IntraPress\News\Channels;
use IntraPress\News\Details;
use IntraPress\News\Post_Type;
use IntraPress\News\Sections;
use IntraPress\Options;
use IntraPress\Organization\Departments as Type;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\News;
use WP_Block_Patterns_Registry;
use WP_Block_Type_Registry;
use WP_UnitTestCase;

/**
 * Holds what the blocks say to whom, and that the lists of the editor are what the page shows.
 *
 * @covers \IntraPress\Blocks\Content_Blocks
 * @covers \IntraPress\Blocks\Texts
 * @covers \IntraPress\Blocks\Patterns
 * @covers \IntraPress\Blocks\Variations
 */
final class ContentBlocksTest extends WP_UnitTestCase {

	/**
	 * IDs of the departments and the location.
	 *
	 * @var array<string, int>
	 */
	private array $areas = array();

	/**
	 * ID of an item for Sales, for IT and for a location, in the name of Sales & Service.
	 *
	 * @var int
	 */
	private int $item;

	public function set_up(): void {
		parent::set_up();
		Sections::forget();
		$this->areas = array(
			'sales'   => Departments::add( 'Sales & Service' ),
			'it'      => Departments::add( 'IT' ),
			'hamburg' => Locations::add( array(), array( 'post_title' => 'Hamburg' ) ),
		);
		$this->item  = News::add( "department-{$this->areas['sales']}", array( "departments-{$this->areas['sales']}", "department-{$this->areas['it']}", "location-{$this->areas['hamburg']}" ), array( 'post_author' => 1 ) );
	}

	public function tear_down(): void {
		$this->reset( array() );
		Sections::forget();
		parent::tear_down();
		wp_cache_flush();
		$this->reset( array() );
	}

	/**
	 * Registers type and blocks again, as the next request does it.
	 *
	 * @param array<string, string> $options Options to store before.
	 */
	private function reset( array $options ): void {
		foreach ( $options as $name => $value ) {
			update_option( $name, $value );
		}
		Post_Type::register_type();
		foreach ( array_keys( Content_Blocks::texts() ) as $name ) {
			unregister_block_type( "intrapress/$name" );
		}
		Content_Blocks::register_types();
		foreach ( array_keys( $this->patterns() ) as $name ) {
			unregister_block_pattern( $name );
		}
		Patterns::add();
	}

	/**
	 * Returns the designs for lists of news. Those for info pages are left alone.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function patterns(): array {
		return array_filter( array_column( WP_Block_Patterns_Registry::get_instance()->get_all_registered(), null, 'name' ), static fn ( string $name ): bool => str_starts_with( $name, 'intrapress/news-' ), ARRAY_FILTER_USE_KEY );
	}

	/**
	 * Returns the text of a block for the current user.
	 *
	 * @param string $name       Name without `intrapress/`.
	 * @param int    $post_id    ID of the post it stands in.
	 * @param string $attributes Attributes as JSON.
	 * @return string
	 */
	private function text( string $name, int $post_id, string $attributes = '' ): string {
		$context = static fn ( array $context ): array => array( 'postId' => $post_id, 'postType' => get_post_type( $post_id ) ) + $context; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		add_filter( 'render_block_context', $context );
		$html    = do_blocks( "<!-- wp:intrapress/$name $attributes /-->" );
		remove_filter( 'render_block_context', $context );
		if ( '' !== $html ) {
			$this->assertStringStartsWith( "<div class=\"wp-block-intrapress-$name\">", $html );
		}

		return wp_strip_all_tags( $html );
	}

	/**
	 * Adds somebody who works in some places.
	 *
	 * @param array<string, int> ...$places Assignments.
	 * @return int ID.
	 */
	private function employee( array ...$places ): int {
		$user_id = self::factory()->user->create();
		foreach ( $places as $place ) {
			Assignments::add( $user_id, $place );
		}

		return $user_id;
	}

	public function test_everybody_who_sees_an_item_reads_its_sender(): void {
		wp_set_current_user( $this->employee( array( 'department' => $this->areas['it'] ) ) );
		$this->assertSame( 'From: Sales &amp; Service', $this->text( 'sender', $this->item ), 'Once.' );
		$this->assertSame( 'Sales &amp; Service', $this->text( 'sender', $this->item, '{"hasLabel":false}' ) );
	}

	/**
	 * An administrator may store HTML in a name, and an import stores what it finds.
	 */
	public function test_html_in_a_name_stays_text(): void {
		global $wpdb;
		$name    = 'R&D <script>alert( 1 )</script>';
		$channel = self::factory()->term->create( array( 'taxonomy' => Channels::NAME ) );
		foreach ( array( Channels::NAME => $channel, Type::NAME => $this->areas['sales'] ) as $taxonomy => $term_id ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two terms.
			$wpdb->update( $wpdb->terms, array( 'name' => $name ), array( 'term_id' => $term_id ) );
			clean_term_cache( $term_id, $taxonomy );
		}
		wp_set_object_terms( $this->item, array( $channel ), Channels::NAME );
		wp_set_current_user( Grants::administrator() );
		foreach ( array( 'sender', 'audience', 'news-channels' ) as $block ) {
			$text = $this->text( $block, $this->item );
			$this->assertStringContainsString( 'R&amp;D &lt;script&gt;alert( 1 )&lt;/script&gt;', $text, $block );
		}
	}

	/**
	 * Who else gets an item is not the business of its readers.
	 */
	public function test_a_reader_reads_only_the_audiences_they_belong_to(): void {
		$it       = array( 'department' => $this->areas['it'] );
		$hamburg  = array( 'department' => Departments::add( 'Purchasing' ), 'location' => $this->areas['hamburg'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One assignment.
		$expected = array(
			'For: IT'                       => array( $it ),
			'For: everybody at Hamburg'     => array( $hamburg ),
			'For: IT; everybody at Hamburg' => array( $it, $hamburg ),
		);
		foreach ( $expected as $text => $places ) {
			wp_set_current_user( $this->employee( ...$places ) );
			$this->assertSame( $text, $this->text( 'audience', $this->item ) );
		}
		$this->assertSame( 'IT; everybody at Hamburg', $this->text( 'audience', $this->item, '{"hasLabel":false}' ) );

		// Whoever may edit it sees all, whoever wrote it and works elsewhere none.
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( 'For: IT; Sales &amp; Service with sub-departments; everybody at Hamburg', $this->text( 'audience', $this->item ) );
		$author = $this->employee( array( 'department' => Departments::add( 'Kitchen' ) ) );
		wp_update_post( array( 'ID' => $this->item, 'post_author' => $author ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		wp_set_current_user( $author );
		$this->assertSame( 'From: Sales &amp; Service', $this->text( 'sender', $this->item ) );
		$this->assertSame( '', $this->text( 'audience', $this->item ) );
	}

	public function test_only_what_is_urgent_now_has_the_mark(): void {
		wp_set_current_user( $this->employee( array( 'department' => $this->areas['it'] ) ) );
		$at = static fn ( int $time ): string => Details::moment( time() + $time );
		foreach ( array(
			'Urgent' => new Details( true, false, $at( DAY_IN_SECONDS ) ),
			''       => new Details( true, false, $at( -DAY_IN_SECONDS ) ),
		) as $text => $details ) {
			$details->store( $this->item );
			$this->assertSame( $text, $this->text( 'news-urgent', $this->item ) );
		}
		( new Details( false, true ) )->store( $this->item );
		$this->assertSame( '', $this->text( 'news-urgent', $this->item ) );
	}

	public function test_an_item_says_until_when_it_is_current_in_the_time_of_the_site(): void {
		update_option( 'timezone_string', 'Asia/Tokyo' );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
		wp_set_current_user( $this->employee( array( 'department' => $this->areas['it'] ) ) );
		$this->assertSame( '', $this->text( 'news-end', $this->item ) );
		foreach ( array(
			'2199-12-31 22:30:00' => 'Current until 2200-01-01, 07:30',
			'2020-06-30 10:00:00' => 'No longer current since 2020-06-30, 19:00',
		) as $end => $text ) {
			( new Details( false, false, $end ) )->store( $this->item );
			$this->assertSame( $text, $this->text( 'news-end', $this->item ) );
		}
	}

	public function test_the_channels_of_an_item_stand_there_while_the_site_has_some(): void {
		wp_set_current_user( $this->employee( array( 'department' => $this->areas['it'] ) ) );
		$this->assertSame( '', $this->text( 'news-channels', $this->item ) );
		foreach ( array( 'Tips & Tricks', 'IT Notices' ) as $name ) {
			wp_set_object_terms( $this->item, array( self::factory()->term->create( array( 'taxonomy' => Channels::NAME, 'name' => $name ) ) ), Channels::NAME, true ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One channel.
		}
		$this->assertSame( 'Channels: IT Notices, Tips &amp; Tricks', $this->text( 'news-channels', $this->item ) );
		$this->assertSame( 'IT Notices, Tips &amp; Tricks', $this->text( 'news-channels', $this->item, '{"hasLabel":false}' ) );
		$this->reset( array( Options::NEWS_CHANNELS => '0' ) );
		$this->assertSame( '', $this->text( 'news-channels', $this->item ) );
	}

	/**
	 * A block can name any post, and the editor asks for a block with the ID of one.
	 */
	public function test_no_block_says_anything_about_an_item_somebody_does_not_see(): void {
		$details = new Details( true, false, Details::moment( time() + DAY_IN_SECONDS ) );
		$details->store( $this->item );
		wp_set_object_terms( $this->item, array( self::factory()->term->create( array( 'taxonomy' => Channels::NAME ) ) ), Channels::NAME );
		$names = array_keys( Content_Blocks::texts() );
		wp_set_current_user( Grants::administrator() );
		foreach ( $names as $name ) {
			$this->assertNotSame( '', $this->text( $name, $this->item ), $name );
		}
		$post   = self::factory()->post->create();
		$others = array( 0, $this->employee( array( 'department' => Departments::add( 'Kitchen' ) ) ), self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		foreach ( $others as $user_id ) {
			wp_set_current_user( $user_id );
			foreach ( $names as $name ) {
				$this->assertSame( '', $this->text( $name, $this->item ), $name );
				$this->assertSame( '', $this->text( $name, $post ), $name );
				$this->assertSame( '', $this->text( $name, 0 ), $name );
			}
		}
		$this->assertSame( '', Texts::sender( array( $this->item ) ) );
	}

	/**
	 * Returns the variations of the Query Loop that the plugin adds.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	private function variations(): array {
		$registry = WP_Block_Type_Registry::get_instance()->get_registered( 'core/query' );

		return array_column( array_filter( $registry->get_variations(), static fn ( array $variation ): bool => str_starts_with( $variation['name'], 'intrapress/' ) ), null, 'name' );
	}

	/**
	 * Returns a variation as it is stored in a page.
	 *
	 * @param array<mixed> $blocks Blocks as in `innerBlocks`.
	 * @return string
	 */
	private function stored( array $blocks ): string {
		$html = '';
		foreach ( $blocks as $block ) {
			list( $name, $attributes, $inner ) = $block + array( '', array(), array() );
			$this->assertTrue( WP_Block_Type_Registry::get_instance()->is_registered( $name ), $name );
			$html .= "<!-- wp:$name " . wp_json_encode( (object) array_diff_key( $attributes, array( 'content' => '' ) ) ) . ' -->' . ( $attributes['content'] ?? '' ) . $this->stored( $inner ) . "<!-- /wp:$name -->";
		}

		return $html;
	}

	public function test_the_editor_offers_a_list_for_each_section(): void {
		wp_set_current_user( $this->employee( array( 'department' => $this->areas['it'] ) ) );
		$everybody = News::add( post: array( 'post_title' => 'For all' ) );
		$urgent    = News::add( 'organization', array( "department-{$this->areas['it']}" ), array( 'post_title' => 'Fire drill' ), new Details( true, false, Details::moment( time() + DAY_IN_SECONDS ) ) );
		wp_set_object_terms( $everybody, array( self::factory()->term->create( array( 'taxonomy' => Channels::NAME ) ) ), Channels::NAME );
		$found = $this->variations();
		$this->assertSame( array( 'intrapress/news-urgent', 'intrapress/news-organization', 'intrapress/news-own-area', 'intrapress/news-channel', 'intrapress/news-area' ), array_keys( $found ) );

		$expected = array(
			'intrapress/news-urgent'       => array( 'Fire drill' ),
			'intrapress/news-organization' => array( 'For all' ),
			'intrapress/news-own-area'     => array( 'Fire drill', 'News item' ),
			'intrapress/news-channel'      => array(),
			'intrapress/news-area'         => array(),
		);
		foreach ( $found as $name => $variation ) {
			Sections::forget();
			$this->assertSame( $name, $variation['attributes']['namespace'] );
			$this->assertStringNotContainsString( 'intrapress_channel', (string) wp_json_encode( $variation ), 'Such a block would be hidden.' );
			$html = do_blocks( $this->stored( array( array( 'core/query', array( 'queryId' => 1 ) + $variation['attributes'], $variation['innerBlocks'] ) ) ) );
			preg_match_all( '~<h3 class="wp-block-post-title"><a [^>]*>(.*?)</a></h3>~', $html, $titles );
			$this->assertSame( $expected[ $name ], $titles[1], $name );
			$this->assertStringContainsString( (string) $variation['innerBlocks'][0][1]['content'], $html );
			$this->assertStringContainsString( '<!-- wp:core/query-no-results', $this->stored( $variation['innerBlocks'] ), "$name: a heading alone says nothing in the editor, and on the page if the plugin is deactivated." );
			$this->assertSame( array() === $titles[1], (bool) preg_match( '/There is nothing new for you (in this channel|from this area) at the moment\./', $html ), $name );
			$this->assertSame( 'intrapress/news-own-area' === $name ? 2 : 0, substr_count( $html, 'For: IT' ), "$name: only what is not for everybody says for whom it is." );
			if ( 'intrapress/news-own-area' === $name ) {
				$this->assertGreaterThan( strpos( $html, 'Fire drill' ), strpos( $html, '<strong>Urgent</strong>' ), 'After its title, or a screen reader that goes from heading to heading leaves it out.' );
			}
		}
		$this->assertGreaterThan( 0, $urgent );
	}

	/**
	 * Several lists stand on a home page. WordPress would show 55 words of each item.
	 */
	public function test_a_list_shows_only_the_beginning_of_an_item(): void {
		wp_set_current_user( $this->employee( array( 'department' => $this->areas['it'] ) ) );
		News::add( post: array( 'post_content' => implode( ' ', array_map( static fn ( int $number ): string => "word$number", range( 1, 90 ) ) ) ) );
		$list = $this->variations()['intrapress/news-organization'];
		$show = fn (): string => do_blocks( $this->stored( array( array( 'core/query', array( 'queryId' => 1 ) + $list['attributes'], $list['innerBlocks'] ) ) ) );
		$this->assertStringContainsString( ' word25&hellip;', $show() );
		$this->assertStringNotContainsString( 'word26', $show() );
		// Japanese has no spaces between words.
		$type                                  = $GLOBALS['wp_locale']->word_count_type;
		$GLOBALS['wp_locale']->word_count_type = 'characters_excluding_spaces';
		try {
			$this->assertStringContainsString( '"excerptLength":50', $this->stored( $this->variations()['intrapress/news-organization']['innerBlocks'] ) );
		} finally {
			$GLOBALS['wp_locale']->word_count_type = $type;
		}
	}

	/**
	 * The editor offers other designs for a list: those that name its variation, and if there are none, those for posts. It keeps the type and the variation of the list and takes the rest from the pattern. So a pattern without the section would make a list with all news of it.
	 */
	public function test_each_list_has_designs_that_leave_it_what_it_is(): void {
		wp_set_current_user( $this->employee( array( 'department' => $this->areas['it'] ) ) );
		News::add( post: array( 'post_title' => 'For all' ) );
		$patterns = $this->patterns();
		$names    = array();
		foreach ( $this->variations() as $name => $variation ) {
			$found = array_filter( $patterns, static fn ( array $pattern ): bool => array( "core/query/$name" ) === $pattern['blockTypes'] );
			$this->assertSame( array( "$name-full", "$name-titles" ), array_keys( $found ) );
			$names = array( ...$names, ...array_keys( $found ) );
			foreach ( $found as $key => $pattern ) {
				list( $list ) = parse_blocks( $pattern['content'] );
				$this->assertSame( 'core/query', $list['blockName'] );
				$this->assertSame( array( $name, $variation['attributes']['query'] ), array( $list['attrs']['namespace'], $list['attrs']['query'] ), $key );
				$this->assertSame( 'intrapress/news-area' !== $name, str_contains( $pattern['content'], '<!-- wp:intrapress/sender /-->' ), "$key: all news of an area have the same sender." );
				$this->assertSame( str_ends_with( $key, '-full' ), str_contains( $pattern['content'], '<!-- wp:post-excerpt {"excerptLength":25} /-->' ), $key );
			}
		}
		$this->assertSame( array_keys( $patterns ), $names, 'Each belongs to a list.' );

		$html = do_blocks( $patterns['intrapress/news-organization-titles']['content'] );
		$this->assertStringContainsString( 'For all', $html );
		$this->assertStringContainsString( 'From: Organization', $html );
		$this->assertStringNotContainsString( 'News item', $html, 'That one is for some areas.' );
	}

	public function test_while_channels_or_the_module_are_off_nothing_of_them_is_offered(): void {
		$inserter = static fn (): array => array_map( static fn ( string $name ): mixed => WP_Block_Type_Registry::get_instance()->get_registered( "intrapress/$name" )->supports['inserter'] ?? true, array_keys( Content_Blocks::texts() ) );
		$this->assertSame( array_fill( 0, 5, true ), $inserter() );
		$this->reset( array( Options::NEWS_CHANNELS => '0' ) );
		$this->assertArrayNotHasKey( 'intrapress/news-channel', $this->variations() );
		$this->assertCount( 4, $this->variations() );
		$this->assertCount( 8, $this->patterns() );
		$this->reset( array( Options::MODULE_NEWS => '0' ) );
		$this->assertSame( array(), $this->variations() );
		$this->assertSame( array(), $this->patterns() );
		$this->assertSame( array( true, true, false, false, false ), $inserter(), 'Info pages have a sender and an audience as well.' );
		$this->reset( array( Options::MODULE_INFO_PAGES => '0' ) );
		$this->assertSame( array_fill( 0, 5, false ), $inserter() );
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( '', $this->text( 'sender', $this->item ) );
		update_option( Options::MODULE_NEWS, '1' );
	}

	/**
	 * The script needs the packages it takes from `wp`, or it works only where another one has loaded them.
	 */
	/**
	 * `blocks.js` knows by this value that a list stands in a design, and `preview-of-lists.test.js` holds that. If WordPress gave it another name, each design would show a sentence in place of items.
	 */
	public function test_wordpress_still_tells_its_designs_by_the_value_the_script_reads(): void {
		$name = 'previewPostType';
		$this->assertContains( $name, WP_Block_Type_Registry::get_instance()->get_registered( 'core/post-template' )->uses_context );
		$this->assertStringContainsString( $name, (string) file_get_contents( ABSPATH . WPINC . '/js/dist/block-library.min.js' ) );
	}

	public function test_the_script_names_every_package_it_uses(): void {
		$script = (string) file_get_contents( \IntraPress\PLUGIN_DIR . '/assets/js/blocks.js' );
		preg_match_all( '/\bwp\.([a-zA-Z0-9]+)/', $script, $used );
		$packages = array_map( static fn ( string $name ): string => 'wp-' . strtolower( (string) preg_replace( '/[A-Z]/', '-$0', $name ) ), array_unique( $used[1] ) );
		$needed   = wp_scripts()->registered[ Content_Blocks::SCRIPT ]->deps;
		$this->assertSame( array(), array_diff( $packages, $needed ) );
		$type = get_post_type_object( Post_Type::NAME );
		$this->assertStringContainsString( "'/{$type->rest_namespace}/{$type->rest_base}?'", $script, 'The address of the preview.' );
		// The store of the REST API has no name in `wp`.
		$this->assertSame( array( 'wp-core-data' ), array_values( array_diff( $needed, $packages ) ) );
	}

	/**
	 * WordPress makes the class for the colors of a block from the parsed block, once for the styles and once for the HTML.
	 */
	public function test_a_block_with_colors_of_its_own_keeps_them(): void {
		$group = '<!-- wp:group {"settings":{"color":{"palette":{"custom":[{"slug":"brand","color":"#123456","name":"Brand"}]}}}} --><div class="wp-block-group"><!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph --></div><!-- /wp:group -->';
		foreach ( array( $group, "<!-- wp:columns --><div class=\"wp-block-columns\">$group</div><!-- /wp:columns -->" ) as $blocks ) {
			$this->assertStringContainsString( _wp_get_presets_class_name( parse_blocks( $group )[0] ), do_blocks( $blocks ) );
		}
	}
}
