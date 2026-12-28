<?php
/**
 * Changes of departments and positions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Records when a department or position comes or goes, and what decides who inherits rights: the place of a
 * department in the tree, and its inheritance.
 *
 * Name and description are free text. The locations of a department give nobody rights: where somebody works
 * stands in the assignment.
 *
 * @since 0.1.0
 */
final class Organization_Changes {

	/**
	 * Values of the departments that are being changed.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, array<string, int|bool>>
	 */
	private static array $before = array();

	/**
	 * Department that is being deleted, 0 for none. Its fields go first, which is no change of its own.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private static int $deleting = 0;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'created_' . Departments::NAME, array( self::class, 'department_added' ) );
		add_action( 'edit_terms', array( self::class, 'department_will_change' ), 10, 2 );
		add_action( 'edited_' . Departments::NAME, array( self::class, 'department_changed' ) );
		// After the deletion could be refused.
		add_action( 'pre_delete_term', array( self::class, 'department_will_go' ), 20, 2 );
		add_action( 'delete_' . Departments::NAME, array( self::class, 'department_deleted' ) );

		add_action( 'update_term_meta', array( self::class, 'field_will_change' ), 10, 3 );
		add_action( 'delete_term_meta', array( self::class, 'field_will_change' ), 10, 3 );
		add_action( 'added_term_meta', array( self::class, 'field_added' ), 10, 3 );
		add_action( 'updated_term_meta', array( self::class, 'field_changed' ), 10, 3 );
		add_action( 'deleted_term_meta', array( self::class, 'field_changed' ), 10, 3 );

		add_action( 'created_' . Positions::NAME, array( self::class, 'position_added' ) );
		add_action( 'delete_' . Positions::NAME, array( self::class, 'position_deleted' ) );
	}

	/**
	 * Returns the values of a department that the log keeps.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the term.
	 * @return array<string, int|bool> Empty if it is no department.
	 */
	private static function values( int $term_id ): array {
		$term = get_term( $term_id, Departments::NAME );

		return $term instanceof WP_Term ? array(
			Field::Parent_Department->value => $term->parent,
			Field::Inheritance->value       => Department_Field::Inheritance->of( $term_id ),
		) : array();
	}

	/**
	 * Records a new department.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the term.
	 */
	public static function department_added( int $term_id ): void {
		Log::record( Action::Department_Added, $term_id, array(), self::values( $term_id ) );
	}

	/**
	 * Remembers a department before it is changed.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID of the term.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function department_will_change( int $term_id, string $taxonomy ): void {
		if ( Departments::NAME === $taxonomy ) {
			self::$before[ $term_id ] = self::values( $term_id );
		}
	}

	/**
	 * Records what has changed.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the term.
	 */
	public static function department_changed( int $term_id ): void {
		$before = self::$before[ $term_id ] ?? array();
		unset( self::$before[ $term_id ] );
		if ( array() !== $before ) {
			Log::record( Action::Department_Changed, $term_id, $before, self::values( $term_id ) );
		}
	}

	/**
	 * Remembers a department before it is deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID of the term.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function department_will_go( int $term_id, string $taxonomy ): void {
		self::department_will_change( $term_id, $taxonomy );
		self::$deleting = Departments::NAME === $taxonomy ? $term_id : 0;
	}

	/**
	 * Records a department that is gone.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the term.
	 */
	public static function department_deleted( int $term_id ): void {
		$before         = self::$before[ $term_id ] ?? array();
		self::$deleting = 0;
		unset( self::$before[ $term_id ] );
		if ( array() !== $before ) {
			Log::record( Action::Department_Deleted, $term_id, $before, array() );
		}
	}

	/**
	 * Tells whether a term meta is the inheritance of a department that stays.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID of the term.
	 * @param string $meta_key Key of the meta.
	 * @return bool
	 */
	private static function is_inheritance( int $term_id, string $meta_key ): bool {
		return Department_Field::Inheritance->key() === $meta_key && self::$deleting !== $term_id;
	}

	/**
	 * Remembers a department before its inheritance is changed.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_id  ID of the meta, or a list of them.
	 * @param int    $term_id  ID of the term.
	 * @param string $meta_key Key of the meta.
	 */
	public static function field_will_change( mixed $meta_id, int $term_id, string $meta_key ): void {
		if ( self::is_inheritance( $term_id, $meta_key ) ) {
			self::department_will_change( $term_id, Departments::NAME );
		}
	}

	/**
	 * Records the first choice of the inheritance. Before it, inheritance was on.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_id  ID of the meta.
	 * @param int    $term_id  ID of the term.
	 * @param string $meta_key Key of the meta.
	 */
	public static function field_added( mixed $meta_id, int $term_id, string $meta_key ): void {
		if ( self::is_inheritance( $term_id, $meta_key ) ) {
			$after = self::values( $term_id );
			if ( array() !== $after ) {
				Log::record( Action::Department_Changed, $term_id, array( Field::Inheritance->value => true ) + $after, $after );
			}
		}
	}

	/**
	 * Records a switched inheritance.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_id  ID of the meta, or a list of them.
	 * @param int    $term_id  ID of the term.
	 * @param string $meta_key Key of the meta.
	 */
	public static function field_changed( mixed $meta_id, int $term_id, string $meta_key ): void {
		if ( self::is_inheritance( $term_id, $meta_key ) ) {
			self::department_changed( $term_id );
		}
	}

	/**
	 * Records a new position.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the term.
	 */
	public static function position_added( int $term_id ): void {
		Log::record( Action::Position_Added, $term_id, array(), array() );
	}

	/**
	 * Records a position that is gone.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the term.
	 */
	public static function position_deleted( int $term_id ): void {
		Log::record( Action::Position_Deleted, $term_id, array(), array() );
	}
}
