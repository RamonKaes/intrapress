<?php
/**
 * Lists of news.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\News;

use IntraPress\Database\DB;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Says what stands in a list of news for its readers and in which order: urgent items first, then pinned ones, then the newest. An item whose end has passed is in no list.
 *
 * This is no protection. Who sees an item is decided by `Visibility`, and those it is meant for still find it by its address and by search. The search, the REST API and the lists in the admin keep the order of
 * WordPress and have the items that have ended.
 *
 * @since 0.1.0
 */
final class Lists {

	/**
	 * Name of the query variable that makes a query such a list. It is not public, so nobody can set it with an address.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const VARIABLE = 'intrapress_news_list';

	/**
	 * Group of the object cache.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const GROUP = 'intrapress_news';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'pre_get_posts', array( self::class, 'mark' ) );
		add_filter( 'query_loop_block_query_vars', array( self::class, 'mark_block' ) );
		add_filter( 'posts_clauses', array( self::class, 'arrange' ), 10, 2 );
		add_filter( 'get_previous_post_where', array( self::class, 'limit_neighbours' ), 10, 5 );
		add_filter( 'get_next_post_where', array( self::class, 'limit_neighbours' ), 10, 5 );
		add_filter( 'getarchives_where', array( self::class, 'limit_archives' ), 10, 2 );
	}

	/**
	 * Makes the archive of the news such a list, also that of a month or an author, and asks for published items only in each of them.
	 *
	 * If no status is named, WordPress adds the private posts of whoever is logged in. No index has the author, so the database reads all items for that: 250 ms and more for 40,000 of them. The block Latest Posts
	 * and the widget Recent Posts name the status as well.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 */
	public static function mark( WP_Query $query ): void {
		if ( ! is_admin() && $query->is_main_query() && ! $query->is_singular() && self::is_list( $query->query_vars ) ) {
			$query->set( self::VARIABLE, true );
		}
		if ( true === $query->get( self::VARIABLE ) && in_array( $query->get( 'post_status' ), array( '', array() ), true ) ) {
			$query->set( 'post_status', array_values( get_post_stati( array( 'public' => true ) ) ) );
		}
	}

	/**
	 * Makes the block Query Loop such a list if it shows news.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $vars Arguments of the query.
	 * @return mixed
	 */
	public static function mark_block( mixed $vars ): mixed {
		return is_array( $vars ) && self::is_list( $vars ) ? array( self::VARIABLE => true ) + $vars : $vars;
	}

	/**
	 * Tells whether a query asks for news and nothing else, without searching.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $vars Arguments of the query.
	 * @return bool
	 */
	private static function is_list( array $vars ): bool {
		return array( Post_Type::NAME ) === array_values( (array) ( $vars['post_type'] ?? '' ) ) && '' === ( $vars['s'] ?? '' );
	}

	/**
	 * Leaves out what has ended, and puts urgent and pinned items first unless somebody has asked for another order.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed    $clauses Parts of the statement; another plugin may have made something else of them.
	 * @param WP_Query $query   Query.
	 * @return mixed
	 */
	public static function arrange( mixed $clauses, WP_Query $query ): mixed {
		if ( true !== $query->get( self::VARIABLE ) || ! is_array( $clauses ) || ! is_string( $clauses['where'] ?? null ) || ! is_string( $clauses['orderby'] ?? null ) ) {
			return $clauses;
		}
		$posts             = DB::wpdb()->posts;
		$clauses['where'] .= ' AND ' . self::has_not_ended( $posts );
		if ( in_array( $query->get( 'orderby' ), array( '', 'date', 'post_date' ), true ) && 'ASC' !== $query->get( 'order' ) ) {
			// The numbers are in the statement for everybody. Which of them somebody sees is decided by the other conditions.
			$first              = array_map( static fn ( array $ids ): string => "$posts.ID IN ( " . DB::numbers( $ids ) . ' ) DESC', array_filter( self::in_front() ) );
			$clauses['orderby'] = implode( ', ', array_filter( array( ...array_values( $first ), $clauses['orderby'] ) ) );
		}

		return $clauses;
	}

	/**
	 * Leaves out what has ended, and private items, when WordPress looks for the item before or after one.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $where          Condition.
	 * @param mixed   $in_same_term   Not used.
	 * @param mixed   $excluded_terms Not used.
	 * @param mixed   $taxonomy       Not used.
	 * @param WP_Post $post           Post it starts from.
	 * @return mixed
	 */
	public static function limit_neighbours( mixed $where, mixed $in_same_term, mixed $excluded_terms, mixed $taxonomy, WP_Post $post ): mixed {
		return is_string( $where ) && Post_Type::NAME === $post->post_type ? "$where AND p.post_status <> 'private' AND " . self::has_not_ended( 'p' ) : $where;
	}

	/**
	 * Leaves out what has ended in the list of the months, so that none of them leads to an empty page.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed        $where     Condition.
	 * @param array<mixed> $arguments Arguments of `wp_get_archives()`.
	 * @return mixed
	 */
	public static function limit_archives( mixed $where, array $arguments ): mixed {
		return is_string( $where ) && Post_Type::NAME === ( $arguments['post_type'] ?? '' ) ? "$where AND " . self::has_not_ended( DB::wpdb()->posts ) : $where;
	}

	/**
	 * Returns the condition for items that are still in the lists.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of posts in the statement, or its alias.
	 * @return string
	 */
	public static function has_not_ended( string $posts ): string {
		return 'NOT ' . self::has_ended( $posts );
	}

	/**
	 * Returns the condition for items whose end has passed. `Details::is_over_at()` compares in the same way.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of posts in the statement, or its alias.
	 * @return string
	 */
	public static function has_ended( string $posts ): string {
		$wpdb = DB::wpdb();

		return (string) $wpdb->prepare( 'EXISTS ( SELECT 1 FROM %i AS passed WHERE passed.post_id = %i.ID AND passed.meta_key = %s AND passed.meta_value <= %s )', $wpdb->postmeta, $posts, Field::End->key(), Details::moment( time() ) );
	}

	/**
	 * Returns the items that stand in front now, whoever sees them. There are few of them, and looking for them first is much faster than asking each item of the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array{urgent: list<int>, pinned: list<int>} IDs. None if the database does not answer: the list is in the order of the date then.
	 */
	private static function in_front(): array {
		$now = Details::moment( time() );
		// The stamp is taken before the table is read. It changes with every value of a post.
		$key   = "front:$now:" . wp_cache_get_last_changed( 'posts' );
		$known = wp_cache_get( $key, self::GROUP );
		if ( is_array( $known ) && is_array( $known['urgent'] ?? null ) && is_array( $known['pinned'] ?? null ) ) {
			return array(
				'urgent' => array_values( array_filter( $known['urgent'], 'is_int' ) ),
				'pinned' => array_values( array_filter( $known['pinned'], 'is_int' ) ),
			);
		}
		$wpdb  = DB::wpdb();
		$rows  = DB::rows( (string) $wpdb->prepare( 'SELECT mark.post_id AS id, mark.meta_key AS field, passed.meta_value AS passed FROM %i AS mark LEFT JOIN %i AS passed ON passed.post_id = mark.post_id AND passed.meta_key = %s WHERE mark.meta_key IN ( %s, %s ) AND mark.meta_value = %s AND ( passed.meta_value IS NULL OR passed.meta_value > %s )', $wpdb->postmeta, $wpdb->postmeta, Field::End->key(), Field::Urgent->key(), Field::Pinned->key(), '1', $now ) );
		$found = array(
			'urgent' => array(),
			'pinned' => array(),
		);
		foreach ( $rows ?? array() as $row ) {
			$id = is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0;
			if ( Field::Pinned->key() === ( $row['field'] ?? '' ) ) {
				$found['pinned'][] = $id;
			} elseif ( null !== ( $row['passed'] ?? null ) ) {
				// Without an end it does not count as urgent.
				$found['urgent'][] = $id;
			}
		}
		if ( null !== $rows ) {
			wp_cache_set( $key, $found, self::GROUP, 5 * MINUTE_IN_SECONDS );
		}

		return $found;
	}
}
