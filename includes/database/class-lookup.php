<?php
/**
 * What exists.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Database;

use IntraPress\Locations\Post_Type;

defined( 'ABSPATH' ) || exit;

/**
 * Asks the database itself whether something exists, and no cache, for changes that hold the lock meanwhile.
 *
 * Null always means that the database did not answer, which is no proof that something is missing.
 *
 * @since 0.1.0
 */
final class Lookup {

	/**
	 * Tells whether a person has an account on this site.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return bool|null
	 */
	public static function has_person( int $user_id ): ?bool {
		$wpdb = DB::wpdb();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- See above.
		$found = is_multisite()
			? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND meta_key = %s', $wpdb->usermeta, $user_id, $wpdb->get_blog_prefix() . 'capabilities' ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ID = %d', $wpdb->users, $user_id ) );
		// phpcs:enable

		return null === $found ? null : '0' !== $found;
	}

	/**
	 * Tells whether a department or position exists.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID.
	 * @param string $taxonomy Taxonomy.
	 * @return bool|null
	 */
	public static function has_term( int $term_id, string $taxonomy ): ?bool {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_id = %d AND taxonomy = %s', $wpdb->term_taxonomy, $term_id, $taxonomy ) );

		return null === $found ? null : '0' !== $found;
	}

	/**
	 * Returns the status of a location.
	 *
	 * @since 0.1.0
	 *
	 * @param int $location_id ID.
	 * @return string|null Empty if there is no such location; one that was only begun is none.
	 */
	public static function location_status( int $location_id ): ?string {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		$status = $wpdb->get_var( $wpdb->prepare( 'SELECT post_status FROM %i WHERE ID = %d AND post_type = %s', $wpdb->posts, $location_id, Post_Type::NAME ) );
		if ( '' !== $wpdb->last_error ) {
			return null;
		}

		return 'auto-draft' === $status ? '' : (string) $status;
	}
}
