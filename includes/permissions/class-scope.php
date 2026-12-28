<?php
/**
 * Area of a right.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Says for which part of the organization a right holds, and also for which part it is asked.
 *
 * It has the columns of the grants: `id` is the ID of a department, committee or person, `location_id` that of a location. A team has both.
 *
 * @since 0.1.0
 */
final class Scope {

	/**
	 * Sets up an area.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope_Type $type        Kind.
	 * @param int        $id          ID of the department, committee or person, or 0.
	 * @param int        $location_id ID of the location, or 0.
	 */
	private function __construct(
		public readonly Scope_Type $type,
		public readonly int $id = 0,
		public readonly int $location_id = 0,
	) {}

	/**
	 * Returns the whole organization.
	 *
	 * @since 0.1.0
	 *
	 * @return self
	 */
	public static function organization(): self {
		return new self( Scope_Type::Organization );
	}

	/**
	 * Returns a location.
	 *
	 * @since 0.1.0
	 *
	 * @param int $location_id ID.
	 * @return self
	 */
	public static function location( int $location_id ): self {
		return new self( Scope_Type::Location, 0, $location_id );
	}

	/**
	 * Returns a department at all of its locations.
	 *
	 * @since 0.1.0
	 *
	 * @param int $department_id ID.
	 * @return self
	 */
	public static function department( int $department_id ): self {
		return new self( Scope_Type::Department, $department_id );
	}

	/**
	 * Returns a department at one location.
	 *
	 * @since 0.1.0
	 *
	 * @param int $department_id ID of the department.
	 * @param int $location_id   ID of the location.
	 * @return self
	 */
	public static function team( int $department_id, int $location_id ): self {
		return new self( Scope_Type::Team, $department_id, $location_id );
	}

	/**
	 * Returns a committee.
	 *
	 * @since 0.1.0
	 *
	 * @param int $committee_id ID.
	 * @return self
	 */
	public static function committee( int $committee_id ): self {
		return new self( Scope_Type::Committee, $committee_id );
	}

	/**
	 * Returns human resources, in whose name news are written.
	 *
	 * @since 0.1.0
	 *
	 * @return self
	 */
	public static function human_resources(): self {
		return new self( Scope_Type::Human_Resources );
	}

	/**
	 * Returns what belongs to a person.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return self
	 */
	public static function person( int $user_id ): self {
		return new self( Scope_Type::Person, $user_id );
	}

	/**
	 * Returns the area for the place of an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param int $department_id ID of the department, or 0 for a main location.
	 * @param int $location_id   ID of the location, or 0 for all.
	 * @return self
	 */
	public static function of_place( int $department_id, int $location_id ): self {
		if ( 0 === $department_id ) {
			return self::location( $location_id );
		}

		return 0 === $location_id ? self::department( $department_id ) : self::team( $department_id, $location_id );
	}

	/**
	 * Makes an area from the columns of a grant.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type        Key of the kind.
	 * @param int    $id          ID of the department or committee, or 0.
	 * @param int    $location_id ID of the location, or 0.
	 * @return self|null Null if this version does not know the kind, or an ID is missing or too much. Such a grant gives nothing.
	 */
	public static function from_columns( string $type, int $id, int $location_id ): ?self {
		$type     = Scope_Type::tryFrom( $type );
		$is_right = match ( $type ) {
			Scope_Type::Organization                      => 0 === $id && 0 === $location_id,
			Scope_Type::Location                          => 0 === $id && $location_id > 0,
			Scope_Type::Department, Scope_Type::Committee => $id > 0 && 0 === $location_id,
			Scope_Type::Team                              => $id > 0 && $location_id > 0,
			Scope_Type::Human_Resources, Scope_Type::Person, null => false,
		};

		return null !== $type && $is_right ? new self( $type, $id, $location_id ) : null;
	}

	/**
	 * Tells whether it is a department or its team at one location, so that inheritance is a question.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_in_department(): bool {
		return in_array( $this->type, array( Scope_Type::Department, Scope_Type::Team ), true );
	}

	/**
	 * Returns the same area of another department.
	 *
	 * @since 0.1.0
	 *
	 * @param int $department_id ID of the other department.
	 * @return self
	 */
	public function in_department( int $department_id ): self {
		return new self( $this->type, $department_id, $this->location_id );
	}

	/**
	 * Tells whether another area is this one or a part of it.
	 *
	 * Departments below another one are not a part of it here, since that depends on the tree and its inheritance, see `Access::path()`.
	 *
	 * @since 0.1.0
	 *
	 * @param self $other Other area.
	 * @return bool
	 */
	public function covers( self $other ): bool {
		return match ( $this->type ) {
			Scope_Type::Organization => ! $other->type->is_protected(),
			Scope_Type::Location     => in_array( $other->type, array( Scope_Type::Location, Scope_Type::Team ), true ) && $other->location_id === $this->location_id,
			Scope_Type::Department   => in_array( $other->type, array( Scope_Type::Department, Scope_Type::Team ), true ) && $other->id === $this->id,
			Scope_Type::Team, Scope_Type::Committee, Scope_Type::Human_Resources, Scope_Type::Person => $this->equals( $other ),
		};
	}

	/**
	 * Tells whether another area is the same.
	 *
	 * @since 0.1.0
	 *
	 * @param self $other Other area.
	 * @return bool
	 */
	public function equals( self $other ): bool {
		return array( $this->type, $this->id, $this->location_id ) === array( $other->type, $other->id, $other->location_id );
	}
}
