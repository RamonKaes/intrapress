<?php
/**
 * Names in assignments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the IDs of assignments into texts for people.
 *
 * It asks for no rights: whoever may read an assignment may read where it is. The texts are not escaped.
 *
 * @since 0.1.0
 */
final class Labels {

	/**
	 * Loads everything the texts of a list need, with the same number of queries for each list.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment[] $assignments Assignments.
	 *
	 * @phpstan-param list<Assignment> $assignments
	 */
	public static function prime( array $assignments ): void {
		self::load( array_column( $assignments, 'department_id' ), array_column( $assignments, 'location_id' ), array_column( $assignments, 'position_id' ) );
	}

	/**
	 * Loads departments, locations and positions.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $departments IDs of departments, 0 for none.
	 * @param int[] $locations   IDs of locations, 0 for none.
	 * @param int[] $positions   IDs of positions, 0 for none.
	 */
	public static function load( array $departments, array $locations, array $positions = array() ): void {
		$locations = array_values( array_unique( array_filter( $locations ) ) );
		if ( array() !== $locations ) {
			_prime_post_caches( $locations, false, false );
		}
		$terms = array_values( array_unique( array_filter( array( ...array_values( $departments ), ...array_values( $positions ) ) ) ) );
		if ( array() === $terms ) {
			return;
		}
		_prime_term_caches( $terms, false );
		$parents = array();
		foreach ( array_filter( $departments ) as $id ) {
			$term = get_term( $id, Departments::NAME );
			if ( $term instanceof WP_Term && $term->parent > 0 ) {
				$parents[] = $term->parent;
			}
		}
		_prime_term_caches( array_values( array_unique( $parents ) ), false );
	}

	/**
	 * Returns the name of a department. A sub-department has its parent behind it, since Support can be in Sales and in IT.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID, or 0 for a main location.
	 * @return string
	 */
	public static function department( int $id ): string {
		if ( 0 === $id ) {
			return __( 'Main location', 'intrapress' );
		}
		$term = get_term( $id, Departments::NAME );
		if ( ! $term instanceof WP_Term ) {
			/* translators: %d: ID of a department. */
			return sprintf( __( 'Deleted department (ID %d)', 'intrapress' ), $id );
		}
		$parent = 0 === $term->parent ? null : get_term( $term->parent, Departments::NAME );

		/* translators: 1: name of a sub-department, 2: name of the department it belongs to. */
		return $parent instanceof WP_Term ? sprintf( __( '%1$s (%2$s)', 'intrapress' ), $term->name, $parent->name ) : $term->name;
	}

	/**
	 * Returns the name of a location.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID, or 0 for all.
	 * @return string
	 */
	public static function location( int $id ): string {
		if ( 0 === $id ) {
			return __( 'All locations', 'intrapress' );
		}
		$post = get_post( $id );
		if ( ! $post instanceof WP_Post || Post_Type::NAME !== $post->post_type ) {
			/* translators: %d: ID of a location. */
			return sprintf( __( 'Deleted location (ID %d)', 'intrapress' ), $id );
		}

		return '' === $post->post_title ? __( '(no name)', 'intrapress' ) : $post->post_title;
	}

	/**
	 * Returns the name of a position.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID, or 0 for none.
	 * @return string Empty for none.
	 */
	public static function position( int $id ): string {
		if ( 0 === $id ) {
			return '';
		}
		$term = get_term( $id, Positions::NAME );

		/* translators: %d: ID of a position. */
		return $term instanceof WP_Term ? $term->name : sprintf( __( 'Deleted position (ID %d)', 'intrapress' ), $id );
	}

	/**
	 * Returns an assignment as one text, such as "Team Lead, Sales, Hamburg".
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @return string
	 */
	public static function text( Assignment $assignment ): string {
		return implode( wp_get_list_item_separator(), array_filter( array( self::position( $assignment->position_id ), self::department( $assignment->department_id ), self::location( $assignment->location_id ) ) ) );
	}

	/**
	 * Returns an area as text, such as "Sales, Hamburg". What it covers is said as well, since a location alone could be taken for one department there.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope|null $scope Area, or null for one this version does not know.
	 * @return string
	 */
	public static function area( ?Scope $scope ): string {
		return match ( $scope?->type ) {
			null                    => __( 'Unknown area', 'intrapress' ),
			Scope_Type::Location    => __( 'All departments', 'intrapress' ) . wp_get_list_item_separator() . self::location( $scope->location_id ),
			Scope_Type::Department,
			Scope_Type::Team        => self::department( $scope->id ) . wp_get_list_item_separator() . self::location( $scope->location_id ),
			/* translators: %d: ID of a committee. */
			Scope_Type::Committee   => sprintf( __( 'Committee (ID %d)', 'intrapress' ), $scope->id ),
			Scope_Type::Organization,
			Scope_Type::Human_Resources,
			Scope_Type::Person      => $scope->type->label(),
		};
	}
}
