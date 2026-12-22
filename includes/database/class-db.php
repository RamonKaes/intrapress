<?php
/**
 * Database object.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Gives the database object of WordPress its type, which a global variable does not have.
 *
 * @since 0.1.0
 */
final class DB {

	/**
	 * Returns the database object of WordPress.
	 *
	 * @since 0.1.0
	 *
	 * @return \wpdb
	 */
	public static function wpdb(): \wpdb {
		/**
		 * Set up by WordPress before it loads a plugin.
		 *
		 * @var \wpdb $wpdb
		 */
		global $wpdb;

		return $wpdb;
	}
}
