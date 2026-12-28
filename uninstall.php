<?php
/**
 * Runs when the plugin is deleted.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// WordPress does not load the plugin itself here. The files below ask for ABSPATH, which is set.
require_once __DIR__ . '/includes/class-autoloader.php';

Autoloader::register( __NAMESPACE__, __DIR__ . '/includes' );

Uninstaller::run();
