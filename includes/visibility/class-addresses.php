<?php
/**
 * Addresses of contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use IntraPress\Database\DB;
use WP;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps WordPress from sending somebody on to a content they do not see, or from telling by the way that there is one.
 *
 * After "not found" WordPress looks once more, past `WP_Query`: for an old address, for one that begins in the same way, for the author. A trackback leads to the post it names.
 *
 * Contents have no embeds: WordPress keeps the HTML of an embed with the post that shows it, for everybody.
 *
 * @since 0.1.0
 */
final class Addresses {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'old_slug_redirect_post_id', array( self::class, 'check_old_slug' ), PHP_INT_MAX );
		add_filter( 'pre_redirect_guess_404_permalink', array( self::class, 'guess' ) );
		add_filter( 'redirect_canonical', array( self::class, 'check_author' ), PHP_INT_MAX );
		add_filter( 'oembed_request_post_id', array( self::class, 'refuse_embed' ), PHP_INT_MAX );
		add_filter( 'oembed_discovery_links', array( self::class, 'leave_out_embed' ), PHP_INT_MAX );
		add_action( 'wp', array( self::class, 'forget_hidden' ), PHP_INT_MIN );
		add_action( 'wp', array( self::class, 'check_trackback' ) );
		add_action( 'template_redirect', array( self::class, 'keep_out_of_page_caches' ), PHP_INT_MIN );
	}

	/**
	 * Forgets the ID in the address of a page that was not found. WordPress looks it up once more to redirect somebody, and does so in another way if there is a post with it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $wp Not used.
	 */
	public static function forget_hidden( mixed $wp ): void {
		$query = $GLOBALS['wp_query'] ?? null;
		if ( ! $wp instanceof WP || ! $query instanceof WP_Query || $query->post_count > 0 || array() === Audiences::types() ) {
			return;
		}
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $name ) {
			$query->set( $name, Known_Ids::in( $query->get( $name ), Id_Kind::Post ) );
		}
	}

	/**
	 * Takes the content with an old address that whoever asks sees, instead of the first one with that address.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID WordPress found, or 0.
	 * @return mixed
	 */
	public static function check_old_slug( mixed $post_id ): mixed {
		if ( ! is_numeric( $post_id ) || ! Single::is_hidden( (int) $post_id ) ) {
			return $post_id;
		}
		$query = array(
			'post_type'      => get_post_type( (int) $post_id ),
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'year'           => get_query_var( 'year' ),
			'monthnum'       => get_query_var( 'monthnum' ),
			'day'            => get_query_var( 'day' ),
			// phpcs:ignore WordPress.DB.SlowDBQuery -- WordPress asks the same, for one address that was not found.
			'meta_query'     => array(
				array(
					'key'   => '_wp_old_slug',
					'value' => get_query_var( 'name' ),
				),
			),
		);

		return ( new WP_Query( $query ) )->posts[0] ?? 0;
	}

	/**
	 * Guesses the address somebody meant among the posts they see. It asks as `redirect_guess_404_permalink()` does, which takes the first one of all.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $address Guess of somebody else, or null.
	 * @return mixed
	 */
	public static function guess( mixed $address ): mixed {
		$types = array_values( array_filter( get_post_types( array( 'exclude_from_search' => false ) ), 'is_post_type_viewable' ) );
		$asked = array_filter( (array) get_query_var( 'post_type' ), static fn ( mixed $type ): bool => is_string( $type ) && '' !== $type );
		$types = array() === $asked ? $types : array_values( array_intersect( $types, $asked ) );
		$name  = get_query_var( 'name' );
		if ( null !== $address || ! is_string( $name ) || '' === $name || ! Reader::concerns( $types ) || array() === $types ) {
			return $address;
		}
		$wpdb     = DB::wpdb();
		$statuses = array_values( array_filter( get_post_stati(), 'is_post_status_viewable' ) );
		/** This filter is documented in wp-includes/canonical.php */
		$is_strict = true === (bool) apply_filters( 'strict_redirect_guess_404_permalink', false ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each type and status.
		$sql = (string) $wpdb->prepare( 'SELECT ID FROM %i WHERE post_name LIKE %s AND post_type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) AND post_status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )', $wpdb->posts, $wpdb->esc_like( $name ) . ( $is_strict ? '' : '%' ), ...$types, ...$statuses );
		foreach ( array(
			'year'     => 'YEAR',
			'monthnum' => 'MONTH',
			'day'      => 'DAYOFMONTH',
		) as $variable => $function ) {
			$value = get_query_var( $variable );
			$sql  .= is_numeric( $value ) && $value > 0 ? $wpdb->prepare( " AND $function( post_date ) = %d", $value ) : ''; // phpcs:ignore WordPress.DB.PreparedSQL -- One of three words.
		}
		$rows    = DB::rows( "$sql AND " . Reader::of( get_current_user_id() )->where( $wpdb->posts ) . ' LIMIT 1' );
		$post_id = is_numeric( $rows[0]['ID'] ?? null ) ? (int) $rows[0]['ID'] : 0;
		if ( 0 === $post_id ) {
			return false;
		}
		$feed = get_query_var( 'feed' );
		$page = get_query_var( 'page' );
		if ( is_string( $feed ) && '' !== $feed ) {
			return get_post_comments_feed_link( $post_id, $feed );
		}

		return is_numeric( $page ) && $page > 1 ? trailingslashit( (string) get_permalink( $post_id ) ) . user_trailingslashit( (string) $page, 'single_paged' ) : get_permalink( $post_id );
	}

	/**
	 * Leads from `?author=1` to the page of the author only if there is something of them to see. WordPress does so as soon as they published anything.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $address Address WordPress wants to redirect to.
	 * @return mixed
	 */
	public static function check_author( mixed $address ): mixed {
		$author = get_query_var( 'author' );
		// phpcs:ignore WordPress.Security.NonceVerification -- As WordPress asks before it redirects.
		if ( ! is_author() || empty( $_GET['author'] ) || ! is_numeric( $author ) || array() === Audiences::types() ) {
			return $address;
		}
		$wpdb = DB::wpdb();
		$rows = DB::rows( $wpdb->prepare( "SELECT ID FROM %i WHERE post_author = %d AND post_status = 'publish' AND ", $wpdb->posts, $author ) . Reader::of( get_current_user_id() )->where( $wpdb->posts ) . ' LIMIT 1' );

		return null === $rows || array() === $rows ? false : $address;
	}

	/**
	 * Refuses the data for an embed of a content. An ID of 0 would mean the post that is shown at the moment.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID of the post, or 0.
	 * @return mixed
	 */
	public static function refuse_embed( mixed $post_id ): mixed {
		$post = is_numeric( $post_id ) ? get_post( (int) $post_id ) : null;

		return $post instanceof WP_Post && null !== Reader::content_of( $post ) ? Known_Ids::NONE : $post_id;
	}

	/**
	 * Leaves the links to the embed out of the page of a content.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html Links.
	 * @return mixed
	 */
	public static function leave_out_embed( mixed $html ): mixed {
		$post = get_queried_object();

		return $post instanceof WP_Post && null !== Reader::content_of( $post ) ? '' : $html;
	}

	/**
	 * Has a trackback to a content somebody does not see end as one to a post that does not exist.
	 *
	 * `wp-trackback.php` takes the ID from the address by itself, and answers as to somebody without a login.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $wp Not used.
	 */
	public static function check_trackback( mixed $wp ): void {
		if ( ! $wp instanceof WP || ! is_trackback() || array() === Audiences::types() ) {
			return;
		}
		// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Only a number is looked at, and it is written back.
		if ( isset( $_GET['tb_id'] ) ) {
			$_GET['tb_id'] = Known_Ids::in( $_GET['tb_id'], Id_Kind::Post, Reader::nobody() );
		}
		$address = $_SERVER['REQUEST_URI'] ?? '';
		$parts   = explode( '/', is_string( $address ) ? $address : '' );
		if ( Known_Ids::NONE === Known_Ids::post( (int) array_pop( $parts ), Reader::nobody() ) ) {
			$_SERVER['REQUEST_URI'] = implode( '/', $parts ) . '/' . Known_Ids::NONE;
		}
		// phpcs:enable
	}

	/**
	 * Asks plugins that keep whole pages not to keep one that somebody saw after their login. The headers of WordPress say the same to browsers and proxies.
	 *
	 * @since 0.1.0
	 */
	public static function keep_out_of_page_caches(): void {
		if ( self::is_for_one_person() && ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- The name the caching plugins agreed on.
		}
	}

	/**
	 * Tells whether a page can say something that only whoever asked for it may read.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public static function is_for_one_person(): bool {
		return is_user_logged_in() && array() !== Audiences::types();
	}
}
