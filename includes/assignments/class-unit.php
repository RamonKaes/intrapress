<?php
/**
 * Unit of the organization.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

defined( 'ABSPATH' ) || exit;

/**
 * A part of the organization: a department, a location, a department at a location, which is a local team, or everybody.
 *
 * It is what a content is meant for. Whether an assignment belongs to it is said here once, in PHP for one person and in SQL for all, and a
 * test holds that both say the same:
 *
 * - Department, location and position have to stand in the same assignment.
 * - An assignment for all locations belongs to the department at each location.
 * - It does not belong to a location as such: news for Hamburg reach those who have their main location or a task there.
 *
 * What is left open does not matter. If everything is open, nobody belongs to it: everybody is a choice of its own.
 *
 * @since 0.1.0
 */
final class Unit {

	/**
	 * IDs of the departments, or null if it does not matter.
	 *
	 * @since 0.1.0
	 *
	 * @var list<int>|null
	 */
	public readonly ?array $department_ids;

	/**
	 * IDs of the locations, or null if it does not matter.
	 *
	 * @since 0.1.0
	 *
	 * @var list<int>|null
	 */
	public readonly ?array $location_ids;

	/**
	 * Whether everybody with an assignment belongs to it.
	 *
	 * @since 0.1.0
	 *
	 * @var bool
	 */
	private bool $is_everybody = false;

	/**
	 * Sets up a unit.
	 *
	 * @since 0.1.0
	 *
	 * @param int[]|null $department_ids IDs of the departments, of which one is enough: a department with its sub-departments. Null if it does not
	 *                                   matter. An empty list is no department, so nobody belongs to it.
	 * @param int[]|null $location_ids   IDs of the locations, in the same way: those of a region.
	 * @param int        $position_id    ID of the position, or 0 if it does not matter.
	 */
	public function __construct( ?array $department_ids, ?array $location_ids = null, public readonly int $position_id = 0 ) {
		// The table has a 0 for a main location and for all locations. Neither is something to choose.
		$this->department_ids = null === $department_ids ? null : array_values( array_filter( $department_ids ) );
		$this->location_ids   = null === $location_ids ? null : array_values( array_filter( $location_ids ) );
	}

	/**
	 * Returns the unit of everybody who has an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @return self
	 */
	public static function everybody(): self {
		$unit = new self( null );

		$unit->is_everybody = true;

		return $unit;
	}

	/**
	 * Tells whether nobody can belong to it: nothing is said about who does, or a list to choose from is empty.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	private function is_nobody(): bool {
		return array() === $this->department_ids || array() === $this->location_ids
			|| ( ! $this->is_everybody && null === $this->department_ids && null === $this->location_ids && 0 === $this->position_id );
	}

	/**
	 * Tells whether another unit is part of this one: whatever it names, this one names it too or leaves it open.
	 *
	 * It goes by what they name. Somebody who works for a department at all locations belongs to it at Hamburg, and not to Hamburg as such.
	 *
	 * @since 0.1.0
	 *
	 * @param self $other Other unit.
	 * @return bool
	 */
	public function contains( self $other ): bool {
		if ( $this->is_everybody || $other->is_nobody() ) {
			return true;
		}
		if ( $this->is_nobody() ) {
			return false;
		}

		return self::has_all( $this->department_ids, $other->department_ids )
			&& self::has_all( $this->location_ids, $other->location_ids )
			&& in_array( $this->position_id, array( 0, $other->position_id ), true );
	}

	/**
	 * Tells whether a list has everything of another one.
	 *
	 * @since 0.1.0
	 *
	 * @param list<int>|null $own    IDs, or null if it has any.
	 * @param list<int>|null $others IDs, or null if it has any.
	 * @return bool
	 */
	private static function has_all( ?array $own, ?array $others ): bool {
		return null === $own || ( null !== $others && array() === array_diff( $others, $own ) );
	}

	/**
	 * Tells whether an assignment belongs to the unit, whenever it holds.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @return bool
	 */
	public function has( Assignment $assignment ): bool {
		if ( $this->is_nobody() ) {
			return false;
		}

		return ( null === $this->department_ids || in_array( $assignment->department_id, $this->department_ids, true ) )
			&& ( null === $this->location_ids || in_array( $assignment->location_id, $this->places( $this->location_ids ), true ) )
			&& ( 0 === $this->position_id || $assignment->position_id === $this->position_id );
	}

	/**
	 * Returns the same as a condition for the table of the assignments.
	 *
	 * @since 0.1.0
	 *
	 * @return string SQL, made of numbers only.
	 */
	public function condition(): string {
		if ( $this->is_nobody() ) {
			return '1 = 0';
		}
		$parts = array( '1 = 1' );
		if ( null !== $this->department_ids ) {
			$parts[] = 'department_id IN ( ' . implode( ', ', array_map( 'intval', $this->department_ids ) ) . ' )';
		}
		if ( null !== $this->location_ids ) {
			$parts[] = 'location_id IN ( ' . implode( ', ', array_map( 'intval', $this->places( $this->location_ids ) ) ) . ' )';
		}
		if ( 0 !== $this->position_id ) {
			$parts[] = "position_id = $this->position_id";
		}

		return implode( ' AND ', $parts );
	}

	/**
	 * Returns what an assignment can have as its location. The 0 stands for all locations: a department is at each of them, but it is no
	 * place where somebody could be met.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $location_ids IDs of the locations.
	 * @return int[]
	 */
	private function places( array $location_ids ): array {
		return null === $this->department_ids ? $location_ids : array( 0, ...$location_ids );
	}
}
