<?php
/**
 * Looks at tables and options for the guards.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use Closure;
use IntraPress\Database\Schema;
use IntraPress\News\Field;
use IntraPress\Visibility\Files;

/**
 * Reads the database as it is, not what the plugin says about it.
 *
 * The test suite turns every table a test creates into a temporary one, which not every server
 * lists. So the names of the tables come from the plugin; `SchemaGuardTest` compares them with the
 * real tables of the first installation.
 */
final class Table_Audit {

	/**
	 * What `content()` returns for a site without content of the plugin.
	 */
	public const NO_CONTENT = array(
		'posts'         => 0,
		'post meta'     => 0,
		'revisions'     => 0,
		'terms'         => 0,
		'relationships' => 0,
		'term meta'     => 0,
	);

	/**
	 * Adds a post in each status and with a revision to every post type of the plugin, and a term with another one
	 * under it and every field to every taxonomy.
	 */
	public static function add_content(): void {
		Locations::restore_fields();
		Departments::restore_fields();
		Field::register_all();
		foreach ( get_post_types() as $type ) {
			if ( ! str_starts_with( $type, 'intrapress_' ) ) {
				continue;
			}
			foreach ( array( 'publish', 'draft', 'trash', 'auto-draft' ) as $status ) {
				$post_id = wp_insert_post(
					array(
						'post_type'   => $type,
						'post_title'  => 'Kept',
						'post_status' => $status,
					)
				);
				foreach ( array_keys( get_registered_meta_keys( 'post', $type ) ) as $key ) {
					$GLOBALS['wpdb']->insert(
						$GLOBALS['wpdb']->postmeta,
						array(
							'post_id'    => $post_id,
							'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
							'meta_value' => 'x', // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
						)
					);
				}
				wp_save_post_revision( $post_id );
				foreach ( get_object_taxonomies( $type ) as $taxonomy ) {
					wp_set_object_terms( $post_id, 'kept', $taxonomy );
				}
			}
			// One that may not be deleted while the plugin runs.
			Locations::assign( $post_id );
		}
		foreach ( get_taxonomies() as $taxonomy ) {
			if ( ! str_starts_with( $taxonomy, 'intrapress_' ) ) {
				continue;
			}
			$parent = is_taxonomy_hierarchical( $taxonomy ) ? wp_insert_term( 'Kept parent', $taxonomy )['term_id'] : 0;
			$term   = wp_insert_term( 'Kept child', $taxonomy, array( 'parent' => $parent ) )['term_id'];
			foreach ( array_keys( get_registered_meta_keys( 'term', $taxonomy ) ) as $key ) {
				$GLOBALS['wpdb']->insert(
					$GLOBALS['wpdb']->termmeta,
					array(
						'term_id'    => $term,
						'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
						'meta_value' => 'x', // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
					)
				);
			}
			// These may not be deleted while the plugin runs either.
			Departments::assign( $term, $term );
		}
		// A file whose content was deleted belongs to the site, and only the mark is of the plugin.
		$GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->postmeta,
			array(
				'post_id'    => wp_insert_post( array( 'post_type' => 'attachment', 'post_title' => 'Kept' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
				'meta_key'   => Files::MARK, // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
				'meta_value' => 'x', // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
			)
		);
	}

	/**
	 * Counts the rows of the current site that belong to contents and terms of the plugin.
	 *
	 * @return array<string, int>
	 */
	public static function content(): array {
		global $wpdb;
		$like = $wpdb->esc_like( 'intrapress_' ) . '%';

		return array_map(
			'intval',
			array(
				'posts'         => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type LIKE %s', $wpdb->posts, $like ) ),
				'post meta'     => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE meta_key LIKE %s', $wpdb->postmeta, '%' . $like ) ),
				'revisions'     => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE post_type = %s', $wpdb->posts, 'revision' ) ),
				'terms'         => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE taxonomy LIKE %s', $wpdb->term_taxonomy, $like ) ),
				'relationships' => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i r LEFT JOIN %i t ON t.term_taxonomy_id = r.term_taxonomy_id WHERE t.taxonomy IS NULL OR t.taxonomy LIKE %s', $wpdb->term_relationships, $wpdb->term_taxonomy, $like ) ),
				'term meta'     => $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE meta_key LIKE %s', $wpdb->termmeta, '%' . $like ) ),
			)
		);
	}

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
	 * Breaks every statement that reads the departments or positions for the rights, as filter of `query`.
	 *
	 * @param string $query Statement.
	 * @return string
	 */
	public static function break_terms( string $query ): string {
		return str_contains( $query, 'field.meta_value AS value' ) ? 'SELECT NOTHING FROM' : $query;
	}

	/**
	 * Returns a filter of `query` that breaks every statement that asks for the terms of a taxonomy of the plugin.
	 *
	 * One that leaves them out goes through: each query of WordPress for other terms does that, also the one with which it looks whether there is a term to delete.
	 *
	 * @param string $taxonomy Name of the taxonomy.
	 * @return Closure
	 */
	public static function breaks_terms_of( string $taxonomy ): Closure {
		return static fn ( string $query ): string => str_contains( (string) preg_replace( '/ NOT IN \( [^()]* \)/', '', $query ), "'$taxonomy'" ) ? 'SELECT NOTHING FROM' : $query;
	}

	/**
	 * Breaks every statement that reads a table of the plugin, as filter of `query`.
	 *
	 * @param string $query Statement.
	 * @return string
	 */
	public static function break_reading( string $query ): string {
		return 1 === preg_match( '/^\s*SELECT\b.*intrapress_(assignments|audit_log|grants)\b/s', $query ) ? 'SELECT NOTHING FROM' : $query;
	}
}
