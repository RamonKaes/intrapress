<?php
/**
 * Terms nobody comes across.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Organization;

use IntraPress\Database\DB;
use WP_Taxonomy;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the terms of the plugin out of blocks and widgets, and out of every query that names no taxonomy.
 *
 * The blocks of WordPress for terms, such as Tag Cloud and Terms List, show whatever taxonomy their attributes
 * name, also one that is not public. The editor does not offer it, but the code of a block can be typed, and
 * the REST API renders any block for everybody who may write a post. The widget Tag Cloud does the same with its settings.
 *
 * Where no taxonomy is named, WordPress takes all of them. The block Terms Query can be written like that, and the search
 * for menus in the Customizer always asks so.
 *
 * It holds for administrators as well: what they see on a page would otherwise end up in the cache of it.
 *
 * @since 0.1.0
 */
final class Hidden_Terms {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'pre_render_block', array( self::class, 'hide' ), 10, 2 );
		add_filter( 'render_block', array( self::class, 'hide' ), PHP_INT_MAX, 2 );
		add_filter( 'widget_display_callback', array( self::class, 'hide_widget' ), PHP_INT_MAX );
		add_filter( 'terms_clauses', array( self::class, 'leave_out' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Leaves out a block that names a taxonomy of the plugin.
	 *
	 * It is asked before and after a block is rendered: the blocks for menus and for groups of widgets render those in them without asking before.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html  HTML, null to render the block.
	 * @param mixed $block Parsed block.
	 * @return mixed
	 */
	public static function hide( mixed $html, mixed $block ): mixed {
		return is_array( $block ) && self::names_one( $block['attrs'] ?? null ) ? '' : $html;
	}

	/**
	 * Leaves out a widget that names a taxonomy of the plugin.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $instance Settings of the widget, false for none.
	 * @return mixed
	 */
	public static function hide_widget( mixed $instance ): mixed {
		return self::names_one( $instance ) ? false : $instance;
	}

	/**
	 * Leaves the terms of the plugin out of a query that does not name their taxonomy. Whoever wants them has to say so.
	 *
	 * With `term_exists()` WordPress looks in all taxonomies for a slug that is free, also for one of ours. That is still answered: it gets an ID and no name. So is a query for the number of a term in its taxonomy: for that WordPress drops the taxonomy somebody names in `get_term_by()`, and its hooks for the terms of a post hand on nothing else.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $clauses    Parts of the query.
	 * @param mixed $taxonomies Taxonomies, none for all.
	 * @param mixed $arguments  Arguments of the query.
	 * @return mixed
	 */
	public static function leave_out( mixed $clauses, mixed $taxonomies = array(), mixed $arguments = array() ): mixed {
		$is_check   = is_array( $arguments ) && 'all' === ( $arguments['get'] ?? '' ) && 'ids' === ( $arguments['fields'] ?? '' );
		$has_number = is_array( $arguments ) && ! empty( $arguments['term_taxonomy_id'] );
		$hidden     = array_filter( get_taxonomies(), static fn ( string $name ): bool => self::is_hidden( $name ) && ! in_array( $name, (array) $taxonomies, true ) );

		return $is_check || $has_number || ! is_array( $clauses ) ? $clauses : self::without( $clauses, array_values( $hidden ) );
	}

	/**
	 * Leaves the terms of some taxonomies out of a query.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed[]  $clauses    Parts of the query.
	 * @param string[] $taxonomies Names of the taxonomies.
	 * @return mixed[]
	 *
	 * @phpstan-param list<string> $taxonomies
	 */
	public static function without( array $clauses, array $taxonomies ): array {
		if ( array() !== $taxonomies ) {
			$wpdb = DB::wpdb();
			// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each taxonomy.
			$condition       = (string) $wpdb->prepare( 'tt.taxonomy NOT IN ( ' . implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) ) . ' )', ...$taxonomies );
			$clauses['join'] = DB::limit( $clauses['join'] ?? '', $condition, "INNER JOIN $wpdb->term_taxonomy AS tt ON t.term_id = tt.term_id" );
		}

		return $clauses;
	}

	/**
	 * Tells whether one of the values of a block or a widget is the name of a taxonomy of the plugin.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $values Values.
	 * @return bool
	 */
	private static function names_one( mixed $values ): bool {
		$is_one = false;
		if ( is_array( $values ) ) {
			array_walk_recursive(
				$values,
				static function ( mixed $value ) use ( &$is_one ): void {
					$is_one = $is_one || ( is_string( $value ) && self::is_hidden( $value ) );
				}
			);
		}

		return $is_one;
	}

	/**
	 * Tells whether a name is that of a taxonomy of the plugin that is not public.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	private static function is_hidden( string $name ): bool {
		$taxonomy = str_starts_with( $name, 'intrapress_' ) ? get_taxonomy( $name ) : false;

		return $taxonomy instanceof WP_Taxonomy && ! $taxonomy->public;
	}
}
