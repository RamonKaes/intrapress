<?php
/**
 * List of the info pages in the admin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Days;
use IntraPress\Assignments\Labels;
use IntraPress\Audience\One_Area;
use IntraPress\Audience\Senders;
use IntraPress\Info_Pages\Details;
use IntraPress\Info_Pages\Field;
use IntraPress\Info_Pages\More_Readers;
use IntraPress\Info_Pages\Places;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Adds to the list of the info pages who is responsible and when a page is due for review, a filter for the area, and what somebody has to know before they move a page to the Trash. Area and audience come from `Content_List`.
 *
 * @since 0.1.0
 */
final class Info_Page_List {

	/**
	 * Parameter of the filter.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const FILTER = 'intrapress_area';

	/**
	 * Start of the names of the columns.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const COLUMN = 'intrapress_';

	/**
	 * Numbers of the pages below those of the list, by the ID.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, int>
	 */
	private static array $below = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		$type = Post_Type::NAME;
		add_filter( "manage_{$type}_posts_columns", array( self::class, 'columns' ) );
		add_action( "manage_{$type}_posts_custom_column", array( self::class, 'show_column' ), 10, 2 );
		add_filter( "manage_edit-{$type}_sortable_columns", array( self::class, 'sortable_columns' ) );
		add_filter( 'display_post_states', array( self::class, 'states' ), 10, 2 );
		add_filter( 'page_row_actions', array( self::class, 'actions' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( self::class, 'show_filter' ), 10, 2 );
		add_action( 'pre_get_posts', array( self::class, 'filter' ) );
	}

	/**
	 * Loads what the rows need, for all of them at once.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs of the pages.
	 */
	public static function load( array $ids ): void {
		Details::load_people( $ids );
		self::$below = Places::count_below( $ids );
	}

	/**
	 * Adds the responsible person and the review date in front of the date.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $columns Columns; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function columns( mixed $columns ): mixed {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		$ours = array();
		foreach ( Field::cases() as $field ) {
			$ours[ self::COLUMN . $field->value ] = $field->label();
		}
		$place = array_search( 'date', array_keys( $columns ), true );

		return false === $place ? $columns + $ours : array_slice( $columns, 0, $place, true ) + $ours + $columns;
	}

	/**
	 * Says in which order the list begins. WordPress sorts all hierarchical types like its pages, but says so for pages only; for others it names the date.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $columns Columns by which the list can be sorted; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function sortable_columns( mixed $columns ): mixed {
		if ( ! is_array( $columns ) || ! is_array( $columns['title'] ?? null ) || ! is_array( $columns['date'] ?? null ) ) {
			return $columns;
		}
		// The fourth value is what a screen reader says of the table, the fifth one the order it begins with.
		$columns['title'][4] = 'asc';
		unset( $columns['date'][4] );
		if ( ! isset( $_GET['orderby'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Changes nothing.
			$columns['title'][3] = __( 'Table ordered by page above, order and title.', 'intrapress' );
		}
		return $columns;
	}

	/**
	 * Shows a cell of our columns. Everybody who sees a page sees the name; the date is for those who work on it.
	 *
	 * @since 0.1.0
	 *
	 * @param string $column  Column.
	 * @param int    $post_id ID of the page.
	 */
	public static function show_column( string $column = '', int $post_id = 0 ): void {
		$field = str_starts_with( $column, self::COLUMN ) ? Field::tryFrom( substr( $column, strlen( self::COLUMN ) ) ) : null;
		if ( null === $field ) {
			return;
		}
		$details   = Details::of( $post_id );
		$is_hidden = Field::Review === $field && ! current_user_can( 'edit_post', $post_id );
		$text      = match ( true ) {
			$is_hidden                    => '',
			Field::Responsible === $field => $details->person()->display_name ?? '',
			default                       => '' === $details->review_date ? '' : Days::text( $details->review_date ),
		};
		if ( '' === $text ) {
			printf( '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">%s</span>', $is_hidden ? esc_html__( 'Only shown to those who can edit it', 'intrapress' ) : esc_html__( 'None', 'intrapress' ) );
			return;
		}
		echo esc_html( $text );
	}

	/**
	 * Says behind the title what whoever edits the page should look at.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed        $states States; another plugin may have made something else of them.
	 * @param WP_Post|null $post   Post. Older versions of WordPress ask for menu items as well, also for one whose content is gone.
	 * @return mixed
	 */
	public static function states( mixed $states, ?WP_Post $post = null ): mixed {
		if ( null === $post || Post_Type::NAME !== $post->post_type || ! is_array( $states ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return $states;
		}

		return $states + array_filter(
			array(
				'intrapress_due'          => Details::of( $post->ID )->is_due() ? __( 'Due for review', 'intrapress' ) : '',
				'intrapress_more_readers' => in_array( More_Readers::of_page( $post ), array( null, array() ), true ) ? '' : __( 'More readers than above', 'intrapress' ),
			)
		);
	}

	/**
	 * Says at the link to the Trash how many pages below stay, as far as whoever is logged in sees them. Without a Trash WordPress has a link that deletes in its place.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed        $actions Links; another plugin may have made something else of them.
	 * @param WP_Post|null $post    Page.
	 * @return mixed
	 */
	public static function actions( mixed $actions, ?WP_Post $post = null ): mixed {
		if ( null === $post || Post_Type::NAME !== $post->post_type || 'trash' === $post->post_status || ! is_array( $actions ) ) {
			return $actions;
		}
		$key = isset( $actions['trash'] ) ? 'trash' : 'delete';
		if ( ! isset( $actions[ $key ] ) ) {
			return $actions;
		}
		$count = self::$below[ $post->ID ] ?? Places::count_below( array( $post->ID ) )[ $post->ID ];
		if ( $count > 0 ) {
			if ( 'trash' === $key ) {
				/* translators: %s: number of pages. */
				$text = _n( 'Trash (%s page below stays)', 'Trash (%s pages below stay)', $count, 'intrapress' );
			} else {
				/* translators: %s: number of pages. */
				$text = _n( 'Delete permanently (%s page below stays)', 'Delete permanently (%s pages below stay)', $count, 'intrapress' );
			}
			$text = sprintf( $text, number_format_i18n( $count ) );
			/* translators: %s: title of a page. */
			$title           = sprintf( __( 'Page “%s”:', 'intrapress' ), Places::title( $post ) );
			$actions[ $key ] = sprintf( '<a href="%1$s" class="submitdelete" aria-label="%2$s">%3$s</a>', esc_url( (string) get_delete_post_link( $post, '', 'delete' === $key ) ), esc_attr( "$title $text" ), esc_html( $text ) );
		}

		return $actions;
	}

	/**
	 * Reads the filter of the address.
	 *
	 * @since 0.1.0
	 *
	 * @return Scope|null Area, or null for all.
	 */
	private static function chosen(): ?Scope {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; only a known key counts.
		$key = $_GET[ self::FILTER ] ?? '';

		return is_string( $key ) ? Senders::from_key( $key ) : null;
	}

	/**
	 * Shows the filter, if there is something to choose from.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type  Post type.
	 * @param string $which `top` or `bottom`.
	 */
	public static function show_filter( string $type = '', string $which = 'top' ): void {
		if ( Post_Type::NAME !== $type || 'top' !== $which ) {
			return;
		}
		$chosen = self::chosen();
		$chosen = null === $chosen ? '' : Senders::key( $chosen );
		$areas  = self::areas();
		if ( count( $areas ) < 2 && '' === $chosen ) {
			return;
		}
		$options = Choices::option( '', __( 'All areas', 'intrapress' ), $chosen );
		foreach ( $areas as $key => $name ) {
			$options .= Choices::option( $key, $name, $chosen );
		}
		if ( '' !== $chosen && ! isset( $areas[ $chosen ] ) ) {
			// The same for one with hidden pages only, for one without any and for one that does not exist.
			$options .= Choices::option( $chosen, __( 'An area without info pages for you', 'intrapress' ), $chosen );
		}
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- `Choices::option()` escapes the options.
		printf( '<label for="intrapress-area" class="screen-reader-text">%1$s</label><select name="%2$s" id="intrapress-area">%3$s</select>', esc_html__( 'Filter by area', 'intrapress' ), esc_attr( self::FILTER ), $options );
	}

	/**
	 * Returns the areas of the pages that whoever is logged in sees. An area with hidden pages only is not named: it would tell that there are some.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string> Names by the keys. What is no department or location stands first.
	 */
	private static function areas(): array {
		$pages = new WP_Query(
			array(
				'post_type'        => Post_Type::NAME,
				// The Trash is a list of its own.
				'post_status'      => 'trash' === ( $_GET['post_status'] ?? '' ) ? 'trash' : 'any', // phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed, and it is only compared.
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'orderby'          => 'none',
				'no_found_rows'    => true,
				One_Area::VARIABLE => true,
			)
		);
		$ids   = array_values( array_filter( (array) $pages->posts, 'is_int' ) );
		$keys  = array() === $ids ? array() : wp_get_object_terms( $ids, Senders::TAXONOMY, array( 'fields' => 'slugs' ) );
		$areas = array_filter( array_map( static fn ( mixed $key ): ?Scope => is_string( $key ) ? Senders::from_key( $key ) : null, $keys instanceof WP_Error ? array() : array_unique( $keys ) ) );
		Labels::load( array_map( static fn ( Scope $area ): int => $area->is_in_department() ? $area->id : 0, $areas ), array_column( $areas, 'location_id' ), array() );
		$whole = array();
		$parts = array();
		foreach ( $areas as $area ) {
			if ( $area->is_in_department() || $area->location_id > 0 ) {
				$parts[ Senders::key( $area ) ] = Senders::name( $area );
			} else {
				$whole[ Senders::key( $area ) ] = Senders::name( $area );
			}
		}
		natcasesort( $whole );
		natcasesort( $parts );

		return $whole + $parts;
	}

	/**
	 * Applies the filter.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $query Query, a `WP_Query`.
	 */
	public static function filter( mixed $query = null ): void {
		$area = is_admin() ? self::chosen() : null;
		if ( null === $area || ! $query instanceof WP_Query || ! $query->is_main_query() || Post_Type::NAME !== $query->get( 'post_type' ) ) {
			return;
		}
		$others = $query->get( 'tax_query' );
		$ours   = One_Area::arguments( $area )['tax_query'];
		$query->set( 'tax_query', is_array( $others ) && array() !== $others ? array( 'relation' => 'AND', $others, ...$ours ) : $ours ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$query->set( One_Area::VARIABLE, true );
	}
}
