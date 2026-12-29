<?php
/**
 * Pages for news in block themes.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

use IntraPress\News\Post_Type;
use IntraPress\Permissions\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Registers a template for a single item and one for the archive. They stand in the Site Editor beside those of the theme and can be changed there. A theme that brings one with the same name comes first.
 *
 * Header and footer are those of the theme.
 *
 * @since 0.1.0
 */
final class Templates {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// After the type, which is at 10.
		add_action( 'init', array( self::class, 'add' ), 20 );
	}

	/**
	 * Registers the templates while the module is on.
	 *
	 * Before 6.7.2 WordPress takes no underscore in the name of a template, but asks for one with the name of the type. There the template of the theme shows the items, and `Theme_Details` adds the sender.
	 *
	 * @since 0.1.0
	 */
	public static function add(): void {
		if ( ! Module::News->is_on() || ! wp_is_block_theme() || ! is_wp_version_compatible( '6.7.2' ) ) {
			return;
		}
		register_block_template(
			'intrapress//single-' . Post_Type::NAME,
			array(
				'title'       => __( 'News Item', 'intrapress' ),
				'description' => __( 'Shows a single news item with its sender and its audience.', 'intrapress' ),
				'content'     => self::page( self::item() ),
				'post_types'  => array( Post_Type::NAME ),
			)
		);
		register_block_template(
			'intrapress//archive-' . Post_Type::NAME,
			array(
				'title'       => __( 'News Archive', 'intrapress' ),
				'description' => __( 'Shows all news the reader may see that have not ended.', 'intrapress' ),
				'content'     => self::page( self::archive() ),
			)
		);
	}

	/**
	 * Returns a page with the header and the footer of the theme.
	 *
	 * Everything between them stands in a single column, since WordPress breaks a very long word in a heading or a paragraph only there. Without it such a word makes the page wider than a phone. For the same reason sender, audience and date stand below each other: in a row a word does not break, not even in a column.
	 *
	 * The column and not the group around it holds the content to the width of a text, so that wide blocks in the text of an item can reach the edges of the window.
	 *
	 * @since 0.1.0
	 *
	 * @param string $content Blocks between them.
	 * @return string
	 */
	private static function page( string $content ): string {
		return '<!-- wp:template-part {"slug":"header","tagName":"header"} /-->

<!-- wp:group {"tagName":"main","style":{"spacing":{"margin":{"top":"var:preset|spacing|50"},"padding":{"bottom":"var:preset|spacing|50"}}},"layout":{"type":"default"}} -->
<main class="wp-block-group" style="margin-top:var(--wp--preset--spacing--50);padding-bottom:var(--wp--preset--spacing--50)"><!-- wp:columns -->
<div class="wp-block-columns"><!-- wp:column {"layout":{"type":"constrained"}} -->
<div class="wp-block-column">' . $content . '</div>
<!-- /wp:column --></div>
<!-- /wp:columns --></main>
<!-- /wp:group -->

<!-- wp:template-part {"slug":"footer","tagName":"footer"} /-->';
	}

	/**
	 * Returns the blocks for a single item.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private static function item(): string {
		return '<!-- wp:post-title {"level":1} /-->

<!-- wp:intrapress/news-urgent /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:intrapress/sender /-->

<!-- wp:intrapress/audience /-->

' . Markup::of( array( Variations::date() ) ) . '</div>
<!-- /wp:group -->

<!-- wp:intrapress/news-end /-->

<!-- wp:post-featured-image /-->

<!-- wp:post-content {"align":"full","layout":{"type":"constrained"}} /-->

<!-- wp:intrapress/news-channels /-->';
	}

	/**
	 * Returns the blocks for the archive.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private static function archive(): string {
		return '<!-- wp:query-title {"type":"archive","showPrefix":false} /-->

<!-- wp:query {"query":{"perPage":10,"pages":0,"offset":0,"postType":"' . Post_Type::NAME . '","order":"desc","orderBy":"date","author":"","search":"","exclude":[],"sticky":"","inherit":true}} -->
<div class="wp-block-query"><!-- wp:post-template -->
<!-- wp:post-title {"isLink":true} /-->

<!-- wp:intrapress/news-urgent /-->

<!-- wp:group {"style":{"spacing":{"blockGap":"0"}},"layout":{"type":"default"}} -->
<div class="wp-block-group"><!-- wp:intrapress/sender /-->

' . Markup::of( array( Variations::date() ) ) . '</div>
<!-- /wp:group -->

<!-- wp:post-excerpt /-->
<!-- /wp:post-template -->

<!-- wp:query-pagination -->
<!-- wp:query-pagination-previous /-->

<!-- wp:query-pagination-numbers /-->

<!-- wp:query-pagination-next /-->
<!-- /wp:query-pagination -->

<!-- wp:query-no-results -->
<!-- wp:paragraph -->
<p>' . esc_html__( 'There is nothing new for you at the moment.', 'intrapress' ) . '</p>
<!-- /wp:paragraph -->
<!-- /wp:query-no-results --></div>
<!-- /wp:query -->';
	}
}
