<?php
/**
 * The sender on pages of themes that know nothing of news.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

use IntraPress\News\Post_Type;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Puts the sender above the text of an item wherever a theme shows items without saying who sends them: in every classic theme, and in a template of a block theme without the block for it. Beside it stands whether the item is urgent, for whom it is and until when it is current.
 *
 * Whoever writes for human resources or for a whole department does so in the name of the area, and readers have to see that. Themes show the account that wrote the item instead. Too often is better than never: if a theme shows the sender below the text and in a pattern, it stands there twice.
 *
 * @since 0.1.0
 */
final class Theme_Details {

	/**
	 * ID of the item whose sender a block has just shown, or 0.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private static int $shown = 0;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// After blocks and shortcodes, so that a name with brackets stays a name.
		add_filter( 'the_content', array( self::class, 'add_to_content' ), 20 );
		add_filter( 'the_excerpt', array( self::class, 'add' ), 20 );
		add_action( 'the_post', array( self::class, 'forget' ) );
	}

	/**
	 * Notes that the page has said who sends an item.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the item.
	 */
	public static function note( int $post_id ): void {
		self::$shown = $post_id;
	}

	/**
	 * Forgets it as soon as the page goes on to another item, or comes back from a list to its own: the sender in a list beside the item is not the one above its text.
	 *
	 * @since 0.1.0
	 */
	public static function forget(): void {
		self::$shown = 0;
	}

	/**
	 * Adds the details to a text. An excerpt that WordPress makes of a text gets them later, or they would count as its first words.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $text Text.
	 * @return mixed
	 */
	public static function add_to_content( mixed $text ): mixed {
		return doing_filter( 'get_the_excerpt' ) ? $text : self::add( $text );
	}

	/**
	 * Adds the details to a text or an excerpt that stands on a page of its own or in the list of a page. Not in other places: a program that reads the REST API has fields for them.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $text Text.
	 * @return mixed
	 */
	public static function add( mixed $text ): mixed {
		$post = get_post();
		if ( ! is_string( $text ) || ! $post instanceof WP_Post || Post_Type::NAME !== $post->post_type || ! in_the_loop() || ! is_main_query() || self::is_shown( $post->ID ) ) {
			return $text;
		}
		$lines = array_filter(
			array(
				'urgent'   => Texts::urgent( $post->ID ),
				'sender'   => Texts::sender( $post->ID ),
				'audience' => Texts::audience( $post->ID ),
				'end'      => Texts::end( $post->ID ),
				'channels' => is_singular() ? Texts::channels( $post->ID ) : '',
			)
		);
		$html  = array();
		foreach ( $lines as $name => $line ) {
			$html[] = sprintf( 'urgent' === $name ? '<strong class="%1$s">%2$s</strong>' : '<span class="%1$s">%2$s</span>', esc_attr( "intrapress-news-$name" ), esc_html( $line ) );
		}

		return array() === $html ? $text : '<p class="intrapress-news-details">' . implode( '<br>', $html ) . "</p>\n$text";
	}

	/**
	 * Tells whether the page says who sends an item, above the text or, in the template of a single item, below it.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the item.
	 * @return bool
	 */
	private static function is_shown( int $post_id ): bool {
		if ( $post_id === self::$shown ) {
			return true;
		}
		$template = is_singular() ? $GLOBALS['_wp_current_template_content'] ?? '' : '';

		return is_string( $template ) && str_contains( $template, 'wp:intrapress/sender' ) && self::has_sender( parse_blocks( $template ) );
	}

	/**
	 * Tells whether the block for the sender is among some blocks and does not belong to a list.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $blocks Blocks as they are parsed.
	 * @return bool
	 */
	private static function has_sender( array $blocks ): bool {
		foreach ( $blocks as $block ) {
			$name = is_array( $block ) ? $block['blockName'] ?? '' : '';
			if ( 'intrapress/sender' === $name || ( is_array( $block ) && 'core/query' !== $name && is_array( $block['innerBlocks'] ?? null ) && self::has_sender( $block['innerBlocks'] ) ) ) {
				return true;
			}
		}

		return false;
	}
}
