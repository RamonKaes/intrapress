<?php
/**
 * Changes of assignments in the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Assignments\Assignment;

defined( 'ABSPATH' ) || exit;

/**
 * Records who was assigned where, by whom, and what was changed. Rights will follow from assignments, so changing one is
 * a change of rights.
 *
 * Nothing is recorded when an assignment begins or ends on its day: the entry about its days said so in advance.
 *
 * @since 0.1.0
 */
final class Assignment_Changes {

	/**
	 * Returns the recorded values. An open end is an empty text, so that it can be told from one that was not recorded.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @return array<string, int|string|bool>
	 */
	private static function values( Assignment $assignment ): array {
		$values = array(
			Field::Department->value => $assignment->department_id,
			Field::Location->value   => $assignment->location_id,
			Field::Position->value   => $assignment->position_id,
			Field::Main_Task->value  => $assignment->is_primary,
			Field::First_Day->value  => $assignment->first_day,
			Field::Last_Day->value   => (string) $assignment->last_day,
		);
		// A main location never has these.
		return $assignment->is_main_location() ? array_diff_key( $values, array_flip( array( Field::Position->value, Field::Main_Task->value ) ) ) : $values;
	}

	/**
	 * Records a new assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 */
	public static function added( Assignment $assignment ): void {
		Log::record( Action::Assignment_Added, $assignment->id, array(), self::values( $assignment ), $assignment->user_id );
	}

	/**
	 * Records what is different.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $before Assignment before.
	 * @param Assignment $after  Assignment after.
	 */
	public static function changed( Assignment $before, Assignment $after ): void {
		Log::record( Action::Assignment_Changed, $after->id, self::values( $before ), self::values( $after ), $after->user_id );
	}

	/**
	 * Records a deletion. The values are the only thing that is left of the assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 */
	public static function deleted( Assignment $assignment ): void {
		Log::record( Action::Assignment_Deleted, $assignment->id, self::values( $assignment ), array(), $assignment->user_id );
	}
}
