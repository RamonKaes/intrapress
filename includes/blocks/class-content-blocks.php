<?php
/**
 * Blocks with what stands beside a news item.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

use IntraPress\Permissions\Module;
use WP_Block;

defined( 'ABSPATH' ) || exit;

/**
 * Registers small blocks for the sender, the audience, the mark "Urgent", the end and the channels of an item, for a Query Loop and for the template of a single item. Each is a text and brings no styles: how it looks is decided by the theme.
 *
 * They stand in `blocks/`, as WordPress has its own. While no module needs them, they are not offered, and those that stand in a page are empty.
 *
 * @since 0.1.0
 */
final class Content_Blocks {

	/**
	 * Handle of the script for the editor.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SCRIPT = 'intrapress-blocks';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_types' ) );
	}

	/**
	 * Returns what makes the text of each block.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, callable(mixed, bool): string> Name of the block without `intrapress/` to a function for the ID of the post and whether to say what it is.
	 */
	public static function texts(): array {
		return array(
			'sender'        => array( Texts::class, 'sender' ),
			'audience'      => array( Texts::class, 'audience' ),
			'news-urgent'   => static fn ( mixed $post_id ): string => Texts::urgent( $post_id ),
			'news-end'      => static fn ( mixed $post_id ): string => Texts::end( $post_id ),
			'news-channels' => static fn ( mixed $post_id ): string => Texts::channels( $post_id ),
		);
	}

	/**
	 * Registers the blocks and their script.
	 *
	 * @since 0.1.0
	 */
	public static function register_types(): void {
		$address = plugins_url( 'assets/js/blocks.js', \IntraPress\PLUGIN_FILE );
		wp_register_script(
			self::SCRIPT,
			'' === $address ? false : $address,
			array( 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-compose', 'wp-core-data', 'wp-data', 'wp-element', 'wp-escape-html', 'wp-hooks', 'wp-html-entities', 'wp-i18n' ),
			\IntraPress\VERSION,
			array( 'in_footer' => true )
		);
		wp_set_script_translations( self::SCRIPT, 'intrapress', \IntraPress\PLUGIN_DIR . '/languages' );
		foreach ( self::texts() as $name => $text ) {
			$type = register_block_type(
				\IntraPress\PLUGIN_DIR . "/blocks/$name",
				array( 'render_callback' => static fn ( array $attributes, string $content, WP_Block $block ): string => self::render( $text( $block->context['postId'] ?? 0, (bool) ( $attributes['hasLabel'] ?? true ) ), 'sender' === $name ? $block->context['postId'] ?? 0 : 0, 'news-urgent' === $name ) )
			);
			if ( false !== $type && ! Module::News->is_on() ) {
				$type->supports = array( 'inserter' => false ) + (array) $type->supports;
			}
		}
	}

	/**
	 * Returns the HTML of a block.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text      Text.
	 * @param mixed  $sender_of ID of the item whose sender this is, or 0.
	 * @param bool   $is_strong Whether it is more important than the rest. Themes without styles for it show it in bold.
	 * @return string Empty for an empty text, so that no gap stands there.
	 */
	private static function render( string $text, mixed $sender_of, bool $is_strong ): string {
		if ( '' === $text ) {
			return '';
		}
		if ( is_numeric( $sender_of ) && (int) $sender_of > 0 ) {
			Theme_Details::note( (int) $sender_of );
		}

		return sprintf( $is_strong ? '<div %1$s><strong>%2$s</strong></div>' : '<div %1$s>%2$s</div>', get_block_wrapper_attributes(), esc_html( $text ) );
	}
}
