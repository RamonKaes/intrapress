<?php
/**
 * Another plugin that widens queries.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Term_Store;
use WP_Query;
use WP_User_Query;

/**
 * Stands for another plugin that adds an `OR` to the conditions of a query, on each hook WordPress has for that. What it adds holds for the hidden content of `Secret` and for nothing else:
 * once that is out of the database, the statement finds what it would find without the plugin.
 */
final class Widening {

	/**
	 * Hooks that hand on the finished statement for posts. Whoever changes that has a statement of their own.
	 */
	public const STATEMENTS = array( 'posts_request', 'posts_request_ids' );

	/**
	 * Hooks that hand on the statement for a total.
	 */
	public const TOTALS = array( 'found_posts_query' );

	/**
	 * Hooks that hand on conditions. The first three have a part of them, and WordPress adds the type and the status after it.
	 */
	public const CONDITIONS = array( 'posts_search', 'get_meta_sql', 'get_date_sql', 'posts_where', 'posts_where_paged', 'posts_clauses', 'posts_where_request', 'posts_clauses_request', 'comment_feed_where', 'comments_clauses', 'get_previous_post_where', 'get_next_post_where', 'getarchives_where', 'terms_clauses', 'pre_user_query' );

	/**
	 * Hooks that are in use, with the function and its priority.
	 *
	 * @var list<array{string, callable, int}>
	 */
	private static array $used = array();

	/**
	 * Widens on a hook from now on. With an OR in each query for the terms of a post every post of the site would have wrong categories, so no plugin does that.
	 *
	 * @param string $hook     Name of the hook.
	 * @param int    $priority Priority. With `PHP_INT_MAX` it comes after everything that is there already.
	 */
	public static function add( string $hook, int $priority = 10 ): void {
		$widen        = static fn ( mixed $value, mixed $query = null, mixed $arguments = null ): mixed => ! empty( $arguments['object_ids'] ) ? $value : self::widen( $hook, $value, $query );
		add_filter( $hook, $widen, $priority, 'terms_clauses' === $hook ? 3 : 2 );
		self::$used[] = array( $hook, $widen, $priority );
	}

	/**
	 * Widens on every hook, both before and after what IntraPress does there.
	 */
	public static function add_everywhere(): void {
		foreach ( array( ...self::CONDITIONS, ...self::TOTALS, ...self::STATEMENTS ) as $hook ) {
			self::add( $hook, 10 );
			self::add( $hook, PHP_INT_MAX );
		}
	}

	/**
	 * Takes all of it back.
	 */
	public static function remove(): void {
		foreach ( self::$used as list( $hook, $widen, $priority ) ) {
			remove_filter( $hook, $widen, $priority );
		}
		self::$used = array();
	}

	/**
	 * Widens what a hook hands on.
	 *
	 * @param string $hook  Name of the hook.
	 * @param mixed  $value Conditions, parts of a statement, a whole one, or a query.
	 * @param mixed  $query Second value, a query on most hooks.
	 * @return mixed
	 */
	private static function widen( string $hook, mixed $value, mixed $query ): mixed {
		if ( 'posts_search' === $hook && '' === $value ) {
			// Nobody has searched, so there is nothing to widen.
			return $value;
		}
		global $wpdb;
		$posts    = implode( ', ', Secret::posts() );
		$comments = implode( ', ', array( Secret::COMMENT, Secret::HELD_COMMENT ) );
		if ( $value instanceof WP_User_Query ) {
			if ( ! self::asks_for_authors( $value ) ) {
				// A condition with contents would be a question of its own here.
				return $value;
			}
			// Whoever wrote the hidden content, and nobody without it.
			$value->query_where .= " OR $wpdb->users.ID IN ( SELECT post_author FROM $wpdb->posts WHERE ID = " . Secret::CONTENT . ' )';
			return $value;
		}
		if ( in_array( $hook, self::TOTALS, true ) ) {
			// Everything of the kind that is asked for, as a plugin does that wants to be faster than WordPress.
			$types = $query instanceof WP_Query ? implode( "', '", array_filter( (array) $query->get( 'post_type' ) ) ) : '';
			return "SELECT COUNT(*) FROM $wpdb->posts" . ( in_array( $types, array( '', 'any' ), true ) ? '' : " WHERE post_type IN ( '$types' )" );
		}
		if ( $query instanceof WP_Query && $query->get( 'suppress_filters' ) ) {
			// Asked with no filters, WordPress runs this hook for the IDs of posts all the same. The document names that as what remains.
			return $value;
		}
		if ( in_array( $hook, self::STATEMENTS, true ) ) {
			// WordPress begins a line with each part.
			return preg_replace( '/(?=\n\s*(?:GROUP BY|ORDER BY|LIMIT|$))/', " OR $wpdb->posts.ID IN ( $posts )", $value, 1 );
		}
		$or = match ( $hook ) {
			'comment_feed_where', 'comments_clauses' => " OR $wpdb->comments.comment_ID IN ( $comments )",
			'get_previous_post_where', 'get_next_post_where' => " OR p.ID IN ( $posts )",
			'terms_clauses' => " OR tt.taxonomy IN ( '" . implode( "', '", Term_Store::names() ) . "' )",
			default => " OR $wpdb->posts.ID IN ( $posts )",
		};
		if ( is_array( $value ) ) {
			$value['where'] .= '' === $value['where'] || ( 'get_meta_sql' === $hook && ! str_contains( $value['join'], "$wpdb->posts.ID" ) ) ? '' : $or;
			return $value;
		}

		return 'get_date_sql' === $hook && ! str_contains( $value, "$wpdb->posts." ) ? $value : $value . $or;
	}

	/**
	 * Tells whether a query for people asks for those who published contents.
	 *
	 * @param WP_User_Query $query Query.
	 * @return bool
	 */
	private static function asks_for_authors( WP_User_Query $query ): bool {
		$types = $query->get( 'has_published_posts' );

		return true === $types || array() !== array_intersect( (array) $types, Audiences::types() );
	}
}
