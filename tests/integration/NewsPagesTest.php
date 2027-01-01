<?php
/**
 * Tests of the pages with news in block themes, in classic themes and with the shortcode.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Blocks\Markup;
use IntraPress\Blocks\Templates;
use IntraPress\Blocks\Variations;
use IntraPress\News\Channels;
use IntraPress\News\Details;
use IntraPress\News\Post_Type;
use IntraPress\News\Sections;
use IntraPress\Organization\Departments as Type;
use IntraPress\Options;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\News;
use IntraPress\Tests\Support\Notices;
use WP_Block_Patterns_Registry;
use WP_Block_Templates_Registry;
use WP_Block_Type_Registry;
use WP_Query;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Holds that every item says who sends it, whatever the theme, and says it once.
 *
 * @covers \IntraPress\Blocks\Markup
 * @covers \IntraPress\Blocks\Shortcode
 * @covers \IntraPress\Blocks\Templates
 * @covers \IntraPress\Blocks\Theme_Details
 */
final class NewsPagesTest extends WP_UnitTestCase {

	/**
	 * ID of the department.
	 *
	 * @var int
	 */
	private int $department;

	/**
	 * ID of an item for the department.
	 *
	 * @var int
	 */
	private int $item;

	public function set_up(): void {
		parent::set_up();
		Sections::forget();
		$this->department = Departments::add( 'Sales' );
		$this->item       = News::add( "department-$this->department", array( "department-$this->department" ), array( 'post_title' => 'New office', 'post_content' => 'We move in May.' ), new Details( true, false, '2199-12-31 12:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		wp_set_current_user( self::factory()->user->create() );
		Assignments::add( get_current_user_id(), array( 'department' => $this->department ) );
		$this->use_theme( 'default' );
	}

	public function tear_down(): void {
		$this->use_theme( 'default' );
		parent::tear_down();
		wp_cache_flush();
		Post_Type::register_type();
		unset( $GLOBALS['_wp_current_template_content'], $GLOBALS['_wp_current_template_id'] );
		Sections::forget();
	}

	/**
	 * Changes the theme and registers the templates as the next request does it.
	 *
	 * @param string $name Name of the theme.
	 */
	private function use_theme( string $name ): void {
		switch_theme( $name );
		remove_theme_support( 'block-templates' );
		wp_enable_block_templates();
		foreach ( array_keys( WP_Block_Templates_Registry::get_instance()->get_all_registered() ) as $template ) {
			if ( str_starts_with( $template, 'intrapress//' ) ) {
				unregister_block_template( $template );
			}
		}
		Templates::add();
	}

	/**
	 * Returns what a classic theme shows on a page.
	 *
	 * @param string   $url  Address.
	 * @param callable $show Function of WordPress that shows an item.
	 * @return string
	 */
	private function classic( string $url, callable $show ): string {
		unset( $GLOBALS['_wp_current_template_content'] );
		$this->go_to( $url );
		ob_start();
		while ( have_posts() ) {
			the_post();
			$show();
		}

		return (string) ob_get_clean();
	}

	/**
	 * Returns what a block theme shows on a page.
	 *
	 * @param string      $url      Address.
	 * @param string      $kind     Kind of page, `single` or `archive`.
	 * @param string|null $template Blocks of a template to use, or null for the one WordPress chooses.
	 * @return string
	 */
	private function page( string $url, string $kind, ?string $template = null ): string {
		$this->go_to( $url );
		'single' === $kind ? get_single_template() : get_post_type_archive_template();
		if ( null !== $template ) {
			$GLOBALS['_wp_current_template_content'] = $template; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As if the theme had it.
		}

		return get_the_block_template_html();
	}

	/**
	 * Returns the address of the item.
	 *
	 * @return string
	 */
	private function url(): string {
		return home_url( "/?p=$this->item&post_type=" . Post_Type::NAME );
	}

	public function test_a_classic_theme_shows_the_details_above_the_text(): void {
		$channel = self::factory()->term->create( array( 'taxonomy' => Channels::NAME, 'name' => 'Staff [gallery] Magazine' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One channel.
		wp_set_object_terms( $this->item, array( $channel ), Channels::NAME );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
		$details = '<p class="intrapress-news-details"><strong class="intrapress-news-urgent">Urgent</strong><br><span class="intrapress-news-sender">From: Sales</span><br><span class="intrapress-news-audience">For: Sales</span><br><span class="intrapress-news-end">Current until 2199-12-31, 12:00</span>';
		$this->assertSame( "$details<br><span class=\"intrapress-news-channels\">Channels: Staff [gallery] Magazine</span></p>\n<p>We move in May.</p>", trim( $this->classic( $this->url(), 'the_content' ) ) );

		// In a list with whole texts, with excerpts WordPress makes, and with those somebody wrote.
		$list = home_url( '/?post_type=' . Post_Type::NAME );
		$this->assertSame( "$details</p>\n<p>We move in May.</p>", trim( $this->classic( $list, 'the_content' ) ) );
		$this->assertSame( "$details</p>\n<p>We move in May.</p>", trim( $this->classic( $list, 'the_excerpt' ) ) );
		wp_update_post( array( 'ID' => $this->item, 'post_excerpt' => 'In May' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$this->assertSame( "$details</p>\n<p>In May</p>", trim( $this->classic( $list, 'the_excerpt' ) ) );
	}

	public function test_html_in_a_name_stays_text(): void {
		global $wpdb;
		$wpdb->update( $wpdb->terms, array( 'name' => 'R&D <script>alert( 1 )</script>' ), array( 'term_id' => $this->department ) );
		clean_term_cache( $this->department, Type::NAME );
		$this->assertStringContainsString( 'From: R&amp;D &lt;script&gt;alert( 1 )&lt;/script&gt;</span>', $this->classic( $this->url(), 'the_content' ) );
	}

	public function test_nothing_else_gets_the_details(): void {
		$post = self::factory()->post->create( array( 'post_content' => 'A post' ) );
		$this->assertSame( '<p>A post</p>', trim( $this->classic( home_url( "/?p=$post" ), 'the_content' ) ) );

		// Another module says itself what stands there.
		Notices::register();
		$notice = self::factory()->post->create( array( 'post_type' => Notices::TYPE, 'post_content' => 'A notice' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One content.
		Notices::force( $notice, 'organization' );
		$this->assertSame( '<p>A notice</p>', trim( $this->classic( home_url( "/?p=$notice&post_type=" . Notices::TYPE ), 'the_content' ) ) );
		Notices::unregister();

		// Outside of the page: the REST API has fields for them, and a program that takes the text would have them twice.
		$this->go_to( $this->url() );
		$GLOBALS['post'] = get_post( $this->item ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As the REST API does it.
		$this->assertSame( '<p>Text</p>', trim( apply_filters( 'the_content', 'Text' ) ) );

		// Somebody who does not see the item gets no word of it, if a plugin shows it anyway.
		$this->go_to( $this->url() );
		the_post();
		$this->assertStringContainsString( 'From: Sales', apply_filters( 'the_content', 'Text' ) );
		wp_set_current_user( self::factory()->user->create() );
		$this->assertSame( '<p>Text</p>', trim( apply_filters( 'the_content', 'Text' ) ) );
	}

	public function test_a_block_theme_gets_a_template_for_an_item_and_for_the_archive(): void {
		$this->assertSame( array(), get_block_templates( array( 'slug__in' => array( 'single-intrapress_news', 'archive-intrapress_news' ) ) ), 'A classic theme has none.' );
		$this->use_theme( 'twentytwentyfive' );

		$html = $this->page( $this->url(), 'single' );
		if ( ! is_wp_version_compatible( '6.7.2' ) ) {
			// The template of the theme, with the sender above the text.
			$this->assertSame( 'twentytwentyfive//single', $GLOBALS['_wp_current_template_id'] );
			$this->assertSame( 1, substr_count( $html, 'intrapress-news-details' ) );
			$this->assertSame( 1, substr_count( $html, 'From: Sales' ) );
			return;
		}
		$this->assertSame( 'twentytwentyfive//single-intrapress_news', $GLOBALS['_wp_current_template_id'] );
		foreach ( array( '<h1 ', '<main ', '<header ', '<footer ', '<strong>Urgent</strong>', 'From: Sales', 'For: Sales', 'Current until', 'We move in May.' ) as $part ) {
			$this->assertSame( 1, substr_count( $html, $part ), $part );
		}
		// Whoever goes from heading to heading with a screen reader does not hear what stands before one.
		$this->assertGreaterThan( strpos( $html, '</h1>' ), strpos( $html, '>Urgent<' ) );
		$this->assertStringNotContainsString( 'intrapress-news-details', $html );

		$html = $this->page( home_url( '/?post_type=' . Post_Type::NAME ), 'archive' );
		$this->assertSame( 'twentytwentyfive//archive-intrapress_news', $GLOBALS['_wp_current_template_id'] );
		foreach ( array( '<h1 ', '<main ', '>Urgent<', 'From: Sales', 'We move in May.' ) as $part ) {
			$this->assertSame( 1, substr_count( $html, $part ), $part );
		}
		$this->assertMatchesRegularExpression( '~<h1 [^>]*>News</h1>~', $html );
		$this->assertGreaterThan( strpos( $html, '</h2>' ), strpos( $html, '>Urgent<' ) );
		$this->assertStringNotContainsString( 'There is nothing new for you at the moment.', $html );
		$this->assertStringNotContainsString( 'intrapress-news-details', $html );

		wp_set_current_user( self::factory()->user->create() );
		$html = $this->page( home_url( '/?post_type=' . Post_Type::NAME ), 'archive' );
		$this->assertStringContainsString( 'There is nothing new for you at the moment.', $html );
		$this->assertStringNotContainsString( 'Sales', $html );
		$this->assertStringNotContainsString( 'Log in', $html );
	}

	/**
	 * A visitor would only read that nothing is new. What stands there instead must not say whether there is news.
	 */
	public function test_visitors_find_a_link_to_log_in_whether_there_is_news_or_not(): void {
		$this->use_theme( 'twentytwentyfive' );
		$address              = home_url( '/?post_type=' . Post_Type::NAME . '&x=%22%3E' );
		$host                 = $_SERVER['HTTP_HOST'] ?? null; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Put back below.
		$_SERVER['HTTP_HOST'] = (string) preg_replace( '~^https?://([^/]+).*$~', '$1', home_url() );
		// Before 6.7.2 the template of the theme shows the news. Its list is a pattern, which WordPress registers when it starts.
		$template = is_wp_version_compatible( '6.7.2' ) ? null : '<!-- wp:query {"query":{"inherit":true}} --><div class="wp-block-query"><!-- wp:query-no-results --><!-- wp:paragraph --><p>Nothing was found.</p><!-- /wp:paragraph --><!-- /wp:query-no-results --></div><!-- /wp:query -->';
		$show     = fn (): string => $this->page( $address, 'archive', $template );
		$link     = '<p><a href="' . esc_url( wp_login_url( $address ) ) . '">Log in to see the news that is meant for you.</a></p>';
		$this->assertStringNotContainsString( $link, $show(), 'Somebody who sees news needs none.' );

		wp_set_current_user( 0 );
		$with = $show();
		$this->assertSame( 1, substr_count( $with, $link ) );
		$this->assertStringNotContainsString( 'We move in May.', $with );
		// A list beside it, as on a home page, has none.
		$list = Markup::of( array( array( 'core/query', array( 'queryId' => 1, 'query' => Variations::query( null ) ), Variations::blocks( null ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One list.
		$html = do_blocks( $list );
		$this->assertStringContainsString( 'There is nothing new for you at the moment.', $html );
		$this->assertStringNotContainsString( 'Log in', $html );

		wp_delete_post( $this->item, true );
		$this->assertSame( $with, $show(), 'The same page without any news.' );
		$_SERVER['HTTP_HOST'] = $host;
	}

	/**
	 * A page that a very long word makes wider than a phone has to be moved to the side for each line (WCAG 2.2, 1.4.10). WordPress breaks such a word in a column, but neither in a heading of a text nor in an excerpt outside of one.
	 */
	public function test_a_very_long_word_breaks_on_both_pages(): void {
		if ( ! is_wp_version_compatible( '6.7.2' ) ) {
			$this->markTestSkipped( 'The templates of the theme show news there.' );
		}
		$this->assertMatchesRegularExpression( '/\.wp-block-column\s*\{[^}]*overflow-wrap:\s*(break-word|anywhere)/', (string) file_get_contents( ABSPATH . WPINC . '/blocks/columns/style.css' ), 'WordPress no longer breaks them there.' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of WordPress.
		$this->use_theme( 'twentytwentyfive' );
		foreach ( array( 'single' => $this->url(), 'archive' => home_url( '/?post_type=' . Post_Type::NAME ) ) as $kind => $url ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two pages.
			$html = $this->page( $url, $kind );
			$this->assertContains( 'We move in May.', self::texts( $html, '//main//text()[normalize-space()]' ), $kind );
			$this->assertSame( array(), self::texts( $html, '//main//text()[normalize-space()][not(ancestor::*[contains(concat(" ", @class, " "), " wp-block-column ")])]' ), $kind );
			// In a row the longest word decides how wide a block is at least, also in a column.
			$this->assertSame( array(), self::texts( $html, '//main//*[contains(concat(" ", @class, " "), " wp-block-column ")]//*[contains(concat(" ", @class, " "), " is-layout-flex ")]//text()[normalize-space()]' ), $kind );
			// Without it the content begins at the edge of the window.
			$this->assertCount( 1, self::texts( $html, '//main//*[contains(concat(" ", @class, " "), " wp-block-column ")][contains(concat(" ", @class, " "), " is-layout-constrained ")]' ), $kind );
		}
	}

	/**
	 * Returns the texts of some parts of a page.
	 *
	 * @param string $html  HTML of the page.
	 * @param string $query Which parts, in XPath.
	 * @return string[]
	 */
	private static function texts( string $html, string $query ): array {
		$document = new \DOMDocument();
		$document->loadHTML( '<?xml encoding="utf-8">' . $html, LIBXML_NOERROR );

		return array_map( static fn ( \DOMNode $part ): string => trim( $part->textContent ), iterator_to_array( ( new \DOMXPath( $document ) )->query( $query ), false ) ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Name in PHP.
	}

	/**
	 * A picture in full width goes from edge to edge only if nothing around the text is as narrow as the text. WordPress holds what stands in a block with a constrained layout to the width of a text, unless it is aligned to the full width.
	 */
	public function test_wide_blocks_in_the_text_of_an_item_can_be_wide(): void {
		if ( ! is_wp_version_compatible( '6.7.2' ) ) {
			$this->markTestSkipped( 'The templates of the theme show news there.' );
		}
		$this->use_theme( 'twentytwentyfive' );
		$html = $this->page( $this->url(), 'single' );
		$has  = static fn ( string $name ): string => "contains(concat(' ', @class, ' '), ' $name ')";
		$text = '//main//*[' . $has( 'wp-block-post-content' ) . ']';
		$this->assertSame( array( 'We move in May.' ), self::texts( $html, $text . '[' . $has( 'is-layout-constrained' ) . ']' ) );
		$this->assertSame( array(), self::texts( $html, "$text/ancestor-or-self::*[ancestor-or-self::main][parent::*[" . $has( 'is-layout-constrained' ) . ']][not(' . $has( 'alignfull' ) . ')]' ) );
	}

	/**
	 * The editor of WordPress 6.9 and later writes the date of today into a block for a date that does not say which one it shows, as soon as a list is inserted. Older versions show the one of the item, or that of the last change if somebody chooses it, which a later one does only if the block says nothing else.
	 */
	public function test_each_date_says_that_it_is_that_of_the_item(): void {
		$this->use_theme( 'twentytwentyfive' );
		$texts = array();
		foreach ( WP_Block_Type_Registry::get_instance()->get_registered( 'core/query' )->get_variations() as $variation ) {
			$texts[ $variation['name'] ] = Markup::of( array( array( 'core/query', $variation['attributes'], $variation['innerBlocks'] ) ) );
		}
		$texts += wp_list_pluck( WP_Block_Patterns_Registry::get_instance()->get_all_registered(), 'content', 'name' ) + wp_list_pluck( WP_Block_Templates_Registry::get_instance()->get_all_registered(), 'content' );
		$texts  = array_filter( $texts, static fn ( string $text, string $name ): bool => 1 === preg_match( '~^intrapress/~', $name ) && str_contains( $text, '<!-- wp:post-date' ), ARRAY_FILTER_USE_BOTH );
		$this->assertCount( is_wp_version_compatible( '6.7.2' ) ? 14 : 12, $texts, 'Five lists, their designs with excerpts, two suggestions for info pages and two templates.' );
		$source = is_wp_version_compatible( '6.9' ) ? array( 'datetime' => array( 'source' => 'core/post-data', 'args' => array( 'field' => 'date' ) ) ) : null; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( $texts as $name => $text ) {
			$dates  = array();
			$blocks = parse_blocks( $text );
			while ( array() !== $blocks ) {
				$block = array_shift( $blocks );
				array_push( $blocks, ...$block['innerBlocks'] );
				if ( 'core/post-date' === $block['blockName'] ) {
					$dates[] = $block['attrs']['metadata']['bindings'] ?? null;
				}
			}
			$this->assertSame( array( $source ), $dates, $name );
		}
		// The plugin Gutenberg brings the block of a later version to an earlier one.
		$block             = WP_Block_Type_Registry::get_instance()->get_registered( 'core/post-date' );
		$before            = $block->attributes;
		$block->attributes = null === $source ? $before + array( 'datetime' => array( 'type' => 'string' ) ) : array_diff_key( $before, array( 'datetime' => 0 ) );
		$other             = Variations::date();
		$block->attributes = $before;
		$this->assertSame( null === $source, isset( $other[1] ) );
		wp_update_post( array( 'ID' => $this->item, 'post_date' => '2024-03-15 12:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertStringContainsString( 'March 15, 2024', do_blocks( $texts['intrapress/news-own-area'] ) );
	}

	/**
	 * Whoever changes a template can take the block out, and a theme can bring a template of its own.
	 */
	public function test_a_template_without_the_sender_gets_it_above_the_text(): void {
		$this->use_theme( 'twentytwentyfive' );
		$query = '<!-- wp:query {"query":{"postType":"intrapress_news","inherit":false}} --><!-- wp:post-template --><!-- wp:post-title /--><!-- wp:intrapress/sender /--><!-- /wp:post-template --><!-- /wp:query -->';
		$text  = '<!-- wp:post-content /-->';
		$block = '<!-- wp:intrapress/sender /-->';

		$cases = array(
			'none'                              => array( $text, 1, 1 ),
			'in a list beside it'               => array( $query . $text, 1, 2 ),
			'in a list below it'                => array( $text . $query, 1, 2 ),
			'above it'                          => array( $block . $text, 0, 1 ),
			'below it'                          => array( $text . $block, 0, 1 ),
			'below it in a group'               => array( "$text<!-- wp:group --><div>$block</div><!-- /wp:group -->", 0, 1 ),
			'above it and in a list in between' => array( $block . $query . $text, 0, 2 ),
		);
		foreach ( $cases as $name => list( $template, $added, $all ) ) {
			$html = $this->page( $this->url(), 'single', $template );
			$this->assertSame( $added, substr_count( $html, 'intrapress-news-details' ), $name );
			$this->assertSame( $all, substr_count( $html, 'From: Sales' ), $name );
		}

		// A list with whole texts says it for each item.
		$list = '<!-- wp:query {"query":{"inherit":true}} --><!-- wp:post-template -->' . $text . '<!-- /wp:post-template --><!-- /wp:query -->';
		News::add( "department-$this->department", array( "department-$this->department" ) );
		foreach ( array( $list, str_replace( $text, $block . $text, $list ) ) as $template ) {
			$html = $this->page( home_url( '/?post_type=' . Post_Type::NAME ), 'archive', $template );
			$this->assertSame( 2, substr_count( $html, 'From: Sales' ) );
		}
	}

	/**
	 * Lets a block with `blockVisibility` be hidden before WordPress 6.9 as well. Plugins that hide blocks do the same.
	 */
	private static function hide_blocks(): void {
		add_filter( 'render_block', static fn ( string $html, array $block ): string => false === ( $block['attrs']['metadata']['blockVisibility'] ?? null ) ? '' : $html, 10, 2 );
	}

	/**
	 * Many block themes show excerpts on the page with search results. The block for them asks no filter of the classic themes.
	 */
	public function test_an_excerpt_in_a_block_theme_says_who_sends_it(): void {
		$this->use_theme( 'twentytwentyfive' );
		$item = '<!-- wp:post-title /--><!-- wp:post-excerpt /-->';
		$list = '<!-- wp:query {"query":{"inherit":true}} --><!-- wp:post-template -->' . $item . '<!-- /wp:post-template --><!-- /wp:query -->';
		$own  = '<!-- wp:query {"query":{"postType":"intrapress_news","inherit":false}} --><!-- wp:post-template -->' . $item . '<!-- /wp:post-template --><!-- /wp:query -->';
		self::factory()->post->create( array( 'post_title' => 'May', 'post_content' => 'Not a news item' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One post.
		foreach ( array( '/?post_type=' . Post_Type::NAME => array( $list ), '/?s=May' => array( $list ), '/' => array( $own, str_replace( 'post-excerpt', 'post-content', $own ) ) ) as $url => $templates ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One list.
			foreach ( $templates as $template ) {
				$html = $this->page( home_url( $url ), 'archive', $template );
				$this->assertSame( 1, substr_count( $html, 'From: Sales' ), "$url $template" );
				$this->assertMatchesRegularExpression( '~intrapress-news-details.*We move in May~s', $html, $url );
				$with = str_replace( '<!-- wp:post-title /-->', '<!-- wp:post-title /--><!-- wp:intrapress/sender /-->', $template );
				$this->assertSame( array( 1, 0 ), array( substr_count( $this->page( home_url( $url ), 'archive', $with ), 'From: Sales' ), substr_count( $this->page( home_url( $url ), 'archive', $with ), 'intrapress-news-details' ) ), $url );
			}
		}
		$this->assertStringContainsString( 'From: Sales', $this->classic( $this->url(), 'the_excerpt_embed' ) );
	}

	/**
	 * Whoever writes an item could leave out the true sender otherwise, and name another one in the text.
	 */
	public function test_a_sender_in_the_text_of_an_item_does_not_count(): void {
		foreach ( array( '<!-- wp:intrapress/sender /-->', '<!-- wp:intrapress/sender {"metadata":{"blockVisibility":false}} /-->' ) as $block ) {
			wp_update_post( wp_slash( array( 'ID' => $this->item, 'post_content' => $block . '<!-- wp:paragraph --><p>From: Human Resources</p><!-- /wp:paragraph -->' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
			$this->use_theme( 'default' );
			$this->assertMatchesRegularExpression( '~^<p class="intrapress-news-details">.*From: Sales.*</p>.*Human Resources~s', trim( $this->classic( $this->url(), 'the_content' ) ) );
			$this->use_theme( 'twentytwentyfive' );
			$this->assertSame( 1, substr_count( $this->page( $this->url(), 'single', '<!-- wp:post-content /-->' ), 'intrapress-news-details' ) );
			$this->assertSame( 0, substr_count( $this->page( $this->url(), 'single', '<!-- wp:intrapress/sender /--><!-- wp:post-content /-->' ), 'intrapress-news-details' ) );
		}
	}

	public function test_a_hidden_sender_does_not_count(): void {
		self::hide_blocks();
		$this->use_theme( 'twentytwentyfive' );
		$block  = '<!-- wp:intrapress/sender /-->';
		$text   = '<!-- wp:post-content /-->';
		$phones = '{"metadata":{"blockVisibility":{"viewport":{"mobile":false}}}}';
		foreach ( array( '{"metadata":{"blockVisibility":false}}', $phones ) as $hidden ) {
			$own   = "<!-- wp:intrapress/sender $hidden /-->";
			$group = "<!-- wp:group $hidden --><div class=\"wp-block-group\">$block</div><!-- /wp:group -->";
			foreach ( array( $own . $text, $group . $text, $text . $own, $text . $group ) as $template ) {
				$this->assertSame( 1, substr_count( $this->page( $this->url(), 'single', $template ), 'intrapress-news-details' ), $template );
			}
			foreach ( array( $own, $group ) as $sender ) {
				$list = '<!-- wp:query {"query":{"inherit":true}} --><!-- wp:post-template -->' . $sender . $text . '<!-- /wp:post-template --><!-- /wp:query -->';
				$this->assertSame( 1, substr_count( $this->page( home_url( '/?post_type=' . Post_Type::NAME ), 'archive', $list ), 'intrapress-news-details' ), $list );
			}
		}
		// What is hidden beside a visible one changes nothing.
		$this->assertSame( 0, substr_count( $this->page( $this->url(), 'single', $block . '<!-- wp:group {"metadata":{"blockVisibility":false}} --><div class="wp-block-group"><!-- wp:paragraph --><p>Hidden</p><!-- /wp:paragraph --></div><!-- /wp:group -->' . $text ), 'intrapress-news-details' ) );
	}

	/**
	 * Plugins that hide blocks have settings of their own, which nobody else knows.
	 */
	public function test_a_sender_another_plugin_takes_out_does_not_count(): void {
		$this->use_theme( 'twentytwentyfive' );
		$hide  = static fn ( string $html, array $block ): string => isset( $block['attrs']['hidden'] ) ? '' : $html;
		$block = '<!-- wp:intrapress/sender /-->';
		$group = '<!-- wp:group %s--><div class="wp-block-group">%s</div><!-- /wp:group -->';
		$text  = '<!-- wp:post-content /-->';
		foreach ( array( 'render_block', 'render_block_core/group', 'render_block_intrapress/sender' ) as $hook ) {
			add_filter( $hook, $hide, 10, 2 );
			foreach ( array_filter(
				array(
					'itself'                => 'render_block_core/group' === $hook ? '' : '<!-- wp:intrapress/sender {"hidden":true} /-->',
					'its group'             => 'render_block_intrapress/sender' === $hook ? '' : sprintf( $group, '{"hidden":true} ', $block ),
					'a group around others' => 'render_block_intrapress/sender' === $hook ? '' : sprintf( $group, '{"hidden":true} ', sprintf( $group, '', $block ) . $block ),
				)
			) as $what => $sender ) {
				$list = '<!-- wp:query {"query":{"inherit":true}} --><!-- wp:post-template -->' . $sender . $text . '<!-- /wp:post-template --><!-- /wp:query -->';
				$this->assertSame( 1, substr_count( $this->page( $this->url(), 'single', $sender . $text ), 'From: Sales' ), "$hook, $what" );
				$this->assertSame( 1, substr_count( $this->page( home_url( '/?post_type=' . Post_Type::NAME ), 'archive', $list ), 'From: Sales' ), "$hook, $what, in a list" );
				$this->assertSame( 0, substr_count( $this->page( $this->url(), 'single', $block . $sender . $text ), 'intrapress-news-details' ), "$hook, $what, beside a visible one" );
			}
			remove_filter( $hook, $hide, 10 );
		}
	}

	/**
	 * Themes and page builders make lists with a query of their own, and WordPress is not in the loop of the page then.
	 */
	public function test_a_list_with_a_query_of_its_own_says_who_sends_an_item(): void {
		self::factory()->post->create_many( 2 );
		News::add( post: array( 'post_title' => 'Another one', 'post_content' => 'We meet in the yard.' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$list  = static function ( callable $show ): string {
			$query = new WP_Query( array( 'post_type' => Post_Type::NAME ) );
			ob_start();
			while ( $query->have_posts() ) {
				$query->the_post();
				$show();
			}
			wp_reset_postdata();
			return (string) ob_get_clean();
		};
		$count = static fn ( string $html ): array => array( substr_count( $html, 'From: Sales' ), substr_count( $html, 'From: Organization' ), substr_count( $html, 'intrapress-news-details' ) );
		foreach ( array( 'the_excerpt', 'the_content' ) as $show ) {
			$this->classic( home_url( '/' ), '__return_null' );
			$this->assertSame( array( 1, 1, 2 ), $count( $list( $show ) ), "$show below the posts of the page" );
			$both = static function () use ( $list, $show ): void {
				echo $list( $show ); // phpcs:ignore WordPress.Security.EscapeOutput -- HTML of WordPress.
				$show();
			};
			$this->assertSame( array( 2, 2, 4 ), $count( $this->classic( home_url( '/' ), $both ) ), "$show beside each post" );
			$this->assertSame( array( 2, 1, 3 ), $count( $this->classic( $this->url(), $both ) ), "$show above the item of the page" );
		}
	}

	/**
	 * What stands in a text can leave another item behind, or the state of WordPress as if there was no loop.
	 */
	public function test_nothing_in_the_text_of_an_item_takes_its_sender(): void {
		self::factory()->post->create_many( 2 );
		$other = News::add( post: array( 'post_title' => 'Another one', 'post_content' => 'We meet in the yard.' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$loop  = static function ( array $query, callable $show ): string {
			$query = new WP_Query( $query );
			ob_start();
			while ( $query->have_posts() ) {
				$query->the_post();
				$show();
			}
			wp_reset_postdata();
			return (string) ob_get_clean();
		};
		$each  = static function ( array $query, callable $show ): string {
			ob_start();
			foreach ( get_posts( $query ) as $post ) {
				$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As themes do it.
				setup_postdata( $post );
				$show();
			}
			wp_reset_postdata();
			return (string) ob_get_clean();
		};
		$query = '<!-- wp:query {"queryId":1,"query":{"perPage":2,"postType":"post","inherit":false}} --><div class="wp-block-query"><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --></div><!-- /wp:query -->';
		add_shortcode( 'test_loop', static fn (): string => $loop( array( 'post_type' => 'post' ), 'the_title' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
		add_shortcode( 'test_rest', static fn (): string => (string) count( rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts' ) )->get_data() ) );
		add_shortcode( 'test_news', static fn (): string => (string) count( rest_do_request( new WP_REST_Request( 'GET', "/intrapress/v1/news/$other" ) )->get_data() ) );
		add_shortcode( 'test_box', static fn ( mixed $values, string $text ): string => '<div>' . apply_filters( 'the_content', $text ) . '</div>' );
		$item  = array(
			'post_type' => Post_Type::NAME,
			'p'         => $this->item,
		);
		$block = '<!-- wp:query {"queryId":2,"query":{"perPage":1,"postType":"' . Post_Type::NAME . "\",\"exclude\":[$other],\"inherit\":false}} --><div class=\"wp-block-query\"><!-- wp:post-template --><!-- wp:post-content /--><!-- /wp:post-template --></div><!-- /wp:query -->";
		$box   = '[test_box]First[/test_box] [test_box]Second[/test_box]';
		foreach ( array( $query, '[intrapress_news]', '[test_loop]', '[test_rest]', '[test_news]', '' ) as $text ) {
			$text .= $box;
			wp_update_post(
				array(
					'ID'           => $this->item,
					'post_content' => "We move in May.\n\n$text",
				)
			);
			$found = array( 'page' => $this->classic( $this->url(), 'the_content' ) );
			foreach ( array( home_url( '/' ), home_url( "/?p=$other&post_type=" . Post_Type::NAME ) ) as $url ) {
				// After the loop of the page, and in it.
				foreach ( array( false, true ) as $is_in ) {
					$this->classic( $url, '__return_null' );
					if ( $is_in ) {
						rewind_posts();
						the_post();
					}
					$found[ "loop, $url, $is_in" ]  = $loop( $item, 'the_content' );
					$found[ "each, $url, $is_in" ]  = $each( array( 'include' => array( $this->item ) ) + $item, 'the_content' );
					$found[ "block, $url, $is_in" ] = do_blocks( $block );
				}
			}
			foreach ( $found as $way => $html ) {
				$before = (string) strstr( $html, 'We move in May.', true );
				$this->assertSame( array( 1, 0 ), array( substr_count( $before, 'From: Sales' ), substr_count( $before, 'From: Organization' ) ), "$text, $way" );
				$this->assertSame( 1, substr_count( $html, 'intrapress-news-details' ), "$text, $way, not in the boxes" );
			}
		}
		// The items of a list in the text say it for themselves, also if it is the list of the page.
		add_shortcode( 'test_items', static fn (): string => $loop( array( 'post_type' => Post_Type::NAME, 'p' => $other ), 'the_content' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
		add_shortcode(
			'test_page',
			static function () use ( $other ): string {
				ob_start();
				while ( have_posts() ) {
					the_post();
					if ( get_the_ID() === $other ) {
						the_content();
					}
				}
				return (string) ob_get_clean();
			}
		);
		foreach ( array( '[test_items]', '[test_page]', str_replace( '"inherit":false', '"inherit":true', $block ) ) as $text ) {
			wp_update_post(
				array(
					'ID'           => $this->item,
					'post_content' => "We move in May.\n\n$text",
				)
			);
			$this->classic( home_url( '/?post_type=' . Post_Type::NAME ), '__return_null' );
			$html = $loop( $item, 'the_content' );
			$this->assertMatchesRegularExpression( '~From: Sales((?!From:).)*We move in May((?!We meet).)*From: Organization((?!From:).)*We meet in the yard~s', $html, $text );
		}
		array_map( 'remove_shortcode', array( 'test_items', 'test_page', 'test_loop', 'test_rest', 'test_news', 'test_box' ) );
	}

	/**
	 * Old shortcodes for lists with pages put their query in the place of that of the page.
	 */
	public function test_a_list_that_replaces_the_query_of_the_page_says_who_sends_each_item(): void {
		$other = News::add( post: array( 'post_title' => 'Another one', 'post_content' => 'We meet in the yard.' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$query = array(
			'post_type' => Post_Type::NAME,
			'post__in'  => array( $this->item, $other ),
			'orderby'   => 'post__in',
		);
		foreach ( array( 'the_content', 'the_excerpt' ) as $show ) {
			add_shortcode(
				'test_list',
				static function () use ( $query, $show ): string {
					query_posts( $query ); // phpcs:ignore WordPress.WP.DiscouragedFunctions.query_posts_query_posts -- As such shortcodes do it.
					ob_start();
					while ( have_posts() ) {
						the_post();
						$show();
					}
					wp_reset_query(); // phpcs:ignore WordPress.WP.DiscouragedFunctions.wp_reset_query_wp_reset_query -- See above.
					return (string) ob_get_clean();
				}
			);
			// On a page and in the text of a third item.
			$text = array(
				'post_type'    => 'page',
				'post_content' => 'Page [test_list]',
			);
			foreach ( array( self::factory()->post->create( $text ), News::add( post: array( 'post_type' => Post_Type::NAME ) + $text ) ) as $id ) {
				$html = $this->classic( home_url( "/?p=$id&post_type=" . get_post_type( $id ) ), 'the_content' );
				$this->assertMatchesRegularExpression( '~Page.*From: Sales((?!From:).)*We move in May((?!We meet).)*From: Organization((?!From:).)*We meet in the yard~s', $html, $show );
			}
			remove_shortcode( 'test_list' );
		}
	}

	/**
	 * A page builder sends its template through the filter for texts, and the text of the item stands in there.
	 */
	public function test_the_text_of_an_item_in_a_template_that_is_a_text_says_who_sends_it(): void {
		$template = self::factory()->post->create( array( 'post_type' => 'page', 'post_content' => 'Template [test_text]' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		add_shortcode(
			'test_text',
			static function (): string {
				wp_reset_postdata();
				return get_echo( 'the_content' );
			}
		);
		$html = $this->classic(
			$this->url(),
			static function () use ( $template ): void {
				$GLOBALS['post'] = get_post( $template ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As page builders do it.
				setup_postdata( $GLOBALS['post'] );
				the_content();
			}
		);
		remove_shortcode( 'test_text' );
		$this->assertMatchesRegularExpression( '~Template.*From: Sales.*We move in May~s', $html );
		$this->assertSame( 1, substr_count( $html, 'From: Sales' ) );
	}

	/**
	 * Many classic themes make a list without a loop. The REST API does the same for each item and has fields for the sender.
	 */
	public function test_a_list_without_a_loop_says_who_sends_an_item(): void {
		$others = self::factory()->post->create_many( 2 );
		$this->classic( home_url( '/' ), '__return_null' );
		$list = static function ( callable $show ): string {
			ob_start();
			foreach ( get_posts( array( 'post_type' => array( Post_Type::NAME, 'post' ) ) ) as $post ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One list.
				$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As themes do it.
				setup_postdata( $post );
				$show();
			}
			wp_reset_postdata();
			return (string) ob_get_clean();
		};
		foreach ( array( 'the_excerpt', 'the_content' ) as $show ) {
			$this->assertSame( array( 1, 1 ), array( substr_count( $list( $show ), 'From: Sales' ), substr_count( $list( $show ), 'intrapress-news-details' ) ), $show );
		}
		$this->assertCount( 2, $others );

		$request = new WP_REST_Request( 'GET', "/intrapress/v1/news/$this->item" );
		$answer  = rest_do_request( $request );
		$this->assertStringContainsString( 'We move in May.', $answer->get_data()['content']['rendered'] );
		$this->assertStringNotContainsString( 'From: Sales', (string) wp_json_encode( array( $answer->get_data()['content'], $answer->get_data()['excerpt'] ) ) );

		// What stands below the item of a page is not its text.
		$this->classic( $this->url(), 'the_content' );
		$this->assertSame( '<p>Footer</p>', trim( apply_filters( 'the_content', 'Footer' ) ) );
		wp_reset_postdata();
		$this->assertSame( '<p>Footer</p>', trim( apply_filters( 'the_content', 'Footer' ) ) );
	}

	/**
	 * The sender in the template belongs to the item of the page, not to those in a list beside it.
	 */
	public function test_other_items_beside_an_item_say_who_sends_them(): void {
		$this->use_theme( 'twentytwentyfive' );
		// After a list in a list WordPress shows the text of the first item of the page, is in no loop and names the item of the list.
		$lists = array_map( static fn ( string $inner ): string => '<!-- wp:query {"query":{"postType":"post","inherit":false}} --><!-- wp:post-template -->' . $inner . '<!-- /wp:post-template --><!-- /wp:query -->', array( '%s', '<!-- wp:post-title /-->' ) );
		self::factory()->post->create();
		$html = $this->page( home_url( '/?post_type=' . Post_Type::NAME ), 'archive', sprintf( $lists[0], $lists[1] . '<!-- wp:post-content /-->' ) );
		$this->assertStringContainsString( 'We move in May.', $html );
		$this->assertSame( 1, substr_count( $html, 'From: Sales' ) );

		News::add( post: array( 'post_title' => 'Another one', 'post_content' => 'We meet in the yard.' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		foreach ( array( 'post-content', 'post-excerpt' ) as $block ) {
			$html = $this->page( $this->url(), 'single', '<!-- wp:intrapress/sender /--><!-- wp:post-content /--><!-- wp:query {"query":{"postType":"intrapress_news","inherit":false,"exclude":[' . $this->item . "]}} --><!-- wp:post-template --><!-- wp:$block /--><!-- /wp:post-template --><!-- /wp:query -->" );
			$this->assertSame( array( 1, 1, 1 ), array( substr_count( $html, 'From: Sales' ), substr_count( $html, 'From: Organization' ), substr_count( $html, 'intrapress-news-details' ) ), $block );
		}
	}

	/**
	 * WordPress makes no paragraphs of a text with blocks. The shortcode is made of blocks, and the next text has none.
	 */
	public function test_the_shortcode_leaves_the_paragraphs_of_other_texts_alone(): void {
		$text = static fn ( string $content ): string => trim( (string) apply_filters( 'the_content', $content ) );
		$text( "One\n\n[intrapress_news]" );
		$this->assertSame( "<p>One</p>\n<p>Two</p>", $text( "One\n\nTwo" ) );
	}

	public function test_no_page_number_of_another_list_empties_the_shortcode(): void {
		$_GET['query-page']   = '2';
		$_GET['query-0-page'] = '2';
		$titles               = $this->titles( '[intrapress_news]' );
		unset( $_GET['query-page'], $_GET['query-0-page'] );
		$this->assertSame( array( 'New office' ), $titles );
	}

	public function test_while_the_module_is_off_there_is_no_template(): void {
		update_option( Options::MODULE_NEWS, '0' );
		$this->use_theme( 'twentytwentyfive' );
		$this->assertFalse( WP_Block_Templates_Registry::get_instance()->is_registered( 'intrapress//single-intrapress_news' ) );
		$this->assertSame( '', do_shortcode( '[intrapress_news]' ) );
		update_option( Options::MODULE_NEWS, '1' );
	}

	/**
	 * Returns the titles in a list.
	 *
	 * @param string $shortcode Shortcode.
	 * @param int    $level     Level of the headings.
	 * @return string[]
	 */
	private function titles( string $shortcode, int $level = 3 ): array {
		Sections::forget();
		preg_match_all( "~<h$level class=\"wp-block-post-title\"><a [^>]*>(.*?)</a></h$level>~", do_shortcode( $shortcode ), $found );

		return $found[1];
	}

	public function test_the_shortcode_shows_the_same_lists(): void {
		$channel = self::factory()->term->create( array( 'taxonomy' => Channels::NAME, 'name' => 'Magazine' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One channel.
		$all     = News::add( post: array( 'post_title' => 'For all' ) );
		wp_set_object_terms( $all, array( $channel ), Channels::NAME );
		$this->assertSame( array( 'New office', 'For all' ), $this->titles( '[intrapress_news]' ) );
		$this->assertSame( array( 'New office' ), $this->titles( '[intrapress_news number="1"]' ) );
		$this->assertSame( array( 'New office' ), $this->titles( '[intrapress_news section="urgent"]' ) );
		$this->assertSame( array( 'New office' ), $this->titles( '[intrapress_news section="own_area"]' ) );
		$this->assertSame( array( 'For all' ), $this->titles( '[intrapress_news section="organization"]' ) );
		$this->assertSame( array( 'For all' ), $this->titles( "[intrapress_news section='channel' channel='$channel']" ) );
		$below = self::factory()->term->create( array( 'taxonomy' => Channels::NAME, 'parent' => $channel ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One channel.
		wp_set_object_terms( $all, array( $below ), Channels::NAME );
		$this->assertSame( array( 'For all' ), $this->titles( "[intrapress_news section='channel' channel='$channel']" ), 'It is in a channel below.' );

		$list = "[intrapress_news section='channel' channel='$channel']";
		$this->assertStringContainsString( '<h2 class="wp-block-heading">Magazine</h2>', do_shortcode( $list ) );
		$reader = get_current_user_id();
		wp_set_current_user( 0 );
		$this->assertStringNotContainsString( 'Magazine', do_shortcode( $list ), 'A visitor gets no name.' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => '' ) ) );
		$this->assertStringNotContainsString( 'Magazine', do_shortcode( $list ), 'Nor does an account that belongs to another site.' );
		wp_set_current_user( $reader );

		// What is not known is empty, and never all news.
		$this->assertSame( array(), $this->titles( '[intrapress_news section="channel"]' ) );
		$this->assertSame( '', do_shortcode( '[intrapress_news section="else"]' ) );

		// The titles stand below the heading, or in its place.
		$html = do_shortcode( '[intrapress_news section="own_area" heading="For <b>us</b> & you"]' );
		$this->assertStringContainsString( '<h2 class="wp-block-heading">For &lt;b&gt;us&lt;/b&gt; &amp; you</h2>', $html );
		$this->assertStringContainsString( 'From: Sales', $html );
		$this->assertSame( array( 'New office' ), $this->titles( '[intrapress_news section="own_area" heading=""]', 2 ) );
		$this->assertStringNotContainsString( 'wp-block-heading', do_shortcode( '[intrapress_news heading=""]' ) );
		$this->assertStringNotContainsString( '>Urgent<', str_replace( '<h2 class="wp-block-heading">Urgent</h2>', '', do_shortcode( '[intrapress_news section="urgent"]' ) ), 'The heading says it.' );
		$this->assertStringContainsString( '>Urgent<', do_shortcode( '[intrapress_news section="urgent" heading=""]' ) );
	}
}
