<?php
/**
 * Removal of the data.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

use IntraPress\Audit\Retention;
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
	 * Tells whether a stored value is the choice to delete the data. It is compared strictly: nothing
	 * that is stored by mistake may delete an intranet.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	public static function is_chosen( mixed $value ): bool {
		return in_array( $value, array( '1', 1, true ), true );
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
		if ( ! self::is_chosen( get_option( Options::DELETE_DATA ) ) ) {
			return false;
		}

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
