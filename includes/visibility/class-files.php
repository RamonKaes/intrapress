<?php
/**
 * Files that WordPress attaches to nothing.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Rule_Terms;
use IntraPress\Audience\Sender_Terms;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Database\DB;
use WP_Error;
use WP_Post;
use WP_REST_Attachments_Controller;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a file closed when WordPress takes it away from its content, or makes another one of it.
 *
 * A file is seen with the content it is attached to. WordPress attaches it to nothing when it deletes the content, for good or after 30 days in the Trash, and from then on it would belong to
 * everybody. So it gets a mark before. A picture that is cropped or turned in the editor becomes a new file, and so does the cover of a sound or a video. Both are attached to nothing as well,
 * with the name of the first file. They go to where that one is.
 *
 * The mark begins with the ID of the content and counts as soon as the file is no longer attached to that one, whatever WordPress attaches it to by itself. So it does no harm if the content stays
 * after all. It is taken away when somebody attaches the file to something.
 *
 * @since 0.1.0
 */
final class Files {

	/**
	 * Name of the custom field with the mark: the ID of the content the file belonged to, a colon and its type, or in place of the type one of the values with `#`, which no type can have in its name.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const MARK = '_intrapress_closed';

	/**
	 * Mark of a file whose mark cannot be read.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const UNREADABLE = '#unreadable';

	/**
	 * Mark of a cover before it is known where it belongs.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const COVER = '#cover';

	/**
	 * ID of the file the REST API makes another one of at the moment, 0 for none.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private static int $edited = 0;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'pre_delete_post', array( self::class, 'close' ), PHP_INT_MAX, 2 );
		add_action( 'attachment_updated', array( self::class, 'open_moved' ), PHP_INT_MIN, 3 );
		add_action( 'wp_media_attach_action', array( self::class, 'open_attached' ), PHP_INT_MIN, 2 );
		add_filter( 'rest_request_before_callbacks', array( self::class, 'note_edited' ), PHP_INT_MAX, 3 );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'forget_edited' ), PHP_INT_MIN );
		add_action( 'add_attachment', array( self::class, 'follow_edited' ), PHP_INT_MIN );
		add_filter( 'attachment_thumbnail_args', array( self::class, 'close_cover' ), PHP_INT_MAX );
		add_action( 'added_post_meta', array( self::class, 'follow_media' ), PHP_INT_MIN, 4 );
		add_action( 'updated_post_meta', array( self::class, 'follow_media' ), PHP_INT_MIN, 4 );
		add_filter( 'xmlrpc_wp_insert_post_data', array( self::class, 'forget_files' ), PHP_INT_MIN );
	}

	/**
	 * Returns what a mark says if the content was closed to everybody without a right within it, such as one of a committee. Only whoever uploaded the file sees it then. Somebody who takes over what
	 * that account has does not.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of whoever uploaded the file, 0 for nobody.
	 * @return string
	 */
	public static function of_uploader( int $user_id ): string {
		return "#uploader-$user_id";
	}

	/**
	 * Returns who sees a file that is no longer attached to its content.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $file Post.
	 * @return string|null Type of the content, or one of the values with `#`. Null if it has no mark, if it is still attached to that content, or if it is another post.
	 */
	public static function mark_of( WP_Post $file ): ?string {
		$mark = self::read( $file );
		// When WordPress deletes a content, it leaves in the object cache that the file is attached to it.
		if ( null === $mark || ( str_starts_with( $mark, "$file->post_parent:" ) && null !== get_post( $file->post_parent ) ) ) {
			return null;
		}

		return substr( (string) strrchr( ":$mark", ':' ), 1 );
	}

	/**
	 * Reads the mark of a file.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $file Post.
	 * @return string|null Null if it has none, or if it is another post.
	 */
	private static function read( WP_Post $file ): ?string {
		if ( 'attachment' !== $file->post_type || array() === Audiences::types() ) {
			return null;
		}
		$mark = get_post_meta( $file->ID, self::MARK, true );
		if ( is_string( $mark ) && '' !== $mark ) {
			return $mark;
		}
		if ( array() !== (array) get_post_meta( $file->ID ) ) {
			return null;
		}
		// Nearly every file has some field. If the database does not answer, WordPress takes that for none and keeps it.
		$wpdb = DB::wpdb();
		$rows = DB::rows( (string) $wpdb->prepare( 'SELECT meta_value AS mark FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $file->ID, self::MARK ) );
		if ( null === $rows ) {
			return self::UNREADABLE;
		}

		return is_string( $rows[0]['mark'] ?? null ) ? $rows[0]['mark'] : null;
	}

	/**
	 * Marks the files of a content before it is deleted. WordPress attaches them to the content above, which can have other readers, or to nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $result Result of somebody else, or null to go on.
	 * @param mixed $post   Post.
	 * @return mixed False if the files cannot be closed. Then the content stays, which can be deleted later. What everybody has seen cannot be closed again.
	 */
	public static function close( mixed $result, mixed $post = null ): mixed {
		if ( null !== $result || ! $post instanceof WP_Post || ! in_array( $post->post_type, Audiences::types(), true ) ) {
			return $result;
		}
		$wpdb = DB::wpdb();
		$rows = DB::rows( (string) $wpdb->prepare( "SELECT ID FROM %i WHERE post_parent = %d AND post_type = 'attachment'", $wpdb->posts, $post->ID ) );
		if ( null === $rows ) {
			return false;
		}
		foreach ( $rows as $row ) {
			$file = is_numeric( $row['ID'] ?? null ) ? get_post( (int) $row['ID'] ) : null;
			if ( ! $file instanceof WP_Post ) {
				return false;
			}
			$old = self::read( $file );
			// One that WordPress attached by itself has the mark of another content, and stays as closed as it is.
			$is_closed = null !== $old && self::UNREADABLE !== $old && ! str_starts_with( $old, "$post->ID:" );
			if ( ! $is_closed && ! self::mark( $file->ID, self::mark_for( $post, $file ) ) ) {
				return false;
			}
		}

		return $result;
	}

	/**
	 * Takes the mark away from a file that somebody has attached to something else.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $file_id ID of the file.
	 * @param mixed $after   File as it is now.
	 * @param mixed $before  File as it was.
	 */
	public static function open_moved( mixed $file_id, mixed $after = null, mixed $before = null ): void {
		if ( is_numeric( $file_id ) && $after instanceof WP_Post && $before instanceof WP_Post && $after->post_parent > 0 && $after->post_parent !== $before->post_parent ) {
			self::open( (int) $file_id );
		}
	}

	/**
	 * Takes the mark away from a file that somebody has attached to something in the media library.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $action  Whether it was attached or taken away.
	 * @param mixed $file_id ID of the file.
	 */
	public static function open_attached( mixed $action, mixed $file_id = 0 ): void {
		if ( 'attach' === $action && is_numeric( $file_id ) ) {
			self::open( (int) $file_id );
		}
	}

	/**
	 * Takes the mark away from a file.
	 *
	 * @since 0.1.0
	 *
	 * @param int $file_id ID of the file.
	 */
	private static function open( int $file_id ): void {
		delete_metadata( 'post', max( 1, $file_id ), self::MARK );
	}

	/**
	 * Notes that the REST API makes a new file of another one. It says of which only when the new one has all of its sizes, and an error before that would leave it open.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $response Answer of somebody else.
	 * @param mixed $handler  Handler of the route.
	 * @param mixed $request  Request.
	 * @return mixed The answer, unchanged.
	 */
	public static function note_edited( mixed $response, mixed $handler = array(), mixed $request = null ): mixed {
		$callback = is_array( $handler ) && is_array( $handler['callback'] ?? null ) ? $handler['callback'] : array();
		if ( $request instanceof WP_REST_Request && ( $callback[0] ?? null ) instanceof WP_REST_Attachments_Controller && 'edit_media_item' === ( $callback[1] ?? '' ) ) {
			self::$edited = is_numeric( $request['id'] ) ? (int) $request['id'] : 0;
		}

		return $response;
	}

	/**
	 * Forgets that file again.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $response Answer.
	 * @return mixed The answer, unchanged.
	 */
	public static function forget_edited( mixed $response ): mixed {
		self::$edited = 0;

		return $response;
	}

	/**
	 * Has a new file go to where the one is that it was made of.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $file_id ID of the new file.
	 */
	public static function follow_edited( mixed $file_id ): void {
		$file = self::$edited > 0 && is_numeric( $file_id ) ? get_post( (int) $file_id ) : null;
		// The request can name a post for it.
		if ( $file instanceof WP_Post && 0 === $file->post_parent ) {
			self::follow( $file->ID, self::$edited );
		}
	}

	/**
	 * Closes the cover of a sound or a video before it is stored. WordPress does not say here whose cover it is.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $values Values of the new file.
	 * @return mixed
	 */
	public static function close_cover( mixed $values ): mixed {
		if ( is_array( $values ) && array() !== Audiences::types() ) {
			$values['meta_input'] = array( self::MARK => self::COVER ) + ( is_array( $values['meta_input'] ?? null ) ? $values['meta_input'] : array() );
		}

		return $values;
	}

	/**
	 * Has the cover go to where the sound or the video is that has got it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $meta_id  Not used.
	 * @param mixed $media_id ID of the sound or the video.
	 * @param mixed $key      Name of the custom field.
	 * @param mixed $cover_id Value of the field.
	 */
	public static function follow_media( mixed $meta_id, mixed $media_id = 0, mixed $key = '', mixed $cover_id = 0 ): void {
		$cover = '_thumbnail_id' === $key && is_numeric( $cover_id ) && (int) $cover_id > 0 ? get_post( (int) $cover_id ) : null;
		if ( $cover instanceof WP_Post && is_numeric( $media_id ) && self::COVER === self::mark_of( $cover ) ) {
			self::follow( $cover->ID, (int) $media_id );
		}
	}

	/**
	 * Has the files of a content read again that comes through XML-RPC. WordPress has just attached those whose address is in the text, and leaves in the object cache that they belong to nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post Values of the post.
	 * @return mixed The values, unchanged.
	 */
	public static function forget_files( mixed $post ): mixed {
		$id = is_array( $post ) && is_numeric( $post['ID'] ?? null ) ? (int) $post['ID'] : 0;
		if ( in_array( get_post_type( $id ), Audiences::types(), true ) ) {
			$wpdb = DB::wpdb();
			$rows = DB::rows( (string) $wpdb->prepare( "SELECT ID FROM %i WHERE post_parent = %d AND post_type = 'attachment'", $wpdb->posts, $id ) );
			array_map( 'clean_post_cache', array_map( 'intval', array_filter( array_column( $rows ?? array(), 'ID' ), 'is_numeric' ) ) );
		}

		return $post;
	}

	/**
	 * Attaches a file to the content another one is attached to. If that was deleted, the file gets the same mark.
	 *
	 * @since 0.1.0
	 *
	 * @param int $file_id  ID of the file, which is attached to nothing.
	 * @param int $other_id ID of the other one.
	 */
	private static function follow( int $file_id, int $other_id ): void {
		$file  = get_post( $file_id );
		$other = get_post( $other_id );
		if ( ! $file instanceof WP_Post || ! $other instanceof WP_Post ) {
			return;
		}
		$content = Reader::content_of( $other );
		if ( null !== $content ) {
			// Marked first, so that it is not open if one of the next steps fails.
			$is_marked = null !== self::mark_of( $other );
			if ( ! self::mark( $file_id, $is_marked ? (string) self::read( $other ) : self::mark_for( $content, $file ) ) || $is_marked || ! self::attach( $file_id, $content->ID ) ) {
				return;
			}
		}
		self::open( $file_id );
	}

	/**
	 * Works out the mark for a file of a content.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $content Content.
	 * @param WP_Post $file    File.
	 * @return string
	 */
	private static function mark_for( WP_Post $content, WP_Post $file ): string {
		$is_closed = false;
		foreach ( array(
			array( Audiences::term_ids( $content->ID ), Rule_Terms::closed() ),
			array( Term_Store::term_ids( $content->ID, Senders::TAXONOMY ), Sender_Terms::closed() ),
		) as list( $terms, $closed ) ) {
			$is_closed = $is_closed || $terms instanceof WP_Error || $closed instanceof WP_Error || array() !== array_intersect( $terms, $closed );
		}

		return "$content->ID:" . ( $is_closed ? self::of_uploader( (int) $file->post_author ) : $content->post_type );
	}

	/**
	 * Stores the mark of a file.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $file_id ID of the file.
	 * @param string $mark    Mark.
	 * @return bool Whether it is stored.
	 */
	private static function mark( int $file_id, string $mark ): bool {
		// WordPress returns false as well if the same was there before.
		return false !== update_post_meta( $file_id, self::MARK, $mark ) || get_post_meta( $file_id, self::MARK, true ) === $mark;
	}

	/**
	 * Attaches a file to a content.
	 *
	 * @since 0.1.0
	 *
	 * @param int $file_id    ID of the file.
	 * @param int $content_id ID of the content.
	 * @return bool Whether it is stored.
	 */
	private static function attach( int $file_id, int $content_id ): bool {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- As `wp_delete_post()` does. `wp_update_post()` would store all of the file again, and change its date.
		if ( false === $wpdb->update( $wpdb->posts, array( 'post_parent' => $content_id ), array( 'ID' => $file_id ) ) ) {
			return false;
		}
		clean_post_cache( $file_id );

		return true;
	}
}
