<?php
/**
 * Areas in which somebody may do something, for forms and filters.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Inheritance;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says which departments and locations a form offers to somebody: those in their areas and no other ones, so that it tells nobody how the rest of the
 * organization is built.
 *
 * It is a help and no check. A department of one area can be combined with a location of another one, and whoever saves that is refused by the editor.
 *
 * @since 0.1.0
 */
final class Own_Areas {

	/**
	 * Sets up the choice.
	 *
	 * @since 0.1.0
	 *
	 * @param int[]|null $departments         IDs of the departments, or null for all.
	 * @param int[]|null $locations           IDs of the locations, or null for all.
	 * @param bool       $has_all_departments Whether they can choose all departments of a location.
	 * @param bool       $has_all_locations   Whether they can choose all locations of a department.
	 */
	private function __construct(
		public readonly ?array $departments,
		public readonly ?array $locations,
		public readonly bool $has_all_departments,
		public readonly bool $has_all_locations,
	) {}

	/**
	 * Works out the choice.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $areas Areas.
	 * @return self|WP_Error An error if the tree of the departments could not be read.
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	public static function of( array $areas ): self|WP_Error {
		$departments = array();
		$locations   = array();
		$anywhere    = array();
		$types       = array_column( $areas, 'type' );
		if ( in_array( Scope_Type::Organization, $types, true ) ) {
			return new self( null, null, true, true );
		}
		foreach ( $areas as $area ) {
			if ( $area->location_id > 0 ) {
				$locations[] = $area->location_id;
			}
			if ( Scope_Type::Location === $area->type ) {
				array_push( $departments, ...self::departments_at( $area->location_id ) );
			}
			if ( ! $area->is_in_department() ) {
				continue;
			}
			$below = Inheritance::below( $area->id );
			if ( null === $below ) {
				return Inheritance::unreadable();
			}
			array_push( $departments, $area->id, ...$below );
			if ( Scope_Type::Department === $area->type ) {
				array_push( $anywhere, $area->id, ...$below );
			}
		}
		update_termmeta_cache( $anywhere );
		$is_anywhere = false;
		foreach ( $anywhere as $id ) {
			$places      = self::places( $id );
			$is_anywhere = $is_anywhere || null === $places;
			array_push( $locations, ...( $places ?? array() ) );
		}

		return new self(
			array_values( array_unique( $departments ) ),
			$is_anywhere ? null : array_values( array_unique( $locations ) ),
			in_array( Scope_Type::Location, $types, true ),
			in_array( Scope_Type::Department, $types, true )
		);
	}

	/**
	 * Returns the locations at which a department exists.
	 *
	 * @since 0.1.0
	 *
	 * @param int $department_id ID.
	 * @return int[]|null IDs, or null for all.
	 */
	private static function places( int $department_id ): ?array {
		$places = (array) Department_Field::Locations->of( $department_id );

		return array() === $places || array( Department_Field::ALL ) === $places ? null : array_values( array_filter( $places, 'is_int' ) );
	}

	/**
	 * Returns the departments that exist at a location.
	 *
	 * @since 0.1.0
	 *
	 * @param int $location_id ID.
	 * @return int[]
	 */
	private static function departments_at( int $location_id ): array {
		$ids = get_terms(
			array(
				'taxonomy'   => Departments::NAME,
				'hide_empty' => false,
				'fields'     => 'ids',
			)
		);
		$ids = array_values( array_filter( is_array( $ids ) ? $ids : array(), 'is_int' ) );
		update_termmeta_cache( $ids );

		return array_values( array_filter( $ids, static fn ( int $id ): bool => Departments::is_at( $id, $location_id ) ) );
	}
}
