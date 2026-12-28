<?php
/**
 * Installation and upgrades.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Database;

use IntraPress\Audit\Log;
use IntraPress\Options;
use IntraPress\Permissions\Administrators;
use IntraPress\Rewrite_Rules;
use WP_Upgrader;

defined( 'ABSPATH' ) || exit;

/**
 * Brings the tables of a site to the version of the code.
 *
 * An update replaces the files without activating the plugin again, so every request compares the
 * versions, as WordPress compares `db_version` with its own. On a network each site does this for
 * itself, on its first request: no request has to walk through all sites, however many there are.
 *
 * Deactivating the plugin changes no data, so there is nothing to do here for it.
 *
 * @since 0.1.0
 */
final class Installer {

	/**
	 * Seconds after which the lock of an upgrade that died is taken over.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const LOCK_TIMEOUT = 15 * MINUTE_IN_SECONDS;

	/**
	 * Seconds before a request tries a failed upgrade again, so that not every request does.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const RETRY_AFTER = HOUR_IN_SECONDS;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// First on `init`, so that the tables are there for everything that uses them.
		add_action( 'init', array( self::class, 'maybe_upgrade' ), 0 );
	}

	/**
	 * Upgrades the current site if its tables are older than the code.
	 *
	 * @since 0.1.0
	 */
	public static function maybe_upgrade(): void {
		if ( self::is_current( get_option( Options::DB_VERSION ) ) ) {
			return;
		}

		$failed = get_option( Options::DB_UPGRADE_FAILED );
		if ( is_numeric( $failed ) && (int) $failed > time() - self::RETRY_AFTER ) {
			return;
		}

		self::upgrade();
	}

	/**
	 * Upgrades the current site, also right after a failure. Runs when the plugin is activated, and then makes sure as well that
	 * there is an administrator: the last one can have been deleted while the plugin was off.
	 *
	 * When it is activated for a network, this is the main site; the others follow on their next
	 * request.
	 *
	 * @since 0.1.0
	 */
	public static function upgrade(): void {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';

		$lock = substr( Options::DB_UPGRADE_LOCK, 0, -strlen( '.lock' ) );
		if ( ! WP_Upgrader::create_lock( $lock, self::LOCK_TIMEOUT ) ) {
			// Another request is upgrading; the next one looks again.
			return;
		}

		// That request may have finished just before the lock was free.
		$version = self::stored_version();
		if ( ! self::is_current( $version ) ) {
			// Noted first, so that the tables of an upgrade that dies are found as well.
			Network::add_site( get_current_blog_id() );

			if ( Schema::install() && self::appoint_administrators( $version ) ) {
				update_option( Options::DB_VERSION, Schema::VERSION, true );
				delete_option( Options::DB_UPGRADE_FAILED );
				Rewrite_Rules::renew();
			} else {
				update_option( Options::DB_UPGRADE_FAILED, time(), false );
			}
		} else {
			Administrators::appoint();
			// Another plugin or theme can have made the list of the addresses while this one was off.
			Rewrite_Rules::renew();
		}

		WP_Upgrader::release_lock( $lock );
	}

	/**
	 * Makes sure that there is an administrator before the version is recorded. If the request dies in between, the next one tries both again.
	 *
	 * The version is that of the time before the grants until all are appointed. One that is missing says nothing: if there is an administrator then,
	 * nobody else becomes one.
	 *
	 * @since 0.1.0
	 *
	 * @param string|null $version Version before the upgrade.
	 * @return bool
	 */
	private static function appoint_administrators( ?string $version ): bool {
		if ( ! Log::exists() ) {
			// On a new site the log has to count as there for its first entries.
			update_option( Options::DB_VERSION, Schema::SINCE_GRANTS - 1, true );
		}

		return Administrators::appoint( is_numeric( $version ) && (int) $version < Schema::SINCE_GRANTS );
	}

	/**
	 * Tells whether a stored version is that of the code, or newer after going back to older code.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $version Stored version.
	 * @return bool
	 */
	private static function is_current( mixed $version ): bool {
		return is_numeric( $version ) && (int) $version >= Schema::VERSION;
	}

	/**
	 * Reads the version from the database; the options in memory are from before the lock.
	 *
	 * @since 0.1.0
	 *
	 * @return ?string
	 */
	private static function stored_version(): ?string {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		return $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, Options::DB_VERSION ) );
	}
}
