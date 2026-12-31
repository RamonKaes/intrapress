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
	 * @param string $content     Blocks of the pattern, as they are stored.
	 */
	public function __construct(
		public readonly string $key,
		public readonly string $title,
		public readonly string $description,
		public readonly string $content,
	) {}

	/**
	 * Returns the blocks a page gets. A pattern can only name other patterns, as those of many themes do. Their blocks take their place, as in the editor, or the page would change with them and be empty without them.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function blocks(): string {
		if ( ! has_block( 'core/pattern', $this->content ) ) {
			return $this->content;
		}
		/**
		 * WordPress says of what it returns only that it is a list of arrays. It has the form of what it is given.
		 *
		 * @var list<array{blockName: string|null, attrs: array<mixed>, innerBlocks: list<array<mixed>>, innerHTML: string, innerContent: list<string|null>}> $blocks
		 */
		$blocks = resolve_pattern_blocks( parse_blocks( $this->content ) );

		return serialize_blocks( $blocks );
	}
}
