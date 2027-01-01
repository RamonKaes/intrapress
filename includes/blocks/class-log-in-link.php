<?php
/**
 * Link to log in on the page with all news.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

use IntraPress\News\Post_Type;
use WP_Block;

defined( 'ABSPATH' ) || exit;

/**
 * Tells visitors on the page with all news to log in. They read there that nothing is new, as somebody for whom there is nothing does, and would not know why.
 *
 * It stands there whether there is news or not, so nobody learns from it that there is some. Lists on other pages do not have it: several of them can stand on one page.
 *
 * @since 0.1.0
 */
final class Log_In_Link {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'render_block_core/query-no-results', array( self::class, 'add' ), 10, 3 );
	}

	/**
	 * Adds the link below what the list of the page says if it is empty. With items WordPress leaves the whole block out.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html     HTML of the block; another plugin may have made something else of it.
	 * @param mixed $block    Not used.
	 * @param mixed $instance Block.
	 * @return mixed
	 */
	public static function add( mixed $html, mixed $block = null, mixed $instance = null ): mixed {
		$query = $instance instanceof WP_Block ? $instance->context['query'] ?? null : null;
		if ( ! is_string( $html ) || '' === trim( $html ) || is_user_logged_in() || ! is_post_type_archive( Post_Type::NAME ) || ! is_array( $query ) || true !== ( $query['inherit'] ?? false ) ) {
			return $html;
		}
		// As the block "Login/out" of WordPress comes back to the page.
		$host    = isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_HOST'] ) ) : '';
		$path    = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? sanitize_url( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$address = wp_login_url( set_url_scheme( "http://$host$path" ) );
		$link    = sprintf( '<p><a href="%1$s">%2$s</a></p>', esc_url( $address ), esc_html__( 'Log in to see the news that is meant for you.', 'intrapress' ) );
		$end     = strrpos( $html, '</div>' );

		// Within the block, so that it gets the same width and the same space.
		return false === $end ? $html . $link : substr_replace( $html, $link, $end, 0 );
	}
}
