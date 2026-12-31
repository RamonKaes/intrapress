<?php
/**
 * Designs for lists of news.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

use IntraPress\News\Channels;
use IntraPress\News\Section;
use IntraPress\Permissions\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Offers patterns for each list of `Variations`.
 *
 * The editor has a button **Change design** at every Query Loop. Without patterns that are made for a list it offers those for posts, and a list for everybody then shows all news, without the sender and the mark for urgent items.
 *
 * @since 0.1.0
 */
final class Patterns {

	/**
	 * Name of the category.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const CATEGORY = 'intrapress-news';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'add' ) );
	}

	/**
	 * Registers the patterns while the module is on.
	 *
	 * @since 0.1.0
	 */
	public static function add(): void {
		if ( ! Module::News->is_on() ) {
			return;
		}
		register_block_pattern_category( self::CATEGORY, array( 'label' => __( 'News', 'intrapress' ) ) );
		foreach ( Section::cases() as $section ) {
			if ( Section::Channel === $section && ! Channels::is_on() ) {
				continue;
			}
			$name                 = Variations::name( $section );
			list( $title, $text ) = Variations::words( $section );
			$patterns             = array(
				/* translators: %s: name of a list, such as "News for Everybody". */
				'full'   => sprintf( __( '%s, with excerpts', 'intrapress' ), $title ),
				'titles' => Section::Area === $section
					/* translators: %s: name of a list, such as "News of the Area of the Page". */
					? sprintf( __( '%s, titles only', 'intrapress' ), $title )
					/* translators: %s: name of a list, such as "News for Everybody". */
					: sprintf( __( '%s, titles and senders only', 'intrapress' ), $title ),
			);
			foreach ( $patterns as $design => $label ) {
				register_block_pattern(
					"$name-$design",
					array(
						'title'       => $label,
						'description' => $text,
						'categories'  => array( self::CATEGORY ),
						'blockTypes'  => array( "core/query/$name" ),
						'content'     => Markup::of(
							array(
								array(
									'core/query',
									array(
										'query'     => Variations::query( $section ),
										'namespace' => $name,
									),
									Variations::blocks( $section, null, 'full' === $design ),
								),
							)
						),
					)
				);
			}
		}
	}
}
