<?php
/**
 * Positions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Organization;

use IntraPress\Capabilities;
use IntraPress\REST\Positions_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Registers positions, such as team lead, as a taxonomy. Like departments it belongs to no post type.
 *
 * A position says what somebody is in one department at one location. It can come with a role, which holds once it was confirmed.
 *
 * @since 0.1.0
 */
final class Positions {

	/**
	 * Name of the taxonomy.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NAME = 'intrapress_position';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_type' ) );
	}

	/**
	 * Registers the taxonomy. The uninstall needs it as well.
	 *
	 * @since 0.1.0
	 */
	public static function register_type(): void {
		register_taxonomy(
			self::NAME,
			array(),
			array(
				'labels'                => self::labels(),
				'description'           => __( 'Positions people have in their department, such as team lead.', 'intrapress' ),
				'public'                => false,
				'show_ui'               => true,
				'show_tagcloud'         => false,
				'show_in_rest'          => true,
				'rest_namespace'        => 'intrapress/v1',
				'rest_base'             => 'positions',
				'rest_controller_class' => Positions_Controller::class,
				'hierarchical'          => false,
				'rewrite'               => false,
				'query_var'             => false,
				'capabilities'          => array(
					'manage_terms' => Capabilities::MANAGE_POSITIONS,
					'edit_terms'   => Capabilities::MANAGE_POSITIONS,
					'delete_terms' => Capabilities::MANAGE_POSITIONS,
					// The REST API of WordPress asks for this one to add a term without a hierarchy.
					'assign_terms' => Capabilities::MANAGE_POSITIONS,
				),
			)
		);
		Archive::register( self::NAME );
		Position_Role::register();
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
			'name'                   => _x( 'Positions', 'taxonomy general name', 'intrapress' ),
			'singular_name'          => _x( 'Position', 'taxonomy singular name', 'intrapress' ),
			'search_items'           => __( 'Search Positions', 'intrapress' ),
			'all_items'              => __( 'All Positions', 'intrapress' ),
			'name_field_description' => __( 'For example Team Lead. Leave out department and location: you choose them when you assign people.', 'intrapress' ),
			'slug_field_description' => __( 'Leave it empty. WordPress fills it in, and it is shown nowhere.', 'intrapress' ),
			'desc_field_description' => __( 'A note for those who manage positions.', 'intrapress' ),
			'edit_item'              => __( 'Edit Position', 'intrapress' ),
			'view_item'              => __( 'View Position', 'intrapress' ),
			'update_item'            => __( 'Update Position', 'intrapress' ),
			'add_new_item'           => __( 'Add Position', 'intrapress' ),
			'new_item_name'          => __( 'New Position Name', 'intrapress' ),
			'not_found'              => __( 'No positions found.', 'intrapress' ),
			'no_terms'               => __( 'No positions', 'intrapress' ),
			'items_list_navigation'  => __( 'Positions list navigation', 'intrapress' ),
			'items_list'             => __( 'Positions list', 'intrapress' ),
			'back_to_items'          => __( '&larr; Go to Positions', 'intrapress' ),
		);
	}
}
