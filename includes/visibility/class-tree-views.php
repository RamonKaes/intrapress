<?php
/**
 * Places where WordPress says what stands above a content.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Admin\Contents_List_Table;
use WP_Post;
use WP_Posts_List_Table;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Has the lists and forms of WordPress show a content below the one somebody sees above it, see `Tree`. They read the post without a query, so `Tree_Queries` does not come there. For the REST API, XML-RPC and the export see `References` and `Export`.
 *
 * @since 0.1.0
 */
final class Tree_Views {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// First, so that the class stands where WordPress would have put it.
		add_filter( 'page_css_class', array( self::class, 'mark_parent' ), PHP_INT_MIN, 5 );
		add_filter( 'page_attributes_dropdown_pages_args', array( self::class, 'select_parent' ), PHP_INT_MIN, 2 );
		// Last, to see whether another plugin has chosen one.
		add_filter( 'wp_list_table_class_name', array( self::class, 'choose_table' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Marks the one above the current content in a list of pages. WordPress marks the one the database has, which is not in the list if it is hidden.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $classes    CSS classes of an item.
	 * @param mixed $page       Post of the item.
	 * @param mixed $depth      Not used.
	 * @param mixed $arguments  Not used.
	 * @param mixed $current_id ID of the current page.
	 * @return mixed
	 */
	public static function mark_parent( mixed $classes, mixed $page = null, mixed $depth = 0, mixed $arguments = array(), mixed $current_id = 0 ): mixed {
		$current = is_numeric( $current_id ) && (int) $current_id > 0 ? get_post( (int) $current_id ) : null;
		if ( is_array( $classes ) && $page instanceof WP_Post && Tree::has( $current ) && Tree::above( $current ) === $page->ID && ! in_array( 'current_page_parent', $classes, true ) ) {
			$classes[] = 'current_page_parent';
		}

		return $classes;
	}

	/**
	 * Selects the one above in the form of a content.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $arguments Arguments for the choice.
	 * @param mixed $post      Post.
	 * @return mixed
	 */
	public static function select_parent( mixed $arguments, mixed $post = null ): mixed {
		return is_array( $arguments ) && Tree::has( $post ) ? array( 'selected' => Tree::above( $post ) ) + $arguments : $arguments;
	}

	/**
	 * Chooses the table for the list of contents, unless another plugin has one of its own for it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $name      Name of the class.
	 * @param mixed $arguments Arguments for it, with the screen.
	 * @return mixed
	 */
	public static function choose_table( mixed $name, mixed $arguments = array() ): mixed {
		$screen = is_array( $arguments ) ? $arguments['screen'] ?? null : null;

		return WP_Posts_List_Table::class === $name && $screen instanceof WP_Screen && in_array( $screen->post_type, Tree::types(), true ) ? Contents_List_Table::class : $name;
	}
}
