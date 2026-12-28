<?php
/**
 * Custom fields with the ID of a content.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Closes the custom fields in which WordPress keeps the ID of another post: the picture above a post, and the post a menu item leads to.
 *
 * WordPress reads the picture as a plain custom field for the media window and for the box of the classic editor. XML-RPC and the export hand out fields as they are. Whoever does not see the
 * picture gets the answer for a post without one, and cannot take it away by saving what they were shown.
 *
 * @since 0.1.0
 */
final class Fields {

	/**
	 * Name of the field with the picture above a post.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const PICTURE = '_thumbnail_id';

	/**
	 * Name of the field with the post or term a menu item leads to.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const TARGET = '_menu_item_object_id';

	/**
	 * Lists of posts whose pictures nobody has asked for yet.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, list<int>>
	 */
	private static array $lists = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'the_posts', array( self::class, 'remember' ), PHP_INT_MAX );
		add_filter( 'get_post_metadata', array( self::class, 'limit_picture' ), PHP_INT_MAX, 4 );
		add_filter( 'delete_post_metadata', array( self::class, 'keep_picture' ), PHP_INT_MAX, 3 );
		add_filter( 'map_meta_cap', array( self::class, 'limit_rights' ), PHP_INT_MAX, 4 );
	}

	/**
	 * Leaves out the picture above a post if it is hidden.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value     Value of somebody else, or null.
	 * @param mixed $post_id   ID of the post.
	 * @param mixed $key       Name of the field, empty for all of them.
	 * @param mixed $is_single Whether one value is asked for.
	 * @return mixed
	 */
	public static function limit_picture( mixed $value, mixed $post_id = 0, mixed $key = '', mixed $is_single = false ): mixed {
		if ( self::PICTURE === $key && is_numeric( $post_id ) ) {
			self::load_pictures( (int) $post_id );
		}
		if ( self::PICTURE !== $key || ! self::is_hidden( null === $value ? self::values( $post_id, self::PICTURE ) : (array) $value, get_current_user_id() ) ) {
			return $value;
		}

		return $is_single ? '' : array();
	}

	/**
	 * Keeps the picture of a post if whoever saves the post does not see it. A form or a program sends back that there is none. If the picture itself is deleted, WordPress names no post here.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $result  Result of somebody else, or null to go on.
	 * @param mixed $post_id ID of the post.
	 * @param mixed $key     Name of the field.
	 * @return mixed
	 */
	public static function keep_picture( mixed $result, mixed $post_id = 0, mixed $key = '' ): mixed {
		// A task in the background has no person and sees no content at all, but nobody told it that there is no picture.
		$user_id = get_current_user_id();
		if ( self::PICTURE !== $key || 0 === $user_id || ! self::is_hidden( self::values( $post_id, self::PICTURE ), $user_id ) ) {
			return $result;
		}

		return false;
	}

	/**
	 * Takes the right to a field from those who do not see what it leads to. XML-RPC shows the fields somebody may edit, and a super admin may edit all of them.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $caps    Capabilities somebody needs.
	 * @param string $cap     Capability that was asked for.
	 * @param int    $user_id ID of the person.
	 * @param mixed  $args    ID of the post and name of the field.
	 * @return mixed
	 */
	public static function limit_rights( mixed $caps, string $cap = '', int $user_id = 0, mixed $args = array() ): mixed {
		if ( ( 'edit_post_meta' !== $cap && 'delete_post_meta' !== $cap ) || ! is_array( $args ) ) {
			return $caps;
		}
		list( $post_id, $key ) = array_values( $args ) + array( 0, '' );
		if ( self::PICTURE !== $key && ( self::TARGET !== $key || array( 'post_type' ) !== self::values( $post_id, '_menu_item_type' ) ) ) {
			return $caps;
		}

		return self::is_hidden( self::values( $post_id, $key ), $user_id ) ? array( 'do_not_allow' ) : $caps;
	}

	/**
	 * Leaves out a field with a hidden picture from the export.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $is_left_out Whether it is left out already.
	 * @param mixed $key         Name of the field.
	 * @param mixed $field       Row of the field.
	 * @return mixed
	 */
	public static function limit_export( mixed $is_left_out, mixed $key = '', mixed $field = null ): mixed {
		return self::PICTURE === $key && is_object( $field ) && self::is_hidden( array( $field->meta_value ?? '' ), get_current_user_id() ) ? true : $is_left_out;
	}

	/**
	 * Remembers which posts are in one list.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $posts Posts; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function remember( mixed $posts ): mixed {
		if ( is_array( $posts ) && count( $posts ) > 1 && array() !== Audiences::types() ) {
			self::$lists[] = array_values( array_filter( array_map( static fn ( mixed $post ): int => $post instanceof WP_Post ? $post->ID : 0, $posts ) ) );
			// A command that goes through all posts must not keep them.
			self::$lists = array_slice( self::$lists, -10 );
		}

		return $posts;
	}

	/**
	 * Loads the pictures of a whole list as soon as somebody asks for one of them, with the contents they belong to. WordPress does so as well, but asks for each of them before.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the post whose picture is asked for.
	 */
	private static function load_pictures( int $post_id ): void {
		foreach ( self::$lists as $index => $list ) {
			if ( ! in_array( $post_id, $list, true ) ) {
				continue;
			}
			unset( self::$lists[ $index ] );
			update_meta_cache( 'post', $list );
			$pictures = array();
			foreach ( $list as $id ) {
				array_push( $pictures, ...array_map( 'intval', array_filter( self::values( $id, self::PICTURE ), 'is_numeric' ) ) );
			}
			$pictures = array_values( array_unique( array_filter( $pictures ) ) );
			_prime_post_caches( $pictures, false, true );
			$contents = array_map( static fn ( int $id ): int => get_post( $id )->post_parent ?? 0, $pictures );
			_prime_post_caches( array_values( array_unique( array_filter( $contents ) ) ), true, false );
		}
	}

	/**
	 * Returns the values of a field as they are stored.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $post_id ID of the post.
	 * @param string $key     Name of the field.
	 * @return mixed[]
	 */
	private static function values( mixed $post_id, string $key ): array {
		$post_id = is_numeric( $post_id ) ? (int) $post_id : 0;
		$fields  = wp_cache_get( $post_id, 'post_meta' );
		if ( ! is_array( $fields ) ) {
			// As `get_metadata_raw()` does.
			$loaded = update_meta_cache( 'post', array( $post_id ) );
			$fields = is_array( $loaded ) ? $loaded[ $post_id ] ?? array() : array();
		}

		return is_array( $fields ) && is_array( $fields[ $key ] ?? null ) ? $fields[ $key ] : array();
	}

	/**
	 * Tells whether one of some IDs is that of a post somebody does not see.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed[] $ids     IDs.
	 * @param int     $user_id ID of the person, 0 for a visitor.
	 * @return bool
	 */
	private static function is_hidden( array $ids, int $user_id ): bool {
		if ( array() === Audiences::types() ) {
			return false;
		}
		foreach ( $ids as $id ) {
			// WordPress takes 0 for the post of the loop.
			$post = is_numeric( $id ) && (int) $id > 0 ? get_post( (int) $id ) : null;
			if ( $post instanceof WP_Post && ! Reader::of( $user_id )->may_read( $post ) ) {
				return true;
			}
		}

		return false;
	}
}
