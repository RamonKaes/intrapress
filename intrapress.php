<?php
/**
 * Plugin Name:       IntraPress
 * Description:       An intranet in which everyone sees exactly the content of their locations, departments and committees.
 * Version:           0.1.0
 * Requires at least: 6.7
 * Requires PHP:      8.3
 * Author:            Ramon Kaes
 * Author URI:        https://github.com/RamonKaes
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       intrapress
 * Domain Path:       /languages
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

defined( 'ABSPATH' ) || exit;

/**
 * Version of the plugin.
 *
 * @since 0.1.0
 *
 * @var string
 */
const VERSION = '0.1.0';

/**
 * Path of the main plugin file.
 *
 * @since 0.1.0
 *
 * @var string
 */
const PLUGIN_FILE = __FILE__;

/**
 * Directory of the plugin.
 *
 * @since 0.1.0
 *
 * @var string
 */
const PLUGIN_DIR = __DIR__;

require_once PLUGIN_DIR . '/includes/class-autoloader.php';

Autoloader::register( __NAMESPACE__, PLUGIN_DIR . '/includes' );

register_activation_hook( PLUGIN_FILE, array( Database\Installer::class, 'upgrade' ) );
register_activation_hook( PLUGIN_FILE, array( Rewrite_Rules::class, 'renew_all' ) );
register_deactivation_hook( PLUGIN_FILE, array( Audit\Retention::class, 'unschedule' ) );
register_deactivation_hook( PLUGIN_FILE, array( Assignments\Upkeep::class, 'unschedule' ) );
register_deactivation_hook( PLUGIN_FILE, array( Rewrite_Rules::class, 'renew_all' ) );

add_action( 'plugins_loaded', array( new Plugin(), 'register' ) );
