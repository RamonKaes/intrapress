<?php
/**
 * Departments and positions for tests.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Database\Schema;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments as Type;
use IntraPress\Organization\Position_Role;
use IntraPress\Organization\Positions;

/**
 * Adds departments, positions and what refers to them.
 */
final class Departments {

	/**
	 * Registers the fields again. The test suite of WordPress 6.7 removes those of all plugins after each test.
	 */
	public static function restore_fields(): void {
		if ( array() === get_registered_meta_keys( 'term', Type::NAME ) ) {
			foreach ( Department_Field::cases() as $field ) {
				$field->register();
			}
			Archive::register( Type::NAME );
			Archive::register( Positions::NAME );
			Position_Role::register();
		}
	}

	/**
	 * Adds a department.
	 *
	 * @param string               $name   Name.
	 * @param int                  $parent_id ID of the parent, 0 for none.
	 * @param array<string, mixed> $fields Values by the names of `Department_Field`.
	 * @return int ID.
	 */
	public static function add( string $name = 'Sales', int $parent_id = 0, array $fields = array() ): int {
		self::restore_fields();
		$term_id = wp_insert_term( wp_slash( $name ), Type::NAME, array( 'parent' => $parent_id ) )['term_id'];
		foreach ( $fields as $field => $value ) {
			update_term_meta( $term_id, Department_Field::from( $field )->key(), $value );
		}

		return $term_id;
	}

	/**
	 * Adds a position.
	 *
	 * @param string $name Name.
	 * @param string $role Key of the role that comes with it, or empty for none.
	 * @return int ID.
	 */
	public static function add_position( string $name = 'Team Lead', string $role = '' ): int {
		self::restore_fields();
		$term_id = wp_insert_term( $name, Positions::NAME )['term_id'];
		if ( '' !== $role ) {
			update_term_meta( $term_id, Position_Role::KEY, $role );
		}

		return $term_id;
	}

	/**
	 * Assigns people, past the code under test.
	 *
	 * @param int $department_id ID of the department.
	 * @param int $position_id   ID of the position, 0 for none.
	 * @param int $count         Number of people.
	 */
	public static function assign( int $department_id, int $position_id = 0, int $count = 1 ): void {
		global $wpdb;
		$rows = array();
		for ( $i = 1; $i <= $count; $i++ ) {
			$rows[] = $wpdb->prepare( '( %d, 0, %d, %d, %s, %s, %s, %s )', $i, $department_id, $position_id, '2020-01-01', '2020-12-31', '2020-01-01 00:00:00', '2021-01-01 00:00:00' );
		}
		$wpdb->query( $wpdb->prepare( 'INSERT INTO %i ( user_id, location_id, department_id, position_id, first_day, last_day, starts_at, ends_at ) VALUES ', Schema::table( 'assignments' ) ) . implode( ',', $rows ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above.
	}

	/**
	 * Adds 200 departments on three levels: 8 with 4 each, and those with 5 each.
	 *
	 * @param int[] $locations Locations of each department.
	 * @return int[] IDs.
	 */
	public static function add_many( array $locations = array() ): array {
		$ids = array();
		for ( $a = 1; $a <= 8; $a++ ) {
			$top   = self::add( "Division $a", 0, array( 'locations' => array( 0 ) ) );
			$ids[] = $top;
			for ( $b = 1; $b <= 4; $b++ ) {
				$middle = self::add( "Department $a-$b", $top, array( 'locations' => $locations ) );
				$ids[]  = $middle;
				for ( $c = 1; $c <= 5; $c++ ) {
					$ids[] = self::add( "Unit $a-$b-$c", $middle, array( 'locations' => $locations ) );
				}
			}
		}

		return $ids;
	}
}
