<?php
/**
 * Info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Audience\Numbered_Addresses;
use IntraPress\Audience\Publication;
use IntraPress\Audience\Term_Store;
use IntraPress\Capabilities;
use IntraPress\Permissions\Module;
use IntraPress\REST\Autosaves_Controller;
use IntraPress\REST\Info_Pages_Controller;
use IntraPress\REST\Revisions_Controller;
use IntraPress\Visibility\Tree_Changes;

defined( 'ABSPATH' ) || exit;

/**
 * Registers info pages as a post type, after the model of `page`.
 *
 * A page belongs to the area in whose name it is written, as a news item does, and one page can stand below another one. Who sees it is decided by `Visibility\Reader`, which page above it somebody sees by `Visibility\Tree`,
 * who may change it by `Audience\Content_Rights`, when it goes live by `Audience\Publication`, and what its address looks like by `Audience\Numbered_Addresses`. Nothing of that stands here.
 *
 * What differs from `page`: there is neither a page above nor an order in the form (`page-attributes`), since the choice of WordPress names pages of every area. There are no authors, and a page stays when the account of whoever wrote it is deleted.
 *
 * @since 0.1.0
 */
final class Post_Type {

	/**
	 * Name of the post type.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NAME = 'intrapress_page';

	/**
	 * First part of the addresses, and address of the archive.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SLUG = 'info';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_type' ) );
		add_filter( 'wp_insert_post_data', array( self::class, 'close_comments' ) );
	}

	/**
	 * Registers the post type. The uninstall needs it as well.
	 *
	 * While the module is off it stays registered, or WordPress would take a file or comment of a page for one that belongs to nothing. Only what leads to it is gone.
	 *
	 * @since 0.1.0
	 */
	public static function register_type(): void {
		$is_on = Module::Info_Pages->is_on();
		register_post_type(
			self::NAME,
			array(
				'labels'                          => self::labels(),
				'description'                     => __( 'Lasting information from the organization, its locations and departments, and human resources. Everybody sees what is meant for them.', 'intrapress' ),
				'public'                          => $is_on,
				'hierarchical'                    => true,
				'has_archive'                     => $is_on,
				'menu_position'                   => 20,
				'menu_icon'                       => 'dashicons-info-outline',
				'show_in_rest'                    => $is_on,
				'rest_namespace'                  => 'intrapress/v1',
				'rest_base'                       => 'info-pages',
				'rest_controller_class'           => Info_Pages_Controller::class,
				'revisions_rest_controller_class' => Revisions_Controller::class,
				'autosave_rest_controller_class'  => Autosaves_Controller::class,
				'capability_type'                 => array( 'intrapress_info_page', 'intrapress_info_pages' ),
				'map_meta_cap'                    => true,
				'capabilities'                    => Capabilities::of_contents( Module::Info_Pages ),
				// The block editor has footnotes only for a type with custom fields.
				'supports'                        => array( 'title', 'editor', 'excerpt', 'thumbnail', 'revisions', 'custom-fields' ),
				'taxonomies'                      => Term_Store::names(),
				'rewrite'                         => $is_on ? array(
					'slug'       => self::SLUG,
					'with_front' => false,
					// A feed has no login, so there is nothing in it.
					'feeds'      => false,
				) : false,
				'query_var'                       => $is_on,
				// It belongs to its area, not to whoever wrote it.
				'delete_with_user'                => false,
				'intrapress_module'               => Module::Info_Pages->value,
				Publication::ARGUMENT             => array( Details::class, 'check' ),
				Numbered_Addresses::ARGUMENT      => true,
				Tree_Changes::ARGUMENT            => array( Place::class, 'check' ),
			)
		);
		Field::register_all();
		Suggestions::register_mark();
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
			'name'                     => _x( 'Info Pages', 'post type general name', 'intrapress' ),
			'singular_name'            => _x( 'Info Page', 'post type singular name', 'intrapress' ),
			'menu_name'                => _x( 'Info Pages', 'admin menu', 'intrapress' ),
			'name_admin_bar'           => _x( 'Info Page', 'add new from admin bar', 'intrapress' ),
			'add_new'                  => __( 'Add Info Page', 'intrapress' ),
			'add_new_item'             => __( 'Add Info Page', 'intrapress' ),
			'edit_item'                => __( 'Edit Info Page', 'intrapress' ),
			'new_item'                 => __( 'New Info Page', 'intrapress' ),
			'view_item'                => __( 'View Info Page', 'intrapress' ),
			'view_items'               => __( 'View Info Pages', 'intrapress' ),
			'search_items'             => __( 'Search Info Pages', 'intrapress' ),
			'not_found'                => __( 'No info pages found.', 'intrapress' ),
			'not_found_in_trash'       => __( 'No info pages found in Trash.', 'intrapress' ),
			'parent_item_colon'        => __( 'Parent Info Page:', 'intrapress' ),
			'all_items'                => __( 'All Info Pages', 'intrapress' ),
			'archives'                 => __( 'Info Pages', 'intrapress' ),
			'attributes'               => __( 'Info Page Attributes', 'intrapress' ),
			'insert_into_item'         => __( 'Insert into info page', 'intrapress' ),
			'uploaded_to_this_item'    => __( 'Uploaded to this info page', 'intrapress' ),
			'filter_items_list'        => __( 'Filter info pages list', 'intrapress' ),
			'items_list_navigation'    => __( 'Info pages list navigation', 'intrapress' ),
			'items_list'               => __( 'Info pages list', 'intrapress' ),
			'item_published'           => __( 'Info page published.', 'intrapress' ),
			'item_published_privately' => __( 'Info page published privately.', 'intrapress' ),
			'item_reverted_to_draft'   => __( 'Info page reverted to draft.', 'intrapress' ),
			'item_trashed'             => __( 'Info page moved to the Trash.', 'intrapress' ),
			'item_scheduled'           => __( 'Info page scheduled.', 'intrapress' ),
			'item_updated'             => __( 'Info page updated.', 'intrapress' ),
			'item_link'                => _x( 'Info Page Link', 'navigation link block title', 'intrapress' ),
			'item_link_description'    => _x( 'A link to an info page.', 'navigation link block description', 'intrapress' ),
		) + self::area_labels();
	}

	/**
	 * Returns the texts for the sender, see `Senders::label()`. It is the same for a page, but there people look for a place and not for a name.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	private static function area_labels(): array {
		return array(
			'intrapress_sender'              => __( 'Area', 'intrapress' ),
			'intrapress_sender_and_audience' => __( 'Area and audience', 'intrapress' ),
			'intrapress_sender_field'        => __( 'Area', 'intrapress' ),
			/* translators: %s: name of the area a page belongs to. */
			'intrapress_sender_is'           => __( 'Area: %s', 'intrapress' ),
			'intrapress_sender_help'         => __( 'The page stands among those of this area. Everybody who sees it reads the name.', 'intrapress' ),
			'intrapress_sender_missing'      => __( 'Choose the area of the page before you publish.', 'intrapress' ),
			/* translators: %s: reason, a whole sentence. */
			'intrapress_sender_kept'         => __( 'Area and audience were not changed. %s', 'intrapress' ),
		);
	}

	/**
	 * Keeps comments closed. WordPress opens them for any type if somebody asks for it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data Slashed data of the post; another plugin may have made something else of it.
	 * @return mixed
	 */
	public static function close_comments( mixed $data ): mixed {
		if ( is_array( $data ) && self::NAME === ( $data['post_type'] ?? '' ) ) {
			$data['comment_status'] = 'closed';
			$data['ping_status']    = 'closed';
		}

		return $data;
	}
}
