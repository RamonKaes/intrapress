<?php
/**
 * Tables of the plugin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Database;

defined( 'ABSPATH' ) || exit;

/**
 * Defines, creates and drops the tables. Why there are tables, and which, stands in
 * docs/data-model.md.
 *
 * The definitions are written the way dbDelta() needs them: a line per column and key, types in
 * lower case, two spaces after `PRIMARY KEY`. A reference to nothing is 0 and not NULL, as in the
 * tables of WordPress (`post_parent`), because a unique key lets any number of NULLs through.
 * Dates are in UTC.
 *
 * @since 0.1.0
 */
final class Schema {

	/**
	 * Version of the tables. Raise it with every change of a definition, and add the new definitions
	 * to `tests/fixtures/schema.php`. Raise it as well if the plugin gets a new kind of address, since WordPress
	 * learns of it only then, see `Rewrite_Rules`. Such a version has the tables of the one
	 * before. Version 6 came with the addresses of the news.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const VERSION = 6;

	/**
	 * Version since which assignments have their days and not only their moments.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const SINCE_DAYS = 3;

	/**
	 * Version since which there is the table of the granted roles.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const SINCE_GRANTS = 4;

	/**
	 * Version since which an assignment says whether the role of its position was confirmed.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const SINCE_DECISIONS = 5;

	/**
	 * Returns the full name of a table of the current site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name without prefixes, such as `assignments`.
	 * @return string
	 */
	public static function table( string $name ): string {
		return DB::wpdb()->prefix . 'intrapress_' . $name;
	}

	/**
	 * Returns the full names of all tables of a site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $prefix Table prefix of the site.
	 * @return string[]
	 */
	public static function table_names( string $prefix ): array {
		return array_keys( self::definitions( $prefix, '' ) );
	}

	/**
	 * Returns the statements that create the tables of a site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $prefix          Table prefix of the site.
	 * @param string $charset_collate Character set and collation, see wpdb::get_charset_collate().
	 * @return array<string, string> Full name of the table to its statement.
	 */
	public static function definitions( string $prefix, string $charset_collate ): array {
		$columns = array(
			'assignments' => "id bigint(20) unsigned NOT NULL auto_increment,
user_id bigint(20) unsigned NOT NULL default '0',
department_id bigint(20) unsigned NOT NULL default '0',
location_id bigint(20) unsigned NOT NULL default '0',
position_id bigint(20) unsigned NOT NULL default '0',
is_primary tinyint(1) NOT NULL default '0',
first_day date NOT NULL,
last_day date default NULL,
starts_at datetime NOT NULL,
ends_at datetime default NULL,
role varchar(50) NOT NULL default '',
role_first_day date default NULL,
role_last_day date default NULL,
role_declined tinyint(1) NOT NULL default '0',
role_decided_by bigint(20) unsigned NOT NULL default '0',
PRIMARY KEY  (id),
UNIQUE KEY assignment (user_id,department_id,location_id,position_id,starts_at),
KEY department_location (department_id,location_id),
KEY location_id (location_id)",
			'grants'      => "id bigint(20) unsigned NOT NULL auto_increment,
user_id bigint(20) unsigned NOT NULL default '0',
role varchar(50) NOT NULL default '',
scope varchar(20) NOT NULL default '',
scope_id bigint(20) unsigned NOT NULL default '0',
location_id bigint(20) unsigned NOT NULL default '0',
first_day date NOT NULL,
last_day date default NULL,
starts_at datetime NOT NULL,
ends_at datetime default NULL,
granted_by bigint(20) unsigned NOT NULL default '0',
PRIMARY KEY  (id),
UNIQUE KEY granted (user_id,role,scope,scope_id,location_id,starts_at),
KEY scope (scope,scope_id,location_id),
KEY role (role)",
			'audit_log'   => "id bigint(20) unsigned NOT NULL auto_increment,
created_at datetime NOT NULL,
actor_id bigint(20) unsigned NOT NULL default '0',
origin varchar(20) NOT NULL default '',
action varchar(50) NOT NULL default '',
object_type varchar(50) NOT NULL default '',
object_id bigint(20) unsigned NOT NULL default '0',
user_id bigint(20) unsigned NOT NULL default '0',
old_values text NOT NULL,
new_values text NOT NULL,
PRIMARY KEY  (id),
KEY created_at (created_at,id),
KEY actor_id (actor_id,created_at,id),
KEY user_id (user_id,created_at,id),
KEY object (object_type,object_id,created_at,id),
KEY action (action,created_at,id)",
		);

		$definitions = array();
		foreach ( $columns as $name => $lines ) {
			$table                 = $prefix . 'intrapress_' . $name;
			$definitions[ $table ] = "CREATE TABLE $table (\n$lines\n) $charset_collate;";
		}

		return $definitions;
	}

	/**
	 * Creates the tables of the current site, or changes them to the current definitions.
	 *
	 * @since 0.1.0
	 *
	 * @return bool Whether all tables are now as defined. dbDelta() does not say if a statement
	 *              failed, so it is asked a second time what it would still change.
	 */
	public static function install(): bool {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$wpdb        = DB::wpdb();
		$definitions = array_values( self::definitions( $wpdb->prefix, $wpdb->get_charset_collate() ) );
		dbDelta( $definitions );

		return array() === dbDelta( $definitions, false );
	}

	/**
	 * Drops the tables of a site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $prefix Table prefix of the site.
	 */
	public static function drop( string $prefix ): void {
		$wpdb = DB::wpdb();
		foreach ( self::table_names( $prefix ) as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no function that drops a table.
			$wpdb->query( (string) $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
		}
	}
}
