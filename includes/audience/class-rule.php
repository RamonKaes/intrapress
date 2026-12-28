<?php
/**
 * Rule of an audience.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Assignments\Labels;
use IntraPress\Assignments\Unit;
use IntraPress\Database\Term_Map;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Inheritance;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says for whom a content is meant. A content has several, of which one is enough. The rules stand in docs/audiences.md.
 *
 * It has a key, a text such as `departments-12-location-3`, by which it is stored. The key never changes its form. A rule that says nothing
 * cannot be made: "everybody" is a rule of its own.
 *
 * @since 0.1.0
 */
final class Rule {

	/**
	 * Keys of rules that are known and are not about a committee, as a regular expression for the database and for PHP. It says so faster than `from_key()`, for thousands of them, and never of a key for which that says otherwise.
	 *
	 * The database takes a capital letter for a small one. Such a key is unknown to `from_key()`, but it cannot be about a committee either. Only what MariaDB 5.5 understands may stand here.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const OPEN_KEYS = '^(organization|(departments?-[1-9][0-9]{0,17}(-(location|region)-[1-9][0-9]{0,17})?|(location|region)-[1-9][0-9]{0,17})(-position-[1-9][0-9]{0,17})?|position-[1-9][0-9]{0,17})$';

	/**
	 * Sets up a rule.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule_Type $type                 Kind.
	 * @param int       $department_id        ID of the department, or 0 for any.
	 * @param bool      $with_sub_departments Whether the departments below it belong to it, also those that are added later.
	 * @param int       $location_id          ID of the location, or 0 for any.
	 * @param int       $region_id            ID of the region, or 0 for any.
	 * @param int       $position_id          ID of the position, or 0 for any.
	 * @param int       $committee_id         ID of the committee, or 0.
	 */
	private function __construct(
		public readonly Rule_Type $type,
		public readonly int $department_id = 0,
		public readonly bool $with_sub_departments = false,
		public readonly int $location_id = 0,
		public readonly int $region_id = 0,
		public readonly int $position_id = 0,
		public readonly int $committee_id = 0,
	) {}

	/**
	 * Returns the rule for the whole organization.
	 *
	 * @since 0.1.0
	 *
	 * @return self
	 */
	public static function organization(): self {
		return new self( Rule_Type::Organization );
	}

	/**
	 * Returns a rule for a place. All of it has to be true in the same assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $department_id        ID of the department, or 0 for any.
	 * @param int  $location_id          ID of the location, or 0 for any.
	 * @param int  $region_id            ID of the region, or 0 for any.
	 * @param int  $position_id          ID of the position, or 0 for any.
	 * @param bool $with_sub_departments Whether the departments below it belong to it.
	 * @return self|null Null if it would say nothing, or has a location and a region.
	 */
	public static function place( int $department_id = 0, int $location_id = 0, int $region_id = 0, int $position_id = 0, bool $with_sub_departments = true ): ?self {
		if ( min( $department_id, $location_id, $region_id, $position_id ) < 0 || 0 === $department_id + $location_id + $region_id + $position_id || $location_id * $region_id > 0 ) {
			return null;
		}

		return new self( Rule_Type::Place, $department_id, $with_sub_departments && $department_id > 0, $location_id, $region_id, $position_id );
	}

	/**
	 * Returns a rule for a committee.
	 *
	 * @since 0.1.0
	 *
	 * @param int $committee_id ID.
	 * @return self|null Null if it is no ID.
	 */
	public static function committee( int $committee_id ): ?self {
		return $committee_id > 0 ? new self( Rule_Type::Committee, committee_id: $committee_id ) : null;
	}

	/**
	 * Returns the rule with a key.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key Key.
	 * @return self|null Null if this version does not know such a rule. Nobody belongs to it then.
	 */
	public static function from_key( string $key ): ?self {
		if ( Rule_Type::Organization->value === $key ) {
			return self::organization();
		}
		preg_match_all( '/([a-z]+)-(\d+)/', $key, $found );
		$ids  = array_map( 'intval', array_combine( $found[1], $found[2] ) );
		$rule = isset( $ids['committee'] )
			? self::committee( $ids['committee'] )
			: self::place( $ids['departments'] ?? $ids['department'] ?? 0, $ids['location'] ?? 0, $ids['region'] ?? 0, $ids['position'] ?? 0, isset( $ids['departments'] ) );

		// A part that got lost would open the content to more people, so the rule has to say all of the key and nothing else.
		return $rule?->key() === $key ? $rule : null;
	}

	/**
	 * Tells whether the rule with a key is closed, also for whoever has a right for the whole organization: it is about a committee, or this version does not know it, since it could be about one.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key Key.
	 * @return bool
	 */
	public static function is_closed( string $key ): bool {
		if ( 1 === preg_match( '/' . self::OPEN_KEYS . '/D', $key ) ) {
			return false;
		}
		$rule = self::from_key( $key );

		return null === $rule || Rule_Type::Committee === $rule->type;
	}

	/**
	 * Returns the key.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function key(): string {
		if ( Rule_Type::Organization === $this->type ) {
			return $this->type->value;
		}
		$parts = array();
		foreach ( $this->parts() as $name => $id ) {
			$parts[] = ( 'department' === $name && $this->with_sub_departments ? 'departments' : $name ) . "-$id";
		}

		return implode( '-', $parts );
	}

	/**
	 * Returns the IDs of what the rule names.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, int> By `department`, `location`, `region`, `position` and `committee`, only those it has.
	 */
	public function parts(): array {
		return array_filter(
			array(
				'department' => $this->department_id,
				'location'   => $this->location_id,
				'region'     => $this->region_id,
				'position'   => $this->position_id,
				'committee'  => $this->committee_id,
			)
		);
	}

	/**
	 * Returns the departments the rule reaches, by the tree as it is now. The switch for inheritance is about rights and does not count.
	 *
	 * @since 0.1.0
	 *
	 * @return list<int>|null|WP_Error Null if the department does not matter.
	 */
	public function departments(): array|null|WP_Error {
		if ( 0 === $this->department_id || ! $this->with_sub_departments ) {
			return 0 === $this->department_id ? null : array( $this->department_id );
		}
		$parents = Term_Map::parents( Departments::NAME );

		return null === $parents ? Inheritance::unreadable() : array( $this->department_id, ...Term_Map::below( $parents, $this->department_id ) );
	}

	/**
	 * Returns the part of the organization the rule is about, as it is now.
	 *
	 * @since 0.1.0
	 *
	 * @return Unit|WP_Error
	 */
	public function unit(): Unit|WP_Error {
		if ( Rule_Type::Place !== $this->type ) {
			// Nobody is in a committee yet.
			return Rule_Type::Organization === $this->type ? Unit::everybody() : new Unit( array() );
		}
		$departments = $this->departments();
		if ( $departments instanceof WP_Error ) {
			return $departments;
		}
		$locations = 0 === $this->location_id ? null : array( $this->location_id );
		if ( 0 !== $this->region_id ) {
			$locations = Regions::locations( $this->region_id );
			if ( null === $locations ) {
				return Audiences::unreadable();
			}
		}

		return new Unit( $departments, $locations, $this->position_id );
	}

	/**
	 * Returns the rule as text, such as "Sales with sub-departments, Hamburg". It asks for no rights and is not escaped.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function label(): string {
		if ( Rule_Type::Organization === $this->type ) {
			return __( 'The whole organization', 'intrapress' );
		}
		if ( Rule_Type::Committee === $this->type ) {
			/* translators: %d: ID of a committee. */
			return sprintf( __( 'Committee (ID %d)', 'intrapress' ), $this->committee_id );
		}
		$parts = array();
		if ( 0 !== $this->department_id ) {
			$name = Labels::department( $this->department_id );
			/* translators: %s: name of a department. */
			$parts[] = sprintf( $this->with_sub_departments ? __( '%s with sub-departments', 'intrapress' ) : __( '%s without sub-departments', 'intrapress' ), $name );
		}
		if ( 0 !== $this->location_id ) {
			$parts[] = Labels::location( $this->location_id );
		}
		if ( 0 !== $this->region_id ) {
			$parts[] = Regions::label( $this->region_id );
		}
		if ( 0 !== $this->position_id ) {
			$parts[] = Labels::position( $this->position_id );
		}

		return implode( wp_get_list_item_separator(), $parts );
	}

	/**
	 * Returns the rule in words for its readers, such as "Sales with sub-departments at Hamburg" or "everybody at Hamburg". A place in a label stands behind a comma, and beside other rules nobody knows whether it belongs to the department.
	 *
	 * It asks for no rights and is not escaped.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function text(): string {
		if ( Rule_Type::Place !== $this->type ) {
			return $this->label();
		}
		$who = 0 === $this->position_id ? '' : Labels::position( $this->position_id );
		if ( 0 !== $this->department_id ) {
			$department = Labels::department( $this->department_id );
			if ( $this->with_sub_departments ) {
				/* translators: %s: name of a department. */
				$department = sprintf( __( '%s with sub-departments', 'intrapress' ), $department );
			}
			/* translators: 1: name of a position, 2: name of a department. */
			$who = '' === $who ? $department : sprintf( __( '%1$s in %2$s', 'intrapress' ), $who, $department );
		}
		if ( 0 !== $this->location_id ) {
			$location = Labels::location( $this->location_id );
			/* translators: 1: name of a department or a position, 2: name of a location. */
			return '' === $who ? sprintf( __( 'everybody at %s', 'intrapress' ), $location ) : sprintf( _x( '%1$s at %2$s', 'department at a location', 'intrapress' ), $who, $location );
		}
		if ( 0 !== $this->region_id ) {
			$region = Regions::label( $this->region_id );
			/* translators: 1: name of a department or a position, 2: name of a region. */
			return '' === $who ? sprintf( __( 'everybody in the region %s', 'intrapress' ), $region ) : sprintf( __( '%1$s in the region %2$s', 'intrapress' ), $who, $region );
		}

		return $who;
	}
}
