<?php
/**
 * Role that comes with the position of an assignment.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Assignments\Assignment;
use IntraPress\Organization\Position_Role;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Works out what follows from an assignment, the role of its position and the decision about it.
 *
 * Nothing of it is stored. So it is right again at once if one of the three changes, and nothing can be forgotten.
 *
 * @since 0.1.0
 */
final class Role_By_Position {

	/**
	 * Sets up the role.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @param Role       $role       Role of its position.
	 * @param Scope      $scope      Area in which it holds.
	 */
	private function __construct(
		public readonly Assignment $assignment,
		public readonly Role $role,
		public readonly Scope $scope,
	) {}

	/**
	 * Returns the role that comes with an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @return self|WP_Error|null Null if there is none. An error if the database did not answer.
	 */
	public static function of( Assignment $assignment ): self|WP_Error|null {
		if ( 0 === $assignment->position_id || $assignment->is_main_location() ) {
			return null;
		}
		$roles = Position_Role::all();
		if ( null === $roles ) {
			return self::unreadable();
		}
		$role  = Roles::get( $roles[ $assignment->position_id ] ?? '' );
		$scope = $role?->area_at( $assignment->department_id, $assignment->location_id );

		return null === $role || null === $scope ? null : new self( $assignment, $role, $scope );
	}

	/**
	 * Returns the role as it is wanted: on all days of the assignment. That is what somebody has to have the right to grant who confirms it.
	 *
	 * @since 0.1.0
	 *
	 * @return Grant
	 */
	public function wanted(): Grant {
		return Grant::by_position( $this->assignment, $this->role->key, $this->scope, 0 );
	}

	/**
	 * Returns the role as it was confirmed.
	 *
	 * @since 0.1.0
	 *
	 * @return Grant|null Null if it holds on no day.
	 */
	public function confirmed(): ?Grant {
		$decision = $this->assignment->decision;
		if ( $decision->role !== $this->role->key || null === $decision->first_day ) {
			return null;
		}
		$grant = Grant::by_position( $this->assignment, $this->role->key, $this->scope, $decision->decided_by );
		if ( $decision->first_day === $grant->first_day && $decision->last_day === $grant->last_day ) {
			return $grant;
		}
		$part = $grant->with_days( $decision->first_day, (string) $decision->last_day );

		// `Decision::after()` keeps it so. If somebody changed the table, it gives nothing beyond the assignment.
		return $part->is_within( $grant ) ? $part : null;
	}

	/**
	 * Returns the status.
	 *
	 * @since 0.1.0
	 *
	 * @return Role_Status
	 */
	public function status(): Role_Status {
		$confirmed = $this->confirmed();
		if ( null !== $confirmed && $this->wanted()->is_within( $confirmed ) ) {
			return Role_Status::Confirmed;
		}
		$decision = $this->assignment->decision;

		return $decision->is_declined && $decision->role === $this->role->key ? Role_Status::Declined : Role_Status::Waiting;
	}

	/**
	 * Returns the role with its status, such as "Team Lead: Waiting".
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function text(): string {
		/* translators: 1: name of a role, 2: what became of it, such as "Waiting". */
		return sprintf( __( '%1$s: %2$s', 'intrapress' ), $this->role->label(), $this->status()->label() );
	}

	/**
	 * Returns a text that is another one as soon as something changes, see `Grant::state()`. The role belongs to it, because the position can get
	 * another one while a form is open.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function state(): string {
		return md5( (string) wp_json_encode( array( $this->assignment->values(), $this->assignment->decision->to_row(), $this->role->key ) ) );
	}

	/**
	 * Returns the error if the roles of the positions cannot be read.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	public static function unreadable(): WP_Error {
		return new WP_Error( 'intrapress_positions_unreadable', __( 'The positions could not be read. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) );
	}
}
