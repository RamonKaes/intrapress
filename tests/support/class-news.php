<?php
/**
 * News for tests.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\News\Details;
use IntraPress\News\Post_Type;
use RuntimeException;
use WP_Error;

/**
 * Writes news items the way the plugin does: everything about an item is stored before it goes live.
 */
final class News {

	/**
	 * Adds an item, whoever is logged in.
	 *
	 * @param string               $sender  Key of the sender, or empty for none.
	 * @param string[]             $rules   Keys of the rules.
	 * @param array<string, mixed> $post    Data of the post. It is published if it says nothing else.
	 * @param Details|null         $details Whether it is urgent or pinned, and its end.
	 * @return int ID.
	 * @throws RuntimeException If anything of it is refused.
	 */
	public static function add( string $sender = 'organization', array $rules = array( 'organization' ), array $post = array(), ?Details $details = null ): int {
		$user_id = get_current_user_id();
		wp_set_current_user( 0 );
		$post   += array(
			'post_type'    => Post_Type::NAME,
			'post_title'   => 'News item',
			'post_content' => 'Text',
			'post_status'  => 'publish',
		);
		$post_id = wp_insert_post( wp_slash( array( 'post_status' => 'draft' ) + $post ) );
		$results = array(
			'' === $sender ? null : Editor::send_as( $post_id, Senders::from_key( $sender ) ),
			Editor::set( $post_id, array_map( static fn ( string $key ): Rule => Rule::from_key( $key ), $rules ) ),
		);
		( $details ?? new Details() )->store( $post_id );
		if ( 'trash' === $post['post_status'] ) {
			wp_trash_post( $post_id );
		} elseif ( 'draft' !== $post['post_status'] ) {
			// WordPress forgets the date of a draft unless it is said that somebody has chosen it.
			$date = array_intersect_key( $post, array_flip( array( 'post_date', 'post_date_gmt' ) ) );
			wp_update_post( array( 'ID' => $post_id, 'post_status' => $post['post_status'], 'edit_date' => array() !== $date ) + $date ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		}
		wp_set_current_user( $user_id );
		foreach ( $results as $result ) {
			if ( $result instanceof WP_Error ) {
				throw new RuntimeException( $result->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read by developers only.
			}
		}

		return $post_id;
	}

	/**
	 * Returns what is stored about an item: status, sender and rules.
	 *
	 * @param int $post_id ID of the item.
	 * @return array{string, string[], string[]}
	 */
	public static function stored( int $post_id ): array {
		clean_post_cache( $post_id );
		$rules = Audiences::keys( $post_id );
		natsort( $rules );

		return array( (string) get_post( $post_id )?->post_status, wp_get_object_terms( $post_id, Senders::TAXONOMY, array( 'fields' => 'slugs' ) ), array_values( $rules ) );
	}
}
