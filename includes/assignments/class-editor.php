<?php
/**
 * Changes of assignments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use IntraPress\Audit\Assignment_Changes;
use IntraPress\Database\DB;
use IntraPress\Database\Lock;
use IntraPress\Database\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The only way to change assignments.
 *
 * Every change reads the assignments of the person again while it has the lock, checks them, writes, makes the cache
 * forget, and records what it did in the audit log. It asks for no rights; whoever calls it has to, as with `wp_insert_post()`.
 *
 * @since 0.1.0
 */
final class Editor {

	/**
	 * Adds an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $values Values by field, see `Assignment::values()`.
	 * @return Assignment|WP_Error
	 */
	public static function add( array $values ): Assignment|WP_Error {
		$values = Rules::values( $values );

		return $values instanceof WP_Error ? $values : self::locked(
			static function () use ( $values ): Assignment|WP_Error {
				$new    = Assignment::make( $values );
				$others = Assignments::read( array( $new->user_id ) );
				if ( $others instanceof WP_Error ) {
					return $others;
				}
				$error = Rules::check( $new, null, $others );
				if ( null !== $error ) {
					return $error;
				}
				$new = self::insert( $values );
				if ( $new instanceof WP_Error ) {
					return $new;
				}
				self::move_mark( $new, $others );
				Assignment_Changes::added( $new );

				return $new;
			}
		);
	}

	/**
	 * Changes an assignment, to correct it or to end it. The person and the kind stay.
	 *
	 * @since 0.1.0
	 *
	 * @param int          $id     ID.
	 * @param array<mixed> $values Values to change, by field.
	 * @param string       $state  What `Assignment::state()` said when somebody began to edit, or an empty text for any.
	 * @return Assignment|WP_Error
	 */
	public static function change( int $id, array $values, string $state = '' ): Assignment|WP_Error {
		return self::locked(
			static function () use ( $id, $values, $state ): Assignment|WP_Error {
				$found = self::find( $id, $state );
				if ( $found instanceof WP_Error ) {
					return $found;
				}
				list( $before, $others ) = $found;

				$values = Rules::values( array( 'user' => $before->user_id ) + $values + $before->values() );
				if ( $values instanceof WP_Error ) {
					return $values;
				}
				$after = Assignment::make( $values, $id );
				$error = Rules::check( $after, $before, $others );
				if ( null !== $error ) {
					return $error;
				}
				if ( ! self::update( $after ) ) {
					return self::not_written();
				}
				self::move_mark( $after, $others );
				Assignment_Changes::changed( $before, $after );

				return $after;
			}
		);
	}

	/**
	 * Transfers a person: the old assignment ends on the day before the new one begins, and stays readable.
	 *
	 * @since 0.1.0
	 *
	 * @param int          $id     ID of the old assignment.
	 * @param array<mixed> $values Values of the new one by field. What is missing stays as in the old one; the end is open.
	 * @param string       $state  What `Assignment::state()` said when somebody began to edit, or an empty text for any.
	 * @return Assignment|WP_Error The new assignment.
	 */
	public static function transfer( int $id, array $values, string $state = '' ): Assignment|WP_Error {
		return self::locked(
			static function () use ( $id, $values, $state ): Assignment|WP_Error {
				$found = self::find( $id, $state );
				if ( $found instanceof WP_Error ) {
					return $found;
				}
				list( $before, $others ) = $found;

				$values = Rules::values( array( 'user' => $before->user_id ) + $values + array( 'last_day' => '' ) + array_diff_key( $before->values(), array( 'first_day' => '' ) ) );
				if ( $values instanceof WP_Error ) {
					return $values;
				}
				$new   = Assignment::make( $values );
				$error = self::check_transfer( $before, $new );
				if ( null !== $error ) {
					return $error;
				}

				$day   = Days::shift( $new->first_day, -1 );
				$ended = Assignment::make( array( 'last_day' => null === $before->last_day ? $day : min( $day, $before->last_day ) ) + $before->values(), $id );
				$error = Rules::check( $new, null, array( ...$others, $ended ) );
				if ( null !== $error ) {
					return $error;
				}

				$new = self::insert( $values );
				if ( $new instanceof WP_Error ) {
					return $new;
				}
				if ( ! self::update( $ended ) ) {
					self::remove( $new->id );

					return self::not_written();
				}
				self::move_mark( $new, $others );
				Assignment_Changes::changed( $before, $ended );
				Assignment_Changes::added( $new );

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
	 * @param int    $id    ID.
	 * @param string $state What `Assignment::state()` said when somebody began, or an empty text for any.
	 * @return Assignment|WP_Error The deleted assignment.
	 */
	public static function delete( int $id, string $state = '' ): Assignment|WP_Error {
		return self::locked(
			static function () use ( $id, $state ): Assignment|WP_Error {
				$found = self::find( $id, $state );
				if ( $found instanceof WP_Error ) {
					return $found;
				}
				if ( ! self::remove( $id ) ) {
					return self::not_written();
				}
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
					Assignment_Changes::deleted( $assignment );
				}

				return null;
			}
		);

		return $result instanceof WP_Error ? $result : null;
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
		try {
			return $change();
		} finally {
			// Before the lock is free, so that the next one does not leave an old cache behind.
			Assignments::forget();
			Lock::release();
		}
	}

	/**
	 * Finds an assignment and the others of the same person.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $id    ID.
	 * @param string $state State it has to have, or an empty text for any.
	 * @return array{Assignment, list<Assignment>}|WP_Error
	 */
	private static function find( int $id, string $state ): array|WP_Error {
		$it = Assignments::get( $id );
		if ( null === $it ) {
			return new WP_Error( 'intrapress_assignment_missing', __( 'The assignment does not exist any more.', 'intrapress' ), array( 'status' => 404 ) );
		}
		if ( $it instanceof WP_Error ) {
			return $it;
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
	 * Those that have not begun keep theirs: from then on they are the main task, see `Assignments::main_task()`.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment   $assignment Assignment that was stored.
	 * @param Assignment[] $others     All other assignments of the person.
	 *
	 * @phpstan-param list<Assignment> $others
	 */
	private static function move_mark( Assignment $assignment, array $others ): void {
		$now = time();
		if ( ! $assignment->is_primary || ! $assignment->holds_at( $now ) ) {
			return;
		}
		foreach ( $others as $other ) {
			if ( ! $other->is_primary || ! $other->holds_at( $now ) ) {
				continue;
			}
			$without = Assignment::make( array( 'main_task' => false ) + $other->values(), $other->id );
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
	 * @param array{user: int, department: int, location: int, position: int, main_task: bool, first_day: string, last_day: string} $values Values.
	 * @return Assignment|WP_Error
	 */
	private static function insert( array $values ): Assignment|WP_Error {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin.
		$added = $wpdb->insert( Schema::table( 'assignments' ), Assignment::make( $values )->to_row() );

		return 1 === $added ? Assignment::make( $values, $wpdb->insert_id ) : self::not_written();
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
