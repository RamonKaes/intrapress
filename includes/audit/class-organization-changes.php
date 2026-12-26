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
use IntraPress\Organization\Position_Role;
use IntraPress\Organization\Positions;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Records when a department or position comes or goes, what decides who inherits rights, which is the place of a
 * department in the tree and its inheritance, and which role comes with a position.
 *
 * Name and description are free text. The locations of a department give nobody rights: where somebody works
 * stands in the assignment.
 *
 * @since 0.1.0
 */
final class Organization_Changes {

	/**
	 * Values of the departments and positions that are being changed.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, array<string, int|bool|string>>
	 */
	private static array $before = array();

	/**
	 * Department or position that is being deleted, 0 for none. Its fields go first, which is no change of its own.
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
		add_action( 'edit_terms', array( self::class, 'term_will_change' ), 10, 2 );
		add_action( 'edited_' . Departments::NAME, array( self::class, 'department_changed' ) );
		// After the deletion could be refused.
		add_action( 'pre_delete_term', array( self::class, 'term_will_go' ), 20, 2 );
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
	 * Returns the values of a department or position that the log keeps.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the term.
	 * @return array<string, int|bool|string> Empty if it is neither.
	 */
	private static function values( int $term_id ): array {
		$term = get_term( $term_id );
		if ( ! $term instanceof WP_Term ) {
			return array();
		}

		return match ( $term->taxonomy ) {
			Departments::NAME => array(
				Field::Parent_Department->value => $term->parent,
				Field::Inheritance->value       => (bool) Department_Field::Inheritance->of( $term_id ),
			),
			Positions::NAME   => array( Field::Granted_Role->value => Position_Role::normalize( get_metadata_raw( 'term', $term_id, Position_Role::KEY, true ) ) ),
			default           => array(),
		};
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
	 * Remembers a department or position before it is changed.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID of the term.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function term_will_change( int $term_id, string $taxonomy ): void {
		if ( in_array( $taxonomy, array( Departments::NAME, Positions::NAME ), true ) ) {
			self::$before[ $term_id ] = self::values( $term_id );
		}
	}

	/**
	 * Records what has changed of a department.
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
	 * Remembers a department or position before it is deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID of the term.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function term_will_go( int $term_id, string $taxonomy ): void {
		self::term_will_change( $term_id, $taxonomy );
		self::$deleting = in_array( $taxonomy, array( Departments::NAME, Positions::NAME ), true ) ? $term_id : 0;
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
	 * Returns the action for a field that decides about rights.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID of the term.
	 * @param string $meta_key Key of the meta.
	 * @return Action|null Null if it is another field, or if the term is being deleted.
	 */
	private static function action( int $term_id, string $meta_key ): ?Action {
		return self::$deleting === $term_id ? null : match ( $meta_key ) {
			Department_Field::Inheritance->key() => Action::Department_Changed,
			Position_Role::KEY                   => Action::Position_Changed,
			default                              => null,
		};
	}

	/**
	 * Remembers a department before its inheritance is changed, or a position before its role is.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_id  ID of the meta, or a list of them.
	 * @param int    $term_id  ID of the term.
	 * @param string $meta_key Key of the meta.
	 */
	public static function field_will_change( mixed $meta_id, int $term_id, string $meta_key ): void {
		if ( null !== self::action( $term_id, $meta_key ) ) {
			self::$before[ $term_id ] = self::values( $term_id );
		}
	}

	/**
	 * Records the first choice. Before it, inheritance was on, and the position had no role.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_id  ID of the meta.
	 * @param int    $term_id  ID of the term.
	 * @param string $meta_key Key of the meta.
	 */
	public static function field_added( mixed $meta_id, int $term_id, string $meta_key ): void {
		$action = self::action( $term_id, $meta_key );
		$after  = self::values( $term_id );
		if ( null !== $action && array() !== $after ) {
			Log::record( $action, $term_id, ( Action::Department_Changed === $action ? array( Field::Inheritance->value => true ) : array( Field::Granted_Role->value => '' ) ) + $after, $after );
		}
	}

	/**
	 * Records a switched inheritance or another role.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_id  ID of the meta, or a list of them.
	 * @param int    $term_id  ID of the term.
	 * @param string $meta_key Key of the meta.
	 */
	public static function field_changed( mixed $meta_id, int $term_id, string $meta_key ): void {
		$action = self::action( $term_id, $meta_key );
		if ( null === $action ) {
			return;
		}
		$before = self::$before[ $term_id ] ?? array();
		unset( self::$before[ $term_id ] );
		if ( array() !== $before ) {
			Log::record( $action, $term_id, $before, self::values( $term_id ) );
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
		$before         = self::$before[ $term_id ] ?? array( Field::Granted_Role->value => '' );
		self::$deleting = 0;
		unset( self::$before[ $term_id ] );
		Log::record( Action::Position_Deleted, $term_id, $before, array() );
	}
}
