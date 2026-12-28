<?php
/**
 * Addresses of the pages for employees.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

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
	 * Takes the list away. Also runs after an update of the plugin that adds addresses, and when it is deactivated.
	 *
	 * @since 0.1.0
	 */
	public static function renew(): void {
		delete_option( 'rewrite_rules' );
	}
}
