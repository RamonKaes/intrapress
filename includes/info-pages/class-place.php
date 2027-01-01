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
use IntraPress\Database\DB;
use IntraPress\Visibility\Tree_Changes;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Says below which page another one can stand: a page and the one above it have the same area, since readers go through the pages area by area.
 *
 * A page without an area is no page of another area. An import has the pages before anybody has given them one, and the tree has to stay meanwhile.
 *
 * What stands above and below a page that gets another area is put right by `Audience\Editor` with `Tree_Changes::settle()`, in the same step.
 *
 * @since 0.1.0
 */
final class Place {

	/**
	 * Registers the hook.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// After area and audience are stored, on every way.
		add_action( 'wp_after_insert_post', array( self::class, 'repair' ), 10, 2 );
		add_action( 'after_delete_post', array( self::class, 'close_gap' ), 10, 2 );
	}

	/**
	 * Puts right what a request has left behind that died after it had stored another area for the page.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id Not used.
	 * @param mixed $post    Page that was saved, or another post.
	 */
	public static function repair( mixed $post_id, mixed $post = null ): void {
		if ( ! $post instanceof WP_Post || Post_Type::NAME !== $post->post_type ) {
			return;
		}
		$wpdb = DB::wpdb();
		$rows = DB::rows(
			(string) $wpdb->prepare(
				'SELECT other.ID FROM %i AS page
				INNER JOIN %i AS other ON other.post_type = page.post_type AND ( other.ID = page.post_parent OR other.post_parent = page.ID )
				INNER JOIN %i AS own ON own.object_id = page.ID
				INNER JOIN %i AS own_kind ON own_kind.term_taxonomy_id = own.term_taxonomy_id AND own_kind.taxonomy = %s
				INNER JOIN %i AS theirs ON theirs.object_id = other.ID AND theirs.term_taxonomy_id <> own.term_taxonomy_id
				INNER JOIN %i AS their_kind ON their_kind.term_taxonomy_id = theirs.term_taxonomy_id AND their_kind.taxonomy = %s
				WHERE page.ID = %d LIMIT 1',
				$wpdb->posts,
				$wpdb->posts,
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				Senders::TAXONOMY,
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				Senders::TAXONOMY,
				$post->ID
			)
		);
		if ( array() !== ( $rows ?? array() ) ) {
			Tree_Changes::repair( $post->ID );
		}
	}

	/**
	 * Looks at what WordPress has moved up from below a deleted page. If that had no area, pages of two areas can meet now.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id Not used.
	 * @param mixed $post    Page that was deleted, or another post.
	 */
	public static function close_gap( mixed $post_id, mixed $post = null ): void {
		if ( $post instanceof WP_Post && Post_Type::NAME === $post->post_type && $post->post_parent > 0 ) {
			self::repair( $post->post_parent, get_post( $post->post_parent ) );
		}
	}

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
	 * Says why a page with an area cannot stand below another page. One that is not there is a matter of WordPress: an import can bring it later.
	 *
	 * @since 0.1.0
	 *
	 * @param string[]|WP_Error $area  Keys of the area of the page. There is one, or none yet.
	 * @param int               $above ID of the one above.
	 * @return WP_Error|null With the status 500 if it is not known, since one of them has several areas, or one this version does not know.
	 *
	 * @phpstan-param list<string>|WP_Error $area
	 */
	public static function refusal( array|WP_Error $area, int $above ): ?WP_Error {
		$type = get_post_type( $above );
		if ( Post_Type::NAME !== $type ) {
			return false === $type ? null : self::refuse( __( 'An info page can only stand below another info page.', 'intrapress' ) );
		}
		$areas = array();
		foreach ( array( $area, Term_Store::stored( $above, Senders::TAXONOMY ) ) as $keys ) {
			$known = $keys instanceof WP_Error ? $keys : Senders::from_keys( $keys );
			if ( $known instanceof WP_Error ) {
				return array() === $areas || 'intrapress_sender_several' !== $known->get_error_code() ? $known
					: new WP_Error( 'intrapress_sender_several', __( 'Several areas are stored for the page above. Nothing can be put below it until one of them is chosen there.', 'intrapress' ), array( 'status' => 409 ) );
			}
			$areas[] = $known;
		}
		list( $own, $other ) = $areas;

		return null === $own || null === $other || $own->equals( $other ) ? null
			: self::refuse( __( 'The page above belongs to another area. Choose one of the same area, or none.', 'intrapress' ) );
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
