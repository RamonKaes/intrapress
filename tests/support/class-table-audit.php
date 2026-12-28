<?php
/**
 * Looks at tables and options for the guards.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Database\Schema;

/**
 * Reads the database as it is, not what the plugin says about it.
 *
 * The test suite turns every table a test creates into a temporary one, which not every server
 * lists. So the names of the tables come from the plugin; `SchemaGuardTest` compares them with the
 * real tables of the first installation.
 */
final class Table_Audit {

	/**
	 * Tells whether a table exists.
	 *
	 * @param string $table Full name.
	 * @return bool
	 */
	public static function exists( string $table ): bool {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		$exists   = false !== $wpdb->query( $wpdb->prepare( 'DESCRIBE %i', $table ) );
		$wpdb->suppress_errors( $suppress );

		return $exists;
	}

	/**
	 * Returns which of our tables a site has.
	 *
	 * @param string $prefix Table prefix of the site.
	 * @return string[]
	 */
	public static function tables( string $prefix ): array {
		return array_values( array_filter( Schema::table_names( $prefix ), array( self::class, 'exists' ) ) );
	}

	/**
	 * Returns the options of the current site that belong to the plugin, with their values.
	 *
	 * @return array<string, string>
	 */
	public static function options(): array {
		global $wpdb;

		return array_column( $wpdb->get_results( $wpdb->prepare( 'SELECT option_name, option_value FROM %i WHERE option_name LIKE %s ORDER BY option_name', $wpdb->options, '%intrapress%' ), ARRAY_A ), 'option_value', 'option_name' );
	}

	/**
	 * Returns the keys of the user meta that belongs to the plugin.
	 *
	 * @return string[]
	 */
	public static function user_meta(): array {
		global $wpdb;

		return $wpdb->get_col( $wpdb->prepare( 'SELECT DISTINCT meta_key FROM %i WHERE meta_key LIKE %s ORDER BY meta_key', $wpdb->usermeta, '%intrapress%' ) );
	}

	/**
	 * Returns the scheduled events of the current site that belong to the plugin.
	 *
	 * @return string[] Hooks.
	 */
	public static function events(): array {
		$hooks = array_merge( array(), ...array_map( 'array_keys', array_values( _get_cron_array() ) ) );

		return array_values( array_unique( array_filter( $hooks, static fn ( $hook ): bool => str_contains( (string) $hook, 'intrapress' ) ) ) );
	}

	/**
	 * Describes columns and keys of tables, whatever their order: a column added later stands at
	 * the end.
	 *
	 * @param string   $prefix Table prefix of the site.
	 * @param string[] $names  Names without prefixes.
	 * @return array<string, array<int, string>>
	 */
	public static function structure( string $prefix, array $names ): array {
		global $wpdb;
		$structure = array();
		foreach ( $names as $name ) {
			$table = $prefix . 'intrapress_' . $name;
			$parts = array();
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW FULL COLUMNS FROM %i', $table ), ARRAY_A ) as $column ) {
				$parts[] = "column {$column['Field']}: {$column['Type']}, {$column['Collation']}, null {$column['Null']}, default " . wp_json_encode( $column['Default'] ) . ", {$column['Extra']}";
			}
			foreach ( $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i', $table ), ARRAY_A ) as $key ) {
				$parts[] = "key {$key['Key_name']} {$key['Seq_in_index']}: {$key['Column_name']}({$key['Sub_part']}), repeats {$key['Non_unique']}";
			}
			sort( $parts );
			$structure[ $name ] = $parts;
		}

		return $structure;
	}

	/**
	 * Breaks every statement that reads a table of the plugin, as filter of `query`.
	 *
	 * @param string $query Statement.
	 * @return string
	 */
	public static function break_reading( string $query ): string {
		return 1 === preg_match( '/^\s*SELECT\b.*intrapress_(assignments|audit_log)\b/s', $query ) ? 'SELECT NOTHING FROM' : $query;
	}
}
