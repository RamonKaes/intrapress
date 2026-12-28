<?php
/**
 * Deletion of locations.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Locations;

use IntraPress\Database\DB;
use IntraPress\Database\Schema;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a location that is in use from being deleted for good.
 *
 * Assignments refer to a location by its ID. Without the location they would point to nothing, and
 * nobody could say any more what somebody was allowed to see, or why. So it can go to the Trash, which changes
 * no assignment, but not further. That holds for every way: the screens, the REST API, WP-CLI and
 * `wp_scheduled_delete`, which empties the Trash after 30 days without asking anybody.
 *
 * @since 0.1.0
 */
final class Deletion {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'pre_delete_post', array( self::class, 'refuse' ), 10, 2 );
	}

	/**
	 * Stops the deletion of a location that is in use, or may be.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $check Null to go on, anything else to stop.
	 * @param WP_Post $post  Post.
	 * @return mixed
	 */
	public static function refuse( mixed $check, WP_Post $post ): mixed {
		return null === $check && Post_Type::NAME === $post->post_type && false !== self::is_used( $post->ID ) ? false : $check;
	}

	/**
	 * Tells whether something refers to a location. Assignments that are over count as well: they
	 * say who worked where.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the location.
	 * @return ?bool Null if the database does not answer. That is no proof that nothing does.
	 */
	public static function is_used( int $post_id ): ?bool {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin, and the answer has to be current.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ( SELECT 1 FROM %i WHERE location_id = %d LIMIT 1 ) AS found', Schema::table( 'assignments' ), $post_id ) );

		return null === $found ? null : '0' !== $found;
	}

	/**
	 * Says why a location cannot be deleted.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function refusal(): string {
		return __( 'A location cannot be deleted while people are or were assigned to it. It can stay in the Trash.', 'intrapress' );
	}
}
