<?php
/**
 * Quick edit and bulk edit of contents that are checked before they go live.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Labels;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Authors;
use IntraPress\Audience\Publication;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_Post;
use WP_Query;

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
	 * Column with the sender.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const SENDER = 'intrapress_sender';

	/**
	 * Column with the audience.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const AUDIENCE = 'intrapress_audience';

	/**
	 * Query for whose contents all names are loaded.
	 *
	 * @since 0.1.0
	 *
	 * @var WP_Query|null
	 */
	private static ?WP_Query $loaded = null;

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
		add_filter( 'manage_posts_columns', array( self::class, 'columns' ), 10, 2 );
		add_action( 'manage_posts_custom_column', array( self::class, 'show_column' ), 10, 2 );
		add_action( 'manage_pages_custom_column', array( self::class, 'show_column' ), 10, 2 );
		// After `Publication`, which has the same priority.
		add_filter( 'wp_insert_post_data', array( self::class, 'refuse_quick_edit' ), PHP_INT_MAX, 2 );
		add_filter( 'quick_edit_dropdown_authors_args', array( self::class, 'remove_authors' ) );
		add_action( 'bulk_edit_posts', array( self::class, 'count' ) );
		add_filter( 'removable_query_args', array( self::class, 'add_removable' ) );
		add_action( 'admin_notices', array( self::class, 'show_kept' ) );
	}

	/**
	 * Adds sender and audience to the columns, behind the title.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $columns Columns of WordPress; another plugin may have made something else of them.
	 * @param string $type    Post type.
	 * @return mixed
	 */
	public static function columns( mixed $columns, string $type ): mixed {
		if ( ! is_array( $columns ) || ! in_array( $type, Audiences::types(), true ) ) {
			return $columns;
		}
		$ours = array(
			self::SENDER   => __( 'Sender', 'intrapress' ),
			self::AUDIENCE => __( 'Audience', 'intrapress' ),
		);
		if ( ! in_array( $type, Senders::types(), true ) ) {
			unset( $ours[ self::SENDER ] );
		}
		$place = array_search( 'title', array_keys( $columns ), true );

		return false === $place ? $columns + $ours : array_slice( $columns, 0, $place + 1, true ) + $ours + $columns;
	}

	/**
	 * Shows a cell of our columns.
	 *
	 * @since 0.1.0
	 *
	 * @param string $column  Column.
	 * @param int    $post_id ID of the content.
	 */
	public static function show_column( string $column, int $post_id ): void {
		if ( ! in_array( $column, array( self::SENDER, self::AUDIENCE ), true ) ) {
			return;
		}
		self::load_names();
		$sender = self::SENDER === $column ? Senders::of( $post_id ) : null;
		// Who else gets it is only for those who work on it.
		$is_hidden = self::AUDIENCE === $column && ! current_user_can( 'edit_post', $post_id );
		$rules     = self::AUDIENCE === $column && ! $is_hidden ? Audiences::of( $post_id ) : array();
		$texts     = match ( true ) {
			$sender instanceof WP_Error || $rules instanceof WP_Error => array( __( 'It could not be read.', 'intrapress' ) ),
			null !== $sender => array( Senders::name( $sender ) ),
			default          => array_map( static fn ( Rule $rule ): string => $rule->label(), $rules ),
		};
		if ( array() === $texts ) {
			printf( '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">%s</span>', $is_hidden ? esc_html__( 'Only shown to those who can edit it', 'intrapress' ) : esc_html__( 'None', 'intrapress' ) );
			return;
		}
		echo implode( '<br />', array_map( 'esc_html', $texts ) );
	}

	/**
	 * Loads the names for all rows at once.
	 *
	 * @since 0.1.0
	 */
	private static function load_names(): void {
		$query = $GLOBALS['wp_query'] ?? null;
		if ( ! $query instanceof WP_Query || self::$loaded === $query ) {
			return;
		}
		self::$loaded = $query;
		$parts        = array();
		foreach ( $query->posts ?? array() as $post ) {
			$id     = $post instanceof WP_Post ? $post->ID : 0;
			$rules  = Audiences::of( $id );
			$sender = Senders::of( $id );
			array_push( $parts, ...( $rules instanceof WP_Error ? array() : $rules ) );
			if ( $sender instanceof Scope ) {
				$parts[] = $sender;
			}
		}
		$departments = array_map( static fn ( Rule|Scope $part ): int => $part instanceof Rule ? $part->department_id : ( $part->is_in_department() ? $part->id : 0 ), $parts );
		$rules       = array_filter( $parts, static fn ( Rule|Scope $part ): bool => $part instanceof Rule );
		// Regions are terms as well.
		Labels::load( $departments, array_column( $parts, 'location_id' ), array( ...array_column( $rules, 'position_id' ), ...array_column( $rules, 'region_id' ) ) );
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
