<?php
/**
 * Requests to screens and forms of WordPress.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use IntraPress\Database\DB;

defined( 'ABSPATH' ) || exit;

/**
 * Has the screens, Ajax actions and forms of WordPress answer for a content somebody does not see as for one that does not exist.
 *
 * WordPress says "does not exist" for one and "not allowed" for the other. The tables below name the parameters it takes IDs from. What is missing there is still closed by the
 * capabilities, but would tell that there is something. The leak test finds it: it calls every Ajax action WordPress knows.
 *
 * @since 0.1.0
 */
final class Requests {

	/**
	 * File the form for comments is sent to.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const COMMENT_FORM = 'wp-comments-post.php';

	/**
	 * Parameters of the screens, and of the form for comments.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, array<string, Id_Kind>>
	 */
	private const SCREENS = array(
		self::COMMENT_FORM  => array(
			'comment_post_ID' => Id_Kind::Post,
			'comment_parent'  => Id_Kind::Comment,
		),
		'post.php'          => array(
			'post'          => Id_Kind::Post,
			'post_ID'       => Id_Kind::Post,
			'_thumbnail_id' => Id_Kind::Post,
		),
		'edit.php'          => array( 'post' => Id_Kind::Post ),
		'upload.php'        => array(
			'item'          => Id_Kind::Post,
			'media'         => Id_Kind::Post,
			'found_post_id' => Id_Kind::Post,
		),
		'media.php'         => array( 'attachment_id' => Id_Kind::Post ),
		'media-upload.php'  => array( 'post_id' => Id_Kind::Post ),
		'async-upload.php'  => array(
			'attachment_id' => Id_Kind::Post,
			'post_id'       => Id_Kind::Post,
		),
		'revision.php'      => array(
			'revision' => Id_Kind::Post,
			'from'     => Id_Kind::Post,
			'to'       => Id_Kind::Post,
		),
		'comment.php'       => array(
			'c'               => Id_Kind::Comment,
			'comment_ID'      => Id_Kind::Comment,
			'comment_post_ID' => Id_Kind::Post,
		),
		'edit-comments.php' => array(
			'p'               => Id_Kind::Post,
			'delete_comments' => Id_Kind::Comment,
		),
	);

	/**
	 * Parameters of the Ajax actions that everybody means a post by.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, Id_Kind>
	 */
	private const AJAX = array(
		'post'            => Id_Kind::Post,
		'post_id'         => Id_Kind::Post,
		'post_ID'         => Id_Kind::Post,
		'postid'          => Id_Kind::Post,
		'attachment_id'   => Id_Kind::Post,
		'thumbnail_id'    => Id_Kind::Post,
		'comment_post_ID' => Id_Kind::Post,
		'comment_ID'      => Id_Kind::Comment,
	);

	/**
	 * Ajax actions of WordPress that take posts or comments, with the parameters that mean something else in other actions.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, array<string, Id_Kind>>
	 */
	private const ACTIONS = array(
		'imgedit-preview'             => array(),
		'oembed-cache'                => array(),
		'add-meta'                    => array(),
		'get-permalink'               => array(),
		'sample-permalink'            => array(),
		'inline-save'                 => array(),
		'media-create-image-subsizes' => array(),
		'upload-attachment'           => array(),
		'image-editor'                => array(),
		'set-post-thumbnail'          => array(),
		'get-post-thumbnail-html'     => array(),
		'set-attachment-thumbnail'    => array(),
		'wp-remove-post-lock'         => array(),
		'wp-fullscreen-save-post'     => array(),
		'save-attachment-order'       => array(),
		'send-attachment-to-editor'   => array(),
		'send-link-to-editor'         => array(),
		'get-revision-diffs'          => array(),
		'parse-embed'                 => array(),
		'parse-media-shortcode'       => array(),
		'replyto-comment'             => array( 'approve_parent' => Id_Kind::Comment ),
		'edit-comment'                => array(),
		'add-menu-item'               => array(),
		'delete-comment'              => array( 'id' => Id_Kind::Comment ),
		'dim-comment'                 => array( 'id' => Id_Kind::Comment ),
		'get-comments'                => array( 'p' => Id_Kind::Post ),
		'delete-post'                 => array( 'id' => Id_Kind::Post ),
		'trash-post'                  => array( 'id' => Id_Kind::Post ),
		'untrash-post'                => array( 'id' => Id_Kind::Post ),
		'delete-page'                 => array( 'id' => Id_Kind::Post ),
		'get-attachment'              => array( 'id' => Id_Kind::Post ),
		'save-attachment'             => array( 'id' => Id_Kind::Post ),
		'save-attachment-compat'      => array( 'id' => Id_Kind::Post ),
		'crop-image'                  => array( 'id' => Id_Kind::Post ),
	);

	/**
	 * Registers the hooks. They come first, since others read the request there.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'admin_init', array( self::class, 'replace' ), PHP_INT_MIN );
		add_action( 'wp_loaded', array( self::class, 'replace_in_form' ), PHP_INT_MIN );
	}

	/**
	 * Replaces the IDs in a comment that was sent from a page.
	 *
	 * @since 0.1.0
	 */
	public static function replace_in_form(): void {
		if ( self::COMMENT_FORM === ( $GLOBALS['pagenow'] ?? '' ) ) {
			self::replace();
		}
	}

	/**
	 * Replaces the IDs in the request.
	 *
	 * This changes no data and gives no right: WordPress checks the nonce and the capabilities afterwards.
	 *
	 * @since 0.1.0
	 */
	public static function replace(): void {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.DB.SlowDBQuery -- Only numbers are looked at, and nothing is done with them here.
		$screen = is_string( $GLOBALS['pagenow'] ?? null ) ? $GLOBALS['pagenow'] : '';
		$action = is_string( $_REQUEST['action'] ?? null ) ? $_REQUEST['action'] : '';
		// The organization is there without any content as well.
		if ( 'menu-quick-search' === $action && wp_doing_ajax() ) {
			self::limit_search();
		}
		if ( array() === Audiences::types() ) {
			return;
		}
		$names = self::SCREENS[ $screen ] ?? array();
		if ( wp_doing_ajax() ) {
			$names = isset( self::ACTIONS[ $action ] ) ? self::ACTIONS[ $action ] + self::AJAX : array();
		}
		foreach ( $names as $name => $kind ) {
			if ( isset( $_GET[ $name ] ) ) {
				$_GET[ $name ] = Known_Ids::in( $_GET[ $name ], $kind );
			}
			if ( isset( $_POST[ $name ] ) ) {
				$_POST[ $name ] = Known_Ids::in( $_POST[ $name ], $kind );
			}
			if ( isset( $_REQUEST[ $name ] ) ) {
				$_REQUEST[ $name ] = Known_Ids::in( $_REQUEST[ $name ], $kind );
			}
		}
		if ( 'add-menu-item' === $action && wp_doing_ajax() && is_array( $_POST['menu-item'] ?? null ) ) {
			$_POST['menu-item'] = array_map( array( self::class, 'replace_in_menu_item' ), $_POST['menu-item'] );
		}
		if ( 'send-attachment-to-editor' === $action && wp_doing_ajax() && is_array( $_POST['attachment'] ?? null ) && isset( $_POST['attachment']['id'] ) ) {
			$_POST['attachment']['id'] = Known_Ids::in( $_POST['attachment']['id'], Id_Kind::Post );
		}
		if ( in_array( $screen, array( 'edit.php', 'upload.php' ), true ) && ( isset( $_REQUEST['delete_all'] ) || isset( $_REQUEST['delete_all2'] ) ) ) {
			self::empty_trash( 'upload.php' === $screen ? 'media' : 'post' );
		}
		// phpcs:enable
	}

	/**
	 * Has the search for menus find nothing of the organization, and no content by its ID.
	 *
	 * @since 0.1.0
	 */
	private static function limit_search(): void {
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- WordPress asks for no nonce here, and nothing is done but to find less.
		$type  = is_string( $_POST['type'] ?? null ) ? $_POST['type'] : '';
		$asked = 1 === preg_match( '/quick-search-(?:posttype|taxonomy)-([a-zA-Z0-9_-]*\b)/', $type, $matches ) ? $matches[1] : ( $_POST['object_type'] ?? '' );
		if ( References::is_never_in_menus( $asked ) ) {
			unset( $_POST['type'] );
		} elseif ( 'get-post-item' === $type && is_string( $asked ) && post_type_exists( $asked ) && isset( $_POST['ID'] ) ) {
			$_POST['ID'] = Known_Ids::in( $_POST['ID'], Id_Kind::Post );
		}
		// phpcs:enable
	}

	/**
	 * Replaces the ID of the content a new menu item leads to.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $item Values of the item.
	 * @return mixed
	 */
	private static function replace_in_menu_item( mixed $item ): mixed {
		if ( is_array( $item ) && 'post_type' === ( $item['menu-item-type'] ?? '' ) && isset( $item['menu-item-object-id'] ) ) {
			$item['menu-item-object-id'] = Known_Ids::in( $item['menu-item-object-id'], Id_Kind::Post );
		}

		return $item;
	}

	/**
	 * Names the posts for "Empty Trash". WordPress would read all of them from the database and stop with a message at the first one somebody may not delete.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the parameter for a list of posts.
	 */
	private static function empty_trash( string $name ): void {
		// phpcs:disable WordPress.Security.NonceVerification -- WordPress checks the nonce of the list afterwards, which is the same for a list of posts.
		$type   = 'media' === $name ? 'attachment' : ( is_string( $_REQUEST['post_type'] ?? null ) ? sanitize_key( $_REQUEST['post_type'] ) : 'post' );
		$status = 'media' === $name ? 'trash' : ( is_string( $_REQUEST['post_status'] ?? null ) ? sanitize_key( $_REQUEST['post_status'] ) : '' );
		if ( ! Reader::concerns( array( $type ) ) || null === get_post_status_object( $status ) ) {
			return;
		}
		$wpdb = DB::wpdb();
		$rows = DB::rows( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type = %s AND post_status = %s AND ', $wpdb->posts, $type, $status ) . Reader::of( get_current_user_id() )->where( $wpdb->posts, array( $type ) ) );
		unset( $_REQUEST['delete_all'], $_REQUEST['delete_all2'], $_REQUEST['ids'] );
		$_REQUEST['action'] = 'delete';
		$_REQUEST[ $name ]  = array_map( 'intval', array_filter( array_column( $rows ?? array(), 'ID' ), 'is_numeric' ) );
		// phpcs:enable
	}
}
