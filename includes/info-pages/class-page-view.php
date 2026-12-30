<?php
/**
 * View of an info page.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Database\DB;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Has a theme show an info page as a page. WordPress shows every type but its own `page` as an entry of a blog, with author, date and the entries before and after it.
 *
 * @since 0.1.0
 */
final class Page_View {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'single_template_hierarchy', array( self::class, 'prefer_page' ) );
		add_filter( 'get_previous_post_join', array( self::class, 'leave_out_neighbours' ), 10, 5 );
		add_filter( 'get_next_post_join', array( self::class, 'leave_out_neighbours' ), 10, 5 );
	}

	/**
	 * Puts the template for pages before the one for entries of a blog. One that is made for info pages, or chosen for this one, stays before both.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $templates Names of templates, the first that exists is taken. They end in `.php` for a page, and have no ending where the block editor asks.
	 * @return mixed
	 */
	public static function prefer_page( mixed $templates ): mixed {
		if ( ! is_array( $templates ) ) {
			return $templates;
		}
		$templates = array_values( $templates );
		foreach ( array( '.php', '' ) as $ending ) {
			$place = array_search( "single$ending", $templates, true );
			if ( false !== $place && in_array( 'single-' . Post_Type::NAME . $ending, $templates, true ) ) {
				array_splice( $templates, $place, 0, "page$ending" );
			}
		}

		return $templates;
	}

	/**
	 * Finds nothing when a theme asks for the page before or after an info page. WordPress goes by date, across all areas, and that leads nowhere.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $join           Joins.
	 * @param mixed $in_same_term   Not used.
	 * @param mixed $excluded_terms Not used.
	 * @param mixed $taxonomy       Not used.
	 * @param mixed $post           Post it starts from, a `WP_Post`. Old themes ask without it.
	 * @return mixed
	 */
	public static function leave_out_neighbours( mixed $join, mixed $in_same_term = false, mixed $excluded_terms = '', mixed $taxonomy = '', mixed $post = null ): mixed {
		return $post instanceof WP_Post && Post_Type::NAME === $post->post_type ? DB::limit( $join, '1 = 0' ) : $join;
	}
}
