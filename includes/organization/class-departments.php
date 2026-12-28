<?php
/**
 * Departments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Organization;

use IntraPress\Capabilities;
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
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_type' ) );
		add_filter( 'pre_insert_term', array( self::class, 'refuse_parent' ), 10, 3 );
		// Before WordPress looks for loops, which it ends by taking the parent away.
		add_filter( 'wp_update_term_parent', array( self::class, 'keep_parent' ), 5, 3 );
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

		return get_term( $parent_id, self::NAME ) instanceof WP_Term
			&& ! in_array( $term_id, array( $parent_id, ...get_ancestors( $parent_id, self::NAME, 'taxonomy' ) ), true );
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

		return self::is_possible_parent( self::parent_id( is_array( $args ) ? $args['parent'] ?? 0 : 0 ), 0 ) ? $name : new WP_Error( 'missing_parent', self::parent_refusal() );
	}

	/**
	 * Keeps the parent of a department if the new one is not possible.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $parent_id ID of the new parent.
	 * @param int    $term_id   ID of the department.
	 * @param string $taxonomy  Taxonomy.
	 * @return mixed
	 */
	public static function keep_parent( mixed $parent_id, int $term_id, string $taxonomy ): mixed {
		if ( self::NAME !== $taxonomy || self::is_possible_parent( self::parent_id( $parent_id ), $term_id ) ) {
			return $parent_id;
		}
		$term = get_term( $term_id, self::NAME );

		return $term instanceof WP_Term ? $term->parent : 0;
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
