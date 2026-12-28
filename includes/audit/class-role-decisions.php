<?php
/**
 * Roles by position in the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Assignments\Assignment;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Role_Status;

defined( 'ABSPATH' ) || exit;

/**
 * Records who confirmed, declined or withdrew the role that comes with the position of a person.
 *
 * It compares what held before and after a change of the assignment, whatever made it. So a role that is lost because somebody changed the place is in
 * the log as well. If an assignment only gets fewer days, the entry about them says it already.
 *
 * @since 0.1.0
 */
final class Role_Decisions {

	/**
	 * Records what is different.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment|null $before Assignment before, or null for a new one.
	 * @param Assignment|null $after  Assignment after, or null for a deleted one.
	 */
	public static function changed( ?Assignment $before, ?Assignment $after ): void {
		$assignment = $after ?? $before;
		if ( null === $assignment ) {
			return;
		}
		$old = null === $before ? null : Role_By_Position::of( $before );
		$new = null === $after ? null : Role_By_Position::of( $after );
		$old = $old instanceof Role_By_Position ? $old : null;
		$new = $new instanceof Role_By_Position ? $new : null;

		$held  = $old?->confirmed();
		$holds = $new?->confirmed();
		if ( null !== $holds && ( null === $held || ! $holds->is_same_role( $held ) || ! $holds->is_within( $held ) ) ) {
			self::record( Action::Position_Role_Confirmed, $assignment, null === $held ? array() : Grant_Changes::values( $held ), Grant_Changes::values( $holds ) );
		} elseif ( null !== $held && null === $holds ) {
			self::record( Action::Position_Role_Withdrawn, $assignment, Grant_Changes::values( $held ), array() );
		} elseif ( null !== $new && Role_Status::Declined === $new->status() && Role_Status::Declined !== $old?->status() ) {
			self::record( Action::Position_Role_Declined, $assignment, array(), Grant_Changes::values( $new->wanted() ) );
		}
	}

	/**
	 * Writes an entry about the person.
	 *
	 * @since 0.1.0
	 *
	 * @param Action                    $action     Action.
	 * @param Assignment                $assignment Assignment.
	 * @param array<string, int|string> $before     Values before.
	 * @param array<string, int|string> $after      Values after.
	 */
	private static function record( Action $action, Assignment $assignment, array $before, array $after ): void {
		Log::record( $action, $assignment->id, $before, $after, $assignment->user_id );
	}
}
