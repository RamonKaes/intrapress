<?php
/**
 * Bootstrap for integration tests with the WordPress test suite.
 *
 * @package IntraPress
 */

$intrapress_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! $intrapress_tests_dir ) {
	$intrapress_tests_dir = rtrim( sys_get_temp_dir(), '/\\' ) . '/wordpress-tests-lib';
}

if ( ! file_exists( $intrapress_tests_dir . '/includes/functions.php' ) ) {
	// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- WordPress is not loaded yet.
	fwrite( STDERR, "WordPress test suite not found in $intrapress_tests_dir. Run the tests through wp-env: npm run test:php\n" );
	exit( 1 );
}

// An autosave in the REST API sets the constant DOING_AUTOSAVE, and WordPress keeps no revision for the rest of the process then. It does not set it if this one is there. It is false, since these are not the tests of WordPress itself.
define( 'WP_RUN_CORE_TESTS', false );
define( 'WP_TESTS_PHPUNIT_POLYFILLS_PATH', dirname( __DIR__, 2 ) . '/vendor/yoast/phpunit-polyfills' );

require_once $intrapress_tests_dir . '/includes/functions.php';

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		global $wpdb;
		// The test suite sets up the tables of WordPress anew, but knows nothing of ours: those of the
		// last run would hide that an installation no longer creates them.
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->base_prefix ) . '%' . $wpdb->esc_like( 'intrapress_' ) . '%' ) ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DROP TABLE %i', $table ) );
		}

		// The test suite leaves out the abilities of WordPress. The leak test asks them as well.
		remove_action( 'wp_abilities_api_categories_init', '_unhook_core_ability_categories_registration', 1 );
		remove_action( 'wp_abilities_api_init', '_unhook_core_abilities_registration', 1 );

		// The guards take routes, types and screens from what is registered, so everything a site can choose is on. A test that needs it off stores a no.
		tests_add_filter( 'default_option_intrapress_news_channels', static fn (): string => '1', PHP_INT_MAX );
		tests_add_filter( 'default_option_intrapress_module_info_pages', static fn (): string => '1', PHP_INT_MAX );

		require dirname( __DIR__, 2 ) . '/intrapress.php';
	}
);

require $intrapress_tests_dir . '/includes/bootstrap.php';

// A term has an ID and another one in its taxonomy. In a new database both are the same number, so code that takes one for the other works, and on a site with a history it does not.
$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'ALTER TABLE %i AUTO_INCREMENT = 100000', $GLOBALS['wpdb']->term_taxonomy ) );
// The guards ask each route of the REST API for the ID of a term. If a menu item had the same number, they would find that one.
$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'ALTER TABLE %i AUTO_INCREMENT = 200000', $GLOBALS['wpdb']->terms ) );

require_once dirname( __DIR__ ) . '/support/class-source-audit.php';
require_once dirname( __DIR__ ) . '/support/class-rest-audit.php';
require_once dirname( __DIR__ ) . '/support/class-table-audit.php';
require_once dirname( __DIR__ ) . '/support/class-log-data.php';
require_once dirname( __DIR__ ) . '/support/class-query-count.php';
require_once dirname( __DIR__ ) . '/support/class-locations.php';
require_once dirname( __DIR__ ) . '/support/class-departments.php';
require_once dirname( __DIR__ ) . '/support/class-assignments.php';
require_once dirname( __DIR__ ) . '/support/class-grants.php';
require_once dirname( __DIR__ ) . '/support/class-notices.php';
require_once dirname( __DIR__ ) . '/support/trait-notice-tree.php';
require_once dirname( __DIR__ ) . '/support/class-news.php';
require_once dirname( __DIR__ ) . '/support/class-info-pages.php';
require_once dirname( __DIR__ ) . '/support/class-parallel.php';
require_once dirname( __DIR__ ) . '/support/class-meanwhile.php';
require_once dirname( __DIR__ ) . '/support/class-leak-audit.php';
require_once dirname( __DIR__ ) . '/support/class-stopped.php';
require_once dirname( __DIR__ ) . '/support/class-term-screen.php';
require_once dirname( __DIR__ ) . '/support/class-secret.php';
require_once dirname( __DIR__ ) . '/support/class-widening.php';
require_once dirname( __DIR__ ) . '/support/trait-queried-site.php';
require_once dirname( __DIR__ ) . '/support/trait-page-ways.php';
require_once dirname( __DIR__ ) . '/support/trait-rest-ways.php';
require_once dirname( __DIR__ ) . '/support/trait-admin-ways.php';
require_once dirname( __DIR__ ) . '/support/trait-xmlrpc-ways.php';
require_once dirname( __DIR__ ) . '/support/trait-tree-ways.php';
require_once dirname( __DIR__ ) . '/support/class-ways.php';
require_once dirname( __DIR__ ) . '/support/class-clean-state.php';
