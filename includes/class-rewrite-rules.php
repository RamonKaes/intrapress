<?php
/**
 * Addresses of the pages for employees.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

use IntraPress\Database\Network;
use IntraPress\Permissions\Module;

defined( 'ABSPATH' ) || exit;

/**
 * Has WordPress make its list of addresses again when those of the plugin change.
 *
 * WordPress keeps the list in the option `rewrite_rules` and makes it only when it is not there. `flush_rewrite_rules()` would make it at once, but the types of this request can be those from before: a module that is switched on
 * has registered its type without addresses. So the list is only taken away, and the next page makes it.
 *
 * @since 0.1.0
 */
final class Rewrite_Rules {

	/**
	 * Registers the hooks: the addresses of a module come and go with its switch.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		foreach ( Module::cases() as $module ) {
			$option = $module->option();
			if ( null !== $option ) {
				add_action( "add_option_$option", array( self::class, 'renew' ), 10, 0 );
				add_action( "update_option_$option", array( self::class, 'renew' ), 10, 0 );
				add_action( "delete_option_$option", array( self::class, 'renew' ), 10, 0 );
			}
		}
	}

	/**
	 * Takes the list away. Also runs after an update of the plugin that adds addresses.
	 *
	 * @since 0.1.0
	 */
	public static function renew(): void {
		delete_option( 'rewrite_rules' );
	}

	/**
	 * Takes the lists away when the plugin is activated or deactivated, on a network those of all sites that have it. Another plugin or theme can have made one while it was off, and a site hears of neither by itself.
	 *
	 * WordPress leaves such a round out on a network with more than 10,000 sites. There the addresses of a site change when somebody saves its permalinks.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $is_network Whether it is for the whole network.
	 */
	public static function renew_all( mixed $is_network = false ): void {
		if ( true === $is_network && is_multisite() && ! wp_is_large_network() ) {
			foreach ( Network::sites() as $site_id ) {
				delete_blog_option( $site_id, 'rewrite_rules' );
			}
		}
		self::renew();
	}
}
