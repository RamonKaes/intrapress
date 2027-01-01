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
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Closes the custom fields in which WordPress keeps the ID of another post: the picture above a post, and the post a menu item leads to. It also closes those of the plugin to whoever has no right to them.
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
	 * Start of the names of all fields of the plugin, those of posts and those of terms.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const OWN = '_intrapress_';

	/**
	 * Rights with which WordPress asks for a single field.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private const RIGHTS = array( 'add_post_meta', 'edit_post_meta', 'delete_post_meta', 'add_term_meta', 'edit_term_meta', 'delete_term_meta' );

	/**
	 * Methods of XML-RPC that write the fields of a term.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private const WRITING_TERMS = array( 'wp.newTerm', 'wp.editTerm' );

	/**
	 * Whether XML-RPC writes a term right now.
	 *
	 * @since 0.1.0
	 *
	 * @var bool
	 */
	private static bool $is_writing_term = false;

	/**
	 * ID of the term that is deleted while XML-RPC writes one, or 0.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private static int $deleted = 0;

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
		add_action( 'xmlrpc_call', array( self::class, 'note_method' ) );
		add_action( 'pre_delete_term', array( self::class, 'note_deleted' ) );
		add_filter( 'update_term_metadata_by_mid', array( self::class, 'keep_field' ), PHP_INT_MAX, 2 );
		add_filter( 'delete_term_metadata_by_mid', array( self::class, 'keep_field' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Notes whether XML-RPC writes a term. It can do several things in one request, and WordPress says each time which one begins.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $method Name of the method.
	 */
	public static function note_method( mixed $method ): void {
		self::$is_writing_term = in_array( $method, self::WRITING_TERMS, true );
		self::$deleted         = 0;
	}

	/**
	 * Notes which term is deleted, as another plugin can do while XML-RPC writes one. Its fields go with it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $term_id ID of the term.
	 */
	public static function note_deleted( mixed $term_id ): void {
		self::$deleted = is_numeric( $term_id ) ? (int) $term_id : 0;
	}

	/**
	 * Keeps a field of the plugin that XML-RPC would change or delete. WordPress takes its number without a look at the term it belongs to, so whoever may edit any term, such as a category, could
	 * give a position another role. Everywhere else the function is called by code that has asked before. The fields of a term that is deleted go with it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $result  Result of somebody else, or null to go on.
	 * @param mixed $meta_id Number of the field.
	 * @return mixed
	 */
	public static function keep_field( mixed $result, mixed $meta_id = 0 ): mixed {
		$field = self::$is_writing_term && is_numeric( $meta_id ) ? get_metadata_by_mid( 'term', (int) $meta_id ) : false;

		if ( ! is_object( $field ) || ! self::is_own( $field->meta_key ?? '' ) ) {
			return $result;
		}
		$term_id = $field->term_id ?? 0;

		return is_numeric( $term_id ) && (int) $term_id === self::$deleted ? $result : false;
	}

	/**
	 * Tells whether a field is one of the plugin. Upper and lower case are the same, as for the database.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $key Name of the field.
	 * @return bool
	 */
	private static function is_own( mixed $key ): bool {
		return is_string( $key ) && 0 === stripos( $key, self::OWN );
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
	 * Takes the right to a field from those who do not see what it leads to, and to a field of the plugin from everybody it is refused to. XML-RPC shows the fields somebody may edit, and a super admin may edit all of them.
	 *
	 * For a term XML-RPC does not say which field it means. The answer would count for all of them, also for those that move rights, so it is no. The REST API names the field.
	 *
	 * If the `auth_callback` of a field says no, or if nobody has registered a protected one, WordPress asks for a capability with the name of the question. Nobody has that but a super admin, who has every one.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $caps    Capabilities somebody needs.
	 * @param string $cap     Capability that was asked for.
	 * @param int    $user_id ID of the person.
	 * @param mixed  $args    ID of the post or the term and name of the field.
	 * @return mixed
	 */
	public static function limit_rights( mixed $caps, string $cap = '', int $user_id = 0, mixed $args = array() ): mixed {
		if ( ! in_array( $cap, self::RIGHTS, true ) || ! is_array( $args ) ) {
			return $caps;
		}
		list( $post_id, $key ) = array_values( $args ) + array( 0, '' );
		if ( empty( $key ) && str_ends_with( $cap, '_term_meta' ) ) {
			$term = get_term( is_numeric( $post_id ) ? (int) $post_id : 0 );

			return $term instanceof WP_Term && str_starts_with( $term->taxonomy, 'intrapress_' ) ? array( 'do_not_allow' ) : $caps;
		}
		if ( self::is_own( $key ) ) {
			return is_array( $caps ) && in_array( $cap, $caps, true ) ? array( 'do_not_allow' ) : $caps;
		}
		if ( 'edit_post_meta' !== $cap && 'delete_post_meta' !== $cap ) {
			return $caps;
		}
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
