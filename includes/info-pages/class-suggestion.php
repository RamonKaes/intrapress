<?php
/**
 * A suggested info page.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

defined( 'ABSPATH' ) || exit;

/**
 * Holds a page that somebody can have created: its title and the text it begins with.
 *
 * @since 0.1.0
 */
final class Suggestion {

	/**
	 * Sets up the values.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key         What a page made from it is marked with: the name of the pattern, or `wp_block/` and the slug of one that was made on this site.
	 * @param string $title       Title of the page.
	 * @param string $description What the page is about, or empty.
	 * @param string $content     Blocks the page begins with, as they are stored.
	 */
	public function __construct(
		public readonly string $key,
		public readonly string $title,
		public readonly string $description,
		public readonly string $content,
	) {}
}
