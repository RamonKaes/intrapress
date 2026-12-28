<?php
/**
 * Who stands as the author of a content.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Permissions\Access;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Holds that nobody is made the author of a content by somebody without the right for the whole organization.
 *
 * Whoever wrote a content sees it, whoever it is meant for. In WordPress everybody who may change the posts of others may choose their author, and with that would show a content to anybody.
 *
 * @since 0.1.0
 */
final class Authors {

	/**
	 * Registers the hook.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'wp_insert_post_data', array( self::class, 'keep' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Tells whether whoever is logged in may choose the author of contents of a type.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Name of the post type.
	 * @return bool True for a type that is not checked here, see `Publication::concerns()`.
	 */
	public static function may_choose( string $type ): bool {
		$module = Audiences::module( $type );

		return ! Publication::concerns( $type ) || ( null !== $module && Access::may( get_current_user_id(), $module, Right::Edit, array( Scope::organization() ) ) );
	}

	/**
	 * Keeps the author a content has, or takes whoever adds it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data    Slashed data of the post; another plugin may have made something else of it.
	 * @param mixed $postarr Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public static function keep( mixed $data, mixed $postarr ): mixed {
		if ( ! is_array( $data ) || ! is_string( $data['post_type'] ?? null ) || ! Publication::concerns( $data['post_type'] ) || ! is_user_logged_in() ) {
			return $data;
		}
		$id     = is_array( $postarr ) && is_numeric( $postarr['ID'] ?? null ) ? (int) $postarr['ID'] : 0;
		$author = self::before( $id );
		if ( ! is_numeric( $data['post_author'] ?? null ) || (int) $data['post_author'] === $author || self::may_choose( $data['post_type'] ) ) {
			return $data;
		}
		$data['post_author'] = $author;

		return $data;
	}

	/**
	 * Returns the author a content has.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content, 0 for a new one.
	 * @return int Whoever is logged in for a new one.
	 */
	public static function before( int $post_id ): int {
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		return null === $post ? get_current_user_id() : (int) $post->post_author;
	}
}
