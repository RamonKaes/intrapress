<?php
/**
 * Sites of a network.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Database;

use IntraPress\Options;
use WP_Site;

defined( 'ABSPATH' ) || exit;

/**
 * Follows new and deleted sites of a network and notes which sites have tables.
 *
 * WordPress drops only the tables it knows when a site is deleted, and those a plugin names in
 * `wpmu_drop_tables`. If IntraPress is active on single sites only, the network admin does not load
 * it, and the tables of a deleted site stay. The notes tell later which tables these are. Looking
 * for similar names instead could drop those of another installation in the same database, whose
 * prefix may begin alike.
 *
 * There is a network option per site instead of one list, because two sites that change a list at
 * the same time would lose an entry.
 *
 * @since 0.1.0
 */
final class Network {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		if ( ! is_multisite() ) {
			return;
		}

		// WordPress creates its own tables at 10 and drops them at 10.
		add_action( 'wp_initialize_site', array( self::class, 'initialize_site' ), 20 );
		add_filter( 'wpmu_drop_tables', array( self::class, 'add_tables_to_drop' ), 10, 2 );
		add_action( 'wp_uninitialize_site', array( self::class, 'uninitialize_site' ), 20 );
		// The daily cleaning of WordPress, on every site, whether or not the plugin is on all of them.
		add_action( 'wp_scheduled_delete', array( self::class, 'drop_tables_of_deleted_sites' ) );
	}

	/**
	 * Creates the tables of a new site if the plugin is active on the whole network.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Site $site New site.
	 */
	public static function initialize_site( WP_Site $site ): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';

		if ( ! is_plugin_active_for_network( plugin_basename( \IntraPress\PLUGIN_FILE ) ) ) {
			return;
		}

		switch_to_blog( (int) $site->blog_id );
		Installer::upgrade();
		restore_current_blog();
	}

	/**
	 * Has WordPress drop our tables with those of a deleted site.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $tables  Names of the tables; another plugin may have made something else of them.
	 * @param int   $site_id Site ID.
	 * @return mixed
	 */
	public static function add_tables_to_drop( mixed $tables, int $site_id ): mixed {
		return is_array( $tables ) ? array_merge( $tables, Schema::table_names( DB::wpdb()->get_blog_prefix( $site_id ) ) ) : $tables;
	}

	/**
	 * Forgets a deleted site.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Site $site Deleted site.
	 */
	public static function uninitialize_site( WP_Site $site ): void {
		self::remove_site( (int) $site->blog_id );
	}

	/**
	 * Drops the tables of sites that were deleted while the plugin was not loaded.
	 *
	 * @since 0.1.0
	 */
	public static function drop_tables_of_deleted_sites(): void {
		foreach ( self::sites() as $site_id ) {
			if ( self::is_deleted( $site_id ) ) {
				Schema::drop( DB::wpdb()->get_blog_prefix( $site_id ) );
				self::remove_site( $site_id );
			}
		}
	}

	/**
	 * Tells whether a site is deleted.
	 *
	 * Dropped tables are gone for good, and get_site() also finds nothing if the database does not
	 * answer or the object cache is out of date. Only a count of 0 from the database is a proof.
	 *
	 * @since 0.1.0
	 *
	 * @param int $site_id Site ID.
	 * @return bool
	 */
	private static function is_deleted( int $site_id ): bool {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		return '0' === $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE blog_id = %d', $wpdb->blogs, $site_id ) );
	}

	/**
	 * Returns the site whose roles a user meta holds. Whoever has it is a member of that site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $meta_key Key of the meta.
	 * @return ?int Site ID, or null if the meta is another one, or the site is gone.
	 */
	public static function site_of_roles( string $meta_key ): ?int {
		$wpdb = DB::wpdb();
		if ( $wpdb->get_blog_prefix() . 'capabilities' === $meta_key ) {
			return get_current_blog_id();
		}
		if ( ! is_multisite() || 1 !== preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(?:(\d+)_)?capabilities$/', $meta_key, $part ) ) {
			return null;
		}
		$site_id = (int) ( $part[1] ?? 1 );

		return null === get_site( $site_id ) ? null : $site_id;
	}

	/**
	 * Notes that a site has tables.
	 *
	 * @since 0.1.0
	 *
	 * @param int $site_id Site ID.
	 */
	public static function add_site( int $site_id ): void {
		if ( is_multisite() ) {
			update_network_option( get_main_network_id(), Options::SITE_PREFIX . $site_id, 1 );
		}
	}

	/**
	 * Notes that a site has no tables any more.
	 *
	 * @since 0.1.0
	 *
	 * @param int $site_id Site ID.
	 */
	public static function remove_site( int $site_id ): void {
		if ( is_multisite() ) {
			delete_network_option( get_main_network_id(), Options::SITE_PREFIX . $site_id );
		}
	}

	/**
	 * Returns the sites with tables, on all networks of the installation.
	 *
	 * @since 0.1.0
	 *
	 * @return int[] Site IDs; a site may be deleted.
	 */
	public static function sites(): array {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no function that lists network options.
		$names = $wpdb->get_col( $wpdb->prepare( 'SELECT meta_key FROM %i WHERE site_id = %d AND meta_key LIKE %s', $wpdb->sitemeta, get_main_network_id(), $wpdb->esc_like( Options::SITE_PREFIX ) . '%' ) );

		return array_map( static fn ( string $name ): int => (int) substr( $name, strlen( Options::SITE_PREFIX ) ), array_filter( $names, 'is_string' ) );
	}
}
