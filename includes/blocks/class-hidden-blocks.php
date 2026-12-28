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
 * Each block carries what was shown before it. WordPress hands the parsed block on from the one filter to the other, so nothing has to be counted.
 *
 * @since 0.1.0
 */
final class Hidden_Blocks {

	/**
	 * Name of the entry in the parsed block.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const BEFORE = 'intrapressShownBefore';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'render_block_data', array( self::class, 'keep' ), PHP_INT_MAX );
		add_filter( 'render_block', array( self::class, 'take_back' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Lets a block carry what was shown before it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $block Block as it is parsed.
	 * @return mixed
	 */
	public static function keep( mixed $block ): mixed {
		if ( is_array( $block ) ) {
			$block[ self::BEFORE ] = array( Sections::shown(), Theme_Details::noted() );
		}

		return $block;
	}

	/**
	 * Goes back to that if the block is hidden.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html  HTML of the block.
	 * @param mixed $block Block as it is parsed.
	 * @return mixed
	 */
	public static function take_back( mixed $html, mixed $block ): mixed {
		// The items of a list are blocks without a name and carry what belongs to the list.
		if ( is_array( $block ) && is_array( $block[ self::BEFORE ] ?? null ) && 'core/null' !== ( $block['blockName'] ?? '' ) && self::is_hidden( $html, $block ) ) {
			list( $shown, $noted ) = $block[ self::BEFORE ] + array( array(), 0 );
			Sections::restore( is_array( $shown ) ? array_values( array_filter( $shown, 'is_int' ) ) : array() );
			Theme_Details::note( is_int( $noted ) ? $noted : 0 );
		}

		return $html;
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
