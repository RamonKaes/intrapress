<?php
/**
 * Quick edit and bulk edit of contents that are checked before they go live.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Audience\Authors;
use IntraPress\Audience\Publication;

defined( 'ABSPATH' ) || exit;

/**
 * Says in the list of contents why something was not published. `Publication` refuses it, and WordPress would show the list as if nothing had happened.
 *
 * @since 0.1.0
 */
final class Content_List {

	/**
	 * Parameter of the address with the number of contents that kept their status.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const KEPT = 'intrapress_status_kept';

	/**
	 * Number of contents that kept their status in this request.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private static int $kept = 0;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// After `Publication`, which has the same priority.
		add_filter( 'wp_insert_post_data', array( self::class, 'refuse_quick_edit' ), PHP_INT_MAX, 2 );
		add_filter( 'quick_edit_dropdown_authors_args', array( self::class, 'remove_authors' ) );
		add_action( 'bulk_edit_posts', array( self::class, 'count' ) );
		add_filter( 'removable_query_args', array( self::class, 'add_removable' ) );
		add_action( 'admin_notices', array( self::class, 'show_kept' ) );
	}

	/**
	 * Stops quick edit before anything is stored, and says why. WordPress shows the text below the fields, and nothing that was typed is lost.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data    Slashed data of the post.
	 * @param mixed $postarr Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public static function refuse_quick_edit( mixed $data, mixed $postarr ): mixed {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- WordPress has checked the nonce, and the name is only compared.
		if ( ! wp_doing_ajax() || 'inline-save' !== ( $_POST['action'] ?? '' ) ) {
			return $data;
		}
		$id    = is_array( $postarr ) && is_numeric( $postarr['ID'] ?? null ) ? (int) $postarr['ID'] : 0;
		$error = $id > 0 ? Publication::refusal_of( $id ) : null;
		if ( null !== $error ) {
			wp_die( esc_html( $error->get_error_message() ) );
		}
		if ( Publication::has_kept_title( $id ) ) {
			wp_die( esc_html__( 'What is published needs a title.', 'intrapress' ) );
		}

		return $data;
	}

	/**
	 * Takes the list of authors out of quick edit and bulk edit for whoever may not choose another one. WordPress shows none if there is nobody in it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $arguments Arguments of `wp_dropdown_users()`.
	 * @return mixed
	 */
	public static function remove_authors( mixed $arguments ): mixed {
		if ( is_array( $arguments ) && ! Authors::may_choose( get_current_screen()->post_type ?? '' ) ) {
			$arguments['include'] = array( 0 );
		}

		return $arguments;
	}

	/**
	 * Counts the contents that kept their status when several were changed.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $updated IDs of the contents.
	 */
	public static function count( mixed $updated ): void {
		$ids        = is_array( $updated ) ? array_filter( $updated, 'is_int' ) : array();
		self::$kept = count( array_filter( $ids, static fn ( int $id ): bool => null !== Publication::refusal_of( $id ) ) );
		if ( self::$kept > 0 ) {
			add_filter( 'wp_redirect', array( self::class, 'add_kept' ) );
		}
	}

	/**
	 * Hands the number on to the next page.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $location Address.
	 * @return mixed
	 */
	public static function add_kept( mixed $location ): mixed {
		if ( ! is_string( $location ) ) {
			return $location;
		}
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		$updated = is_numeric( $query['updated'] ?? null ) ? (int) $query['updated'] : 0;

		return add_query_arg(
			array(
				self::KEPT => self::$kept,
				'updated'  => max( 0, $updated - self::$kept ),
			),
			$location
		);
	}

	/**
	 * Lets WordPress take the number out of the address after it was shown.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $names Names of parameters.
	 * @return mixed
	 */
	public static function add_removable( mixed $names ): mixed {
		return is_array( $names ) ? array( ...$names, self::KEPT ) : $names;
	}

	/**
	 * Says how many contents kept their status.
	 *
	 * @since 0.1.0
	 */
	public static function show_kept(): void {
		$screen = get_current_screen();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; only a number counts.
		$kept = is_string( $_GET[ self::KEPT ] ?? null ) ? absint( $_GET[ self::KEPT ] ) : 0;
		if ( $kept < 1 || 'edit' !== $screen?->base || ! Publication::concerns( $screen->post_type ) ) {
			return;
		}
		/* translators: %s: number of contents. */
		$text = sprintf( _n( '%s kept its status. Open it to see what is missing before it can be published.', '%s kept their status. Open them to see what is missing before they can be published.', $kept, 'intrapress' ), number_format_i18n( $kept ) );
		wp_admin_notice( esc_html( $text ), array( 'type' => 'warning' ) );
	}
}
