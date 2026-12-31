<?php
/**
 * Creation of the first pages of an area.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Audience\Editor;
use IntraPress\Audience\Rule;
use IntraPress\Capabilities;
use IntraPress\Database\Lock;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Makes pages of an area from suggestions, for **Info Pages > Suggested Info Pages**.
 *
 * Each one is a draft at the top level of the area and has what every new page gets, see `New_Page`. None is put below another one, or publishing one would depend on another.
 *
 * It has the lock from the look at the pages that are there to the last one it makes. So two clicks, or two people at the same moment, do not make the same page twice.
 *
 * @since 0.1.0
 */
final class Creation {

	/**
	 * Sets up what came of it.
	 *
	 * @since 0.1.0
	 *
	 * @param int[]         $created IDs of the new pages.
	 * @param int[]         $skipped IDs of pages that are there by now, one for each suggestion no page was made from.
	 * @param WP_Error|null $error   Why something was not made, or null.
	 *
	 * @phpstan-param list<int> $created
	 * @phpstan-param list<int> $skipped
	 */
	private function __construct(
		public readonly array $created = array(),
		public readonly array $skipped = array(),
		public readonly ?WP_Error $error = null,
	) {}

	/**
	 * Tells whether whoever is logged in has the right to make pages of an area. Nobody has it while the module is off. It does not ask whether the area is there and active, so that a list can have a link in each row.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area Area.
	 * @return bool
	 */
	public static function may( Scope $area ): bool {
		$right = get_post_type_object( Post_Type::NAME )?->cap->create_posts;

		return is_string( $right ) && current_user_can( $right ) && null !== Page_Set::of( $area ) && Capabilities::may_write_as( Module::Info_Pages )( $area, array() );
	}

	/**
	 * Says why whoever is logged in cannot make pages of an area.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area Area.
	 * @return WP_Error|null Null if they can.
	 */
	public static function refusal( Scope $area ): ?WP_Error {
		if ( ! self::may( $area ) ) {
			return new WP_Error( 'intrapress_cannot_create_pages', __( 'You are not allowed to create info pages for this area.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return Editor::refusal( 0, $area, null, Capabilities::may_write_as( Module::Info_Pages ), 'draft' );
	}

	/**
	 * Finds the pages of an area that are there already for each suggestion: those made from it, whatever they are called by now, and those with its title. A page somebody has written by hand has only that.
	 *
	 * It knows only pages whoever is logged in sees, and none in the Trash. Nothing tells them that there is another one.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope        $area        Area.
	 * @param Suggestion[] $suggestions Suggestions.
	 * @return array<string, list<WP_Post>> Pages by the key of the suggestion.
	 *
	 * @phpstan-param list<Suggestion> $suggestions
	 */
	public static function existing( Scope $area, array $suggestions ): array {
		$pages = Places::pages( $area );
		update_meta_cache( 'post', array_column( $pages, 'ID' ) );
		$existing = array();
		foreach ( $suggestions as $suggestion ) {
			$is_one = static fn ( WP_Post $page ): bool => get_post_meta( $page->ID, Suggestions::MARK, true ) === $suggestion->key || self::name( $page->post_title ) === self::name( $suggestion->title );

			$existing[ $suggestion->key ] = array_values( array_filter( $pages, $is_one ) );
		}

		return $existing;
	}

	/**
	 * Returns a title in the form in which two are compared. WordPress stores `&` in another way for whoever may not write HTML.
	 *
	 * @since 0.1.0
	 *
	 * @param string $title Title.
	 * @return string
	 */
	private static function name( string $title ): string {
		$name = trim( html_entity_decode( $title, ENT_QUOTES, 'UTF-8' ) );

		// WordPress runs without the extension and has a replacement for some of its functions, but not for this one. Letters such as `Ü` then have to be written alike.
		return function_exists( 'mb_strtolower' ) ? mb_strtolower( $name, 'UTF-8' ) : strtolower( $name );
	}

	/**
	 * Makes a page from each chosen suggestion.
	 *
	 * It stops at the first one that cannot be made. Those before it stay.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope    $area  Area.
	 * @param string[] $keys  Keys of the suggestions.
	 * @param array    $known IDs of the pages that whoever chose them knew of, by the key of the suggestion. With another one that is there by now, no second one is made.
	 * @return self
	 *
	 * @phpstan-param array<string, list<int>> $known
	 */
	public static function run( Scope $area, array $keys, array $known ): self {
		if ( ! Lock::take() ) {
			return new self( error: Lock::refusal() );
		}
		// A role that was withdrawn while this request waited must not count.
		Access::forget();
		try {
			// Somebody else can have made pages while this request waited, and an object cache still has the answer from before.
			array_map( 'wp_cache_set_last_changed', array( 'posts', 'terms' ) );
			$set   = Page_Set::of( $area );
			$rules = self::refusal( $area ) ?? New_Page::audience( $area, 0 );
			if ( null === $set || $rules instanceof WP_Error ) {
				return new self( error: $rules instanceof WP_Error ? $rules : null );
			}
			$chosen   = array_values( array_filter( Suggestions::of( $set ), static fn ( Suggestion $suggestion ): bool => in_array( $suggestion->key, $keys, true ) ) );
			$existing = self::existing( $area, $chosen );
			$order    = New_Page::order( $area, 0 );
			$created  = array();
			$skipped  = array();
			foreach ( $chosen as $suggestion ) {
				$new = array_values( array_diff( array_column( $existing[ $suggestion->key ], 'ID' ), $known[ $suggestion->key ] ?? array() ) );
				if ( array() !== $new ) {
					$skipped[] = $new[0];
					continue;
				}
				$id = self::add( $suggestion, $area, $rules, $order + count( $created ) );
				if ( $id instanceof WP_Error ) {
					return new self( $created, $skipped, $id );
				}
				$created[] = $id;
			}
			$is_gone = array() !== array_diff( $keys, array_column( $chosen, 'key' ) );

			return new self( $created, $skipped, $is_gone ? new WP_Error( 'intrapress_suggestion_gone', __( 'A page you have chosen is not suggested any more, so it was not created.', 'intrapress' ), array( 'status' => 404 ) ) : null );
		} finally {
			Lock::release();
		}
	}

	/**
	 * Makes a page. If its area, its audience, the responsible person or the review date cannot be stored, it is deleted again.
	 *
	 * An exception of another plugin ends the request as everywhere in WordPress, and the draft stays. Nobody knows then which site of a network is the current one, so deleting by ID could hit a content of another site.
	 *
	 * @since 0.1.0
	 *
	 * @param Suggestion  $suggestion What it begins with.
	 * @param Scope       $area       Area.
	 * @param Rule[]|null $rules      Audience, or null for none.
	 * @param int         $order      Order.
	 * @return int|WP_Error ID.
	 *
	 * @phpstan-param list<Rule>|null $rules
	 */
	private static function add( Suggestion $suggestion, Scope $area, ?array $rules, int $order ): int|WP_Error {
		$id = wp_insert_post(
			wp_slash(
				array(
					'post_type'    => Post_Type::NAME,
					'post_status'  => 'draft',
					'post_title'   => $suggestion->title,
					'post_content' => $suggestion->blocks(),
					'menu_order'   => $order,
					'meta_input'   => array( Suggestions::MARK => $suggestion->key ),
				)
			),
			true,
			// Not before it has everything, as in the REST API.
			false
		);
		if ( $id instanceof WP_Error ) {
			return $id;
		}
		$error = Editor::address( $id, $area, $rules, Capabilities::may_send_as( $id ) );
		if ( null === $error && ! ( $id > 0 && Details::of( $id )->filled()->store( $id ) ) ) {
			$error = new WP_Error( 'intrapress_not_stored', __( 'The responsible person and the review date could not be stored. Please try again.', 'intrapress' ), array( 'status' => 500 ) );
		}
		if ( null !== $error ) {
			wp_delete_post( $id, true );

			return $error;
		}
		wp_after_insert_post( $id, false, null );

		return $id;
	}
}
