<?php
/**
 * Lists of news where there are no blocks.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

use IntraPress\News\Channels;
use IntraPress\News\Section;
use IntraPress\News\Sections;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the shortcode `[intrapress_news]` for the classic editor and for page builders. It is the same list as in the block editor, so it shows the same.
 *
 * @since 0.1.0
 */
final class Shortcode {

	/**
	 * Name of the shortcode.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NAME = 'intrapress_news';

	/**
	 * Most items in a list, as in the REST API.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const MOST = 100;

	/**
	 * Number of the list. Without one WordPress takes the page number of any other list without a number from the address, and with a usual one that of the list in the text that has it.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const LIST_ID = 2147483647;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'add' ) );
	}

	/**
	 * Adds the shortcode. It stays while the module is off and is empty then, or its name would stand in the text.
	 *
	 * @since 0.1.0
	 */
	public static function add(): void {
		add_shortcode( self::NAME, array( self::class, 'render' ) );
	}

	/**
	 * Returns the list.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $attributes Attributes: `section`, empty for all news; `channel`, the ID of one for that section, while the section `area` has the area of the page; `number` of items; `heading`, empty for none. Without a heading of its own a channel has its name.
	 * @return string
	 */
	public static function render( mixed $attributes ): string {
		$asked   = shortcode_atts(
			array(
				'section' => '',
				'channel' => '',
				'number'  => '',
				'heading' => null,
			),
			is_array( $attributes ) ? $attributes : array(),
			self::NAME
		);
		$name    = is_string( $asked['section'] ) ? $asked['section'] : '';
		$section = Section::tryFrom( $name );
		if ( null === $section && '' !== $name ) {
			// All news would stand there in place of some.
			return '';
		}
		$query  = Variations::query( $section );
		$number = is_numeric( $asked['number'] ) ? (int) $asked['number'] : 0;
		if ( $number > 0 ) {
			$query['perPage'] = min( self::MOST, $number );
		}
		$heading = is_string( $asked['heading'] ) ? $asked['heading'] : null;
		if ( Section::Channel === $section ) {
			$channel           = is_numeric( $asked['channel'] ) ? (int) $asked['channel'] : 0;
			$query['channels'] = array( 'terms' => array( $channel ), 'include_children' => true ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One channel.
			$heading         ??= Channels::name( $channel );
		}

		$attributes = array(
			'queryId' => self::LIST_ID,
			'query'   => $query,
		);

		// Not with do_blocks(), which would keep WordPress from making paragraphs of the next text on the page.
		return implode( '', array_map( 'render_block', parse_blocks( Markup::of( array( array( 'core/query', $attributes, Variations::blocks( $section, $heading ) ) ) ) ) ) );
	}
}
