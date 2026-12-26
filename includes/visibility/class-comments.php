<?php
/**
 * Comments on contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use WP_Comment;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Handles comments outside of queries: mails about them, and the tools for personal data.
 *
 * @since 0.1.0
 */
final class Comments {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'comment_notification_recipients', array( self::class, 'limit_recipients' ), PHP_INT_MAX, 2 );
		add_filter( 'comment_moderation_recipients', array( self::class, 'limit_recipients' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'complete_export' ), PHP_INT_MAX );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'complete_erasure' ), PHP_INT_MAX );
	}

	/**
	 * Sends a mail about a comment only to people who see the content. The title and the comment are in it, and the address of the site belongs to whoever set it up.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $addresses  E-mail addresses.
	 * @param mixed $comment_id ID of the comment.
	 * @return mixed
	 */
	public static function limit_recipients( mixed $addresses, mixed $comment_id = 0 ): mixed {
		$comment = is_numeric( $comment_id ) ? get_comment( (int) $comment_id ) : null;
		$post    = $comment instanceof WP_Comment && (int) $comment->comment_post_ID > 0 ? get_post( (int) $comment->comment_post_ID ) : null;
		if ( ! $post instanceof WP_Post || null === Reader::content_of( $post ) ) {
			return $addresses;
		}

		return array_values( array_filter( (array) $addresses, static fn ( mixed $address ): bool => is_string( $address ) && self::sees( $address, $post ) ) );
	}

	/**
	 * Tells whether the account with an e-mail address sees a post.
	 *
	 * @since 0.1.0
	 *
	 * @param string  $address E-mail address.
	 * @param WP_Post $post    Post.
	 * @return bool False if nobody has this address.
	 */
	private static function sees( string $address, WP_Post $post ): bool {
		$user = get_user_by( 'email', $address );

		return $user instanceof WP_User && Reader::of( $user->ID )->may_read( $post );
	}

	/**
	 * Has the export of personal data give a person all of their comments.
	 *
	 * Whoever runs it may not see each content they are on. But it is what the person wrote, and they have a right to it. The title is not in the file, and the address has only the ID in it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $exporters Exporters by name.
	 * @return mixed
	 */
	public static function complete_export( mixed $exporters ): mixed {
		if ( is_array( $exporters ) && is_array( $exporters['wordpress-comments'] ?? null ) ) {
			$exporters['wordpress-comments']['callback'] = array( self::class, 'export' );
		}

		return $exporters;
	}

	/**
	 * Has the erasure of personal data find all comments of a person. Otherwise it would say that it is done while some are left.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $erasers Erasers by name.
	 * @return mixed
	 */
	public static function complete_erasure( mixed $erasers ): mixed {
		if ( is_array( $erasers ) && is_array( $erasers['wordpress-comments'] ?? null ) ) {
			$erasers['wordpress-comments']['callback'] = array( self::class, 'erase' );
		}

		return $erasers;
	}

	/**
	 * Exports the comments of a person as WordPress does.
	 *
	 * @since 0.1.0
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page.
	 * @return mixed[]
	 */
	public static function export( string $email, int $page = 1 ): array {
		return Queries::among_all_comments( static fn (): array => wp_comments_personal_data_exporter( $email, $page ) );
	}

	/**
	 * Erases the comments of a person as WordPress does.
	 *
	 * @since 0.1.0
	 *
	 * @param string $email E-mail address.
	 * @param int    $page  Page.
	 * @return mixed[]
	 */
	public static function erase( string $email, int $page = 1 ): array {
		return Queries::among_all_comments( static fn (): array => wp_comments_personal_data_eraser( $email, $page ) );
	}
}
