<?php
/**
 * Single contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Numbered_Addresses;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Closes a single content for whoever does not see it, also where somebody has its ID and asks past every query.
 *
 * The rights to read come from the `Reader` alone, so `current_user_can( 'read_post', $id )` says the same as a list. The rights to change something are only taken away here, never given.
 *
 * WordPress has no hook for a post that is loaded by its ID. So the title, the excerpt, the address and the status are answered here as well: a theme that shows what it
 * has loaded without asking for a right shows nothing.
 *
 * @since 0.1.0
 */
final class Single {

	/**
	 * Capabilities about one post, those to read it first.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, bool>
	 */
	private const CAPABILITIES = array(
		'read_post'    => true,
		'read_page'    => true,
		'edit_post'    => false,
		'edit_page'    => false,
		'publish_post' => false,
		'delete_post'  => false,
		'delete_page'  => false,
	);

	/**
	 * Registers the hooks. They come last, so that nobody opens again what is closed here.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'limit_rights' ), PHP_INT_MAX, 4 );
		add_filter( 'get_post_status', array( self::class, 'hide_status' ), PHP_INT_MAX, 2 );
		add_filter( 'the_title', array( self::class, 'hide_text' ), PHP_INT_MAX, 2 );
		add_filter( 'get_the_excerpt', array( self::class, 'hide_text' ), PHP_INT_MAX, 2 );
		add_filter( 'post_type_link', array( self::class, 'hide_address' ), PHP_INT_MAX, 2 );
		add_filter( 'page_link', array( self::class, 'hide_address' ), PHP_INT_MAX, 2 );
		add_filter( 'attachment_link', array( self::class, 'hide_address' ), PHP_INT_MAX, 2 );
		add_filter( 'get_page_uri', array( self::class, 'hide_path' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_get_attachment_url', array( self::class, 'hide_text' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_get_attachment_caption', array( self::class, 'hide_text' ), PHP_INT_MAX, 2 );
		add_filter( 'rest_route_for_post', array( self::class, 'hide_text' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_get_attachment_image_src', array( self::class, 'hide_image' ), PHP_INT_MAX, 4 );
		add_filter( 'comments_open', array( self::class, 'close' ), PHP_INT_MAX, 2 );
		add_filter( 'pings_open', array( self::class, 'close' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Tells whether a post is hidden from whoever is logged in, or from a visitor.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post Post or its ID.
	 * @return bool False for one that does not exist.
	 */
	public static function is_hidden( mixed $post ): bool {
		if ( array() === Audiences::types() ) {
			return false;
		}
		$post = self::post( $post );

		return null !== $post && ! Reader::of( get_current_user_id() )->may_read( $post );
	}

	/**
	 * Returns a post that was given as such or with its ID.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post Post or its ID.
	 * @return WP_Post|null
	 */
	private static function post( mixed $post ): ?WP_Post {
		if ( is_numeric( $post ) ) {
			// WordPress takes 0 for the post of the loop.
			$post = (int) $post > 0 ? get_post( (int) $post ) : null;
		}

		return $post instanceof WP_Post ? $post : null;
	}

	/**
	 * Decides who may read a content, and takes every other right from those who do not see it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $caps    Capabilities somebody needs.
	 * @param string $cap     Capability that was asked for.
	 * @param int    $user_id ID of the person.
	 * @param mixed  $args    What was given along with it, the post first.
	 * @return mixed
	 */
	public static function limit_rights( mixed $caps, string $cap = '', int $user_id = 0, mixed $args = array() ): mixed {
		if ( ! isset( self::CAPABILITIES[ $cap ] ) ) {
			return $caps;
		}
		$about   = is_array( $args ) ? reset( $args ) : null;
		$post    = is_numeric( $about ) ? get_post( (int) $about ) : $about;
		$content = $post instanceof WP_Post ? Reader::content_of( $post ) : null;
		if ( ! $post instanceof WP_Post || null === $content ) {
			return $caps;
		}
		if ( ! Reader::of( $user_id )->may_read( $post ) ) {
			return array( 'do_not_allow' );
		}

		// A file has a status of its own, such as in the Trash.
		return self::CAPABILITIES[ $cap ] && ( $content === $post || 'inherit' === $post->post_status ) ? array( 'exist' ) : $caps;
	}

	/**
	 * Says of a published content that it is private if somebody does not see it. WordPress takes that for its own private posts and asks for the right to read.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $status Status.
	 * @param mixed $post   Post.
	 * @return mixed
	 */
	public static function hide_status( mixed $status, mixed $post = null ): mixed {
		return is_string( $status ) && 'private' !== $status && is_post_status_viewable( $status ) && self::is_hidden( $post ) ? 'private' : $status;
	}

	/**
	 * Leaves out a title, an excerpt, the address of a file or the path in the REST API.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $text Text.
	 * @param mixed $post Post or its ID.
	 * @return mixed
	 */
	public static function hide_text( mixed $text, mixed $post = null ): mixed {
		return self::is_hidden( $post ) ? '' : $text;
	}

	/**
	 * Gives the address with the ID, which whoever asks has already, instead of that with the title in it.
	 *
	 * What stands below a hidden content gets it as well, since the usual address would name both. WordPress does the same with drafts.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $address Address.
	 * @param mixed $post    Post or its ID.
	 * @return mixed
	 */
	public static function hide_address( mixed $address, mixed $post = null ): mixed {
		$post = self::post( $post );
		if ( null === $post ) {
			return $address;
		}
		if ( self::is_hidden( $post ) ) {
			return home_url( "/?p=$post->ID" );
		}

		return self::is_below_hidden( $post ) ? home_url( 'page' === $post->post_type ? "/?page_id=$post->ID" : "/?post_type=$post->post_type&p=$post->ID" ) : $address;
	}

	/**
	 * Leaves the names of hidden contents out of the path of a page.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $path Path.
	 * @param mixed $post Post.
	 * @return mixed
	 */
	public static function hide_path( mixed $path, mixed $post = null ): mixed {
		if ( self::is_hidden( $post ) ) {
			return '';
		}

		return $post instanceof WP_Post && self::is_below_hidden( $post ) ? $post->post_name : $path;
	}

	/**
	 * Tells whether something stands below a content that is hidden.
	 *
	 * Below a content, one that is no longer there counts as well, as both have to look the same. A page whose parent was deleted keeps its address, and so does every content whose address has nothing but its ID.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	private static function is_below_hidden( WP_Post $post ): bool {
		if ( $post->post_parent < 1 || ! is_post_type_hierarchical( $post->post_type ) || Numbered_Addresses::has( $post->post_type ) ) {
			return false;
		}
		$above = get_post_ancestors( $post );

		return in_array( $post->post_type, Audiences::types(), true ) ? in_array( Known_Ids::NONE, array_map( static fn ( int $id ): int => Known_Ids::post( $id ), $above ), true ) : array() !== array_filter( $above, array( self::class, 'is_hidden' ) );
	}

	/**
	 * Says about a hidden file what WordPress says about one that is not there. If somebody wants an icon, that is another one than for the kind of the file.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $image   Address and size.
	 * @param mixed $file_id ID of the file.
	 * @param mixed $size    Name of the size, or width and height.
	 * @param mixed $icon    Whether an icon will do.
	 * @return mixed
	 */
	public static function hide_image( mixed $image, mixed $file_id = 0, mixed $size = 'thumbnail', mixed $icon = false ): mixed {
		return self::is_hidden( $file_id ) ? wp_get_attachment_image_src( Known_Ids::NONE, is_string( $size ) ? $size : 'thumbnail', (bool) $icon ) : $image;
	}

	/**
	 * Closes comments and pings, and leaves out an image.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $given Whether they are open, or the address and size of the image.
	 * @param mixed $post  Post or its ID.
	 * @return mixed
	 */
	public static function close( mixed $given, mixed $post = null ): mixed {
		return self::is_hidden( $post ) ? false : $given;
	}
}
