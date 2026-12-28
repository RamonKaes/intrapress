<?php
/**
 * Deletion of locations.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Locations;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Senders;
use IntraPress\Database\DB;
use IntraPress\Database\Lock;
use IntraPress\Database\Schema;
use IntraPress\Organization\Department_Field;
use IntraPress\Permissions\Grants;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a location that is in use from being deleted for good, and the headquarters also from the Trash.
 *
 * Assignments, departments and the audiences of contents refer to a location by its ID. Without the location they would point to nothing, and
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
		add_filter( 'pre_trash_post', array( self::class, 'refuse_trash' ), 10, 2 );
		add_filter( 'pre_delete_post', array( self::class, 'refuse' ), 10, 2 );
		add_action( 'after_delete_post', array( self::class, 'unlock' ), 10, 2 );
	}

	/**
	 * Stops the headquarters from going to the Trash.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $check Null to go on, anything else to stop.
	 * @param WP_Post $post  Post.
	 * @return mixed
	 */
	public static function refuse_trash( mixed $check, WP_Post $post ): mixed {
		return null === $check && Headquarters::is( $post->ID ) ? false : $check;
	}

	/**
	 * Stops the deletion of a location that is in use, or may be, and of the headquarters.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $check Null to go on, anything else to stop.
	 * @param WP_Post $post  Post.
	 * @return mixed
	 */
	public static function refuse( mixed $check, WP_Post $post ): mixed {
		if ( null !== $check || Post_Type::NAME !== $post->post_type ) {
			return $check;
		}
		if ( Headquarters::is( $post->ID ) ) {
			return false;
		}
		// Nobody can be assigned to it between this look and the deletion.
		if ( ! Lock::take() ) {
			return false;
		}
		if ( false === self::is_used( $post->ID ) ) {
			return null;
		}
		Lock::release();

		return false;
	}

	/**
	 * Lets others change the organization again after a location is gone.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id ID of the post.
	 * @param WP_Post $post    Post.
	 */
	public static function unlock( int $post_id, WP_Post $post ): void {
		if ( Post_Type::NAME === $post->post_type ) {
			Lock::release();
		}
	}

	/**
	 * Tells whether something refers to a location: a department that exists there, a granted role, an assignment, or a content that is meant for it or written in its name. Assignments that
	 * are over count as well: they say who worked where.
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

		if ( '0' !== $found ) {
			return null === $found ? null : true;
		}
		$is_granted = Grants::have_location( $post_id );
		if ( false !== $is_granted ) {
			return $is_granted;
		}

		// WordPress stores the list as text, in which the number of a place looks like an ID. So what the database
		// finds is read again.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- get_terms() does not say whether the database answered.
		$lists = $wpdb->get_col( (string) $wpdb->prepare( 'SELECT meta_value FROM %i WHERE meta_key = %s AND meta_value LIKE %s', $wpdb->termmeta, Department_Field::Locations->key(), '%' . $wpdb->esc_like( "i:$post_id;" ) . '%' ) );
		if ( '' !== $wpdb->last_error ) {
			return null;
		}
		foreach ( $lists as $list ) {
			$ids = maybe_unserialize( (string) $list );
			if ( is_array( $ids ) && in_array( $post_id, $ids, true ) ) {
				return true;
			}
		}

		return match ( Audiences::have( 'location', $post_id ) ) {
			null  => null,
			true  => true,
			false => Senders::have( 'location', $post_id ),
		};
	}

	/**
	 * Says why a location cannot be deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the location, 0 for several.
	 * @return string
	 */
	public static function refusal( int $post_id = 0 ): string {
		return Headquarters::is( $post_id ) ? Headquarters::refusal() : __( 'A location cannot be deleted while people are or were assigned to it, somebody has or had a role for it, a department exists there, or a content is meant for it or written in its name. It can stay in the Trash.', 'intrapress' );
	}
}
