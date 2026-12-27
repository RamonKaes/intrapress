<?php
/**
 * IDs somebody may know.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use WP_Comment;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the ID of a post or comment somebody does not see into one that cannot exist, before WordPress looks at it.
 *
 * WordPress answers differently for a post that does not exist and for one somebody may not read or change: another text, another status, another order of the checks. Whoever tries numbers
 * would learn which ones are taken. With this ID WordPress gives its own answer for a missing one in both cases, and nobody has to know all the places where it differs. An ID that does
 * not exist is replaced as well, so that the two are the same everywhere.
 *
 * @since 0.1.0
 */
final class Known_Ids {

	/**
	 * ID that no post and no comment has.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const NONE = PHP_INT_MAX;

	/**
	 * Returns the ID of a post, or `NONE`.
	 *
	 * @since 0.1.0
	 *
	 * @param int         $id     ID.
	 * @param Reader|null $reader Reader, or null for whoever is logged in.
	 * @return int
	 */
	public static function post( int $id, ?Reader $reader = null ): int {
		if ( $id < 1 ) {
			return $id;
		}
		$post = get_post( $id );

		return $post instanceof WP_Post && ( $reader ?? Reader::of( get_current_user_id() ) )->may_read( $post ) ? $id : self::NONE;
	}

	/**
	 * Returns the ID of a comment, or `NONE` for one on a post somebody does not see.
	 *
	 * @since 0.1.0
	 *
	 * @param int         $id     ID.
	 * @param Reader|null $reader Reader, or null for whoever is logged in.
	 * @return int
	 */
	public static function comment( int $id, ?Reader $reader = null ): int {
		if ( $id < 1 ) {
			return $id;
		}
		$comment = get_comment( $id );
		// WordPress takes 0 for the post of the loop.
		$post = $comment instanceof WP_Comment && (int) $comment->comment_post_ID > 0 ? get_post( (int) $comment->comment_post_ID ) : null;

		return $comment instanceof WP_Comment && ( null === $post || ( $reader ?? Reader::of( get_current_user_id() ) )->may_read( $post ) ) ? $id : self::NONE;
	}

	/**
	 * Replaces the IDs in a value of a request: a number, a text with one or with several, or a list.
	 *
	 * WordPress reads `5x` as 5 in most places, and -5 as well in some.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed       $value  Value.
	 * @param Id_Kind     $kind   What the IDs are of.
	 * @param Reader|null $reader Reader, or null for whoever is logged in.
	 * @return mixed The same value if there is nothing to replace.
	 */
	public static function in( mixed $value, Id_Kind $kind, ?Reader $reader = null ): mixed {
		if ( is_array( $value ) ) {
			return array_map( static fn ( mixed $part ): mixed => self::in( $part, $kind, $reader ), $value );
		}
		if ( ! is_scalar( $value ) ) {
			return $value;
		}
		$parts = is_string( $value ) ? wp_parse_list( $value ) : array();
		if ( count( $parts ) > 1 ) {
			$known = array_map( static fn ( string $part ): string => (string) self::known( $part, $kind, $reader ), $parts );

			return $known === $parts ? $value : implode( ',', $known );
		}

		return self::known( $value, $kind, $reader );
	}

	/**
	 * Replaces a single ID.
	 *
	 * @since 0.1.0
	 *
	 * @param bool|float|int|string $value  Value.
	 * @param Id_Kind               $kind   What it is the ID of.
	 * @param Reader|null           $reader Reader, or null for whoever is logged in.
	 * @return bool|float|int|string
	 */
	private static function known( bool|float|int|string $value, Id_Kind $kind, ?Reader $reader ): bool|float|int|string {
		if ( Id_Kind::Picture === $kind && is_numeric( $value ) && -1 === (int) $value ) {
			return $value;
		}
		$id    = absint( $value );
		$known = Id_Kind::Comment === $kind ? self::comment( $id, $reader ) : self::post( $id, $reader );

		return $known === $id ? $value : $known;
	}
}
