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
	 * Argument of a list of pages with the ID of the one it has above the current page, 0 for none. For a list that leaves out more than what is hidden.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ABOVE = 'intrapress_above';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// First, so that the class stands where WordPress would have put it.
		add_filter( 'page_css_class', array( self::class, 'mark_parent' ), PHP_INT_MIN, 5 );
		add_filter( 'page_attributes_dropdown_pages_args', array( self::class, 'select_parent' ), PHP_INT_MIN, 2 );
		add_filter( 'wp_dropdown_pages', array( self::class, 'name_shown' ), 10, 3 );
		add_filter( 'get_ancestors', array( self::class, 'name_all_above' ), PHP_INT_MIN, 4 );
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
	 * @param mixed $arguments  Arguments of the list. `ABOVE` says what the list has above the current page, if that can be another one.
	 * @param mixed $current_id ID of the current page.
	 * @return mixed
	 */
	public static function mark_parent( mixed $classes, mixed $page = null, mixed $depth = 0, mixed $arguments = array(), mixed $current_id = 0 ): mixed {
		$current = is_numeric( $current_id ) && (int) $current_id > 0 ? get_post( (int) $current_id ) : null;
		if ( ! Tree::has( $current ) ) {
			return $classes;
		}
		$above = is_array( $arguments ) ? $arguments[ self::ABOVE ] ?? null : null;
		if ( is_array( $classes ) && $page instanceof WP_Post && ( $above ?? Tree::above( $current ) ) === $page->ID && ! in_array( 'current_page_parent', $classes, true ) ) {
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
		return is_array( $arguments ) && Tree::has( $post ) ? array( 'selected' => (int) Tree::above( $post ) ) + $arguments : $arguments;
	}

	/**
	 * Adds to the choice of the one above in the form of a content what it shows, so that `Tree_Changes` can tell a move from an old form. Meanwhile somebody else can have moved something, or published one in between.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html      HTML of the choice, empty if there is nothing to choose.
	 * @param mixed $arguments Arguments for it.
	 * @param mixed $pages     Posts that can be chosen. WordPress offers no draft, so what stands below one is shown at the top there.
	 * @return mixed
	 */
	public static function name_shown( mixed $html, mixed $arguments = array(), mixed $pages = array() ): mixed {
		if ( ! is_string( $html ) || '' === $html || ! is_array( $arguments ) || 'parent_id' !== ( $arguments['name'] ?? '' ) || ! in_array( $arguments['post_type'] ?? '', Tree::types(), true ) ) {
			return $html;
		}
		$selected = is_numeric( $arguments['selected'] ?? null ) ? (int) $arguments['selected'] : 0;
		$offered  = array_filter( (array) $pages, static fn ( mixed $page ): bool => $page instanceof WP_Post && $page->ID === $selected );
		$shown    = array() === $offered ? 0 : $selected;

		return $html . sprintf( '<input type="hidden" name="%s" value="%d">', esc_attr( Tree_Queries::SHOWN ), $shown );
	}

	/**
	 * Returns what stands above a content for a theme or a plugin that asks for all of them.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $ids    IDs, the next one first.
	 * @param mixed $id     ID of the content.
	 * @param mixed $name   Not used.
	 * @param mixed $source What the ID is of.
	 * @return mixed
	 */
	public static function name_all_above( mixed $ids, mixed $id = 0, mixed $name = '', mixed $source = '' ): mixed {
		$post = 'post_type' === $source && is_numeric( $id ) && (int) $id > 0 ? get_post( (int) $id ) : null;

		return Tree::has( $post ) ? Tree::all_above( $post ) : $ids;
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
