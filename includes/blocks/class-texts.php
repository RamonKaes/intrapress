<?php
/**
 * What stands beside a news item for its readers.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Membership;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\News\Channels;
use IntraPress\News\Details;
use IntraPress\News\Post_Type;
use IntraPress\Visibility\Reader;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Says in words who sends an item, for whom it is, whether it is urgent, until when it is current and in which channels it stands. The blocks, the shortcode and the pages of classic themes show the same.
 *
 * Whoever does not see the item gets no word of it. The texts are not escaped.
 *
 * @since 0.1.0
 */
final class Texts {

	/**
	 * Returns a content if the current user sees it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed    $post_id ID.
	 * @param string[] $types   Post types that are asked for.
	 * @return WP_Post|null
	 */
	public static function readable( mixed $post_id, array $types ): ?WP_Post {
		$post = is_numeric( $post_id ) && (int) $post_id > 0 ? get_post( (int) $post_id ) : null;

		return $post instanceof WP_Post && in_array( $post->post_type, $types, true ) && Reader::of( get_current_user_id() )->may_read( $post ) ? $post : null;
	}

	/**
	 * Returns the name of the sender.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id   ID of the content.
	 * @param bool  $has_label Whether to say what it is. A sender and an audience are areas both, so the name alone does not say which of them is meant.
	 * @return string Empty if there is none, as in a draft.
	 */
	public static function sender( mixed $post_id, bool $has_label = true ): string {
		$post   = self::readable( $post_id, Senders::types() );
		$sender = null === $post ? null : Senders::of( $post->ID );
		if ( null === $sender ) {
			return '';
		}
		$name = Senders::name( $sender instanceof WP_Error ? null : $sender );

		/* translators: %s: name of the area in whose name a news item is written, such as "Sales, Hamburg". */
		return $has_label ? sprintf( __( 'From: %s', 'intrapress' ), $name ) : $name;
	}

	/**
	 * Returns for whom a content is meant. Readers get the rules that apply to themselves: who else gets it is not their business. Whoever may edit it gets all of them.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id   ID of the content.
	 * @param bool  $has_label Whether to say what it is.
	 * @return string Empty for somebody who sees it for another reason.
	 */
	public static function audience( mixed $post_id, bool $has_label = true ): string {
		$post  = self::readable( $post_id, Audiences::types() );
		$rules = null === $post ? array() : Audiences::of( $post->ID );
		if ( null === $post || $rules instanceof WP_Error ) {
			return '';
		}
		if ( ! current_user_can( 'edit_post', $post->ID ) ) {
			$reasons = Membership::reasons( get_current_user_id(), $rules );
			$rules   = $reasons instanceof WP_Error ? array() : array_column( $reasons, 'rule' );
		}
		// The names of an area can have commas in them.
		$name = implode( '; ', array_unique( array_map( static fn ( Rule $rule ): string => $rule->text(), $rules ) ) );

		/* translators: %s: for whom a news item is meant, such as "Sales with sub-departments at Hamburg". */
		return '' === $name || ! $has_label ? $name : sprintf( __( 'For: %s', 'intrapress' ), $name );
	}

	/**
	 * Returns the mark of an item that is urgent now.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID of the item.
	 * @return string Empty for all others.
	 */
	public static function urgent( mixed $post_id ): string {
		$post = self::readable( $post_id, array( Post_Type::NAME ) );

		return null !== $post && Details::of( $post->ID )->is_urgent_at( time() ) ? __( 'Urgent', 'intrapress' ) : '';
	}

	/**
	 * Returns until when an item is current. Whoever finds an old one by search has to see that it does not hold any more.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID of the item.
	 * @return string Empty for one without an end.
	 */
	public static function end( mixed $post_id ): string {
		$post    = self::readable( $post_id, array( Post_Type::NAME ) );
		$details = null === $post ? new Details() : Details::of( $post->ID );
		$time    = null === $details->end ? false : strtotime( $details->end . ' UTC' );
		if ( false === $time ) {
			return '';
		}
		$format = static fn ( mixed $chosen ): string => (string) wp_date( is_string( $chosen ) ? $chosen : 'Y-m-d H:i', $time );

		return sprintf(
			$details->is_over_at( time() )
				/* translators: 1: date, 2: time. */
				? __( 'No longer current since %1$s, %2$s', 'intrapress' )
				/* translators: 1: date, 2: time. */
				: __( 'Current until %1$s, %2$s', 'intrapress' ),
			$format( get_option( 'date_format' ) ),
			$format( get_option( 'time_format' ) )
		);
	}

	/**
	 * Returns the names of the channels of an item.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id   ID of the item.
	 * @param bool  $has_label Whether to say what it is. Without that the names look like more of the audience.
	 * @return string Empty if it stands in none, or if the site has none.
	 */
	public static function channels( mixed $post_id, bool $has_label = true ): string {
		$post  = self::readable( $post_id, array( Post_Type::NAME ) );
		$names = null === $post ? '' : implode( wp_get_list_item_separator(), Channels::names_of( $post->ID ) );

		/* translators: %s: names of the channels in which a news item stands, such as "IT Notices, Staff Magazine". */
		return '' === $names || ! $has_label ? $names : sprintf( __( 'Channels: %s', 'intrapress' ), $names );
	}
}
