<?php
/**
 * Assignments of a person.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use IntraPress\Database\Person_Table;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Answers where somebody works. Rights and audiences ask that on nearly every page.
 *
 * The cache of `Person_Table` has all assignments of a person, also those of the past and the future, and what holds is
 * decided when somebody asks. So an assignment begins and ends on time without anything being written or thrown away.
 *
 * An error of the database is a `WP_Error` and never an empty list: "nobody may see this" and "I do not
 * know" are different answers.
 *
 * @since 0.1.0
 */
final class Assignments {

	/**
	 * Returns the table with its cache.
	 *
	 * @since 0.1.0
	 *
	 * @return Person_Table
	 */
	private static function table(): Person_Table {
		return new Person_Table( 'assignments' );
	}

	/**
	 * Makes assignments from rows.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, array<mixed>>|null $rows Rows, or null if the database did not answer.
	 * @return list<Assignment>|WP_Error
	 */
	private static function from_rows( ?array $rows ): array|WP_Error {
		return null === $rows ? self::unreadable() : array_values( array_map( array( Assignment::class, 'from_row' ), $rows ) );
	}

	/**
	 * Returns all assignments of a person, the oldest first.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return list<Assignment>|WP_Error
	 */
	public static function of( int $user_id ): array|WP_Error {
		return self::from_rows( self::table()->of( $user_id ) );
	}

	/**
	 * Returns the assignments of a person that hold now.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id ID of the person.
	 * @param int|null $time    Another time than now, as Unix time.
	 * @return list<Assignment>|WP_Error
	 */
	public static function current( int $user_id, ?int $time = null ): array|WP_Error {
		$all  = self::of( $user_id );
		$time = $time ?? time();

		return $all instanceof WP_Error ? $all : array_values( array_filter( $all, static fn ( Assignment $assignment ): bool => $assignment->holds_at( $time ) ) );
	}

	/**
	 * Picks the main task from the assignments of a person. Whoever has a task has exactly one main task at a time.
	 *
	 * It is the one with the mark. If two have it, because a new main task begins while the old one goes on, it is the one that
	 * began last. If none has it, it is the one that began first.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment[] $assignments Assignments of the person.
	 * @param int          $time        Unix time.
	 * @return Assignment|null Null if the person has no task at that time.
	 *
	 * @phpstan-param list<Assignment> $assignments
	 */
	public static function main_task( array $assignments, int $time ): ?Assignment {
		$tasks  = array_filter( $assignments, static fn ( Assignment $assignment ): bool => ! $assignment->is_main_location() && $assignment->holds_at( $time ) );
		$marked = array_filter( $tasks, static fn ( Assignment $assignment ): bool => $assignment->is_primary );
		$by_age = static fn ( Assignment $a, Assignment $b ): int => array( $a->starts_at, $a->id ) <=> array( $b->starts_at, $b->id );
		usort( $tasks, $by_age );
		usort( $marked, $by_age );

		return array() === $marked ? $tasks[0] ?? null : end( $marked );
	}

	/**
	 * Picks the main location from the assignments of a person.
	 *
	 * The days of two never overlap. But a day ends later in Hamburg than in Tokyo, so after a move there can be hours in
	 * which both hold; then it is the new one.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment[] $assignments Assignments of the person.
	 * @param int          $time        Unix time.
	 * @return Assignment|null Null if the person has none at that time.
	 *
	 * @phpstan-param list<Assignment> $assignments
	 */
	public static function main_location( array $assignments, int $time ): ?Assignment {
		$found = array_filter( $assignments, static fn ( Assignment $assignment ): bool => $assignment->is_main_location() && $assignment->holds_at( $time ) );
		usort( $found, static fn ( Assignment $a, Assignment $b ): int => array( $b->starts_at, $b->id ) <=> array( $a->starts_at, $a->id ) );

		return $found[0] ?? null;
	}

	/**
	 * Returns an assignment as it is in the database now.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID.
	 * @return Assignment|WP_Error|null Null if there is none.
	 */
	public static function get( int $id ): Assignment|WP_Error|null {
		$found = self::with_ids( array( $id ) );

		return $found instanceof WP_Error ? $found : $found[0] ?? null;
	}

	/**
	 * Returns some assignments by ID, as far as they exist.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs.
	 * @return list<Assignment>|WP_Error
	 *
	 * @phpstan-param list<int> $ids
	 */
	public static function with_ids( array $ids ): array|WP_Error {
		return self::from_rows( self::table()->rows( 'id', $ids ) );
	}

	/**
	 * Loads the assignments of many people with one query, for a list.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $user_ids IDs of the people.
	 * @return WP_Error|null Null if they are loaded.
	 *
	 * @phpstan-param list<int> $user_ids
	 */
	public static function prime( array $user_ids ): ?WP_Error {
		return self::table()->prime( $user_ids ) ? null : self::unreadable();
	}

	/**
	 * Reads the assignments of people from the table, without the cache.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $user_ids IDs of the people.
	 * @return list<Assignment>|WP_Error
	 *
	 * @phpstan-param list<int> $user_ids
	 */
	public static function read( array $user_ids ): array|WP_Error {
		return self::from_rows( self::table()->rows( 'user_id', $user_ids ) );
	}

	/**
	 * Returns a text that is another one after every change of the assignments, for whoever keeps an answer that depends on them.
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
		return new WP_Error( 'intrapress_assignments_unreadable', __( 'The assignments could not be read. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) );
	}
}
