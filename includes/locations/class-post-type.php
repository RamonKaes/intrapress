<?php
/**
 * Locations and regions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Locations;

use IntraPress\Capabilities;
use IntraPress\REST\Locations_Controller;
use IntraPress\REST\Revisions_Controller;
use IntraPress\REST\Terms_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Registers locations as a post type and regions as a taxonomy.
 *
 * Neither is public, in the way of `wp_block` or `wp_navigation` in WordPress: they have no page, and
 * search, feeds, sitemaps and oEmbed do not know them. If the plugin is not active, WordPress does not
 * know the types at all.
 *
 * A published location is an active one. Everything else is not in use yet, or no longer. Whatever refers to
 * a location does so by its ID, so a new name changes nothing.
 *
 * @since 0.1.0
 */
final class Post_Type {

	/**
	 * Name of the post type. WordPress allows 20 characters.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NAME = 'intrapress_location';

	/**
	 * Name of the taxonomy of the regions.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const REGION = 'intrapress_region';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_types' ) );
		add_filter( 'wp_insert_post_data', array( self::class, 'keep_status' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( self::class, 'require_name' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( self::class, 'remove_author' ) );
		foreach ( array( 'add', 'update', 'delete' ) as $change ) {
			add_filter( "{$change}_post_metadata", array( self::class, 'keep_time_zone' ), 10, 3 );
		}
		add_filter( 'wp_untrash_post_status', array( self::class, 'restore_status' ), 10, 3 );
	}

	/**
	 * Registers the post type, its fields and the taxonomy. The uninstall needs them as well.
	 *
	 * @since 0.1.0
	 */
	public static function register_types(): void {
		register_taxonomy(
			self::REGION,
			self::NAME,
			array(
				'labels'                => self::region_labels(),
				'description'           => __( 'Groups of locations, such as countries or sales areas.', 'intrapress' ),
				'public'                => false,
				'show_ui'               => true,
				'show_admin_column'     => true,
				'show_tagcloud'         => false,
				'show_in_rest'          => true,
				'rest_namespace'        => 'intrapress/v1',
				'rest_base'             => 'regions',
				'rest_controller_class' => Terms_Controller::class,
				'hierarchical'          => true,
				'rewrite'               => false,
				'query_var'             => false,
				'capabilities'          => array(
					'manage_terms' => Capabilities::MANAGE_REGIONS,
					'edit_terms'   => Capabilities::MANAGE_REGIONS,
					'delete_terms' => Capabilities::MANAGE_REGIONS,
					'assign_terms' => Capabilities::EDIT_LOCATIONS,
				),
			)
		);
		register_post_type(
			self::NAME,
			array(
				'labels'                          => self::labels(),
				'description'                     => __( 'Places at which people of the organization work.', 'intrapress' ),
				'public'                          => false,
				'show_ui'                         => true,
				'show_in_menu'                    => true,
				'menu_position'                   => 26,
				'menu_icon'                       => 'dashicons-building',
				'show_in_rest'                    => true,
				'rest_namespace'                  => 'intrapress/v1',
				'rest_base'                       => 'locations',
				'rest_controller_class'           => Locations_Controller::class,
				'revisions_rest_controller_class' => Revisions_Controller::class,
				// The names of `edit_post`, `read_post` and `delete_post` for a location.
				'capability_type'                 => array( 'intrapress_location', 'intrapress_locations' ),
				'map_meta_cap'                    => true,
				'capabilities'                    => array(
					// WordPress asks for `read` to show a published post.
					'read'                   => Capabilities::READ_LOCATIONS,
					'read_private_posts'     => Capabilities::READ_LOCATIONS,
					'create_posts'           => Capabilities::CREATE_LOCATIONS,
					'edit_posts'             => Capabilities::EDIT_LOCATIONS,
					'edit_others_posts'      => Capabilities::EDIT_LOCATIONS,
					'edit_private_posts'     => Capabilities::EDIT_LOCATIONS,
					'edit_published_posts'   => Capabilities::EDIT_LOCATIONS,
					// Also asked for with every change of the status, see `keep_status()`.
					'publish_posts'          => Capabilities::CREATE_LOCATIONS,
					'delete_posts'           => Capabilities::DELETE_LOCATIONS,
					'delete_others_posts'    => Capabilities::DELETE_LOCATIONS,
					'delete_private_posts'   => Capabilities::DELETE_LOCATIONS,
					'delete_published_posts' => Capabilities::DELETE_LOCATIONS,
				),
				// Without `editor` WordPress shows the form with meta boxes: a location is a set of fields
				// without a text. `custom-fields` is what the REST API needs to show the fields.
				'supports'                        => array( 'title', 'revisions', 'custom-fields' ),
				'taxonomies'                      => array( self::REGION ),
				'rewrite'                         => false,
				'query_var'                       => false,
				// See `remove_author()`.
				'delete_with_user'                => false,
			)
		);
		foreach ( Field::cases() as $field ) {
			$field->register();
		}
	}

	/**
	 * Returns the texts for locations. The menu holds the other parts of the organization as well.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return array(
			'name'                   => _x( 'Locations', 'post type general name', 'intrapress' ),
			'singular_name'          => _x( 'Location', 'post type singular name', 'intrapress' ),
			'menu_name'              => _x( 'Organization', 'admin menu', 'intrapress' ),
			'name_admin_bar'         => _x( 'Location', 'add new from admin bar', 'intrapress' ),
			'add_new'                => __( 'Add Location', 'intrapress' ),
			'add_new_item'           => __( 'Add Location', 'intrapress' ),
			'edit_item'              => __( 'Edit Location', 'intrapress' ),
			'new_item'               => __( 'New Location', 'intrapress' ),
			'view_item'              => __( 'View Location', 'intrapress' ),
			'view_items'             => __( 'View Locations', 'intrapress' ),
			'search_items'           => __( 'Search Locations', 'intrapress' ),
			'not_found'              => __( 'No locations found.', 'intrapress' ),
			'not_found_in_trash'     => __( 'No locations found in Trash.', 'intrapress' ),
			'all_items'              => __( 'Locations', 'intrapress' ),
			'filter_items_list'      => __( 'Filter locations list', 'intrapress' ),
			'items_list_navigation'  => __( 'Locations list navigation', 'intrapress' ),
			'items_list'             => __( 'Locations list', 'intrapress' ),
			'item_published'         => __( 'Location added.', 'intrapress' ),
			'item_reverted_to_draft' => __( 'Location reverted to draft.', 'intrapress' ),
			'item_trashed'           => __( 'Location moved to the Trash.', 'intrapress' ),
			'item_updated'           => __( 'Location updated.', 'intrapress' ),
		);
	}

	/**
	 * Returns the texts for regions.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	private static function region_labels(): array {
		return array(
			'name'                     => _x( 'Regions', 'taxonomy general name', 'intrapress' ),
			'singular_name'            => _x( 'Region', 'taxonomy singular name', 'intrapress' ),
			'search_items'             => __( 'Search Regions', 'intrapress' ),
			'popular_items'            => __( 'Popular Regions', 'intrapress' ),
			'all_items'                => __( 'All Regions', 'intrapress' ),
			'parent_item'              => __( 'Parent Region', 'intrapress' ),
			'parent_item_colon'        => __( 'Parent Region:', 'intrapress' ),
			'name_field_description'   => __( 'The name is how it appears in the intranet.', 'intrapress' ),
			'parent_field_description' => __( 'Assign a parent region to create a hierarchy. Europe, for example, could be the parent of Northern Europe and Southern Europe.', 'intrapress' ),
			'desc_field_description'   => __( 'A note for those who manage regions.', 'intrapress' ),
			'edit_item'                => __( 'Edit Region', 'intrapress' ),
			'view_item'                => __( 'View Region', 'intrapress' ),
			'update_item'              => __( 'Update Region', 'intrapress' ),
			'add_new_item'             => __( 'Add Region', 'intrapress' ),
			'new_item_name'            => __( 'New Region Name', 'intrapress' ),
			'not_found'                => __( 'No regions found.', 'intrapress' ),
			'no_terms'                 => __( 'No regions', 'intrapress' ),
			'filter_by_item'           => __( 'Filter by region', 'intrapress' ),
			'items_list_navigation'    => __( 'Regions list navigation', 'intrapress' ),
			'items_list'               => __( 'Regions list', 'intrapress' ),
			'most_used'                => _x( 'Most Used', 'regions', 'intrapress' ),
			'back_to_items'            => __( '&larr; Go to Regions', 'intrapress' ),
		);
	}

	/**
	 * Tells whether a text is a name: something is left without tags and spaces.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Text.
	 * @return bool
	 */
	public static function is_name( string $name ): bool {
		return '' !== trim( wp_strip_all_tags( $name ) );
	}

	/**
	 * Holds that an active location has a name, whatever way it is saved. Without a name the old one
	 * stays; a location that never had one is a draft.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data    Slashed data of the post; another plugin may have made something else of it.
	 * @param mixed $postarr Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public static function require_name( mixed $data, mixed $postarr ): mixed {
		if ( ! is_array( $data ) || self::NAME !== ( $data['post_type'] ?? '' ) || in_array( $data['post_status'] ?? '', array( 'auto-draft', 'trash' ), true ) ) {
			return $data;
		}
		$title = $data['post_title'] ?? '';
		if ( is_string( $title ) && self::is_name( wp_unslash( $title ) ) ) {
			return $data;
		}

		$id  = is_array( $postarr ) ? $postarr['ID'] ?? 0 : 0;
		$old = is_numeric( $id ) && (int) $id > 0 ? get_post( (int) $id ) : null;
		if ( null !== $old && 'auto-draft' !== $old->post_status && self::is_name( $old->post_title ) ) {
			$data['post_title'] = wp_slash( $old->post_title );
		} else {
			$data['post_status'] = 'draft';
		}

		return $data;
	}

	/**
	 * Keeps the time zone of a location if somebody may edit it, but not change that field, see `Field::is_open_to()`.
	 *
	 * The forms of WordPress and XML-RPC ask for the right to a post meta. Whoever restores an earlier revision is not asked, and gets its
	 * time zone back along with the rest.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $check     Null to go on, anything else to stop.
	 * @param mixed $object_id ID of the post.
	 * @param mixed $key       Key of the post meta.
	 * @return mixed
	 */
	public static function keep_time_zone( mixed $check, mixed $object_id, mixed $key ): mixed {
		if ( null !== $check || Field::Time_Zone->key() !== $key || ! is_numeric( $object_id ) || ! is_user_logged_in() ) {
			return $check;
		}

		// A revision is the record of what was, and gets the time zone with everything else.
		return self::NAME !== get_post_type( (int) $object_id ) || Field::Time_Zone->is_open_to( get_current_user_id() ) ? $check : false;
	}

	/**
	 * Keeps the status of a location if somebody has the right to edit it, but not the one to add locations. A draft is offered to
	 * nobody, so the status is about the whole organization.
	 *
	 * WordPress asks whether somebody may publish, but not whether they may withdraw what is published. It does not ask either who writes
	 * the Trash into the form as a status, or another status for what lies there. That needs the right to delete.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data    Slashed data of the post; another plugin may have made something else of it.
	 * @param mixed $postarr Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public static function keep_status( mixed $data, mixed $postarr ): mixed {
		if ( ! is_array( $data ) || self::NAME !== ( $data['post_type'] ?? '' ) || ! is_user_logged_in() ) {
			return $data;
		}
		$id  = is_array( $postarr ) ? $postarr['ID'] ?? 0 : 0;
		$old = is_numeric( $id ) && (int) $id > 0 ? get_post_status( (int) $id ) : false;
		$new = $data['post_status'] ?? '';
		if ( false !== $old && $old !== $new && ! current_user_can( in_array( 'trash', array( $old, $new ), true ) ? Capabilities::DELETE_LOCATIONS : Capabilities::CREATE_LOCATIONS ) ) {
			$data['post_status'] = $old;
		}

		return $data;
	}

	/**
	 * Stores a location without an author: it belongs to the organization, not to whoever added it.
	 *
	 * On a network WordPress deletes everything an account is the author of together with the account,
	 * whatever `delete_with_user` says. Who added a location is in the audit log.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data Slashed data of the post; another plugin may have made something else of it.
	 * @return mixed
	 */
	public static function remove_author( mixed $data ): mixed {
		if ( is_array( $data ) && self::NAME === ( $data['post_type'] ?? '' ) ) {
			$data['post_author'] = 0;
		}

		return $data;
	}

	/**
	 * Restores a location from the Trash with the status it had, as WordPress does for attachments.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $status          Status WordPress would give it.
	 * @param int    $post_id         ID of the post.
	 * @param string $previous_status Status before it was moved to the Trash.
	 * @return mixed
	 */
	public static function restore_status( mixed $status, int $post_id, string $previous_status ): mixed {
		return self::NAME === get_post_type( $post_id ) && '' !== $previous_status ? $previous_status : $status;
	}
}
