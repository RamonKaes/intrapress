<?php
/**
 * Requests with XML-RPC.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Has a method of XML-RPC answer for a content somebody does not see as for one that does not exist.
 *
 * Each method logs in by itself, after it was called. So the IDs are replaced for the person whose username is sent along. If the password is wrong, nobody gets an answer
 * at all, and what somebody may read or change is still decided by the capabilities of whoever is logged in then.
 *
 * @since 0.1.0
 */
final class XMLRPC_Requests {

	/**
	 * Methods of the server with the place of the username and those of the IDs. A text after the place is the name of a value in a structure.
	 *
	 * They are called by other names, some by more than one.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, array{int|null, list<array{int, string, Id_Kind}>}>
	 */
	private const METHODS = array(
		'wp_getPost'           => array( 1, array( array( 3, '', Id_Kind::Post ) ) ),
		'wp_newPost'           => array( 1, array( array( 3, 'post_parent', Id_Kind::Post ), array( 3, 'post_thumbnail', Id_Kind::Post ) ) ),
		'wp_editPost'          => array( 1, array( array( 3, '', Id_Kind::Post ), array( 4, 'post_parent', Id_Kind::Post ), array( 4, 'post_thumbnail', Id_Kind::Post ) ) ),
		'wp_deletePost'        => array( 1, array( array( 3, '', Id_Kind::Post ) ) ),
		'wp_getRevisions'      => array( 1, array( array( 3, '', Id_Kind::Post ) ) ),
		'wp_restoreRevision'   => array( 1, array( array( 3, '', Id_Kind::Post ) ) ),
		'wp_getMediaItem'      => array( 1, array( array( 3, '', Id_Kind::Post ) ) ),
		'wp_getMediaLibrary'   => array( 1, array( array( 3, 'parent_id', Id_Kind::Post ) ) ),
		'wp_getPage'           => array( 2, array( array( 1, '', Id_Kind::Post ) ) ),
		'wp_newPage'           => array( 1, array( array( 3, 'wp_page_parent_id', Id_Kind::Post ) ) ),
		'wp_editPage'          => array( 2, array( array( 1, '', Id_Kind::Post ), array( 4, 'wp_page_parent_id', Id_Kind::Post ) ) ),
		'wp_deletePage'        => array( 1, array( array( 3, '', Id_Kind::Post ) ) ),
		'wp_getCommentCount'   => array( 1, array( array( 3, '', Id_Kind::Post ) ) ),
		'wp_getComments'       => array( 1, array( array( 3, 'post_id', Id_Kind::Post ) ) ),
		'wp_getComment'        => array( 1, array( array( 3, '', Id_Kind::Comment ) ) ),
		'wp_editComment'       => array( 1, array( array( 3, '', Id_Kind::Comment ) ) ),
		'wp_deleteComment'     => array( 1, array( array( 3, '', Id_Kind::Comment ) ) ),
		'wp_newComment'        => array( 1, array( array( 3, '', Id_Kind::Post ), array( 4, 'comment_parent', Id_Kind::Comment ) ) ),
		'blogger_getPost'      => array( 2, array( array( 1, '', Id_Kind::Post ) ) ),
		'blogger_editPost'     => array( 2, array( array( 1, '', Id_Kind::Post ) ) ),
		'blogger_deletePost'   => array( 2, array( array( 1, '', Id_Kind::Post ) ) ),
		'mw_getPost'           => array( 1, array( array( 0, '', Id_Kind::Post ) ) ),
		'mw_newPost'           => array( 1, array( array( 3, 'wp_page_parent_id', Id_Kind::Post ), array( 3, 'wp_post_thumbnail', Id_Kind::Post ) ) ),
		'mw_editPost'          => array( 1, array( array( 0, '', Id_Kind::Post ), array( 3, 'wp_page_parent_id', Id_Kind::Post ), array( 3, 'wp_post_thumbnail', Id_Kind::Post ) ) ),
		'mt_getPostCategories' => array( 1, array( array( 0, '', Id_Kind::Post ) ) ),
		'mt_setPostCategories' => array( 1, array( array( 0, '', Id_Kind::Post ) ) ),
		'mt_publishPost'       => array( 1, array( array( 0, '', Id_Kind::Post ) ) ),
		'mt_getTrackbackPings' => array( null, array( array( 0, '', Id_Kind::Post ) ) ),
	);

	/**
	 * Registers the hook.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'xmlrpc_methods', array( self::class, 'wrap' ), PHP_INT_MAX );
	}

	/**
	 * Puts a step before the methods of WordPress that take an ID.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $methods Name of each method to what it calls.
	 * @return mixed
	 */
	public static function wrap( mixed $methods ): mixed {
		if ( ! is_array( $methods ) || array() === Audiences::types() ) {
			return $methods;
		}
		foreach ( $methods as $name => $method ) {
			// Another plugin that answers itself asks for the rights itself.
			if ( is_string( $method ) && str_starts_with( $method, 'this:' ) && isset( self::METHODS[ substr( $method, 5 ) ] ) ) {
				$methods[ $name ] = array( new XMLRPC_Method( substr( $method, 5 ) ), 'call' );
			}
		}

		return $methods;
	}

	/**
	 * Replaces the IDs among the arguments of a method.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name      Name of the method of the server.
	 * @param mixed  $arguments Arguments, a list or a single value.
	 * @return mixed
	 */
	public static function replace( string $name, mixed $arguments ): mixed {
		list( $login, $places ) = self::METHODS[ $name ] ?? array( null, array() );
		// WordPress hands over the only argument without a list around it.
		$given  = is_array( $arguments ) ? $arguments : array( $arguments );
		$user   = null !== $login && is_string( $given[ $login ] ?? null ) ? self::user( wp_unslash( $given[ $login ] ) ) : null;
		$reader = $user instanceof WP_User ? Reader::of( $user->ID ) : Reader::nobody();
		foreach ( $places as list( $index, $key, $kind ) ) {
			if ( ! isset( $given[ $index ] ) ) {
				continue;
			}
			if ( '' === $key ) {
				$given[ $index ] = Known_Ids::in( $given[ $index ], $kind, $reader );
			} elseif ( is_array( $given[ $index ] ) && isset( $given[ $index ][ $key ] ) ) {
				$given[ $index ][ $key ] = Known_Ids::in( $given[ $index ][ $key ], $kind, $reader );
			}
		}

		return is_array( $arguments ) ? $given : ( $given[0] ?? $arguments );
	}

	/**
	 * Returns the account of a username or an e-mail address, as WordPress takes both for a login.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Username or address.
	 * @return WP_User|null
	 */
	private static function user( string $name ): ?WP_User {
		$user = get_user_by( 'login', $name );
		if ( false === $user && is_email( $name ) ) {
			$user = get_user_by( 'email', $name );
		}

		return $user instanceof WP_User ? $user : null;
	}
}
