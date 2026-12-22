<?php
/**
 * Plugin bootstrap.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the parts of the plugin to WordPress.
 *
 * @since 0.1.0
 */
final class Plugin {

	/**
	 * Registers the hooks of the plugin. Runs on `plugins_loaded`.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		Database\Installer::register();
		Database\Network::register();
		Capabilities::register();
		Audit\WordPress_Changes::register();
		Audit\Retention::register();
		Audit\Privacy::register();
		REST\Audit_Log_Controller::register();
		Admin\Settings_Screen::register();
		Admin\Audit_Log_Screen::register();
		Admin\Site_Health::register();

		/**
		 * Fires when IntraPress is loaded, so that other plugins can connect to it.
		 *
		 * @since 0.1.0
		 */
		do_action( 'intrapress_loaded' );
	}
}
