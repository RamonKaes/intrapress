<?php
/**
 * Areas as conditions for the database.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Assignments\List_Query;
use IntraPress\Database\DB;
use IntraPress\Organization\Inheritance;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says to the database which roles and assignments of people lie in some areas, the inheritance of the departments included.
 *
 * `Access` decides about one of them, and this class finds all. Both have to give the same answer, which a test holds for every kind of area.
 *
 * @since 0.1.0
 */
final class Reach {

	/**
	 * Sets up a part of the reach.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area        Area.
	 * @param int[] $departments ID of its department with those below it, or of its committee. Empty for an area without one.
	 *
	 * @phpstan-param list<int> $departments
	 */
	private function __construct( private readonly Scope $area, private readonly array $departments ) {}

	/**
	 * Works out what areas reach.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $areas Areas.
	 * @return list<self>|WP_Error One for each area. An error if the tree of the departments could not be read.
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	public static function of( array $areas ): array|WP_Error {
		$found = array();
		foreach ( $areas as $area ) {
			$below = $area->is_in_department() ? Inheritance::below( $area->id ) : array();
			if ( null === $below ) {
				return Inheritance::unreadable();
			}
			$found[] = new self( $area, 0 === $area->id ? array() : array( $area->id, ...$below ) );
		}

		return $found;
	}

	/**
	 * Returns the condition for granted roles that lie in at least one area.
	 *
	 * @since 0.1.0
	 *
	 * @param self[] $reach Areas.
	 * @return string Prepared SQL about a row `item` of the grants.
	 *
	 * @phpstan-param list<self> $reach
	 */
	public static function of_grants( array $reach ): string {
		$wpdb  = DB::wpdb();
		$parts = array();
		foreach ( $reach as $one ) {
			foreach ( Scope_Type::cases() as $type ) {
				$condition = $one->condition( $type, 'scope_id' );
				if ( null !== $condition ) {
					// Only rows whose columns make sense: a grant with an area this version does not know may be in a protected one.
					$has_id       = in_array( $type, array( Scope_Type::Department, Scope_Type::Team, Scope_Type::Committee ), true ) ? '>' : '=';
					$has_location = in_array( $type, array( Scope_Type::Location, Scope_Type::Team ), true ) ? '>' : '=';
					$parts[]      = $wpdb->prepare( '( item.scope = %s AND ', $type->value ) . "item.scope_id $has_id 0 AND item.location_id $has_location 0 AND $condition )";
				}
			}
		}

		return self::any( $parts );
	}

	/**
	 * Returns the condition for assignments that lie in at least one area, as `Access` decides about the place of one of them, or about its person.
	 *
	 * @since 0.1.0
	 *
	 * @param self[] $reach Areas, also what belongs to a person.
	 * @return string Prepared SQL about a row `item` of the assignments.
	 *
	 * @phpstan-param list<self> $reach
	 */
	public static function of_assignments( array $reach ): string {
		$parts = array();
		foreach ( $reach as $one ) {
			// A team is the smallest place, so every area that has some of them says with these two columns which ones. The 0 of a main location is in no
			// department, and that of all locations at no location, just as in `Scope::covers()`.
			$condition = Scope_Type::Person === $one->area->type ? DB::wpdb()->prepare( 'item.user_id = %d', $one->area->id ) : $one->condition( Scope_Type::Team, 'department_id' );
			if ( null !== $condition ) {
				$parts[] = "( $condition )";
			}
		}

		return self::any( $parts );
	}

	/**
	 * Returns the condition for assignments whose position comes with a role that lies in at least one area.
	 *
	 * @since 0.1.0
	 *
	 * @param self[]             $reach Areas.
	 * @param array<int, string> $roles ID of each position with a role to the key of the role.
	 * @return string Prepared SQL about a row `item` of the assignments.
	 *
	 * @phpstan-param list<self> $reach
	 */
	public static function of_positions( array $reach, array $roles ): string {
		$parts = array();
		foreach ( array_unique( $roles ) as $key ) {
			$role = Roles::get( $key );
			if ( null === $role ) {
				continue;
			}
			$positions = List_Query::is_one_of( 'position_id', array_keys( $roles, $key, true ) );
			// The area is another kind if the assignment is for all locations, see `Role::area_at()`.
			foreach ( array(
				'item.location_id = 0' => $role->area_at( 1, 0 ),
				'item.location_id > 0' => $role->area_at( 1, 1 ),
			) as $at => $example ) {
				foreach ( $reach as $one ) {
					$condition = null === $example ? null : $one->condition( $example->type, 'department_id' );
					if ( null !== $condition ) {
						$parts[] = "( $positions AND item.department_id > 0 AND $at AND $condition )";
					}
				}
			}
		}

		return self::any( $parts );
	}

	/**
	 * Joins conditions of which one is enough.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $parts List_Query. None lets nothing through.
	 * @return string
	 *
	 * @phpstan-param list<string> $parts
	 */
	public static function any( array $parts ): string {
		return array() === $parts ? '( 0 = 1 )' : '( ' . implode( ' OR ', $parts ) . ' )';
	}

	/**
	 * Returns the condition for rows about one kind of area, as `Scope::covers()` decides about one of them.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope_Type $type   Kind of area the rows are about.
	 * @param string     $column Column with the ID of the department or committee.
	 * @return string|null Prepared SQL, or null if this area reaches none of them.
	 */
	private function condition( Scope_Type $type, string $column ): ?string {
		$at          = DB::wpdb()->prepare( 'item.location_id = %d', $this->area->location_id );
		$departments = List_Query::is_one_of( $column, $this->departments );

		list( $types, $condition ) = match ( $this->area->type ) {
			Scope_Type::Organization => array( array_filter( Scope_Type::cases(), static fn ( Scope_Type $any ): bool => ! $any->is_protected() && ! in_array( $any, array( Scope_Type::Human_Resources, Scope_Type::Person ), true ) ), '1 = 1' ),
			Scope_Type::Location     => array( array( Scope_Type::Location, Scope_Type::Team ), $at ),
			Scope_Type::Department   => array( array( Scope_Type::Department, Scope_Type::Team ), $departments ),
			Scope_Type::Team         => array( array( Scope_Type::Team ), "$at AND $departments" ),
			Scope_Type::Committee    => array( array( Scope_Type::Committee ), $departments ),
			Scope_Type::Human_Resources, Scope_Type::Person => array( array(), '0 = 1' ),
		};

		return in_array( $type, $types, true ) ? $condition : null;
	}
}
