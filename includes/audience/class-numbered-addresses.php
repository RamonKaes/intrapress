<?php
/**
 * Addresses with the ID of a content.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Visibility\Known_Ids;
use WP_Post;
use WP_Post_Type;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps titles out of the addresses of contents: `/news/123/` has the ID in place of a slug.
 *
 * With a title in the address, a `-2` at the end would tell that somebody else has written something with the same title. If one content stands below another one, WordPress would put the slugs of all those above it into the
 * address, also of one that is hidden. With the ID an address stays the same when a content gets another title or another place.
 *
 * A post type has such addresses if it says so in `register_post_type()`, see docs/visibility.md.
 *
 * @since 0.1.0
 */
final class Numbered_Addresses {

	/**
	 * Name of the argument of `register_post_type()`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ARGUMENT = 'intrapress_numbered_addresses';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'registered_post_type', array( self::class, 'read_only_numbers' ), 10, 2 );
		// Last, as another plugin can put a path or a type into the query.
		add_action( 'pre_get_posts', array( self::class, 'read_last_part' ), PHP_INT_MAX );
		add_filter( 'pre_wp_unique_post_slug', array( self::class, 'slug' ), 10, 5 );
		add_filter( 'wp_insert_post_data', array( self::class, 'normalize' ), 10, 2 );
		add_filter( 'get_page_uri', array( self::class, 'path' ), 10, 2 );
		add_filter( 'get_sample_permalink', array( self::class, 'sample_address' ), 10, 5 );
	}

	/**
	 * Tells whether the contents of a type have such addresses.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $type Name of the type.
	 * @return bool
	 */
	public static function has( mixed $type ): bool {
		$type = is_string( $type ) ? get_post_type_object( $type ) : null;

		return null !== $type && true === ( get_object_vars( $type )[ self::ARGUMENT ] ?? false );
	}

	/**
	 * Has WordPress take one number for the address if contents of the type can stand below each other. It would take a whole path otherwise.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $name Name of the type.
	 * @param mixed $type Type, a `WP_Post_Type`.
	 */
	public static function read_only_numbers( mixed $name, mixed $type = null ): void {
		// The same question as in `WP_Post_Type::add_rewrite_rules()`.
		if ( is_string( $name ) && self::has( $name ) && $type instanceof WP_Post_Type && $type->hierarchical && false !== $type->rewrite && ( is_admin() || get_option( 'permalink_structure' ) ) ) {
			add_rewrite_tag( "%$name%", '([0-9]+)', "post_type=$name&p=" );
		}
	}

	/**
	 * Takes the last part of a path for the ID. Somebody can write any path into an address, such as `?pagename=5/6/7`, and WordPress would find 7 only if 6 stands above it and 5 above that, which would tell where a hidden
	 * content stands.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $query Query, a `WP_Query`.
	 */
	public static function read_last_part( mixed $query ): void {
		if ( ! $query instanceof WP_Query ) {
			return;
		}
		$types    = array_filter( (array) $query->get( 'post_type' ), 'is_string' );
		$numbered = array_filter( $types, static fn ( string $type ): bool => is_post_type_hierarchical( $type ) && self::has( $type ) );
		$vars     = array( 'pagename', ...array_filter( array_map( static fn ( string $type ): mixed => get_post_type_object( $type )?->query_var, $numbered ), 'is_string' ) );
		$paths    = array_filter( array_map( static fn ( string $name ): mixed => $query->get( $name ), $vars ), static fn ( mixed $path ): bool => is_string( $path ) && '' !== $path );
		if ( array() === $numbered || array() === $paths ) {
			return;
		}
		$last = wp_basename( (string) end( $paths ) );
		$id   = ctype_digit( $last ) && (int) $last > 0 ? (int) $last : Known_Ids::NONE;
		if ( count( $numbered ) < count( $types ) && ! in_array( get_post_type( $id ), $numbered, true ) ) {
			// It can be the path of something else.
			return;
		}
		foreach ( array( 'name', ...$vars ) as $name ) {
			$query->set( $name, '' );
		}
		$query->set( 'p', $id );
		// A page can have the same path.
		unset( $query->queried_object, $query->queried_object_id );
	}

	/**
	 * Gives a content its ID as slug.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $slug    Slug of somebody else, or null.
	 * @param mixed $wanted  Not used.
	 * @param mixed $post_id ID of the post, 0 or null if it is not stored yet. WordPress asks again then.
	 * @param mixed $status  Not used.
	 * @param mixed $type    Post type.
	 * @return mixed
	 */
	public static function slug( mixed $slug, mixed $wanted = '', mixed $post_id = 0, mixed $status = '', mixed $type = '' ): mixed {
		if ( ! self::has( $type ) ) {
			return $slug;
		}

		return is_numeric( $post_id ) && (int) $post_id > 0 ? (string) (int) $post_id : '';
	}

	/**
	 * Stores the ID as slug also where WordPress does not ask for one, as for a draft and in the Trash, whatever was sent.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data    Slashed data of the post; another plugin may have made something else of it.
	 * @param mixed $postarr Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public static function normalize( mixed $data, mixed $postarr = array() ): mixed {
		if ( is_array( $data ) && self::has( $data['post_type'] ?? '' ) ) {
			$id                = is_array( $postarr ) ? $postarr['ID'] ?? 0 : 0;
			$data['post_name'] = is_numeric( $id ) && (int) $id > 0 ? (string) (int) $id : '';
		}

		return $data;
	}

	/**
	 * Leaves out what stands above a content.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $path Path.
	 * @param mixed $post Post.
	 * @return mixed
	 */
	public static function path( mixed $path, mixed $post = null ): mixed {
		return $post instanceof WP_Post && self::has( $post->post_type ) ? (string) $post->ID : $path;
	}

	/**
	 * Shows the address as it will be, without a part to type. Both editors offer a field for the slug only if there is a place for it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $address Address with a place for the slug, and the slug.
	 * @param mixed $post_id ID of the post.
	 * @param mixed $title   Not used.
	 * @param mixed $name    Not used.
	 * @param mixed $post    Post.
	 * @return mixed
	 */
	public static function sample_address( mixed $address, mixed $post_id = 0, mixed $title = '', mixed $name = '', mixed $post = null ): mixed {
		if ( ! $post instanceof WP_Post || ! self::has( $post->post_type ) || ! is_array( $address ) || ! is_string( $address[0] ?? null ) ) {
			return $address;
		}

		return array( str_replace( array( '%pagename%', '%postname%' ), (string) $post->ID, $address[0] ), (string) $post->ID );
	}
}
