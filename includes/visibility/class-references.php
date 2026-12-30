<?php
/**
 * References to contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Term_Store;
use IntraPress\Locations\Post_Type;
use IntraPress\News\Channels;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use stdClass;
use WP_Block;
use WP_Customize_Manager;
use WP_Customize_Nav_Menu_Item_Setting;
use WP_HTTP_Response;
use WP_Post;
use WP_REST_Response;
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
	 * Blocks that read the post whose ID they have, with the names of the attributes. A picture and a video say how large the file is.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, list<string>>
	 */
	private const BLOCKS = array(
		'core/navigation' => array( 'ref', 'navigationMenuId' ),
		'core/image'      => array( 'id' ),
		'core/video'      => array( 'id' ),
	);

	/**
	 * Blocks for a link in the navigation.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private const LINKS = array( 'core/navigation-link', 'core/navigation-submenu' );

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'wp_setup_nav_menu_item', array( self::class, 'limit_menu_item' ), PHP_INT_MAX );
		add_filter( 'wp_insert_post_data', array( self::class, 'forget_placeholder' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_insert_post_parent', array( self::class, 'limit_parent' ), PHP_INT_MAX, 3 );
		add_action( 'rest_api_init', array( self::class, 'watch_answers' ) );
		add_filter( 'xmlrpc_prepare_post', array( self::class, 'limit_xmlrpc' ), PHP_INT_MAX );
		add_filter( 'xmlrpc_prepare_page', array( self::class, 'limit_xmlrpc' ), PHP_INT_MAX );
		add_filter( 'wp_ability_execute_result', array( self::class, 'limit_ability' ), PHP_INT_MAX, 2 );
		add_filter( 'post_thumbnail_id', array( self::class, 'limit_picture' ), PHP_INT_MAX );
		add_filter( 'widget_display_callback', array( self::class, 'limit_widget' ), PHP_INT_MAX );
		add_filter( 'render_block_data', array( self::class, 'limit_block' ), PHP_INT_MAX );
		add_filter( 'register_block_type_args', array( self::class, 'watch_block' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_img_tag_add_width_and_height_attr', array( self::class, 'limit_size' ), PHP_INT_MAX, 4 );
		add_filter( 'wp_img_tag_add_srcset_and_sizes_attr', array( self::class, 'limit_size' ), PHP_INT_MAX, 4 );
		add_action( 'customize_register', array( self::class, 'watch_customizer' ), PHP_INT_MAX );
		add_filter( 'customize_nav_menu_available_items', array( self::class, 'limit_choice' ), PHP_INT_MAX );
		foreach ( self::LINKS as $name ) {
			add_filter( "render_block_$name", array( self::class, 'limit_link' ), PHP_INT_MAX, 2 );
		}
		add_filter( 'block_bindings_source_value', array( self::class, 'limit_bound' ), PHP_INT_MAX, 4 );
		add_filter( 'block_core_breadcrumbs_items', array( self::class, 'limit_breadcrumbs' ), PHP_INT_MAX );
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
		return Term_Store::has( $name ) || in_array( $name, array( Post_Type::NAME, Post_Type::REGION, Departments::NAME, Positions::NAME, Channels::NAME ), true );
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
		// In the preview of the Customizer WordPress shows a new item without a word if there is no such post. On the site it leaves the item out, and both have to look the same.
		$is_gone = 'post_type' === $item->type && ( Single::is_hidden( $id ) || ( $id > 0 && is_customize_preview() && array() !== Audiences::types() && null === get_post( $id ) ) );
		if ( ! $is_gone && ! self::is_never_in_menus( $item->object ) ) {
			return $item;
		}
		$own = $item instanceof WP_Post && 'nav_menu_item' === $item->post_type ? $item->post_title : '';
		// The Customizer puts the name in the place of a label that is missing, and has it in a field of its own.
		$has_name = isset( $item->original_title );
		if ( $has_name && $own === $item->original_title ) {
			$own = '';
		}
		$object = 'taxonomy' === $item->type ? get_taxonomy( $item->object ) : get_post_type_object( $item->object );
		// The label could say something about the page, such as "Draft".
		$values = array(
			'type_label' => $object->labels->singular_name ?? $item->object,
			'title'      => '' === $own ? self::placeholder( $id ) : $own,
			'url'        => '',
			'_invalid'   => true,
		);
		if ( $has_name ) {
			$values['original_title'] = '';
			$values['post_title']     = $own;
		}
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
		if ( ! is_array( $data ) || 'nav_menu_item' !== ( $data['post_type'] ?? '' ) || ! is_array( $post ) || ! is_numeric( $post['ID'] ?? null ) ) {
			return $data;
		}
		$id = get_post_meta( (int) $post['ID'], '_menu_item_object_id', true );
		if ( is_numeric( $id ) && Single::is_hidden( (int) $id ) && self::placeholder( (int) $id ) === wp_unslash( $data['post_title'] ?? '' ) ) {
			$data['post_title'] = '';
		}

		return $data;
	}

	/**
	 * Lets nobody put a post below a content they do not see, and leaves it below one. A form shows them that it stands below none and sends that back.
	 *
	 * What can stand below others of its type has rules of its own, see `Tree_Changes`. A revision always goes to its content. Something else can save that in the request of a person who does not see it, and on its own the revision would be open to everybody who has its ID.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $parent_id ID of the parent.
	 * @param mixed $post_id   ID of the post, 0 for a new one.
	 * @param mixed $values    Values of the post.
	 * @return mixed
	 */
	public static function limit_parent( mixed $parent_id, mixed $post_id = 0, mixed $values = array() ): mixed {
		$given = is_numeric( $parent_id ) ? (int) $parent_id : 0;
		$post  = is_numeric( $post_id ) && (int) $post_id > 0 ? get_post( (int) $post_id ) : null;
		$known = $post instanceof WP_Post ? $post->post_parent : 0;
		$type  = is_array( $values ) ? $values['post_type'] ?? '' : '';
		if ( $given === $known || ! is_user_logged_in() || in_array( $type, array( 'revision', ...Tree::types() ), true ) ) {
			return $parent_id;
		}

		return $given > 0 ? ( 0 === self::seen( $given ) ? $known : $parent_id ) : ( Single::is_hidden( $known ) ? $known : $parent_id );
	}

	/**
	 * Returns an ID, or 0 if the post is hidden or does not exist.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $id ID.
	 * @return int
	 */
	private static function seen( mixed $id ): int {
		$known = Known_Ids::post( is_numeric( $id ) ? (int) $id : 0 );

		return Known_Ids::NONE === $known ? 0 : $known;
	}

	/**
	 * Watches what the REST API says about posts. Anything can stand below a content, not only another one.
	 *
	 * An item of a menu is another matter: its `parent` is the item above it, not that of the post it leads to.
	 *
	 * @since 0.1.0
	 */
	public static function watch_answers(): void {
		foreach ( array_diff( get_post_types( array( 'show_in_rest' => true ) ), array( 'nav_menu_item' ) ) as $type ) {
			add_filter( "rest_prepare_$type", array( self::class, 'limit_rest' ), PHP_INT_MAX, 2 );
		}
	}

	/**
	 * Returns what stands above a post, as whoever is logged in sees it.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Post.
	 * @return int ID, or 0 for none. Only a content moves up if the one above is hidden, as only children of the same type do if WordPress deletes a post.
	 */
	private static function above( WP_Post $post ): int {
		return Tree::has( $post ) ? (int) Tree::above( $post ) : self::seen( $post->post_parent );
	}

	/**
	 * Has the REST API say of a post what stands above it as somebody sees it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $response Answer. Another plugin can have made an array of it, which WordPress takes as well.
	 * @param mixed $post     Post.
	 * @return mixed
	 */
	public static function limit_rest( mixed $response, mixed $post = null ): mixed {
		$data = $response instanceof WP_HTTP_Response ? $response->get_data() : $response;
		if ( ! is_array( $data ) || ! $post instanceof WP_Post || $post->post_parent < 1 ) {
			return $response;
		}
		$above = self::above( $post );
		if ( $above === $post->post_parent ) {
			return $response;
		}
		if ( isset( $data['parent'] ) ) {
			$data['parent'] = $above;
		}
		$links = $data['_links'] ?? null;
		if ( is_array( $links ) && isset( $links['up'] ) ) {
			// Its other attributes stay, in their order, as everything else would tell what happened.
			$link           = is_array( $links['up'] ) ? reset( $links['up'] ) : null;
			$links['up']    = array( array_merge( is_array( $link ) ? $link : array(), array( 'href' => rest_url( rest_get_route_for_post( $above ) ) ) ) );
			$data['_links'] = $above > 0 ? $links : array_diff_key( $links, array( 'up' => true ) );
		}
		if ( ! $response instanceof WP_HTTP_Response ) {
			return $data;
		}
		$response->set_data( $data );
		if ( ! $response instanceof WP_REST_Response ) {
			return $response;
		}
		// The links keep their order. One that has moved to the end would tell what happened.
		foreach ( $response->get_links() as $name => $links ) {
			$response->remove_link( $name );
			if ( 'up' === $name ) {
				$links = $above > 0 ? array( array( 'href' => rest_url( rest_get_route_for_post( $above ) ) ) + $links[0] ) : array();
			}
			foreach ( $links as $link ) {
				$response->add_link( $name, $link['href'], $link['attributes'] );
			}
		}

		return $response;
	}

	/**
	 * Has XML-RPC say of a post what stands above it as somebody sees it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $answer What WordPress says about a post or a page.
	 * @return mixed
	 */
	public static function limit_xmlrpc( mixed $answer ): mixed {
		if ( ! is_array( $answer ) ) {
			return $answer;
		}
		$id   = $answer['post_id'] ?? $answer['page_id'] ?? 0;
		$post = is_numeric( $id ) && (int) $id > 0 ? get_post( (int) $id ) : null;
		// Without an ID somebody else asks this hook.
		$above = $post instanceof WP_Post ? self::above( $post ) : self::seen( $answer['post_parent'] ?? $answer['wp_page_parent_id'] ?? 0 );
		// A post has a text there, a page a number and the title.
		if ( isset( $answer['post_parent'] ) ) {
			$answer['post_parent'] = (string) $above;
		}
		if ( isset( $answer['wp_page_parent_id'] ) ) {
			$answer['wp_page_parent_id'] = $above;
			if ( $above < 1 && isset( $answer['wp_page_parent_title'] ) ) {
				$answer['wp_page_parent_title'] = '';
			}
		}

		return $answer;
	}

	/**
	 * Leaves out in the ability of WordPress that lists posts that something stands below a hidden content.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $result Result of an ability.
	 * @param mixed $name   Name of the ability.
	 * @return mixed
	 */
	public static function limit_ability( mixed $result, mixed $name = '' ): mixed {
		if ( 'core/content-query' !== $name || array() === Audiences::types() || ! is_array( $result ) || ! is_array( $result['items'] ?? null ) ) {
			return $result;
		}
		$result['items'] = array_map( static fn ( mixed $item ): mixed => is_array( $item ) && isset( $item['parent'] ) ? array_merge( $item, array( 'parent' => self::seen( $item['parent'] ) ) ) : $item, $result['items'] );

		return $result;
	}

	/**
	 * Leaves out a widget with a file of a hidden content, as WordPress does if the file was deleted. It would stay as a title above nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $instance Settings of the widget.
	 * @return mixed False for none.
	 */
	public static function limit_widget( mixed $instance ): mixed {
		if ( ! is_array( $instance ) ) {
			return $instance;
		}
		// The names in the widgets for a picture, a sound, a video and a gallery.
		$files = array( $instance['attachment_id'] ?? 0, ...( is_array( $instance['ids'] ?? null ) ? $instance['ids'] : array() ) );

		return array() === array_filter( $files, array( Single::class, 'is_hidden' ) ) ? $instance : false;
	}

	/**
	 * Leaves out a picture that another plugin puts above a post and that belongs to a hidden content. XML-RPC would send its title and its text along. For the custom field see `Fields`.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $id ID of the picture.
	 * @return mixed
	 */
	public static function limit_picture( mixed $id ): mixed {
		return array() === Audiences::types() ? $id : self::seen( $id );
	}

	/**
	 * Replaces the ID in a block that reads a post.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $block Block.
	 * @return mixed
	 */
	public static function limit_block( mixed $block ): mixed {
		if ( is_array( $block ) && is_string( $block['blockName'] ?? null ) && is_array( $block['attrs'] ?? null ) ) {
			$block['attrs'] = self::limit_values( $block['blockName'], $block['attrs'] );
		}

		return $block;
	}

	/**
	 * Takes the ID of a post somebody does not see away from a block that reads a post, right before it is rendered.
	 *
	 * The hook for the data of a block is not enough: WordPress reads the values of a block in another one earlier, and the blocks for menus and for groups of widgets ask no hook about those in them.
	 *
	 * A link in the navigation is left out here if it leads nowhere. WordPress renders what stands in a link once before and, for a link it shows, once more in this function, which would leave a trace on the page, such as the next number for a field.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $settings Settings of a kind of block.
	 * @param mixed $name     Name.
	 * @return mixed
	 */
	public static function watch_block( mixed $settings, mixed $name = '' ): mixed {
		$render = is_array( $settings ) ? $settings['render_callback'] ?? null : null;
		if ( is_string( $name ) && isset( self::BLOCKS[ $name ] ) && is_callable( $render ) ) {
			$settings['render_callback'] = static function ( mixed $values = array(), mixed $html = '', mixed $block = null, mixed ...$others ) use ( $name, $render ): mixed {
				// What comes after the block reads the values as they were parsed, such as the size of a picture that opens.
				if ( $block instanceof WP_Block && is_array( $block->parsed_block['attrs'] ?? null ) ) {
					$block->parsed_block['attrs'] = self::limit_values( $name, $block->parsed_block['attrs'] );
				}

				return $render( is_array( $values ) ? self::limit_values( $name, $values ) : $values, $html, $block, ...$others );
			};
		}
		if ( in_array( $name, self::LINKS, true ) && is_callable( $render ) ) {
			$settings['render_callback'] = static fn ( mixed $values = array(), mixed ...$others ): mixed => self::leads_nowhere( $values ) ? '' : $render( $values, ...$others );
		}

		return $settings;
	}

	/**
	 * Replaces the IDs of posts somebody does not see among the values of a block.
	 *
	 * @since 0.1.0
	 *
	 * @param string       $name   Name of the block.
	 * @param array<mixed> $values Values.
	 * @return array<mixed>
	 */
	private static function limit_values( string $name, array $values ): array {
		foreach ( self::BLOCKS[ $name ] ?? array() as $key ) {
			if ( ! isset( $values[ $key ] ) ) {
				continue;
			}
			$values[ $key ] = Known_Ids::in( $values[ $key ], Id_Kind::Post );
			// WordPress takes any post for a menu, a location as well.
			if ( is_numeric( $values[ $key ] ) && self::is_never_in_menus( get_post_type( (int) $values[ $key ] ) ) ) {
				$values[ $key ] = Known_Ids::NONE;
			}
		}

		return $values;
	}

	/**
	 * Adds nothing to a picture in a text that belongs to a hidden content. WordPress takes the ID from the class, and writes the size and the names of the other sizes into the text.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $is_added Whether WordPress adds it.
	 * @param mixed $image    Not used.
	 * @param mixed $context  Not used.
	 * @param mixed $file_id  ID of the picture.
	 * @return mixed
	 */
	public static function limit_size( mixed $is_added, mixed $image = '', mixed $context = '', mixed $file_id = 0 ): mixed {
		return Single::is_hidden( $file_id ) ? false : $is_added;
	}

	/**
	 * Watches what the Customizer says about the menu items there are.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $manager Customizer.
	 */
	public static function watch_customizer( mixed $manager ): void {
		foreach ( $manager instanceof WP_Customize_Manager ? $manager->settings() : array() as $setting ) {
			if ( $setting instanceof WP_Customize_Nav_Menu_Item_Setting ) {
				add_filter( "customize_sanitize_js_$setting->id", array( self::class, 'limit_customizer' ), PHP_INT_MAX );
			}
		}
	}

	/**
	 * Leaves everything of the organization out of what the Customizer offers for a menu. It lists what is there of any type whose name is in the request. For its search see `Hidden_Terms`.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $items Items, each with the name of its post type or taxonomy.
	 * @return mixed
	 */
	public static function limit_choice( mixed $items ): mixed {
		return is_array( $items ) ? array_values( array_filter( $items, static fn ( mixed $item ): bool => ! is_array( $item ) || ! self::is_never_in_menus( $item['object'] ?? '' ) ) ) : $items;
	}

	/**
	 * Leaves out in the Customizer that there is a content below a menu item, which would be there without a title, and the name of something of the organization.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $item Values of the menu item.
	 * @return mixed
	 */
	public static function limit_customizer( mixed $item ): mixed {
		if ( ! is_array( $item ) ) {
			return $item;
		}
		$is_closed = self::is_never_in_menus( $item['object'] ?? '' ) || ( 'post_type' === ( $item['type'] ?? '' ) && Single::is_hidden( $item['object_id'] ?? 0 ) );

		return $is_closed ? array_merge( $item, array( 'original_title' => '' ) ) : $item;
	}

	/**
	 * Leaves out a link in the navigation that leads nowhere, also if another plugin has replaced what renders it. See `watch_block()`.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html  HTML of the block.
	 * @param mixed $block Block.
	 * @return mixed
	 */
	public static function limit_link( mixed $html, mixed $block = array() ): mixed {
		return self::leads_nowhere( is_array( $block ) ? $block['attrs'] ?? null : null ) ? '' : $html;
	}

	/**
	 * Gives a link in the navigation no date and no address of a content that is hidden or not there. WordPress reads the post with the ID of the link, whatever the link says its ID is of, and asks about the post of the loop if there is none.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value  Value for the block.
	 * @param mixed $source Name of the source.
	 * @param mixed $args   Not used.
	 * @param mixed $block  Block.
	 * @return mixed
	 */
	public static function limit_bound( mixed $value, mixed $source = '', mixed $args = array(), mixed $block = null ): mixed {
		$is_link = 'core/post-data' === $source && $block instanceof WP_Block && in_array( $block->name, self::LINKS, true );
		$id      = $is_link ? $block->attributes['id'] ?? 0 : 0;

		// Without an ID there is nothing to tell, and the value comes from another plugin.
		return ! empty( $id ) && null === self::content( $id ) ? null : $value;
	}

	/**
	 * Tells whether a link in the navigation leads to a content that is hidden or no longer there. The label and the address stand in the block itself.
	 *
	 * WordPress leaves out a link to nothing only if the block says in the words of today that it leads to a post. Both have to look the same, or the link tells that the ID belongs to something.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $values Values of the block.
	 * @return bool
	 */
	private static function leads_nowhere( mixed $values ): bool {
		$values = is_array( $values ) ? $values : array();
		$id     = $values['id'] ?? 0;
		$kind   = $values['kind'] ?? '';
		$type   = $values['type'] ?? '';
		if ( ! is_numeric( $id ) || (int) $id < 1 || ! self::leads_to_content( $kind, $type ) ) {
			return false;
		}
		$post = self::content( $id );
		if ( null === $post ) {
			return true;
		}

		// Where WordPress knows of the post, it looks at the status. The address of a file is open, whatever the file belongs to.
		return ! self::is_link_to_post( $kind, $type ) && 'attachment' !== $post->post_type && ! self::has_page( $post );
	}

	/**
	 * Tells whether a post has a page the current user may see.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Post.
	 * @return bool False also for a revision, and for a type or a status that belongs to a plugin that is gone.
	 */
	private static function has_page( WP_Post $post ): bool {
		if ( ! is_post_type_viewable( $post->post_type ) ) {
			return false;
		}

		// WordPress has a notice for a status it does not know, which would tell the post from none.
		return is_post_status_viewable( $post->post_status ) || ( null !== get_post_status_object( $post->post_status ) && current_user_can( 'read_post', $post->ID ) );
	}

	/**
	 * Returns the post a link in the navigation can lead to.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $id ID.
	 * @return WP_Post|null Null if it is hidden or does not exist, and for a location, which has no page.
	 */
	private static function content( mixed $id ): ?WP_Post {
		$known = self::seen( $id );
		// WordPress takes 0 for the post of the loop.
		$post = $known > 0 ? get_post( $known ) : null;

		return $post instanceof WP_Post && ! self::is_never_in_menus( $post->post_type ) ? $post : null;
	}

	/**
	 * Tells whether the ID in a link of the navigation is that of a content.
	 *
	 * A taxonomy can have the same name as a post type, so the type says it only where the kind does not. A link to an archive has the name of a post type as well. Its ID is that of its item in a classic menu: a number below 0, but the editor of WordPress 6.7 loses the sign, and it turns only the first underscore of the kind into a dash.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $kind Kind of the link. Older blocks have none.
	 * @param mixed $type Name of a post type or taxonomy, or a word of the editor such as "tag" or "custom".
	 * @return bool False for a term, for an archive, for an address of its own, where an ID means nothing, and for what another plugin has as a kind of its own.
	 */
	private static function leads_to_content( mixed $kind, mixed $type ): bool {
		$type = is_string( $type ) ? $type : '';

		return self::is_link_to_post( $kind, $type ) || ( ! in_array( $kind, array( 'taxonomy', 'post-type-archive', 'post-type_archive' ), true ) && ( post_type_exists( $type ) || ( '' === $kind && ! in_array( $type, array( 'tag', 'custom' ), true ) && ! taxonomy_exists( $type ) ) ) );
	}

	/**
	 * Tells whether WordPress knows that the ID in a link of the navigation is that of a post. It goes by one of the two, whatever the other one says.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $kind Kind of the link.
	 * @param mixed $type Name of a post type or taxonomy.
	 * @return bool
	 */
	private static function is_link_to_post( mixed $kind, mixed $type ): bool {
		return 'post-type' === $kind || in_array( $type, array( 'post', 'page' ), true );
	}

	/**
	 * Leaves out of the breadcrumbs what stands above a content and is hidden or no longer there. WordPress would show "(no title)".
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $items Items, each with a label and an address. The last one has no address.
	 * @return mixed
	 */
	public static function limit_breadcrumbs( mixed $items ): mixed {
		if ( ! is_array( $items ) || array() === Audiences::types() ) {
			return $items;
		}

		return array_values( array_filter( $items, array( self::class, 'leads_somewhere' ) ) );
	}

	/**
	 * Tells whether an item of the breadcrumbs does not lead to a hidden content or to nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $item Item.
	 * @return bool
	 */
	private static function leads_somewhere( mixed $item ): bool {
		if ( ! is_array( $item ) || ! array_key_exists( 'url', $item ) ) {
			return true;
		}
		// The address of a hidden content, see `Single::hide_address()`.
		$start = home_url( '/?p=' );

		return is_string( $item['url'] ) && ( ! str_starts_with( $item['url'], $start ) || ! Single::is_hidden( substr( $item['url'], strlen( $start ) ) ) );
	}
}
