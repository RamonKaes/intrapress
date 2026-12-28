<?php
/**
 * News.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\News;

use IntraPress\Audience\Publication;
use IntraPress\Audience\Term_Store;
use IntraPress\Capabilities;
use IntraPress\Permissions\Module;
use IntraPress\REST\Autosaves_Controller;
use IntraPress\REST\News_Controller;
use IntraPress\REST\Revisions_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * Registers news as a post type and keeps titles out of its addresses.
 *
 * An item belongs to the area in whose name it is written. Who sees it is decided by `Visibility\Reader`, who may change it by `Audience\Content_Rights`, and when it goes live by
 * `Audience\Publication`. Nothing of that stands here.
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
	public const NAME = 'intrapress_news';

	/**
	 * First part of the addresses, and address of the archive.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SLUG = 'news';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'register_type' ) );
		add_filter( 'pre_wp_unique_post_slug', array( self::class, 'slug' ), 10, 5 );
		add_filter( 'wp_insert_post_data', array( self::class, 'normalize' ), 10, 2 );
		add_filter( 'get_sample_permalink', array( self::class, 'sample_address' ), 10, 5 );
	}

	/**
	 * Registers the post type. The uninstall needs it as well.
	 *
	 * While the module is off it stays registered, or WordPress would take a file or comment of an item for one that belongs to nothing. Only what leads to it is gone.
	 *
	 * @since 0.1.0
	 */
	public static function register_type(): void {
		$is_on = Module::News->is_on();
		register_post_type(
			self::NAME,
			array(
				'labels'                          => self::labels(),
				'description'                     => __( 'News from the organization, its locations and departments, and human resources. Everybody sees what is meant for them.', 'intrapress' ),
				'public'                          => $is_on,
				'has_archive'                     => $is_on,
				'menu_position'                   => 5,
				'menu_icon'                       => 'dashicons-megaphone',
				'show_in_rest'                    => $is_on,
				'rest_namespace'                  => 'intrapress/v1',
				'rest_base'                       => 'news',
				'rest_controller_class'           => News_Controller::class,
				'revisions_rest_controller_class' => Revisions_Controller::class,
				'autosave_rest_controller_class'  => Autosaves_Controller::class,
				'capability_type'                 => array( 'intrapress_news_item', 'intrapress_news_items' ),
				'map_meta_cap'                    => true,
				// Without an item each asks whether somebody has the right anywhere. For an item `Capabilities` asks for the areas it names.
				'capabilities'                    => array(
					'create_posts'           => Capabilities::CREATE_SOME_NEWS,
					'edit_posts'             => Capabilities::EDIT_SOME_NEWS,
					'edit_others_posts'      => Capabilities::EDIT_SOME_NEWS,
					'edit_private_posts'     => Capabilities::EDIT_SOME_NEWS,
					'edit_published_posts'   => Capabilities::EDIT_SOME_NEWS,
					'read_private_posts'     => Capabilities::EDIT_SOME_NEWS,
					'publish_posts'          => Capabilities::PUBLISH_SOME_NEWS,
					'delete_posts'           => Capabilities::DELETE_SOME_NEWS,
					'delete_others_posts'    => Capabilities::DELETE_SOME_NEWS,
					'delete_private_posts'   => Capabilities::DELETE_SOME_NEWS,
					'delete_published_posts' => Capabilities::DELETE_SOME_NEWS,
				),
				// The block editor has footnotes only for a type with custom fields.
				// Nobody chooses an author: WordPress offers only accounts that may write posts, and an item is written in the name of its sender.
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
				'intrapress_module'               => Module::News->value,
				Publication::ARGUMENT             => array( Details::class, 'check' ),
			)
		);
		Field::register_all();
		Channels::register_type();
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
			'name'                     => _x( 'News', 'post type general name', 'intrapress' ),
			'singular_name'            => _x( 'News Item', 'post type singular name', 'intrapress' ),
			'menu_name'                => _x( 'News', 'admin menu', 'intrapress' ),
			'name_admin_bar'           => _x( 'News Item', 'add new from admin bar', 'intrapress' ),
			'add_new'                  => __( 'Add News Item', 'intrapress' ),
			'add_new_item'             => __( 'Add News Item', 'intrapress' ),
			'edit_item'                => __( 'Edit News Item', 'intrapress' ),
			'new_item'                 => __( 'New News Item', 'intrapress' ),
			'view_item'                => __( 'View News Item', 'intrapress' ),
			'view_items'               => __( 'View News', 'intrapress' ),
			'search_items'             => __( 'Search News', 'intrapress' ),
			'not_found'                => __( 'No news found.', 'intrapress' ),
			'not_found_in_trash'       => __( 'No news found in Trash.', 'intrapress' ),
			'all_items'                => __( 'All News', 'intrapress' ),
			'archives'                 => __( 'News', 'intrapress' ),
			'attributes'               => __( 'News Item Attributes', 'intrapress' ),
			'insert_into_item'         => __( 'Insert into news item', 'intrapress' ),
			'uploaded_to_this_item'    => __( 'Uploaded to this news item', 'intrapress' ),
			'filter_items_list'        => __( 'Filter news list', 'intrapress' ),
			'items_list_navigation'    => __( 'News list navigation', 'intrapress' ),
			'items_list'               => __( 'News list', 'intrapress' ),
			'item_published'           => __( 'News item published.', 'intrapress' ),
			'item_published_privately' => __( 'News item published privately.', 'intrapress' ),
			'item_reverted_to_draft'   => __( 'News item reverted to draft.', 'intrapress' ),
			'item_trashed'             => __( 'News item moved to the Trash.', 'intrapress' ),
			'item_scheduled'           => __( 'News item scheduled.', 'intrapress' ),
			'item_updated'             => __( 'News item updated.', 'intrapress' ),
			'item_link'                => _x( 'News Item Link', 'navigation link block title', 'intrapress' ),
			'item_link_description'    => _x( 'A link to a news item.', 'navigation link block description', 'intrapress' ),
		);
	}

	/**
	 * Gives an item its ID as slug. With a title in the address, a `-2` at the end would tell that somebody else has written something with the same title.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed    $slug    Slug of somebody else, or null.
	 * @param string   $wanted  Slug WordPress has made from the title.
	 * @param int|null $post_id ID of the post, 0 or null if it is not stored yet. WordPress asks again then.
	 * @param string   $status  Not used.
	 * @param string   $type    Post type.
	 * @return mixed
	 */
	public static function slug( mixed $slug, string $wanted, ?int $post_id, string $status, string $type ): mixed {
		if ( self::NAME !== $type ) {
			return $slug;
		}

		return $post_id > 0 ? (string) $post_id : '';
	}

	/**
	 * Stores the ID as slug also where WordPress does not ask for one, as for a draft and in the Trash, whatever was sent. Comments stay closed: WordPress opens them for any type if somebody asks for it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data    Slashed data of the post; another plugin may have made something else of it.
	 * @param mixed $postarr Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public static function normalize( mixed $data, mixed $postarr ): mixed {
		if ( is_array( $data ) && self::NAME === ( $data['post_type'] ?? '' ) ) {
			$id                     = is_array( $postarr ) ? $postarr['ID'] ?? 0 : 0;
			$data['post_name']      = is_numeric( $id ) && (int) $id > 0 ? (string) (int) $id : '';
			$data['comment_status'] = 'closed';
			$data['ping_status']    = 'closed';
		}

		return $data;
	}

	/**
	 * Shows the address as it will be, without a part to type. Both editors offer a field for the slug only if there is a place for it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed    $address Address with a place for the slug, and the slug.
	 * @param int      $post_id ID of the post.
	 * @param mixed    $title   Not used.
	 * @param mixed    $name    Not used.
	 * @param \WP_Post $post    Post.
	 * @return mixed
	 */
	public static function sample_address( mixed $address, int $post_id, mixed $title, mixed $name, \WP_Post $post ): mixed {
		if ( self::NAME !== $post->post_type || ! is_array( $address ) || ! is_string( $address[0] ?? null ) ) {
			return $address;
		}

		return array( str_replace( array( '%pagename%', '%postname%' ), (string) $post_id, $address[0] ), (string) $post_id );
	}
}
