<?php
/**
 * Channels of the news.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\News;

use IntraPress\Admin\Channels_Screen;
use IntraPress\Capabilities;
use IntraPress\Options;
use IntraPress\Permissions\Module;
use IntraPress\REST\Channels_Controller;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Registers channels as a taxonomy of the news, as posts have categories.
 *
 * A channel only sorts. Who sees an item is decided by its audience alone, and nothing here says how many items a channel has: that would tell of items somebody does not see.
 *
 * Its name is read by everybody who may use the intranet, so only whoever may manage news for the whole organization adds one. Visitors do not get the names, and so the taxonomy is not public: it has no page, and no block and no
 * menu of WordPress shows it.
 *
 * Channels are a choice of the site and off at first. While they are off, the taxonomy stays registered and the items keep their channels, but nothing of them is shown.
 *
 * @since 0.1.0
 */
final class Channels {

	/**
	 * Name of the taxonomy.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NAME = 'intrapress_channel';

	/**
	 * Tells whether the site sorts its news into channels.
	 *
	 * @since 0.1.0
	 *
	 * @return bool False as well while the module is off.
	 */
	public static function is_on(): bool {
		return Module::News->is_on() && Options::is_chosen( get_option( Options::NEWS_CHANNELS ) );
	}

	/**
	 * Registers the taxonomy. The uninstall needs it as well.
	 *
	 * @since 0.1.0
	 */
	public static function register_type(): void {
		$is_on = self::is_on();
		register_taxonomy(
			self::NAME,
			Post_Type::NAME,
			array(
				'labels'                => self::labels(),
				'description'           => __( 'Channels for news, such as the staff magazine or notices of the IT.', 'intrapress' ),
				'public'                => false,
				'show_ui'               => $is_on,
				'show_admin_column'     => $is_on,
				'show_tagcloud'         => false,
				'show_in_rest'          => $is_on,
				'rest_namespace'        => 'intrapress/v1',
				'rest_base'             => 'channels',
				'rest_controller_class' => Channels_Controller::class,
				// Chosen from a list. WordPress adds what is typed into the field of any other taxonomy.
				'hierarchical'          => true,
				'meta_box_cb'           => array( Channels_Screen::class, 'show_box' ),
				'meta_box_sanitize_cb'  => 'taxonomy_meta_box_sanitize_cb_checkboxes',
				'rewrite'               => false,
				'query_var'             => false,
				'capabilities'          => array(
					'manage_terms' => Capabilities::MANAGE_CHANNELS,
					'edit_terms'   => Capabilities::MANAGE_CHANNELS,
					'delete_terms' => Capabilities::MANAGE_CHANNELS,
					'assign_terms' => Capabilities::EDIT_SOME_NEWS,
				),
			)
		);
	}

	/**
	 * Returns the channels of an item for its readers.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the item.
	 * @return list<string> Names. None while channels are off.
	 */
	public static function names_of( int $post_id ): array {
		$terms = self::is_on() ? get_the_terms( $post_id, self::NAME ) : false;

		return is_array( $terms ) ? array_values( array_map( static fn ( WP_Term $term ): string => $term->name, $terms ) ) : array();
	}

	/**
	 * Returns the name of a channel for the reader.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID.
	 * @return string|null Null for a visitor and for an account that has no role on this site, while channels are off and if there is no such channel.
	 */
	public static function name( int $id ): ?string {
		$term = current_user_can( 'read' ) && self::is_on() && $id > 0 ? get_term( $id, self::NAME ) : null;

		return $term instanceof WP_Term ? $term->name : null;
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
			'name'                     => _x( 'Channels', 'taxonomy general name', 'intrapress' ),
			'singular_name'            => _x( 'Channel', 'taxonomy singular name', 'intrapress' ),
			'search_items'             => __( 'Search Channels', 'intrapress' ),
			'all_items'                => __( 'All Channels', 'intrapress' ),
			'parent_item'              => __( 'Parent Channel', 'intrapress' ),
			'parent_item_colon'        => __( 'Parent Channel:', 'intrapress' ),
			'name_field_description'   => __( 'For example Staff Magazine or IT Notices. Everybody in the intranet can read the name, also if no item of the channel is meant for them.', 'intrapress' ),
			'slug_field_description'   => __( 'Leave it empty. WordPress fills it in, and readers do not see it.', 'intrapress' ),
			'parent_field_description' => __( 'A list of the parent channel shows the news of this one as well.', 'intrapress' ),
			'desc_field_description'   => __( 'A note, for example on what belongs into the channel. Everybody in the intranet can read it as well.', 'intrapress' ),
			'edit_item'                => __( 'Edit Channel', 'intrapress' ),
			'view_item'                => __( 'View Channel', 'intrapress' ),
			'update_item'              => __( 'Update Channel', 'intrapress' ),
			'add_new_item'             => __( 'Add Channel', 'intrapress' ),
			'new_item_name'            => __( 'New Channel Name', 'intrapress' ),
			'not_found'                => __( 'No channels found.', 'intrapress' ),
			'no_terms'                 => __( 'No channels', 'intrapress' ),
			'filter_by_item'           => __( 'Filter by channel', 'intrapress' ),
			'items_list_navigation'    => __( 'Channels list navigation', 'intrapress' ),
			'items_list'               => __( 'Channels list', 'intrapress' ),
			'back_to_items'            => __( '&larr; Go to Channels', 'intrapress' ),
		);
	}
}
