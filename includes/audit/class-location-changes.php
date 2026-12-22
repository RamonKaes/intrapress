<?php
/**
 * Changes of locations.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Locations\Post_Type;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Records when a location comes, goes, or becomes active, on the hooks WordPress has for every post.
 *
 * Rights and audiences refer to locations, so the log has to say which there were. Name, address and the
 * other fields change nobody's rights and are free text; their history is in the revisions of the location.
 * Regions only sort locations and are not recorded.
 *
 * @since 0.1.0
 */
final class Location_Changes {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'transition_post_status', array( self::class, 'status_changed' ), 10, 3 );
		add_action( 'deleted_post', array( self::class, 'deleted' ), 10, 2 );
	}

	/**
	 * Returns the status of a location as the log knows it. While somebody fills in the form for a new
	 * location, WordPress has an `auto-draft`, which is no location yet.
	 *
	 * @since 0.1.0
	 *
	 * @param string $status Status in WordPress.
	 * @return array<string, string>
	 */
	private static function values( string $status ): array {
		return in_array( $status, array( 'new', 'auto-draft' ), true ) ? array() : array( Field::Status->value => $status );
	}

	/**
	 * Records a new location or a new status.
	 *
	 * @since 0.1.0
	 *
	 * @param string  $new_status New status.
	 * @param string  $old_status Old status, `new` if there was none.
	 * @param WP_Post $post       Post.
	 */
	public static function status_changed( string $new_status, string $old_status, WP_Post $post ): void {
		$before = self::values( $old_status );
		$after  = self::values( $new_status );
		// WordPress fires this with every save.
		if ( Post_Type::NAME === $post->post_type && $before !== $after ) {
			Log::record( array() === $before ? Action::Location_Added : Action::Location_Status_Changed, $post->ID, $before, $after );
		}
	}

	/**
	 * Records a location that is gone.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id ID of the post.
	 * @param WP_Post $post    Post as it was.
	 */
	public static function deleted( int $post_id, WP_Post $post ): void {
		$before = self::values( $post->post_status );
		if ( Post_Type::NAME === $post->post_type && array() !== $before ) {
			Log::record( Action::Location_Deleted, $post_id, $before, array() );
		}
	}
}
