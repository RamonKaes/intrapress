<?php
/**
 * Rights for a content that exists.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Publishing;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Answers whether somebody may edit, publish, approve or delete a content.
 *
 * It is the question of `Permissions\Publishing`, with the sender and all rules the content has: a changed text reaches the same people as a new one. So whoever may not write to somebody
 * cannot change either what others have written to them.
 *
 * @since 0.1.0
 */
final class Content_Rights {

	/**
	 * Tells whether somebody has a right for a content.
	 *
	 * What is out needs the right to publish as well to be changed. A content without a sender belongs to whoever wrote it as long as it is a draft, since WordPress stores the empty draft before anybody
	 * can choose, and otherwise to those with a right for the whole organization. One with several senders belongs to whoever has the right for each of them.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $user_id ID of the person.
	 * @param Right   $right   Right.
	 * @param WP_Post $content Content.
	 * @return bool False if anything could not be read, or is not known to this version.
	 */
	public static function may( int $user_id, Right $right, WP_Post $content ): bool {
		$module  = Audiences::module( $content->post_type );
		$senders = Senders::all( Term_Store::keys( $content->ID, Senders::TAXONOMY ) );
		$areas   = Areas::of_content( $content->ID, false );
		if ( null === $module || $senders instanceof WP_Error || $areas instanceof WP_Error ) {
			return false;
		}
		$is_out = Publication::is_out( self::status( $content ) );
		if ( array() === $senders && ! $is_out && $user_id === (int) $content->post_author && in_array( $right, array( Right::Edit, Right::Delete ), true ) ) {
			$created = Access::areas( $user_id, $module, Right::Create );

			return is_array( $created ) && array() !== $created;
		}
		foreach ( Right::Edit === $right && $is_out ? array( Right::Edit, Right::Publish ) : array( $right ) as $needed ) {
			foreach ( array() === $senders ? array( null ) : $senders as $sender ) {
				if ( ! self::has( $user_id, $module, $needed, $sender, $areas ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Returns the status of a content, and of one in the Trash that from before.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $content Content.
	 * @return string
	 */
	private static function status( WP_Post $content ): string {
		$before = 'trash' === $content->post_status ? get_post_meta( $content->ID, '_wp_trash_meta_status', true ) : '';

		return is_string( $before ) && '' !== $before ? $before : $content->post_status;
	}

	/**
	 * Asks for one right. As long as there is no audience, that for the sender is enough.
	 *
	 * @since 0.1.0
	 *
	 * @param int        $user_id ID of the person.
	 * @param Module     $module  Module.
	 * @param Right      $right   Right.
	 * @param Scope|null $sender  Sender, or null if there is none.
	 * @param Scope[]    $areas   Areas the content is meant for.
	 * @return bool
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	private static function has( int $user_id, Module $module, Right $right, ?Scope $sender, array $areas ): bool {
		return null === $sender
			? Access::may( $user_id, $module, $right, array( Scope::organization() ) )
			: Publishing::may( $user_id, $module, $right, $sender, array() === $areas ? array( $sender ) : $areas );
	}
}
