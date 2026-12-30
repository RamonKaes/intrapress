<?php
/**
 * List of contents that can stand below others.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use ArrayObject;
use IntraPress\Visibility\Single;
use IntraPress\Visibility\Tree;
use WP_Post;
use WP_Posts_List_Table;

defined( 'ABSPATH' ) || exit;

/**
 * The list of WordPress, with each content at the level where somebody sees it. WordPress finds the contents of a page with a query, but then goes up from each of them in the database by itself.
 *
 * @since 0.1.0
 */
final class Contents_List_Table extends WP_Posts_List_Table {

	/**
	 * Rows WordPress wants to show, each a post with its level, or null if it shows them at once.
	 *
	 * @since 0.1.0
	 *
	 * @var ArrayObject<int, array{WP_Post, int}>|null
	 */
	private ?ArrayObject $rows = null;

	/**
	 * Level at which somebody sees the content of the current row.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private int $shown_level = 0;

	/**
	 * Shows the rows.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int|WP_Post> $posts Posts, or none for those of the query.
	 * @param int                $level Level of the first one.
	 */
	public function display_rows( $posts = array(), $level = 0 ): void {
		// WordPress finds out first which rows there are, among them those above the first one on a page. It writes something for each, also for one that is hidden.
		/**
		 * Rows, see `$rows`.
		 *
		 * @var ArrayObject<int, array{WP_Post, int}> $rows
		 */
		$rows       = new ArrayObject();
		$this->rows = $rows;
		ob_start();
		parent::display_rows( $posts, $level );
		ob_end_clean();
		$this->rows = null;
		$above      = Tree::all_above_each( array_map( static fn ( array $row ): int => $row[0]->ID, $rows->getArrayCopy() ) );
		foreach ( $rows as list( $post, $level ) ) {
			echo $this->hierarchical_display ? "\t" : '';
			$this->show( $post, $level, $above[ $post->ID ] );
		}
	}

	/**
	 * Shows a row.
	 *
	 * @since 0.1.0
	 *
	 * @param int|WP_Post $post  Post.
	 * @param int         $level Level.
	 */
	public function single_row( $post, $level = 0 ): void {
		$post = get_post( $post );
		if ( ! $post instanceof WP_Post || Single::is_hidden( $post ) ) {
			return;
		}
		if ( null === $this->rows ) {
			$this->show( $post, $level, Tree::all_above( $post ) );
		} else {
			$this->rows[] = array( $post, $level );
		}
	}

	/**
	 * Shows the title. If WordPress does not know the level, such as in a search, it counts all contents above by itself.
	 *
	 * It names the one above in the row only if it has counted, so the level cannot simply be given to it: the name would be missing where something is hidden, and tell that.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Post.
	 */
	public function column_title( $post ): void {
		$print = function () use ( $post ): string {
			ob_start();
			parent::column_title( $post );

			return (string) ob_get_clean();
		};
		$html  = $print();
		// Also if the level is right, so that every row is made in the same way.
		if ( $this->current_level > 0 ) {
			// A dash for each level, in WordPress 6.7 with nothing around it.
			$html = preg_replace_callback( '~(?<=>)((?:<span aria-hidden="true">)?&#8212;(?:</span>)? )(?:\1){' . ( $this->current_level - 1 ) . '}~', fn ( array $found ): string => str_repeat( $found[1], $this->shown_level ), $html, 1, $count );
			if ( 1 !== $count ) {
				// Another WordPress shows the level in another way. Then no row names the one above, but none has the level of the database either.
				$this->current_level = $this->shown_level;
				$html                = $print();
			}
		}
		echo $html; // phpcs:ignore WordPress.Security.EscapeOutput -- Written by WordPress.
	}

	/**
	 * Shows a row at the level where somebody sees the content.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post  Post.
	 * @param int     $level Level WordPress has for it, 0 also if it does not know it or shows none.
	 * @param array   $above IDs of all contents above it.
	 * @phpstan-param list<int<1, max>> $above
	 */
	private function show( WP_Post $post, int $level, array $above ): void {
		$number = count( $above );
		$say    = static fn ( mixed $classes ): mixed => is_array( $classes ) ? array_map( static fn ( mixed $name ): mixed => is_string( $name ) ? preg_replace( '/^level-\d+$/', "level-$number", $name ) : $name, $classes ) : $classes;
		$copy   = clone $post;

		$copy->post_parent = $above[0] ?? 0;
		$this->shown_level = $number;
		add_filter( 'post_class', $say, PHP_INT_MIN );
		parent::single_row( $copy, $level > 0 ? $number : 0 );
		remove_filter( 'post_class', $say, PHP_INT_MIN );
	}
}
