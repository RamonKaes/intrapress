<?php
/**
 * Departments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Organization;

use IntraPress\Capabilities;
use IntraPress\Database\DB;
use IntraPress\Database\Lock;
use IntraPress\REST\Departments_Controller;
use WP_Error;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Registers departments as a hierarchical taxonomy.
 *
 * It belongs to no post type: who works in a department is in the table of the assignments, and for whom
 * a content is meant will be in a taxonomy of its own. WordPress allows that, and link categories, which have no post
 * type either, are its own example. So it has no box in any form and counts nothing.
 *
 * A move within the tree changes whose rights are inherited. Where WordPress would quietly put a department
 * at the top instead of the parent that was asked for, it stays where it was.
 *
 * @since 0.1.0
 */
final class Departments {

	/**
	 * Name of the taxonomy.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NAME = 'intrapress_department';

	/**
	 * Whether a change of a department that is not written yet holds the lock.
	 *
	 * @since 0.1.0
	 *
	 * @var bool
	 */
	private static bool $is_locked = false;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_type' ) );
		add_filter( 'pre_insert_term', array( self::class, 'refuse_parent' ), 10, 3 );
		// Before WordPress looks for loops, which it ends by taking the parent away.
		add_filter( 'wp_update_term_parent', array( self::class, 'keep_parent' ), 5, 3 );
		add_action( 'saved_term', array( self::class, 'unlock' ), 10, 3 );
	}

	/**
	 * Registers the taxonomy and its fields. The uninstall needs them as well.
	 *
	 * @since 0.1.0
	 */
	public static function register_type(): void {
		register_taxonomy(
			self::NAME,
			array(),
			array(
				'labels'                => self::labels(),
				'description'           => __( 'Departments of the organization with their sub-departments.', 'intrapress' ),
				'public'                => false,
				'show_ui'               => true,
				'show_tagcloud'         => false,
				'show_in_rest'          => true,
				'rest_namespace'        => 'intrapress/v1',
				'rest_base'             => 'departments',
				'rest_controller_class' => Departments_Controller::class,
				'hierarchical'          => true,
				'rewrite'               => false,
				'query_var'             => false,
				'capabilities'          => array(
					'manage_terms' => Capabilities::EDIT_DEPARTMENTS,
					'edit_terms'   => Capabilities::EDIT_DEPARTMENTS,
					'delete_terms' => Capabilities::DELETE_DEPARTMENTS,
					// There is nothing to assign them to in the way of WordPress.
					'assign_terms' => 'do_not_allow',
				),
			)
		);
		foreach ( Department_Field::cases() as $field ) {
			$field->register();
		}
		Archive::register( self::NAME );
	}

	/**
	 * Returns the texts.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return array(
			'name'                     => _x( 'Departments', 'taxonomy general name', 'intrapress' ),
			'singular_name'            => _x( 'Department', 'taxonomy singular name', 'intrapress' ),
			'search_items'             => __( 'Search Departments', 'intrapress' ),
			'all_items'                => __( 'All Departments', 'intrapress' ),
			'parent_item'              => __( 'Parent Department', 'intrapress' ),
			'parent_item_colon'        => __( 'Parent Department:', 'intrapress' ),
			'name_field_description'   => __( 'For example Sales. Do not add a team at one location, such as Sales Hamburg: it is the department Sales together with the location Hamburg, and you choose both when you assign people.', 'intrapress' ),
			'slug_field_description'   => __( 'Leave it empty. WordPress fills it in, and it is shown nowhere.', 'intrapress' ),
			'parent_field_description' => __( 'Only for a real division of the work, such as Field Sales in Sales.', 'intrapress' ),
			'desc_field_description'   => __( 'A note for those who manage departments.', 'intrapress' ),
			'edit_item'                => __( 'Edit Department', 'intrapress' ),
			'view_item'                => __( 'View Department', 'intrapress' ),
			'update_item'              => __( 'Update Department', 'intrapress' ),
			'add_new_item'             => __( 'Add Department', 'intrapress' ),
			'new_item_name'            => __( 'New Department Name', 'intrapress' ),
			'not_found'                => __( 'No departments found.', 'intrapress' ),
			'no_terms'                 => __( 'No departments', 'intrapress' ),
			'filter_by_item'           => __( 'Filter by department', 'intrapress' ),
			'items_list_navigation'    => __( 'Departments list navigation', 'intrapress' ),
			'items_list'               => __( 'Departments list', 'intrapress' ),
			'back_to_items'            => __( '&larr; Go to Departments', 'intrapress' ),
		);
	}

	/**
	 * Tells whether a department exists at a location. One whose locations nobody has stated can be anywhere.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id     ID of the department.
	 * @param int $location_id ID of the location.
	 * @return bool
	 */
	public static function is_at( int $term_id, int $location_id ): bool {
		$places = (array) Department_Field::Locations->of( $term_id );

		return array() === $places || array( Department_Field::ALL ) === $places || in_array( $location_id, $places, true );
	}

	/**
	 * Tells whether a department can be put under another one: it exists, and is neither the department itself
	 * nor one below it.
	 *
	 * @since 0.1.0
	 *
	 * @param int $parent_id ID of the parent, 0 for none.
	 * @param int $term_id   ID of the department, 0 for a new one.
	 * @return bool
	 */
	public static function is_possible_parent( int $parent_id, int $term_id ): bool {
		if ( 0 === $parent_id ) {
			return true;
		}

		$parents = self::parents();
		$seen    = array();
		for ( $id = $parent_id; 0 !== $id; $id = $parents[ $id ] ?? 0 ) {
			if ( $id === $term_id || ! isset( $parents[ $id ] ) || isset( $seen[ $id ] ) ) {
				return false;
			}
			$seen[ $id ] = true;
		}

		return true;
	}

	/**
	 * Returns the parent of every department as it is in the database now. A cache could be older than the move of
	 * somebody else.
	 *
	 * @since 0.1.0
	 *
	 * @return array<int, int> Empty as well if the database does not answer, so that no move is possible.
	 */
	private static function parents(): array {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT term_id, parent FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, self::NAME ), ARRAY_A );

		$parents = array();
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			if ( is_array( $row ) && is_numeric( $row['term_id'] ?? null ) && is_numeric( $row['parent'] ?? null ) ) {
				$parents[ (int) $row['term_id'] ] = (int) $row['parent'];
			}
		}

		return $parents;
	}

	/**
	 * Makes sure that nobody else moves or deletes a department until this change is written.
	 *
	 * @since 0.1.0
	 *
	 * @param int $parent_id ID of the parent. Without one nothing can go wrong.
	 * @return bool False if somebody else kept the lock too long.
	 */
	private static function lock( int $parent_id ): bool {
		// Kept from a change that WordPress refused after ours let it through.
		self::unlock( 0, 0, self::NAME );
		if ( 0 === $parent_id ) {
			return true;
		}
		self::$is_locked = Lock::take();

		return self::$is_locked;
	}

	/**
	 * Lets others change the organization again after a department was written.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID of the term.
	 * @param int    $tt_id    ID of the term in its taxonomy.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function unlock( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( self::$is_locked && self::NAME === $taxonomy ) {
			self::$is_locked = false;
			Lock::release();
		}
	}

	/**
	 * Says why a department cannot be put under another one.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function parent_refusal(): string {
		return __( 'A department cannot be put under itself, one of its sub-departments or a department that does not exist.', 'intrapress' );
	}

	/**
	 * Says why somebody cannot move a department they may edit.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function right_refusal(): string {
		return __( 'Sorry, you are not allowed to move a department or to change its inheritance. That decides who gets the rights of others.', 'intrapress' );
	}

	/**
	 * Says why a possible parent was not taken.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function lock_refusal(): string {
		return __( 'The department was not moved, because somebody else is changing the organization right now. Please try again.', 'intrapress' );
	}

	/**
	 * Refuses a new department whose parent is no department. WordPress only asks whether there is a term with
	 * the ID, in whatever taxonomy.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $name     Name, or an error of another plugin.
	 * @param mixed $taxonomy Taxonomy.
	 * @param mixed $args     Arguments.
	 * @return mixed
	 */
	public static function refuse_parent( mixed $name, mixed $taxonomy, mixed $args = array() ): mixed {
		if ( self::NAME !== $taxonomy || $name instanceof WP_Error ) {
			return $name;
		}

		$parent_id = self::parent_id( is_array( $args ) ? $args['parent'] ?? 0 : 0 );
		if ( ! self::lock( $parent_id ) ) {
			return Lock::refusal();
		}
		if ( self::is_possible_parent( $parent_id, 0 ) ) {
			return $name;
		}
		self::unlock( 0, 0, self::NAME );

		return new WP_Error( 'missing_parent', self::parent_refusal() );
	}

	/**
	 * Keeps the parent of a department if the new one is not possible, or if whoever is logged in may not move departments.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $parent_id ID of the new parent.
	 * @param int    $term_id   ID of the department.
	 * @param string $taxonomy  Taxonomy.
	 * @return mixed
	 */
	public static function keep_parent( mixed $parent_id, int $term_id, string $taxonomy ): mixed {
		if ( self::NAME !== $taxonomy ) {
			return $parent_id;
		}
		$new  = self::parent_id( $parent_id );
		$term = get_term( $term_id, self::NAME );
		$old  = $term instanceof WP_Term ? $term->parent : 0;
		if ( $new !== $old && is_user_logged_in() && ! current_user_can( Capabilities::MANAGE_DEPARTMENTS ) ) {
			return $old;
		}

		return self::lock( $new ) && self::is_possible_parent( $new, $term_id ) ? $parent_id : $old;
	}

	/**
	 * Reads the ID of a parent as WordPress does. The form sends -1 for none.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	private static function parent_id( mixed $value ): int {
		return is_numeric( $value ) ? max( 0, (int) $value ) : 0;
	}
}
