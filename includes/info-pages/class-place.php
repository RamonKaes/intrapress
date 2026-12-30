<?php
/**
 * Where an info page can stand.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says below which page another one can stand: a page and the one above it have the same area, since readers go through the pages area by area.
 *
 * A page without an area is no page of another area. An import has the pages before anybody has given them one, and the tree has to stay meanwhile.
 *
 * @since 0.1.0
 */
final class Place {

	/**
	 * Says why a page cannot stand below another one, for `Tree_Changes`.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the page, 0 for a new one, which has no area yet.
	 * @param int $above   ID of the one above.
	 * @return WP_Error|null
	 */
	public static function check( int $post_id, int $above ): ?WP_Error {
		return self::refusal( $post_id > 0 ? Term_Store::stored( $post_id, Senders::TAXONOMY ) : array(), $above );
	}

	/**
	 * Says why a page with an area cannot stand below another page.
	 *
	 * @since 0.1.0
	 *
	 * @param string[]|WP_Error $area  Keys of the area of the page. There is one, or none yet; with more nobody knows where it belongs.
	 * @param int               $above ID of the one above.
	 * @return WP_Error|null
	 *
	 * @phpstan-param list<string>|WP_Error $area
	 */
	public static function refusal( array|WP_Error $area, int $above ): ?WP_Error {
		if ( Post_Type::NAME !== get_post_type( $above ) ) {
			return self::refuse( __( 'An info page can only stand below another info page.', 'intrapress' ) );
		}
		$other = Term_Store::stored( $above, Senders::TAXONOMY );

		return match ( true ) {
			$area instanceof WP_Error             => $area,
			$other instanceof WP_Error            => $other,
			array() === $area, array() === $other => null,
			array( $area[0] ) === $area && $other === $area => null,
			default                               => self::refuse( __( 'The page above belongs to another area. Choose one of the same area, or none.', 'intrapress' ) ),
		};
	}

	/**
	 * Returns a refusal.
	 *
	 * @since 0.1.0
	 *
	 * @param string $reason Reason, a whole sentence.
	 * @return WP_Error
	 */
	private static function refuse( string $reason ): WP_Error {
		return new WP_Error(
			'intrapress_parent_refused',
			$reason,
			array(
				'status' => 400,
				'params' => array( 'parent' => $reason ),
			)
		);
	}
}
