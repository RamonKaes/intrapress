<?php
/**
 * Bootstrap for unit tests that run without WordPress.
 *
 * @package IntraPress
 */

// The plugin files exit early without this constant.
define( 'ABSPATH', __DIR__ . '/' );

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once dirname( __DIR__, 2 ) . '/includes/class-autoloader.php';
require_once dirname( __DIR__ ) . '/support/class-source-audit.php';

IntraPress\Autoloader::register( 'IntraPress', dirname( __DIR__, 2 ) . '/includes' );
