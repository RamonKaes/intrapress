<?php
/**
 * Blocks that show terms.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Organization;

use WP_Taxonomy;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the terms of the plugin out of blocks.
 *
 * The blocks of WordPress for terms, such as Tag Cloud and Terms List, show whatever taxonomy their attributes
 * name, also one that is not public. The editor does not offer it, but the code of a block can be typed, and
 * the REST API renders any block for everybody who may write a post.
 *
 * It holds for administrators as well: what they see on a page would otherwise end up in the cache of it.
 *
 * @since 0.1.0
 */
final class Hidden_Terms {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'pre_render_block', array( self::class, 'hide' ), 10, 2 );
	}

	/**
	 * Leaves out a block that names a taxonomy of the plugin, or asks for the terms of all of them.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html  HTML, null to render the block.
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public static function hide( mixed $html, mixed $block ): mixed {
		$attributes = is_array( $block ) ? $block['attrs'] ?? null : null;
		if ( ! is_array( $attributes ) ) {
			return $html;
		}
		// The block Terms Query hands its value on as it is, and without a name WordPress takes all taxonomies, ours included. The editor always writes one.
		$terms     = $attributes['termQuery'] ?? null;
		$taxonomy  = is_array( $terms ) ? $terms['taxonomy'] ?? '' : '';
		$is_hidden = null !== $terms && ( ! is_string( $taxonomy ) || '' === $taxonomy );
		array_walk_recursive(
			$attributes,
			static function ( mixed $value ) use ( &$is_hidden ): void {
				$is_hidden = $is_hidden || ( is_string( $value ) && str_starts_with( $value, 'intrapress_' ) && self::is_hidden( $value ) );
			}
		);

		return $is_hidden ? '' : $html;
	}

	/**
	 * Tells whether a name is that of a taxonomy that is not public.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	private static function is_hidden( string $name ): bool {
		$taxonomy = get_taxonomy( $name );

		return $taxonomy instanceof WP_Taxonomy && ! $taxonomy->public;
	}
}
