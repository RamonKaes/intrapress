<?php
/**
 * Removal of the data.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

use IntraPress\Database\DB;
use IntraPress\Database\Network;
use IntraPress\Database\Schema;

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
			self::remove_data_if_chosen();
			return;
		}

		Network::drop_tables_of_deleted_sites();

		// The main site is not noted if it had its tables before it became a network.
		$sites = array_merge( array( get_main_site_id( get_main_network_id() ) ), Network::sites() );
		foreach ( array_unique( $sites ) as $site_id ) {
			switch_to_blog( $site_id );
			self::remove_data_if_chosen();
			restore_current_blog();
		}
	}

	/**
	 * Removes the data of the current site if it chose that.
	 *
	 * @since 0.1.0
	 */
	private static function remove_data_if_chosen(): void {
		// Compared strictly: nothing that is stored by mistake may delete an intranet.
		if ( ! in_array( get_option( Options::DELETE_DATA ), array( '1', 1, true ), true ) ) {
			return;
		}

		Schema::drop( DB::wpdb()->prefix );
		// The choice goes last, so that a removal that dies can be repeated.
		foreach ( array_diff( Options::names(), array( Options::DELETE_DATA ) ) as $name ) {
			delete_option( $name );
		}
		Network::remove_site( get_current_blog_id() );
		delete_option( Options::DELETE_DATA );
	}
}
