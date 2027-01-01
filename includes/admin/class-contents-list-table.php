<?php
/**
 * List of contents that can stand below others.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use ArrayObject;
use IntraPress\Audience\Term_Store;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Visibility\Single;
use IntraPress\Visibility\Tree;
use WP_Post;
use WP_Posts_List_Table;
use WP_Query;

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
		$query  = $GLOBALS['wp_query'] ?? null;
		$posts  = array() === $posts && $query instanceof WP_Query ? (array) $query->posts : $posts;
		$placed = array();
		// In a search WordPress makes no tree.
		if ( $this->hierarchical_display && empty( $_REQUEST['s'] ) ) { // phpcs:ignore WordPress.Security -- As WordPress asks.
			list( $placed, $rest ) = self::tree( $posts );
			// WordPress finds out which of them are on the page. It would go up from the first one in the database, so nothing seems to stand above any.
			$posts = array_map( static fn ( int $id ): object => (object) array( 'ID' => $id, 'post_parent' => 0 ), array( ...$placed, ...$rest ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
		/**
		 * Rows, see `$rows`.
		 *
		 * @var ArrayObject<int, array{WP_Post, int}> $rows
		 */
		$rows       = new ArrayObject();
		$this->rows = $rows;
		// It writes something for each row, also for one that is hidden.
		ob_start();
		parent::display_rows( $posts, $level );
		ob_end_clean();
		$this->rows = null;
		// Whether somebody sees a row is asked for all of them together, or the database would be asked about each one without a sender or an audience.
		Term_Store::prime( array_map( static fn ( array $row ): int => $row[0]->ID, $rows->getArrayCopy() ) );
		$rows  = array_values( array_filter( $rows->getArrayCopy(), static fn ( array $row ): bool => ! Single::is_hidden( $row[0] ) ) );
		$above = Tree::all_above_each( array_map( static fn ( array $row ): int => $row[0]->ID, $rows ) );
		// The title of each one above is shown, and WordPress asks for its audience.
		_prime_post_caches( array_values( array_unique( array_merge( ...array_values( $above ) ) ) ), true, false );
		$first   = isset( $rows[0] ) ? $rows[0][0]->ID : 0;
		$leading = in_array( $first, $placed, true ) ? array_reverse( $above[ $first ], true ) : array();
		$ids     = array_values( array_unique( array( ...array_keys( $above ), ...$leading ) ) );
		Content_List::expect( $ids );
		if ( Post_Type::NAME === $this->screen->post_type ) {
			Info_Page_List::load( $ids );
		}
		foreach ( $leading as $index => $id ) {
			$post = get_post( $id );
			if ( $post instanceof WP_Post ) {
				echo "\t";
				$this->show( $post, 1, array_slice( $above[ $first ], $index + 1 ) );
			}
		}
		foreach ( $rows as list( $post, $level ) ) {
			echo $this->hierarchical_display ? "\t" : '';
			$this->show( $post, in_array( $post->ID, $placed, true ) ? 1 : $level, $above[ $post->ID ] );
		}
	}

	/**
	 * Puts contents into the order WordPress has in the list.
	 *
	 * @since 0.1.0
	 *
	 * @param array $posts Contents with their IDs and what somebody sees above them.
	 * @return array{list<int>, list<int>} IDs of those that can be reached from the top, each followed by what stands below it, and of the rest, with those below the same one together.
	 *
	 * @phpstan-param array<mixed> $posts
	 */
	private static function tree( array $posts ): array {
		$below = array();
		foreach ( $posts as $post ) {
			if ( is_object( $post ) && isset( $post->ID, $post->post_parent ) && is_numeric( $post->ID ) && is_numeric( $post->post_parent ) ) {
				$below[ (int) $post->post_parent ][] = (int) $post->ID;
			}
		}
		$tree = array();
		$next = array_reverse( $below[0] ?? array() );
		while ( array() !== $next ) {
			$id     = array_pop( $next );
			$tree[] = $id;
			array_push( $next, ...array_reverse( $below[ $id ] ?? array() ) );
			unset( $below[ $id ] );
		}
		unset( $below[0] );

		return array( $tree, array_merge( ...array_values( $below ) ) );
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
		if ( ! $post instanceof WP_Post ) {
			return;
		}
		if ( null !== $this->rows ) {
			// `display_rows()` leaves out what is hidden.
			$this->rows[] = array( $post, (int) $level );
		} elseif ( ! Single::is_hidden( $post ) ) {
			$this->show( $post, (int) $level, Tree::all_above( $post ) );
		}
	}

	/**
	 * Shows the title.
	 *
	 * If WordPress does not know the level, such as in a search, it counts all contents above by itself, as the database has them, and names the next one. So it always gets the level here, and the name is added for it. If it
	 * cannot be added one day, it is missing in every such row, also where nothing is hidden.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Post.
	 */
	public function column_title( $post ): void {
		$above = $this->hierarchical_display && 0 === $this->current_level && $this->shown_level > 0 ? get_post( $post->post_parent ) : null;
		if ( null === $above ) {
			parent::column_title( $post );

			return;
		}
		$this->current_level = $this->shown_level;
		ob_start();
		parent::column_title( $post );
		$html = (string) ob_get_clean();
		/** This filter is documented in wp-includes/post-template.php */
		$title = apply_filters( 'the_title', $above->post_title, $above->ID ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- As WordPress asks for it here.
		$type  = get_post_type_object( $post->post_type );
		$label = $type?->labels->parent_item_colon;
		$name  = ' | ' . ( is_string( $label ) ? $label : '' ) . ' ' . esc_html( is_string( $title ) ? $title : '' );
		$end   = strpos( $html, "</strong>\n" );

		echo false === $end ? $html : substr_replace( $html, $name, $end, 0 ); // phpcs:ignore WordPress.Security.EscapeOutput -- Written by WordPress, and the name as WordPress writes it.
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
