<?php
/**
 * References to contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use stdClass;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Treats a reference to a content somebody does not see like one to a post that does not exist.
 *
 * Menus and blocks keep the ID of a post and read it without a query. WordPress has an answer for an ID that leads nowhere, and that is the one given here.
 *
 * @since 0.1.0
 */
final class References {

	/**
	 * Blocks that show the post whose ID they have, with the names of the attributes.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, list<string>>
	 */
	private const BLOCKS = array(
		'core/block'      => array( 'ref' ),
		'core/navigation' => array( 'ref', 'navigationMenuId' ),
	);

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'wp_setup_nav_menu_item', array( self::class, 'limit_menu_item' ), PHP_INT_MAX );
		add_filter( 'wp_insert_post_data', array( self::class, 'forget_placeholder' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_post_parent', array( self::class, 'limit_parent' ), PHP_INT_MAX, 2 );
		add_filter( 'render_block_data', array( self::class, 'limit_block' ), PHP_INT_MAX );
		add_filter( 'render_block_core/navigation-link', array( self::class, 'limit_link' ), PHP_INT_MAX, 2 );
		add_filter( 'render_block_core/navigation-submenu', array( self::class, 'limit_link' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Tells whether something of the organization has no place in a menu: it has no page. WordPress would look for it there all the same and say its name to everybody who may edit menus.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $name Name of a post type or taxonomy.
	 * @return bool
	 */
	public static function is_never_in_menus( mixed $name ): bool {
		return in_array( $name, array( Post_Type::NAME, Post_Type::REGION, Departments::NAME, Positions::NAME, Audiences::TAXONOMY ), true );
	}

	/**
	 * Makes a menu item invalid whose content is hidden. WordPress leaves such items out of the menu and marks them on the screen.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $item Menu item, or a post or term that could become one.
	 * @return mixed
	 */
	public static function limit_menu_item( mixed $item ): mixed {
		// Another post or term that could become an item is an object of the same kind.
		if ( ( ! $item instanceof WP_Post && ! $item instanceof WP_Term && ! $item instanceof stdClass ) || ! isset( $item->type, $item->object ) || ! is_string( $item->object ) || ! in_array( $item->type, array( 'post_type', 'taxonomy' ), true ) ) {
			return $item;
		}
		$id = is_numeric( $item->object_id ?? null ) ? (int) $item->object_id : 0;
		if ( ! self::is_never_in_menus( $item->object ) && ( 'post_type' !== $item->type || ! Single::is_hidden( $id ) ) ) {
			return $item;
		}
		$own    = $item instanceof WP_Post && 'nav_menu_item' === $item->post_type ? $item->post_title : '';
		$object = 'taxonomy' === $item->type ? get_taxonomy( $item->object ) : get_post_type_object( $item->object );
		// The label could say something about the page, such as "Draft".
		$values = array(
			'type_label' => is_object( $object ) && isset( $object->labels->singular_name ) ? $object->labels->singular_name : $item->object,
			'title'      => '' === $own ? self::placeholder( $id ) : $own,
			'url'        => '',
			'_invalid'   => true,
		);
		// A copy, since the post itself could be in the cache.
		$new = (object) array_merge( get_object_vars( $item ), $values );

		return match ( true ) {
			$item instanceof WP_Post => new WP_Post( $new ),
			$item instanceof WP_Term => new WP_Term( $new ),
			default                  => $new,
		};
	}

	/**
	 * Returns what WordPress calls a post without a title.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID.
	 * @return string
	 */
	private static function placeholder( int $id ): string {
		/* translators: %d: ID of a post. */
		return sprintf( __( '#%d (no title)', 'default' ), $id ); // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- The words of WordPress, so that both say the same.
	}

	/**
	 * Keeps a menu item without a label of its own when somebody saves the menu who does not see the content. The form sends back what it showed them.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data Values for the database, with slashes.
	 * @param mixed $post Values that were given, with the ID.
	 * @return mixed
	 */
	public static function forget_placeholder( mixed $data, mixed $post = array() ): mixed {
		if ( ! is_array( $data ) || 'nav_menu_item' !== ( $data['post_type'] ?? '' ) || ! is_array( $post ) || ! is_numeric( $post['ID'] ?? null ) || (int) $post['ID'] < 1 ) {
			return $data;
		}
		$id = get_post_meta( (int) $post['ID'], '_menu_item_object_id', true );
		if ( is_numeric( $id ) && 'post_type' === get_post_meta( (int) $post['ID'], '_menu_item_type', true ) && Single::is_hidden( (int) $id ) && self::placeholder( (int) $id ) === wp_unslash( $data['post_title'] ?? '' ) ) {
			$data['post_title'] = '';
		}

		return $data;
	}

	/**
	 * Lets nobody put a post below a content they do not see. The address of a page has that of its parent in it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $parent_id ID of the parent.
	 * @param mixed $post_id   ID of the post, 0 for a new one.
	 * @return mixed
	 */
	public static function limit_parent( mixed $parent_id, mixed $post_id = 0 ): mixed {
		$given = is_numeric( $parent_id ) ? (int) $parent_id : 0;
		$post  = is_numeric( $post_id ) && (int) $post_id > 0 ? get_post( (int) $post_id ) : null;
		$known = $post instanceof WP_Post ? $post->post_parent : 0;

		return $given > 0 && $given !== $known && is_user_logged_in() && Known_Ids::NONE === Known_Ids::post( $given ) ? $known : $parent_id;
	}

	/**
	 * Replaces the ID in a block that shows a post.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $block Block.
	 * @return mixed
	 */
	public static function limit_block( mixed $block ): mixed {
		if ( ! is_array( $block ) || ! is_string( $block['blockName'] ?? null ) || ! is_array( $block['attrs'] ?? null ) ) {
			return $block;
		}
		foreach ( self::BLOCKS[ $block['blockName'] ] ?? array() as $name ) {
			if ( isset( $block['attrs'][ $name ] ) ) {
				$block['attrs'][ $name ] = Known_Ids::in( $block['attrs'][ $name ], Id_Kind::Post );
			}
		}

		return $block;
	}

	/**
	 * Leaves out a link in the navigation whose content is hidden. The label and the address stand in the block itself.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html  HTML of the block.
	 * @param mixed $block Block.
	 * @return mixed
	 */
	public static function limit_link( mixed $html, mixed $block = array() ): mixed {
		$attributes = is_array( $block ) && is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$is_post    = 'taxonomy' !== ( $attributes['kind'] ?? '' ) && is_numeric( $attributes['id'] ?? null );

		return $is_post && Single::is_hidden( (int) $attributes['id'] ) ? '' : $html;
	}
}
