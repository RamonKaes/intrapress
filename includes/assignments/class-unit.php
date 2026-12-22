<?php
/**
 * Unit of the organization.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use IntraPress\Database\DB;

defined( 'ABSPATH' ) || exit;

/**
 * A department, a location, or a department at a location, which is a local team.
 *
 * It is what a role or a content will be meant for. Whether somebody belongs to it is said here once, in PHP for one
 * person and in SQL for all, and a test holds that both say the same:
 *
 * - Department and location have to stand in the same assignment.
 * - An assignment for all locations belongs to the department at each location.
 * - It does not belong to a location as such: news for Hamburg reach those who have their main location or a task there.
 *
 * @since 0.1.0
 */
final class Unit {

	/**
	 * Sets up a unit.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $department_ids IDs of the departments, of which one is enough: a department with its sub-departments.
	 *                                  Empty for a location as such.
	 * @param int   $location_id    ID of the location, or 0 for all.
	 *
	 * @phpstan-param list<int> $department_ids
	 */
	public function __construct( public readonly array $department_ids, public readonly int $location_id = 0 ) {}

	/**
	 * Tells whether an assignment belongs to the unit, whenever it holds.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @return bool
	 */
	public function has( Assignment $assignment ): bool {
		if ( array() === $this->department_ids ) {
			return 0 !== $this->location_id && $assignment->location_id === $this->location_id;
		}

		return ! $assignment->is_main_location()
			&& in_array( $assignment->department_id, $this->department_ids, true )
			&& ( 0 === $this->location_id || in_array( $assignment->location_id, array( 0, $this->location_id ), true ) );
	}

	/**
	 * Returns the same as a condition for the table of the assignments.
	 *
	 * @since 0.1.0
	 *
	 * @return string Prepared SQL.
	 */
	public function condition(): string {
		$wpdb = DB::wpdb();
		if ( array() === $this->department_ids ) {
			// The 0 stands for all locations, and that is no place where somebody could be met.
			return 0 === $this->location_id ? '1 = 0' : (string) $wpdb->prepare( 'location_id = %d', $this->location_id );
		}
		$ids = implode( ',', array_map( 'intval', $this->department_ids ) );

		return "department_id IN ( $ids ) AND department_id <> 0" . ( 0 === $this->location_id ? '' : (string) $wpdb->prepare( ' AND location_id IN ( 0, %d )', $this->location_id ) );
	}
}
