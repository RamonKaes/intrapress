<?php
/**
 * Blocks that are rendered and then not shown.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

use IntraPress\News\Sections;

defined( 'ABSPATH' ) || exit;

/**
 * Takes back what the page has noted as shown if the block it stands in is hidden.
 *
 * WordPress since 6.9 and many plugins render a block with all blocks in it first and empty it afterwards. An urgent list in a hidden group would then be missing from the lists below as well, and a hidden sender would count as one that readers see.
 *
 * The parsed block itself stays as it is: WordPress makes the class for the colors of a block from it, and a value of ours in it would give the block another class than its styles have.
 *
 * @since 0.1.0
 */
final class Hidden_Blocks {

	/**
	 * Blocks that are being rendered, the innermost last: each as it is parsed, with what the urgent lists have shown before it, and the item whose sender the page has said.
	 *
	 * @since 0.1.0
	 *
	 * @var list<array{array<mixed>, list<int>, int}>
	 */
	private static array $open = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'render_block_data', array( self::class, 'keep' ), PHP_INT_MAX );
	}

	/**
	 * Keeps what was shown before a block.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $block Block as it is parsed.
	 * @return mixed
	 */
	public static function keep( mixed $block ): mixed {
		if ( ! is_array( $block ) || ! is_string( $block['blockName'] ?? null ) ) {
			return $block;
		}
		// The last hook of a block has its name in it. Plugins hide blocks there too.
		$hook = "render_block_{$block['blockName']}";
		if ( false === has_filter( $hook, array( self::class, 'take_back' ) ) ) {
			add_filter( $hook, array( self::class, 'take_back' ), PHP_INT_MAX, 2 );
		}
		self::$open[] = array( $block, Sections::shown(), Theme_Details::noted() );

		return $block;
	}

	/**
	 * Goes back to that if the block is hidden. The sender above a block still stands there after it in any case, also if the block had a list with other items.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html  HTML of the block.
	 * @param mixed $block Block as it is parsed.
	 * @return mixed
	 */
	public static function take_back( mixed $html, mixed $block ): mixed {
		// The blocks for menus and for groups of widgets render those in them without the first hook, so some are not there. Those above the one that is found were never finished, because of an error.
		for ( $i = is_array( $block ) ? count( self::$open ) - 1 : -1; $i >= 0; --$i ) {
			list( $kept, $shown, $noted ) = self::$open[ $i ];
			if ( ! self::is_same( $kept, $block ) ) {
				continue;
			}
			self::$open = array_slice( self::$open, 0, $i );
			$is_hidden  = self::is_hidden( $html, $block );
			if ( $is_hidden ) {
				Sections::restore( $shown );
			}
			if ( $is_hidden || 0 !== $noted ) {
				Theme_Details::note( $noted );
			}
			break;
		}

		return $html;
	}

	/**
	 * Tells whether a block is the one that was kept. The block for a synced pattern gets the blocks in it only while it is rendered.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $kept  Block as it was kept.
	 * @param array<mixed> $block Block as it was rendered.
	 * @return bool
	 */
	private static function is_same( array $kept, array $block ): bool {
		foreach ( array( 'blockName', 'attrs', 'innerBlocks' ) as $part ) {
			$before = $kept[ $part ] ?? null;
			if ( ( $block[ $part ] ?? null ) !== $before && ( 'innerBlocks' !== $part || array() !== $before ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Tells whether a block is hidden from everybody or from some, such as those with a phone. WordPress does the second with a style, so the HTML is there.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed        $html  HTML of the block.
	 * @param array<mixed> $block Block as it is parsed.
	 * @return bool
	 */
	public static function is_hidden( mixed $html, array $block ): bool {
		return ! is_string( $html ) || '' === trim( $html ) || self::is_set_to_hidden( $block );
	}

	/**
	 * Tells whether the settings of a block hide it.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $block Block as it is parsed.
	 * @return bool
	 */
	public static function is_set_to_hidden( array $block ): bool {
		$attributes = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$metadata   = is_array( $attributes['metadata'] ?? null ) ? $attributes['metadata'] : array();
		$visibility = $metadata['blockVisibility'] ?? null;

		return false === $visibility || ( is_array( $visibility ) && is_array( $visibility['viewport'] ?? null ) && in_array( false, $visibility['viewport'], true ) );
	}
}
