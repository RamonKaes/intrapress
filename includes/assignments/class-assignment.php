<?php
/**
 * Assignment of a person.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

defined( 'ABSPATH' ) || exit;

/**
 * Says in which department, at which location and in which position somebody works, and from when to when.
 *
 * There are two kinds. A task has a department; its location can be 0 for all locations, its position 0 for none.
 * Without a department it is the main location of the person, which has neither a position nor the mark of the main task.
 *
 * @since 0.1.0
 */
final class Assignment {

	/**
	 * Sets up an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param int         $id            ID, or 0 for a new one.
	 * @param int         $user_id       ID of the person.
	 * @param int         $department_id ID of the department, or 0 for a main location.
	 * @param int         $location_id   ID of the location, or 0 for all.
	 * @param int         $position_id   ID of the position, or 0.
	 * @param bool        $is_primary    Whether it is marked as main task.
	 * @param string      $first_day     First day, `Y-m-d`.
	 * @param string|null $last_day      Last day, which still counts, or null for open.
	 * @param string      $starts_at     First moment in UTC.
	 * @param string|null $ends_at       Moment in UTC from which it no longer holds, or null for open.
	 */
	private function __construct(
		public readonly int $id,
		public readonly int $user_id,
		public readonly int $department_id,
		public readonly int $location_id,
		public readonly int $position_id,
		public readonly bool $is_primary,
		public readonly string $first_day,
		public readonly ?string $last_day,
		public readonly string $starts_at,
		public readonly ?string $ends_at,
	) {}

	/**
	 * Makes an assignment from values that `Rules::values()` let through. The moments follow from the days.
	 *
	 * @since 0.1.0
	 *
	 * @param array{user: int, department: int, location: int, position: int, main_task: bool, first_day: string, last_day: string} $values Values.
	 * @param int                                                                                                                   $id     ID, or 0 for a new one.
	 * @return self
	 */
	public static function make( array $values, int $id = 0 ): self {
		$zone = Days::zone( $values['location'] );
		$last = '' === $values['last_day'] ? null : $values['last_day'];

		return new self(
			$id,
			$values['user'],
			$values['department'],
			$values['location'],
			$values['position'],
			$values['main_task'],
			$values['first_day'],
			$last,
			Days::start( $values['first_day'], $zone ),
			null === $last ? null : Days::end( $last, $zone )
		);
	}

	/**
	 * Makes an assignment from a row of the table.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $row Row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		// The database hands on every value as text.
		$row = array_filter( $row, 'is_string' );

		return new self(
			(int) ( $row['id'] ?? 0 ),
			(int) ( $row['user_id'] ?? 0 ),
			(int) ( $row['department_id'] ?? 0 ),
			(int) ( $row['location_id'] ?? 0 ),
			(int) ( $row['position_id'] ?? 0 ),
			'1' === ( $row['is_primary'] ?? '' ),
			$row['first_day'] ?? '',
			$row['last_day'] ?? null,
			$row['starts_at'] ?? '',
			$row['ends_at'] ?? null
		);
	}

	/**
	 * Returns the columns to store.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, int|string|null>
	 */
	public function to_row(): array {
		return array(
			'user_id'       => $this->user_id,
			'department_id' => $this->department_id,
			'location_id'   => $this->location_id,
			'position_id'   => $this->position_id,
			'is_primary'    => (int) $this->is_primary,
			'first_day'     => $this->first_day,
			'last_day'      => $this->last_day,
			'starts_at'     => $this->starts_at,
			'ends_at'       => $this->ends_at,
		);
	}

	/**
	 * Returns the values as they are entered. An open end is an empty text.
	 *
	 * @since 0.1.0
	 *
	 * @return array{user: int, department: int, location: int, position: int, main_task: bool, first_day: string, last_day: string}
	 */
	public function values(): array {
		return array(
			'user'       => $this->user_id,
			'department' => $this->department_id,
			'location'   => $this->location_id,
			'position'   => $this->position_id,
			'main_task'  => $this->is_primary,
			'first_day'  => $this->first_day,
			'last_day'   => (string) $this->last_day,
		);
	}

	/**
	 * Returns a text that is another one as soon as a value changes. A form sends it back, so that a change somebody
	 * else made in the meantime is noticed.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function state(): string {
		return md5( (string) wp_json_encode( $this->values() ) );
	}

	/**
	 * Tells whether it is the main location of the person and not a task.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_main_location(): bool {
		return 0 === $this->department_id;
	}

	/**
	 * Tells whether it holds at a time.
	 *
	 * @since 0.1.0
	 *
	 * @param int $time Unix time.
	 * @return bool
	 */
	public function holds_at( int $time ): bool {
		return Status::Current === $this->status( $time );
	}

	/**
	 * Returns its status at a time.
	 *
	 * @since 0.1.0
	 *
	 * @param int $time Unix time.
	 * @return Status
	 */
	public function status( int $time ): Status {
		$moment = gmdate( 'Y-m-d H:i:s', $time );
		if ( $this->starts_at > $moment ) {
			return Status::Future;
		}

		return null === $this->ends_at || $this->ends_at > $moment ? Status::Current : Status::Ended;
	}

	/**
	 * Tells whether it has a day in common with another.
	 *
	 * @since 0.1.0
	 *
	 * @param self $other Other assignment.
	 * @return bool
	 */
	public function overlaps( self $other ): bool {
		return ( null === $this->last_day || $other->first_day <= $this->last_day )
			&& ( null === $other->last_day || $this->first_day <= $other->last_day );
	}

	/**
	 * Tells whether it is for the same work as another, whatever the days.
	 *
	 * @since 0.1.0
	 *
	 * @param self $other Other assignment.
	 * @return bool
	 */
	public function is_same_work( self $other ): bool {
		return array( $this->user_id, $this->department_id, $this->location_id, $this->position_id ) === array( $other->user_id, $other->department_id, $other->location_id, $other->position_id );
	}
}
