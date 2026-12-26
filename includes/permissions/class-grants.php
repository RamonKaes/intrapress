<?php
/**
 * Granted roles.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Database\DB;
use IntraPress\Database\Person_Table;
use IntraPress\Database\Schema;
use IntraPress\Options;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Reads who has which role where.
 *
 * It works as `Assignments` does: the cache has all grants of a person whatever the day is, and an error of the database is a
 * `WP_Error` and never an empty list. What follows from a grant is not decided here, but in `Access`.
 *
 * @since 0.1.0
 */
final class Grants {

	/**
	 * Returns the table with its cache.
	 *
	 * @since 0.1.0
	 *
	 * @return Person_Table
	 */
	private static function table(): Person_Table {
		return new Person_Table( 'grants' );
	}

	/**
	 * Tells whether the current site has the table. It has none before the first request with this version, and none if the plugin is
	 * active on other sites of the network only.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public static function exist(): bool {
		$version = get_option( Options::DB_VERSION );

		return is_numeric( $version ) && (int) $version >= Schema::SINCE_GRANTS;
	}

	/**
	 * Makes grants from rows.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, array<mixed>>|null $rows Rows, or null if the database did not answer.
	 * @return list<Grant>|WP_Error
	 */
	private static function from_rows( ?array $rows ): array|WP_Error {
		return null === $rows ? self::unreadable() : array_values( array_map( array( Grant::class, 'from_row' ), $rows ) );
	}

	/**
	 * Returns all grants of a person, the oldest first, also those of the past and the future.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return list<Grant>|WP_Error
	 */
	public static function of( int $user_id ): array|WP_Error {
		return self::from_rows( self::table()->of( $user_id ) );
	}

	/**
	 * Returns a grant as it is in the database now.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID.
	 * @return Grant|WP_Error|null Null if there is none.
	 */
	public static function get( int $id ): Grant|WP_Error|null {
		$found = self::from_rows( self::table()->rows( 'id', array( $id ) ) );

		return $found instanceof WP_Error ? $found : $found[0] ?? null;
	}

	/**
	 * Reads the grants of a person from the table, without the cache.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return list<Grant>|WP_Error
	 */
	public static function read( int $user_id ): array|WP_Error {
		return self::from_rows( self::table()->rows( 'user_id', array( $user_id ) ) );
	}

	/**
	 * Returns all grants of the role of the administrator, also those that are over.
	 *
	 * @since 0.1.0
	 *
	 * @param bool $is_fresh Whether to ask the database itself, for a change that holds the lock.
	 * @return list<Grant>|WP_Error
	 */
	public static function of_administrators( bool $is_fresh = false ): array|WP_Error {
		$values = array(
			'role'  => Roles::ADMINISTRATOR,
			'scope' => Scope_Type::Organization->value,
		);

		return self::from_rows( $is_fresh ? self::table()->rows_with( $values ) : self::table()->with( $values ) );
	}

	/**
	 * Tells whether somebody has or had a role for a department, or for its team at a location. The ID of a committee is no answer to that.
	 *
	 * @since 0.1.0
	 *
	 * @param int $department_id ID of the department.
	 * @return bool|null Null if the database did not answer.
	 */
	public static function have_department( int $department_id ): ?bool {
		return self::have( 'scope_id', $department_id, Scope_Type::Department );
	}

	/**
	 * Tells whether somebody has or had a role for a location, or for a team at it.
	 *
	 * @since 0.1.0
	 *
	 * @param int $location_id ID of the location.
	 * @return bool|null Null if the database did not answer.
	 */
	public static function have_location( int $location_id ): ?bool {
		return self::have( 'location_id', $location_id, Scope_Type::Location );
	}

	/**
	 * Tells whether a grant refers to something.
	 *
	 * @since 0.1.0
	 *
	 * @param string     $column Column with the ID.
	 * @param int        $id     ID.
	 * @param Scope_Type $type   Kind of area with that ID, besides a team.
	 * @return bool|null Null if the database did not answer.
	 */
	private static function have( string $column, int $id, Scope_Type $type ): ?bool {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin, and the answer has to be current.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ( SELECT 1 FROM %i WHERE scope IN ( %s, %s ) AND %i = %d LIMIT 1 ) AS found', Schema::table( 'grants' ), $type->value, Scope_Type::Team->value, $column, $id ) );

		return null === $found ? null : '0' !== $found;
	}

	/**
	 * Returns all departments for which somebody has or had a role.
	 *
	 * @since 0.1.0
	 *
	 * @return list<int>|null IDs, or null if the database did not answer.
	 */
	public static function departments(): ?array {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin, and the answer has to be current.
		$ids = $wpdb->get_col( (string) $wpdb->prepare( 'SELECT DISTINCT scope_id FROM %i WHERE scope IN ( %s, %s )', Schema::table( 'grants' ), Scope_Type::Department->value, Scope_Type::Team->value ) );

		return '' === $wpdb->last_error ? array_values( array_map( 'intval', $ids ) ) : null;
	}

	/**
	 * Returns a text that is another one after every change of the table.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function stamp(): string {
		return self::table()->stamp();
	}

	/**
	 * Makes everybody read the table again. Has to follow every change of it.
	 *
	 * @since 0.1.0
	 */
	public static function forget(): void {
		self::table()->forget();
	}

	/**
	 * Returns the error for a table that cannot be read.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	public static function unreadable(): WP_Error {
		return new WP_Error( 'intrapress_grants_unreadable', __( 'The granted roles could not be read. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) );
	}
}
