<?php
/**
 * Removal of the data.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

use IntraPress\Assignments\Upkeep;
use IntraPress\Audience\Term_Store;
use IntraPress\Audit\Retention;
use IntraPress\Database\DB;
use IntraPress\Database\Network;
use IntraPress\Database\Schema;
use IntraPress\Info_Pages\Post_Type as Info_Pages;
use IntraPress\Locations\Deletion;
use IntraPress\Locations\Post_Type;
use IntraPress\News\Channels;
use IntraPress\News\Post_Type as News;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use IntraPress\Organization\Term_Deletion;
use IntraPress\Visibility\Files;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the data when the plugin is deleted, on the sites that chose it. All others keep
 * everything, so that installing the plugin again brings the intranet back.
 *
 * @since 0.1.0
 */
final class Uninstaller {

	/**
	 * Removes the data of every site that chose it.
	 *
	 * On a network WordPress deletes a plugin in one request. If there are too many sites for it, the
	 * plugin is still there afterwards, and deleting it again goes on with the sites that are left.
	 *
	 * @since 0.1.0
	 */
	public static function run(): void {
		if ( ! is_multisite() ) {
			if ( self::remove_data_if_chosen() ) {
				self::remove_user_options();
			}
			return;
		}

		Network::drop_tables_of_deleted_sites();

		// The main site is not noted if it had its tables before it became a network.
		$sites = array_merge( array( get_main_site_id( get_main_network_id() ) ), Network::sites() );
		$kept  = 0;
		foreach ( array_unique( $sites ) as $site_id ) {
			switch_to_blog( $site_id );
			// Asked first, since the removal deletes the version. A site that never had the plugin keeps nothing.
			$has_data = false !== get_option( Options::DB_VERSION );
			$kept    += self::remove_data_if_chosen() || ! $has_data ? 0 : 1;
			restore_current_blog();
		}
		// These belong to the users of all sites.
		if ( 0 === $kept ) {
			self::remove_user_options();
		}
	}

	/**
	 * Removes all news with their channels, info pages, locations, regions, departments, positions, rules of audiences and senders of the current site, with fields and revisions.
	 *
	 * @since 0.1.0
	 */
	private static function remove_content(): void {
		// The plugin is not loaded, but WordPress has to know the types. If it is, because it is active on
		// another site of the network, it would keep what is in use.
		Post_Type::register_types();
		Departments::register_type();
		Positions::register_type();
		Term_Store::register_types();
		News::register_type();
		Info_Pages::register_type();
		remove_filter( 'pre_delete_post', array( Deletion::class, 'refuse' ) );
		remove_action( 'pre_delete_term', array( Term_Deletion::class, 'stop' ) );
		remove_filter( 'terms_clauses', array( Term_Store::class, 'leave_out_of_lists' ), PHP_INT_MAX );

		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WP_Query leaves out some statuses.
		foreach ( $wpdb->get_col( (string) $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type IN ( %s, %s, %s )', $wpdb->posts, News::NAME, Info_Pages::NAME, Post_Type::NAME ) ) as $id ) {
			wp_delete_post( (int) $id, true );
		}
		foreach ( array( ...Term_Store::names(), Post_Type::REGION, Departments::NAME, Positions::NAME, Channels::NAME ) as $taxonomy ) {
			$terms = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);
			foreach ( is_array( $terms ) ? array_filter( $terms, 'is_int' ) : array() as $id ) {
				wp_delete_term( $id, $taxonomy );
			}
		}
	}

	/**
	 * Removes what users chose for the screens of the plugin.
	 *
	 * @since 0.1.0
	 */
	private static function remove_user_options(): void {
		foreach ( User_Options::names() as $name ) {
			delete_metadata( 'user', 0, $name, '', true );
		}
	}

	/**
	 * Removes the data of the current site if it chose that. Its scheduled events go in any case:
	 * without the plugin they do nothing.
	 *
	 * @since 0.1.0
	 *
	 * @return bool Whether it chose that.
	 */
	private static function remove_data_if_chosen(): bool {
		Retention::unschedule();
		Upkeep::unschedule();
		if ( ! Options::is_chosen( get_option( Options::DELETE_DATA ) ) ) {
			return false;
		}

		self::remove_content();
		delete_post_meta_by_key( Files::MARK );
		Schema::drop( DB::wpdb()->prefix );
		// The version goes first, since without it nothing writes to the audit log any more. The choice
		// goes last, so that a removal that dies can be repeated.
		foreach ( array_diff( Options::names(), array( Options::DELETE_DATA ) ) as $name ) {
			delete_option( $name );
		}
		Network::remove_site( get_current_blog_id() );
		delete_option( Options::DELETE_DATA );

		return true;
	}
}
