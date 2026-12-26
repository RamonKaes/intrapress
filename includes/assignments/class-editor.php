<?php
/**
 * Changes of assignments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use IntraPress\Audit\Assignment_Changes;
use IntraPress\Audit\Role_Decisions;
use IntraPress\Database\DB;
use IntraPress\Database\Lock;
use IntraPress\Database\Schema;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Editor as Permissions_Editor;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Role_Status;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The only way to change assignments.
 *
 * Every change reads the assignments of the person again while it has the lock, checks them, writes, makes the cache
 * forget, and records what it did in the audit log.
 *
 * It decides about no rights; whoever calls it has to, as with `wp_insert_post()`. But a right for the place an assignment had a moment ago says
 * nothing about the place it has now. So everything that acts for somebody hands over the question, `$may`, and it is asked while
 * nobody else can change anything. It gets an assignment as it was or as it will be, or the ID of a person for what is about all of their tasks.
 *
 * If the position comes with a role, `$may` also gets that role as a `Grant`. Whoever may give it has confirmed it with the change. For everybody else, and
 * for a change by the system, it waits. `Capabilities::may_assign()` is that question for whoever is logged in.
 *
 * @since 0.1.0
 */
final class Editor {

	/**
	 * Adds an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed>                                $values Values by field, see `Assignment::values()`.
	 * @param (callable(Assignment|Grant|int): bool)|null $may    Whether whoever wants it has the right, or null for a change by the system.
	 * @return Assignment|WP_Error
	 */
	public static function add( array $values, ?callable $may = null ): Assignment|WP_Error {
		$values = Rules::values( $values );

		return $values instanceof WP_Error ? $values : self::locked(
			static function () use ( $values, $may ): Assignment|WP_Error {
				$new     = Assignment::make( $values );
				$refusal = self::refuse( $may, $new, false );
				if ( null !== $refusal ) {
					return $refusal;
				}
				$others = Assignments::read( array( $new->user_id ) );
				if ( $others instanceof WP_Error ) {
					return $others;
				}
				$error = Rules::check( $new, null, $others );
				if ( null !== $error ) {
					return $error;
				}
				$new = self::insert( self::decide( $new, null, $may ) );
				if ( $new instanceof WP_Error ) {
					return $new;
				}
				self::move_mark( $new, $others, $may );
				Assignment_Changes::added( $new );
				Role_Decisions::changed( null, $new );

				return $new;
			}
		);
	}

	/**
	 * Changes an assignment, to correct it or to end it. The person and the kind stay.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                         $id     ID.
	 * @param array<mixed>                                $values Values to change, by field.
	 * @param string                                      $state  What `Assignment::state()` said when somebody began to edit, or an empty text for any.
	 * @param (callable(Assignment|Grant|int): bool)|null $may    Whether whoever wants it has the right, or null for a change by the system.
	 * @return Assignment|WP_Error
	 */
	public static function change( int $id, array $values, string $state = '', ?callable $may = null ): Assignment|WP_Error {
		return self::locked(
			static function () use ( $id, $values, $state, $may ): Assignment|WP_Error {
				$found = self::find( $id, $state, $may );
				if ( $found instanceof WP_Error ) {
					return $found;
				}
				list( $before, $others ) = $found;

				$values = Rules::values( array( 'user' => $before->user_id ) + $values + $before->values() );
				if ( $values instanceof WP_Error ) {
					return $values;
				}
				$after = Assignment::make( $values, $id );
				$error = self::refuse( $may, $after, $before->is_primary ) ?? Rules::check( $after, $before, $others );
				if ( null !== $error ) {
					return $error;
				}
				$after = self::decide( $after, $before, $may );
				if ( ! self::update( $after ) ) {
					return self::not_written();
				}
				self::move_mark( $after, $others, $may );
				Assignment_Changes::changed( $before, $after );
				Role_Decisions::changed( $before, $after );

				return $after;
			}
		);
	}

	/**
	 * Transfers a person: the old assignment ends on the day before the new one begins, and stays readable.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                         $id     ID of the old assignment.
	 * @param array<mixed>                                $values Values of the new one by field. What is missing stays as in the old one; the end is open.
	 * @param string                                      $state  What `Assignment::state()` said when somebody began to edit, or an empty text for any.
	 * @param (callable(Assignment|Grant|int): bool)|null $may    Whether whoever wants it has the right, or null for a change by the system.
	 * @return Assignment|WP_Error The new assignment.
	 */
	public static function transfer( int $id, array $values, string $state = '', ?callable $may = null ): Assignment|WP_Error {
		return self::locked(
			static function () use ( $id, $values, $state, $may ): Assignment|WP_Error {
				$found = self::find( $id, $state, $may );
				if ( $found instanceof WP_Error ) {
					return $found;
				}
				list( $before, $others ) = $found;

				$values = Rules::values( array( 'user' => $before->user_id ) + $values + array( 'last_day' => '' ) + array_diff_key( $before->values(), array( 'first_day' => '' ) ) );
				if ( $values instanceof WP_Error ) {
					return $values;
				}
				$new   = Assignment::make( $values );
				$error = self::refuse( $may, $new, $before->is_primary ) ?? self::check_transfer( $before, $new );
				if ( null !== $error ) {
					return $error;
				}

				$day   = Days::shift( $new->first_day, -1 );
				$ended = Assignment::make( array( 'last_day' => null === $before->last_day ? $day : min( $day, $before->last_day ) ) + $before->values(), $id );
				$ended = $ended->with_decision( Decision::after( $before, $ended ) );
				$error = Rules::check( $new, null, array( ...$others, $ended ) );
				if ( null !== $error ) {
					return $error;
				}

				$new = self::insert( self::decide( $new, null, $may ) );
				if ( $new instanceof WP_Error ) {
					return $new;
				}
				if ( ! self::update( $ended ) ) {
					self::remove( $new->id );

					return self::not_written();
				}
				self::move_mark( $new, $others, $may );
				Assignment_Changes::changed( $before, $ended );
				Assignment_Changes::added( $new );
				Role_Decisions::changed( null, $new );

				return $new;
			}
		);
	}

	/**
	 * Checks what only a transfer has to hold.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $before Old assignment.
	 * @param Assignment $next    New assignment.
	 * @return WP_Error|null
	 */
	private static function check_transfer( Assignment $before, Assignment $next ): ?WP_Error {
		if ( $next->is_main_location() !== $before->is_main_location() ) {
			return Rules::refuse( 'department', __( 'A main location cannot become a task in a department, nor the other way around. Add a new assignment.', 'intrapress' ) );
		}
		if ( $next->is_same_work( $before ) ) {
			return Rules::refuse( 'department', __( 'A transfer changes the department, the location or the position.', 'intrapress' ) );
		}
		if ( $next->first_day <= $before->first_day ) {
			return Rules::refuse( 'first_day', __( 'The new assignment has to begin after the first day of the old one. If the old one was wrong from the start, correct it.', 'intrapress' ) );
		}

		return Status::Ended === $before->status( time() ) ? Rules::refuse( '', __( 'This assignment is over. Add a new one instead.', 'intrapress' ), 409 ) : null;
	}

	/**
	 * Deletes an assignment that was wrong. One that was right is ended instead, or nobody could say later who worked where.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                         $id    ID.
	 * @param string                                      $state What `Assignment::state()` said when somebody began, or an empty text for any.
	 * @param (callable(Assignment|Grant|int): bool)|null $may   Whether whoever wants it has the right, or null for a change by the system.
	 * @return Assignment|WP_Error The deleted assignment.
	 */
	public static function delete( int $id, string $state = '', ?callable $may = null ): Assignment|WP_Error {
		return self::locked(
			static function () use ( $id, $state, $may ): Assignment|WP_Error {
				$found = self::find( $id, $state, $may );
				if ( $found instanceof WP_Error ) {
					return $found;
				}
				if ( ! self::remove( $id ) ) {
					return self::not_written();
				}
				Role_Decisions::changed( $found[0], null );
				Assignment_Changes::deleted( $found[0] );

				return $found[0];
			}
		);
	}

	/**
	 * Deletes all assignments of a person whose account is gone. An assignment is no content, so nobody inherits it.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return WP_Error|null Null if there are none any more.
	 */
	public static function delete_all_of( int $user_id ): ?WP_Error {
		$result = self::locked(
			static function () use ( $user_id ): ?WP_Error {
				$all = Assignments::read( array( $user_id ) );
				if ( $all instanceof WP_Error ) {
					return $all;
				}
				foreach ( $all as $assignment ) {
					if ( ! self::remove( $assignment->id ) ) {
						return self::not_written();
					}
					Role_Decisions::changed( $assignment, null );
					Assignment_Changes::deleted( $assignment );
				}

				return null;
			}
		);

		return $result instanceof WP_Error ? $result : null;
	}

	/**
	 * Confirms the role that comes with the position of an assignment, for all of its days.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                 $id    ID of the assignment.
	 * @param string                              $state What `Role_By_Position::state()` said when somebody began, or an empty text for any.
	 * @param (callable(Grant, Right): bool)|null $may   Whether whoever wants it may give the role, or null for a change by the system.
	 * @return Assignment|WP_Error
	 */
	public static function confirm( int $id, string $state = '', ?callable $may = null ): Assignment|WP_Error {
		return self::settle(
			$id,
			$state,
			Right::Edit,
			$may,
			static fn ( Role_By_Position $role ): Decision|WP_Error => Role_Status::Confirmed === $role->status() ? self::is_settled( __( 'This role is confirmed already.', 'intrapress' ) ) : self::confirmation( $role )
		);
	}

	/**
	 * Declines what waits of the role that comes with the position of an assignment. Days that were confirmed before stay.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                 $id    ID of the assignment.
	 * @param string                              $state What `Role_By_Position::state()` said when somebody began, or an empty text for any.
	 * @param (callable(Grant, Right): bool)|null $may   Whether whoever wants it may take the role away, or null for a change by the system.
	 * @return Assignment|WP_Error
	 */
	public static function decline( int $id, string $state = '', ?callable $may = null ): Assignment|WP_Error {
		return self::settle(
			$id,
			$state,
			Right::Delete,
			$may,
			static function ( Role_By_Position $role ): Decision|WP_Error {
				if ( Role_Status::Waiting !== $role->status() ) {
					return self::is_settled( __( 'Nothing of this role is waiting for a decision.', 'intrapress' ) );
				}
				$confirmed = $role->confirmed();

				return new Decision( $role->role->key, $confirmed?->first_day, $confirmed?->last_day, true, get_current_user_id() );
			}
		);
	}

	/**
	 * Takes the role away that comes with the position of an assignment. The assignment stays.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                 $id    ID of the assignment.
	 * @param string                              $state What `Role_By_Position::state()` said when somebody began, or an empty text for any.
	 * @param (callable(Grant, Right): bool)|null $may   Whether whoever wants it may take the role away, or null for a change by the system.
	 * @return Assignment|WP_Error
	 */
	public static function withdraw( int $id, string $state = '', ?callable $may = null ): Assignment|WP_Error {
		return self::settle(
			$id,
			$state,
			Right::Delete,
			$may,
			static fn ( Role_By_Position $role ): Decision|WP_Error => null === $role->confirmed() ? self::is_settled( __( 'The person does not have this role.', 'intrapress' ) ) : new Decision( $role->role->key, null, null, true, get_current_user_id() )
		);
	}

	/**
	 * Decides about the role of an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                             $id     ID of the assignment.
	 * @param string                                          $state  State it has to have, or an empty text for any.
	 * @param Right                                           $right  Right that is needed for the role on all days of the assignment.
	 * @param (callable(Grant, Right): bool)|null             $may    Whether somebody has it.
	 * @param callable(Role_By_Position): (Decision|WP_Error) $decide Makes the decision.
	 * @return Assignment|WP_Error
	 */
	private static function settle( int $id, string $state, Right $right, ?callable $may, callable $decide ): Assignment|WP_Error {
		return self::locked(
			static function () use ( $id, $state, $right, $may, $decide ): Assignment|WP_Error {
				$before = Assignments::get( $id );
				$role   = $before instanceof Assignment ? Role_By_Position::of( $before ) : $before;
				if ( null === $before || null === $role ) {
					return new WP_Error( 'intrapress_role_missing', __( 'There is no role to decide about any more.', 'intrapress' ), array( 'status' => 404 ) );
				}
				if ( ! $before instanceof Assignment || ! $role instanceof Role_By_Position ) {
					return $before instanceof WP_Error ? $before : Role_By_Position::unreadable();
				}
				// Before its state, which would tell somebody without the right that it was changed.
				if ( null !== $may && ! $may( $role->wanted(), $right ) ) {
					return Permissions_Editor::forbidden( $role->wanted(), $right );
				}
				if ( '' !== $state && $role->state() !== $state ) {
					return new WP_Error( 'intrapress_assignment_changed', __( 'Somebody has changed this assignment or the role of the position in the meantime, so nothing was changed.', 'intrapress' ), array( 'status' => 409 ) );
				}
				$decision = Status::Ended === $before->status( time() ) ? self::is_settled( __( 'This assignment is over, so there is nothing to decide about any more.', 'intrapress' ) ) : $decide( $role );
				if ( $decision instanceof WP_Error ) {
					return $decision;
				}
				$after = $before->with_decision( $decision );
				if ( ! self::update( $after ) ) {
					return self::not_written();
				}
				Role_Decisions::changed( $before, $after );

				return $after;
			}
		);
	}

	/**
	 * Returns the confirmation of a role by whoever is logged in, for all days of the assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $role Role.
	 * @return Decision
	 */
	private static function confirmation( Role_By_Position $role ): Decision {
		return new Decision( $role->role->key, $role->assignment->first_day, $role->assignment->last_day, false, get_current_user_id() );
	}

	/**
	 * Returns the refusal if there is nothing to decide.
	 *
	 * @since 0.1.0
	 *
	 * @param string $reason Reason, a whole sentence.
	 * @return WP_Error
	 */
	private static function is_settled( string $reason ): WP_Error {
		return new WP_Error( 'intrapress_role_settled', $reason, array( 'status' => 409 ) );
	}

	/**
	 * Says what becomes of the role of the position when an assignment is added or changed.
	 *
	 * What was confirmed stays as far as `Decision::after()` lets it. Whoever may give the role confirms it with a new place or position, and with
	 * new days if it was confirmed for all days before. A role that waits or was declined needs a decision of its own.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment                                  $assignment Assignment as it will be.
	 * @param Assignment|null                             $before     Assignment before, or null for a new one.
	 * @param (callable(Assignment|Grant|int): bool)|null $may        Whether somebody has the right for it.
	 * @return Assignment The same with its decision.
	 */
	private static function decide( Assignment $assignment, ?Assignment $before, ?callable $may ): Assignment {
		$is_new = null === $before || ! $assignment->is_same_work( $before );
		if ( null !== $before && ! $is_new ) {
			$assignment = $assignment->with_decision( Decision::after( $before, $assignment ) );
		}
		$role = Role_By_Position::of( $assignment );
		// If the positions cannot be read, the role waits.
		if ( null === $may || ! $role instanceof Role_By_Position || Role_Status::Confirmed === $role->status() ) {
			return $assignment;
		}
		$old          = null === $before ? null : Role_By_Position::of( $before );
		$is_confirmed = $old instanceof Role_By_Position && Role_Status::Confirmed === $old->status();

		return ( $is_new || $is_confirmed ) && $may( $role->wanted() ) ? $assignment->with_decision( self::confirmation( $role ) ) : $assignment;
	}

	/**
	 * Runs a change while no other one can.
	 *
	 * @since 0.1.0
	 *
	 * @template T
	 *
	 * @param callable(): T $change Change.
	 * @return T|WP_Error
	 */
	private static function locked( callable $change ): mixed {
		if ( ! Lock::take() ) {
			return Lock::refusal();
		}
		// A role that was withdrawn while this request waited must not count, and WordPress keeps what it has read before.
		Access::forget();
		try {
			return $change();
		} finally {
			// Before the lock is free, so that the next one does not leave an old cache behind.
			Assignments::forget();
			Lock::release();
		}
	}

	/**
	 * Refuses an assignment at a place for which somebody has no right. That comes before the check whether the place exists or the person is
	 * already there, so that the answer tells nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param (callable(Assignment|Grant|int): bool)|null $may        Whether somebody has the right for it.
	 * @param Assignment                                  $assignment Assignment as it will be.
	 * @param bool                                        $was_marked Whether it was marked as the main task before. The mark is about all tasks of the person.
	 * @return WP_Error|null
	 */
	private static function refuse( ?callable $may, Assignment $assignment, bool $was_marked ): ?WP_Error {
		if ( null === $may || ( $may( $assignment ) && ( $was_marked === $assignment->is_primary || $may( $assignment->user_id ) ) ) ) {
			return null;
		}

		return self::forbidden();
	}

	/**
	 * Returns the refusal for somebody without the right.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	private static function forbidden(): WP_Error {
		return new WP_Error( 'intrapress_assignment_forbidden', __( 'Sorry, you are not allowed to assign people there.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Finds an assignment and the others of the same person.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                         $id    ID.
	 * @param string                                      $state State it has to have, or an empty text for any.
	 * @param (callable(Assignment|Grant|int): bool)|null $may   Whether somebody has the right for it.
	 * @return array{Assignment, list<Assignment>}|WP_Error
	 */
	private static function find( int $id, string $state, ?callable $may ): array|WP_Error {
		$it = Assignments::get( $id );
		if ( null === $it ) {
			return new WP_Error( 'intrapress_assignment_missing', __( 'The assignment does not exist any more.', 'intrapress' ), array( 'status' => 404 ) );
		}
		if ( $it instanceof WP_Error ) {
			return $it;
		}
		// Before its state, which would tell somebody without the right that it was changed.
		if ( null !== $may && ! $may( $it ) ) {
			return self::forbidden();
		}
		if ( '' !== $state && $it->state() !== $state ) {
			return new WP_Error( 'intrapress_assignment_changed', __( 'Somebody has changed this assignment in the meantime, so nothing was changed.', 'intrapress' ), array( 'status' => 409 ) );
		}
		$all = Assignments::read( array( $it->user_id ) );

		return $all instanceof WP_Error ? $all : array( $it, array_values( array_filter( $all, static fn ( Assignment $other ): bool => $other->id !== $id ) ) );
	}

	/**
	 * Takes the mark of the main task from the others that hold now, if the assignment has it and holds now.
	 *
	 * Those that have not begun keep theirs: from then on they are the main task, see `Assignments::main_task()`. So do those for which
	 * somebody has no right: a marked assignment they may change can begin to hold now, and of two marks the later one counts.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment                                  $assignment Assignment that was stored.
	 * @param Assignment[]                                $others     All other assignments of the person.
	 * @param (callable(Assignment|Grant|int): bool)|null $may        Whether somebody has the right for one.
	 *
	 * @phpstan-param list<Assignment> $others
	 */
	private static function move_mark( Assignment $assignment, array $others, ?callable $may ): void {
		$now = time();
		if ( ! $assignment->is_primary || ! $assignment->holds_at( $now ) ) {
			return;
		}
		foreach ( $others as $other ) {
			if ( ! $other->is_primary || ! $other->holds_at( $now ) || ( null !== $may && ! $may( $other ) ) ) {
				continue;
			}
			$without = Assignment::make( array( 'main_task' => false ) + $other->values(), $other->id )->with_decision( $other->decision );
			if ( self::update( $without ) ) {
				Assignment_Changes::changed( $other, $without );
			}
		}
	}

	/**
	 * Adds a row.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment without an ID.
	 * @return Assignment|WP_Error The same with its ID.
	 */
	private static function insert( Assignment $assignment ): Assignment|WP_Error {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin.
		$added = $wpdb->insert( Schema::table( 'assignments' ), $assignment->to_row() );

		return 1 === $added ? $assignment->with_id( $wpdb->insert_id ) : self::not_written();
	}

	/**
	 * Writes a row again.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @return bool
	 */
	private static function update( Assignment $assignment ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin.
		return false !== DB::wpdb()->update( Schema::table( 'assignments' ), $assignment->to_row(), array( 'id' => $assignment->id ) );
	}

	/**
	 * Deletes a row.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID.
	 * @return bool
	 */
	private static function remove( int $id ): bool {
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin.
		return false !== DB::wpdb()->delete( Schema::table( 'assignments' ), array( 'id' => $id ) );
	}

	/**
	 * Returns the error if a row could not be written.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	private static function not_written(): WP_Error {
		return new WP_Error( 'intrapress_assignment_not_written', __( 'The assignment could not be stored. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) );
	}
}
