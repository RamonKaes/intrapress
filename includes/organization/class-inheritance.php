<?php
/**
 * Inheritance between departments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Organization;

use IntraPress\Database\Term_Map;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Knows which departments hand their rights down to which.
 *
 * A department whose inheritance is switched off hands nothing down, neither its own rights nor those from above. It still gets what comes from
 * above itself. The rule and what follows from it stand in docs/permissions.md.
 *
 * @since 0.1.0
 */
final class Inheritance {

	/**
	 * Returns for each department the one right above it that hands down to it.
	 *
	 * @since 0.1.0
	 *
	 * @return array<int, int|string>|null ID of a department to that of the one above, or 0. Null if the database did not answer.
	 */
	private static function sources(): ?array {
		return Term_Map::of(
			Departments::NAME,
			Department_Field::Inheritance->key(),
			static function ( array $departments ): array {
				$is_on = array_map( static fn ( array $department ): bool => null === $department['value'] || false !== Department_Field::Inheritance->normalize( $department['value'] ), $departments );

				return array_map( static fn ( array $department ): int => $is_on[ $department['parent'] ] ?? false ? $department['parent'] : 0, $departments );
			}
		);
	}

	/**
	 * Returns the departments whose rights come down to one.
	 *
	 * @since 0.1.0
	 *
	 * @param int $department_id ID of the department.
	 * @return list<int>|null IDs, the nearest first. Null if the database did not answer.
	 */
	public static function above( int $department_id ): ?array {
		$sources = self::sources();

		return null === $sources ? null : Term_Map::above( $sources, $department_id );
	}

	/**
	 * Returns the departments to which the rights for one come down.
	 *
	 * @since 0.1.0
	 *
	 * @param int $department_id ID of the department.
	 * @return list<int>|null IDs. Null if the database did not answer.
	 */
	public static function below( int $department_id ): ?array {
		$sources = self::sources();

		return null === $sources ? null : Term_Map::below( $sources, $department_id );
	}

	/**
	 * Returns the error for a tree that cannot be read.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	public static function unreadable(): WP_Error {
		return new WP_Error( 'intrapress_departments_unreadable', __( 'The departments could not be read. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) );
	}
}
