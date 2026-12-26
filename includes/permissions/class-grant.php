<?php
/**
 * Granted role.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Days;
use IntraPress\Assignments\Has_Days;

defined( 'ABSPATH' ) || exit;

/**
 * Says which role a person has in which area, from when to when, and who granted it.
 *
 * @since 0.1.0
 */
final class Grant {

	use Has_Days;

	/**
	 * Sets up a grant.
	 *
	 * @since 0.1.0
	 *
	 * @param int         $id         ID, or 0 for a new one.
	 * @param int         $user_id    ID of the person.
	 * @param string      $role       Key of the role.
	 * @param Scope|null  $scope      Area, or null if this version does not know it. Such a grant gives nothing.
	 * @param string      $first_day  First day, `Y-m-d`.
	 * @param string|null $last_day   Last day, which still counts, or null for open.
	 * @param string      $starts_at  First moment in UTC.
	 * @param string|null $ends_at    Moment in UTC from which it no longer holds, or null for open.
	 * @param int         $granted_by ID of whoever granted it, or 0 if nobody was logged in.
	 */
	private function __construct(
		public readonly int $id,
		public readonly int $user_id,
		public readonly string $role,
		public readonly ?Scope $scope,
		public readonly string $first_day,
		public readonly ?string $last_day,
		public readonly string $starts_at,
		public readonly ?string $ends_at,
		public readonly int $granted_by,
	) {}

	/**
	 * Makes a new grant. The moments follow from the days, by the clock at the location.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id    ID of the person.
	 * @param string $role       Key of the role.
	 * @param Scope  $scope      Area.
	 * @param string $first_day  First day.
	 * @param string $last_day   Last day, or an empty text for open.
	 * @param int    $granted_by ID of whoever grants it, or 0.
	 * @return self
	 */
	public static function make( int $user_id, string $role, Scope $scope, string $first_day, string $last_day, int $granted_by ): self {
		return self::with( 0, $user_id, $role, $scope, $first_day, $last_day, $granted_by );
	}

	/**
	 * Describes a role that comes with a position as a grant for the days of the assignment. It has no ID and is not stored as one.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @param string     $role       Key of the role.
	 * @param Scope      $scope      Area.
	 * @param int        $granted_by ID of whoever confirmed it, or 0.
	 * @return self
	 */
	public static function by_position( Assignment $assignment, string $role, Scope $scope, int $granted_by ): self {
		return new self( 0, $assignment->user_id, $role, $scope, $assignment->first_day, $assignment->last_day, $assignment->starts_at, $assignment->ends_at, $granted_by );
	}

	/**
	 * Returns the same grant with other days.
	 *
	 * @since 0.1.0
	 *
	 * @param string $first_day First day.
	 * @param string $last_day  Last day, or an empty text for open.
	 * @return self
	 */
	public function with_days( string $first_day, string $last_day ): self {
		return self::with( $this->id, $this->user_id, $this->role, $this->scope, $first_day, $last_day, $this->granted_by );
	}

	/**
	 * Returns the same grant with an ID.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID.
	 * @return self
	 */
	public function with_id( int $id ): self {
		return new self( $id, $this->user_id, $this->role, $this->scope, $this->first_day, $this->last_day, $this->starts_at, $this->ends_at, $this->granted_by );
	}

	/**
	 * Works out the moments and makes a grant.
	 *
	 * @since 0.1.0
	 *
	 * @param int        $id         ID.
	 * @param int        $user_id    ID of the person.
	 * @param string     $role       Key of the role.
	 * @param Scope|null $scope      Area.
	 * @param string     $first_day  First day.
	 * @param string     $last_day   Last day, or an empty text for open.
	 * @param int        $granted_by ID of whoever granted it.
	 * @return self
	 */
	private static function with( int $id, int $user_id, string $role, ?Scope $scope, string $first_day, string $last_day, int $granted_by ): self {
		$zone = Days::zone( $scope->location_id ?? 0 );
		$last = '' === $last_day ? null : $last_day;

		return new self( $id, $user_id, $role, $scope, $first_day, $last, Days::start( $first_day, $zone ), null === $last ? null : Days::end( $last, $zone ), $granted_by );
	}

	/**
	 * Makes a grant from a row of the table.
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
			$row['role'] ?? '',
			Scope::from_columns( $row['scope'] ?? '', (int) ( $row['scope_id'] ?? 0 ), (int) ( $row['location_id'] ?? 0 ) ),
			$row['first_day'] ?? '',
			$row['last_day'] ?? null,
			$row['starts_at'] ?? '',
			$row['ends_at'] ?? null,
			(int) ( $row['granted_by'] ?? 0 )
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
			'user_id'     => $this->user_id,
			'role'        => $this->role,
			'scope'       => (string) $this->scope?->type->value,
			'scope_id'    => (int) $this->scope?->id,
			'location_id' => (int) $this->scope?->location_id,
			'first_day'   => $this->first_day,
			'last_day'    => $this->last_day,
			'starts_at'   => $this->starts_at,
			'ends_at'     => $this->ends_at,
			'granted_by'  => $this->granted_by,
		);
	}

	/**
	 * Returns a text that is another one as soon as something changes. A form sends it back, so that a change somebody else made in the
	 * meantime is noticed.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function state(): string {
		return md5( (string) wp_json_encode( array_diff_key( $this->to_row(), array_flip( array( 'starts_at', 'ends_at' ) ) ) ) );
	}

	/**
	 * Tells whether it is the same role of the same person in the same area as another, whatever the days.
	 *
	 * @since 0.1.0
	 *
	 * @param self $other Other grant.
	 * @return bool
	 */
	public function is_same_role( self $other ): bool {
		return $this->user_id === $other->user_id && $this->role === $other->role && null !== $this->scope && null !== $other->scope && $this->scope->equals( $other->scope );
	}

	/**
	 * Tells whether it makes somebody administrator now, and with an open end. Only such a grant counts when the last one is looked for.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_lasting_administrator(): bool {
		return Roles::ADMINISTRATOR === $this->role && Scope_Type::Organization === $this->scope?->type && null === $this->ends_at && $this->holds_at( time() );
	}
}
