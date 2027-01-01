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
use IntraPress\Audience\Publication;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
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
	 * Parameter of the address with the number of contents of which nothing was stored, since another plugin wanted to change their type.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const SAME_TYPE = 'intrapress_type_kept';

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
	 * IDs of the rows a table is about to show, or null if the query has them.
	 *
	 * @since 0.1.0
	 *
	 * @var int[]|null
	 */
	private static ?array $rows = null;

	/**
	 * Numbers of contents that were not changed as somebody wanted in this request, by the parameters of the address.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, int>
	 */
	private static array $kept = array();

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
	public static function columns( mixed $columns, string $type = '' ): mixed {
		if ( ! is_array( $columns ) || ! in_array( $type, Audiences::types(), true ) ) {
			return $columns;
		}
		$ours = array(
			self::SENDER   => Senders::label( $type, 'sender' ),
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
	public static function show_column( string $column = '', int $post_id = 0 ): void {
		if ( ! in_array( $column, array( self::SENDER, self::AUDIENCE ), true ) ) {
			return;
		}
		self::load_names();
		$sender = self::SENDER === $column ? Senders::of( $post_id ) : null;
		// Who else gets it is only for those who work on it.
		$is_hidden = self::AUDIENCE === $column && ! current_user_can( 'edit_post', $post_id );
		$rules     = self::AUDIENCE === $column && ! $is_hidden ? Audiences::of( $post_id ) : array();
		$several   = $sender instanceof WP_Error ? Senders::several( $post_id ) : array();
		$texts     = match ( true ) {
			array() !== $several => $several,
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
	 * Says which rows a list will have. `Contents_List_Table` knows them, but the query of a hierarchical type has all contents.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs of the contents.
	 */
	public static function expect( array $ids ): void {
		self::$rows   = $ids;
		self::$loaded = null;
		// Before the first row: its title already asks for the rights, and those for the sender.
		Term_Store::prime( $ids );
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
		$ids          = self::$rows ?? array_map( static fn ( mixed $post ): int => $post instanceof WP_Post ? $post->ID : 0, (array) $query->posts );
		self::$rows   = null;
		$parts        = array();
		$ids          = array_filter( $ids );
		// Nothing is left to ask if `expect()` has done it.
		Term_Store::prime( $ids );
		foreach ( $ids as $id ) {
			$rules   = Audiences::of( $id );
			$senders = Senders::all( Term_Store::keys( $id, Senders::TAXONOMY ) );
			array_push( $parts, ...( $rules instanceof WP_Error ? array() : $rules ), ...( $senders instanceof WP_Error ? array() : $senders ) );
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
		if ( null !== Publication::text_with_other_type( $id ) ) {
			wp_die( esc_html__( 'The type was not changed, and nothing else was either: an audience belongs to the type, and without one everybody could read the text.', 'intrapress' ) );
		}

		return $data;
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
		self::$kept = array_filter(
			array(
				self::KEPT      => count( array_filter( $ids, static fn ( int $id ): bool => null !== Publication::refusal_of( $id ) ) ),
				self::SAME_TYPE => count( array_filter( $ids, static fn ( int $id ): bool => null !== Publication::text_with_other_type( $id ) ) ),
			)
		);
		if ( array() !== self::$kept ) {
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
			array( 'updated' => max( 0, $updated - array_sum( self::$kept ) ) ) + self::$kept,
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
		return is_array( $names ) ? array( ...$names, self::KEPT, self::SAME_TYPE ) : $names;
	}

	/**
	 * Says how many contents kept their status.
	 *
	 * @since 0.1.0
	 */
	public static function show_kept(): void {
		$screen = get_current_screen();
		if ( 'edit' !== $screen?->base || ! Publication::concerns( $screen->post_type ) ) {
			return;
		}
		foreach ( array( self::KEPT, self::SAME_TYPE ) as $name ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; only a number counts.
			$kept = is_string( $_GET[ $name ] ?? null ) ? absint( $_GET[ $name ] ) : 0;
			if ( $kept < 1 ) {
				continue;
			}
			$text = self::KEPT === $name
				/* translators: %s: number of contents. */
				? _n( '%s kept its status. Open it to see what is missing before it can be published.', '%s kept their status. Open them to see what is missing before they can be published.', $kept, 'intrapress' )
				/* translators: %s: number of contents. */
				: _n( '%s was not changed, since its type would have changed: an audience belongs to the type, and without one everybody could read the text.', '%s were not changed, since their type would have changed: an audience belongs to the type, and without one everybody could read the text.', $kept, 'intrapress' );
			wp_admin_notice( esc_html( sprintf( $text, number_format_i18n( $kept ) ) ), array( 'type' => 'warning' ) );
		}
	}
}
