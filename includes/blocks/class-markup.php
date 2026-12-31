<?php
/**
 * Blocks as they are stored in a page.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

defined( 'ABSPATH' ) || exit;

/**
 * Turns blocks in the form of `innerBlocks` of a variation into the text WordPress stores. So the lists of the editor and those of the shortcode are the same.
 *
 * @since 0.1.0
 *
 * @phpstan-type Block array{0: string, 1?: array<string, mixed>, 2?: list<mixed>}
 */
final class Markup {

	/**
	 * Returns the text of blocks.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $blocks Blocks: name, attributes and the blocks in it. Of those with HTML of their own, only headings, paragraphs, lists and lists of posts are known.
	 * @return string
	 */
	public static function of( array $blocks ): string {
		$text = '';
		foreach ( $blocks as $block ) {
			$name       = is_array( $block ) && is_string( $block[0] ?? null ) ? $block[0] : '';
			$attributes = is_array( $block ) && is_array( $block[1] ?? null ) ? $block[1] : array();
			$inner      = is_array( $block ) && is_array( $block[2] ?? null ) ? $block[2] : array();
			$content    = is_string( $attributes['content'] ?? null ) ? esc_html( $attributes['content'] ) : '';
			unset( $attributes['content'] );
			$text .= get_comment_delimited_block_content(
				$name,
				$attributes,
				match ( $name ) {
					'core/heading'   => '<h2 class="wp-block-heading">' . $content . '</h2>',
					'core/paragraph' => '<p>' . $content . '</p>',
					'core/list'      => sprintf( '<%1$s class="wp-block-list">%2$s</%1$s>', true === ( $attributes['ordered'] ?? false ) ? 'ol' : 'ul', self::of( $inner ) ),
					'core/list-item' => '<li>' . $content . '</li>',
					'core/query'     => '<div class="wp-block-query">' . self::of( $inner ) . '</div>',
					default          => self::of( $inner ),
				}
			);
		}

		return $text;
	}
}
