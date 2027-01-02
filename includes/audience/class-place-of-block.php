<?php
/**
 * Contents around a block.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Known_Ids;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Knows in which content a block stands, for the lists that take their area from it.
 *
 * @since 0.1.0
 */
final class Place_Of_Block {

	/**
	 * Returns the content from the ID WordPress tells a block.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID.
	 * @return int ID. 0 if it only happens to be the first of a list, and if the reader does not see it: what the block shows would tell something of it.
	 */
	public static function content( mixed $post_id ): int {
		$id = is_numeric( $post_id ) && (int) $post_id > 0 ? Known_Ids::post( (int) $post_id ) : 0;

		return $id > 0 && Known_Ids::NONE !== $id && ! self::is_leftover( $id ) ? $id : 0;
	}

	/**
	 * Returns the area of that content.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID.
	 * @return string Key as in `Senders`. Empty if there is no such content, and if it has no area or several.
	 */
	public static function area( mixed $post_id ): string {
		$id   = self::content( $post_id );
		$area = $id > 0 ? Senders::of( $id ) : null;

		return $area instanceof Scope ? Senders::key( $area ) : '';
	}

	/**
	 * Tells whether a content is only the first or the last item of an archive or a search. Outside of its loop WordPress keeps one of them as the current post, and tells each block that it stands there.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return bool
	 */
	private static function is_leftover( int $post_id ): bool {
		$main = $GLOBALS['wp_query'] ?? null;
		$post = $GLOBALS['post'] ?? null;

		// An item of another loop is an object of its own, also if it is the same content.
		return $main instanceof WP_Query && ! $main->is_singular() && ! $main->in_the_loop && $post instanceof WP_Post && $post->ID === $post_id && in_array( $post, (array) $main->posts, true );
	}
}
