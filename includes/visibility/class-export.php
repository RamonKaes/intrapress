<?php
/**
 * Export of the site.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Term_Store;
use IntraPress\Capabilities;
use IntraPress\Database\DB;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use stdClass;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Has Tools > Export write down only what whoever exports sees.
 *
 * WordPress asks for the right to export and then reads everything with statements of its own. There is no hook for them except the one for every statement, so the condition is put in there while the
 * export runs. A post that comes along all the same stops the export before a word of it is written.
 *
 * The rules of an audience are never in the file: they consist of IDs that mean something else on another site.
 *
 * @since 0.1.0
 */
final class Export {

	/**
	 * Rights to read what is not a content.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, string>
	 */
	private const RIGHTS = array(
		Post_Type::NAME   => Capabilities::READ_LOCATIONS,
		Post_Type::REGION => Capabilities::READ_LOCATIONS,
		Departments::NAME => Capabilities::READ_DEPARTMENTS,
		Positions::NAME   => Capabilities::READ_POSITIONS,
	);

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'load-export.php', array( self::class, 'leave_out_types' ) );
		add_action( 'export_wp', array( self::class, 'start' ), PHP_INT_MAX );
	}

	/**
	 * Takes the locations out of the choice and the file for somebody who may not read them.
	 *
	 * @since 0.1.0
	 */
	public static function leave_out_types(): void {
		$type = get_post_type_object( Post_Type::NAME );
		if ( null !== $type && ! current_user_can( self::RIGHTS[ Post_Type::NAME ] ) ) {
			$type->can_export = false;
		}
	}

	/**
	 * Limits the export that begins now. On the screen the request ends with it.
	 *
	 * @since 0.1.0
	 */
	public static function start(): void {
		self::leave_out_types();
		add_filter( 'get_terms', array( self::class, 'leave_out_terms' ), PHP_INT_MAX );
		if ( array() !== Audiences::types() ) {
			add_filter( 'query', array( self::class, 'limit' ), PHP_INT_MAX );
			add_action( 'the_post', array( self::class, 'stop_at_hidden' ), PHP_INT_MIN );
			add_filter( 'wxr_export_skip_postmeta', array( Fields::class, 'limit_export' ), PHP_INT_MAX, 3 );
		}
	}

	/**
	 * Ends what `start()` began, for code that exports and goes on.
	 *
	 * @since 0.1.0
	 */
	public static function stop(): void {
		remove_filter( 'get_terms', array( self::class, 'leave_out_terms' ), PHP_INT_MAX );
		remove_filter( 'query', array( self::class, 'limit' ), PHP_INT_MAX );
		remove_action( 'the_post', array( self::class, 'stop_at_hidden' ), PHP_INT_MIN );
		remove_filter( 'wxr_export_skip_postmeta', array( Fields::class, 'limit_export' ), PHP_INT_MAX );
	}

	/**
	 * Leaves out the terms somebody may not read.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $terms Terms, or what was asked for of them.
	 * @return mixed
	 */
	public static function leave_out_terms( mixed $terms ): mixed {
		return is_array( $terms ) ? array_values( array_filter( $terms, static fn ( mixed $term ): bool => ! $term instanceof WP_Term || ( ! Term_Store::has( $term->taxonomy ) && ( ! isset( self::RIGHTS[ $term->taxonomy ] ) || current_user_can( self::RIGHTS[ $term->taxonomy ] ) ) ) ) ) : $terms;
	}

	/**
	 * Adds the condition to the statements with which `export_wp()` looks for posts.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $sql Statement.
	 * @return mixed
	 */
	public static function limit( mixed $sql ): mixed {
		if ( ! is_string( $sql ) ) {
			return $sql;
		}
		$wpdb = DB::wpdb();
		// Building the condition asks the database as well.
		remove_filter( 'query', array( self::class, 'limit' ), PHP_INT_MAX );
		$reader = Reader::of( get_current_user_id() );
		$posts  = preg_quote( $wpdb->posts, '/' );
		if ( 1 === preg_match( "/^\s*SELECT (ID|DISTINCT post_author)\s+FROM $posts\s.*\bWHERE\b/s", $sql ) ) {
			// Also a menu item that leads to something hidden, or to nothing.
			$sql .= ' AND ' . $reader->where( $wpdb->posts ) . $wpdb->prepare(
				" AND NOT ( post_type = 'nav_menu_item' AND EXISTS ( SELECT 1 FROM %i AS type WHERE type.post_id = %i.ID AND type.meta_key = '_menu_item_type' AND type.meta_value = 'post_type' )
				AND NOT EXISTS ( SELECT 1 FROM %i AS target INNER JOIN %i AS target_post ON target_post.ID = target.meta_value WHERE target.post_id = %i.ID AND target.meta_key = '_menu_item_object_id' AND ",
				$wpdb->postmeta,
				$wpdb->posts,
				$wpdb->postmeta,
				$wpdb->posts,
				$wpdb->posts
			) . $reader->where( 'target_post' ) . ' ) )';
		} elseif ( 1 === preg_match( '/^\s*SELECT meta_value\s+FROM ' . preg_quote( $wpdb->postmeta, '/' ) . "\s.*'_thumbnail_id'\s*$/s", $sql ) ) {
			$sql .= $wpdb->prepare( ' AND EXISTS ( SELECT 1 FROM %i AS thumbnail WHERE thumbnail.ID = %i.meta_value AND ', $wpdb->posts, $wpdb->postmeta ) . $reader->where( 'thumbnail' ) . ' )';
		}
		add_filter( 'query', array( self::class, 'limit' ), PHP_INT_MAX );

		return $sql;
	}

	/**
	 * Ends the export at a post that should not be in it. That happens if WordPress asks in another way than `limit()` knows. Each content goes into the file below the one it is shown below, see `Tree`, and something else below a hidden content, or below one that is gone, below none.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post Post.
	 */
	public static function stop_at_hidden( mixed $post ): void {
		if ( $post instanceof WP_Post && Single::is_hidden( $post ) ) {
			wp_die( esc_html__( 'The export stopped, because it would have contained something you may not see.', 'intrapress' ) );
		}
		// WordPress writes the post of its loop, which is a plain row.
		$row = $GLOBALS['post'] ?? null;
		if ( ! $row instanceof stdClass || ! is_numeric( $row->post_parent ?? null ) ) {
			return;
		}
		if ( Tree::has( $post ) ) {
			$row->post_parent = Tree::shown( array( $post->ID => (int) $row->post_parent ) )[ $post->ID ];
		} elseif ( Known_Ids::NONE === Known_Ids::post( (int) $row->post_parent ) ) {
			$row->post_parent = 0;
		}
	}
}
