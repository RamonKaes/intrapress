<?php
/**
 * List of the news in the admin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\News\Details;
use IntraPress\News\Field;
use IntraPress\News\Lists;
use IntraPress\News\Post_Type;
use IntraPress\Database\DB;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Adds to the list of the news what is urgent, pinned or has ended, and a filter for those that have. Its order stays that of WordPress: an author looks for the last thing written.
 *
 * @since 0.1.0
 */
final class News_List {

	/**
	 * Parameter of the filter.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const FILTER = 'intrapress_ended';

	/**
	 * Column with the end.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const COLUMN = 'intrapress_end';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		$type = Post_Type::NAME;
		add_filter( "manage_{$type}_posts_columns", array( self::class, 'columns' ) );
		add_action( "manage_{$type}_posts_custom_column", array( self::class, 'show_column' ), 10, 2 );
		add_filter( 'display_post_states', array( self::class, 'states' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( self::class, 'show_filter' ), 10, 2 );
		add_filter( 'posts_clauses_request', array( self::class, 'filter' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Adds the end behind the date.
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
		// WordPress shows who wrote an item only if one can choose somebody else.
		$place = array_search( 'date', array_keys( $columns ), true );
		$ours  = array( 'author' => __( 'Author', 'intrapress' ) );

		return ( false === $place ? $columns + $ours : array_slice( $columns, 0, $place, true ) + $ours + $columns ) + array( self::COLUMN => Field::End->label() );
	}

	/**
	 * Shows a cell of our column.
	 *
	 * @since 0.1.0
	 *
	 * @param string $column  Column.
	 * @param int    $post_id ID of the item.
	 */
	public static function show_column( string $column = '', int $post_id = 0 ): void {
		if ( self::COLUMN !== $column ) {
			return;
		}
		$end  = Details::of( $post_id )->end;
		$time = null === $end ? false : strtotime( "$end UTC" );
		if ( false === $time ) {
			echo '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'None', 'intrapress' ) . '</span>';
			return;
		}
		echo esc_html( wp_date( Audit_Log_Screen::format( 'date_format' ), $time ) . wp_get_list_item_separator() . wp_date( Audit_Log_Screen::format( 'time_format' ), $time ) );
	}

	/**
	 * Says behind the title what counts now, as WordPress does for a sticky post.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed        $states States; another plugin may have made something else of them.
	 * @param WP_Post|null $post   Post. Older versions of WordPress ask for menu items as well, also for one whose content is gone.
	 * @return mixed
	 */
	public static function states( mixed $states, ?WP_Post $post = null ): mixed {
		if ( null === $post || Post_Type::NAME !== $post->post_type || ! is_array( $states ) ) {
			return $states;
		}
		$details = Details::of( $post->ID );
		$is_over = $details->is_over_at( time() );

		return $states + array_filter(
			array(
				'intrapress_ended'  => $is_over ? __( 'Ended', 'intrapress' ) : '',
				'intrapress_urgent' => $details->is_urgent_at( time() ) ? Field::Urgent->label() : '',
				'intrapress_pinned' => $details->is_pinned && ! $is_over ? Field::Pinned->label() : '',
			)
		);
	}

	/**
	 * Reads the filter of the address.
	 *
	 * @since 0.1.0
	 *
	 * @return string `yes` for items that have ended, `no` for the others, or empty for all.
	 */
	private static function chosen(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; only two values count.
		$value = $_GET[ self::FILTER ] ?? '';

		return 'yes' === $value || 'no' === $value ? $value : '';
	}

	/**
	 * Shows the filter.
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
		printf( '<label for="intrapress-ended" class="screen-reader-text">%s</label><select name="%s" id="intrapress-ended">', esc_html__( 'Filter by end', 'intrapress' ), esc_attr( self::FILTER ) );
		$texts = array(
			''    => __( 'Ended or not', 'intrapress' ),
			'no'  => __( 'Not ended', 'intrapress' ),
			'yes' => __( 'Ended', 'intrapress' ),
		);
		foreach ( $texts as $value => $text ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( self::chosen(), $value, false ), esc_html( $text ) );
		}
		echo '</select>';
	}

	/**
	 * Applies the filter.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $clauses Parts of the statement; another plugin may have made something else of them.
	 * @param mixed $query   Query, a `WP_Query`.
	 * @return mixed
	 */
	public static function filter( mixed $clauses, mixed $query = null ): mixed {
		$chosen = self::chosen();
		if ( '' === $chosen || ! is_admin() || ! is_array( $clauses ) || ! $query instanceof WP_Query || ! $query->is_main_query() || Post_Type::NAME !== $query->get( 'post_type' ) ) {
			return $clauses;
		}
		$posts           = DB::wpdb()->posts;
		$clauses['join'] = DB::limit( $clauses['join'] ?? '', 'yes' === $chosen ? Lists::has_ended( $posts ) : Lists::has_not_ended( $posts ) );

		return $clauses;
	}
}
