<?php
/**
 * One of several processes that `Parallel` starts at the same time.
 *
 * It loads the WordPress of the test suite as the bootstrap does, but resets nothing.
 *
 * @package IntraPress
 */

use IntraPress\Tests\Support\Parallel;

$intrapress_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( PHP_SAPI !== 'cli' || ! isset( $argv[2] ) ) {
	exit( 1 );
}
if ( ! $intrapress_tests_dir ) {
	$intrapress_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

require $intrapress_tests_dir . '/wp-tests-config.php';
require $intrapress_tests_dir . '/includes/functions.php';
tests_reset__SERVER();
define( 'DISABLE_WP_CRON', true );
if ( '1' === $argv[1] ) {
	define( 'MULTISITE', true );
	define( 'SUBDOMAIN_INSTALL', false );
	$GLOBALS['base'] = '/';
}
tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		require dirname( __DIR__, 2 ) . '/intrapress.php';
	}
);

require ABSPATH . 'wp-settings.php';
require ABSPATH . 'wp-admin/includes/user.php';
require __DIR__ . '/class-parallel.php';
require __DIR__ . '/class-notices.php';

Parallel::work( $argv[2] );
