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
		add_filter( 'posts_clauses', array( self::class, 'arrange' ), 10, 2 );
		// Behind all others, when they have written what they want behind the table.
		add_filter( 'posts_clauses_request', array( self::class, 'limit' ), PHP_INT_MAX, 2 );
		add_filter( 'get_previous_post_join', array( self::class, 'limit_neighbours' ), 10, 5 );
		add_filter( 'get_next_post_join', array( self::class, 'limit_neighbours' ), 10, 5 );
		add_filter( 'getarchives_join', array( self::class, 'limit_archives' ), 10, 2 );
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
	 * Puts urgent and pinned items first unless somebody has asked for another order, and has the ID decide between items with the same date.
	 *
	 * Without that the database may put them in another order for each page of a list: one of them stands on two pages then, and another one on none. `WP_Comment_Query` does the same if an order is named, and `get_adjacent_post()`
	 * since WordPress 6.9, in the direction of the date as well. An order that does not end with the date, or that names the ID, is left to whoever chose it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $clauses Parts of the statement; another plugin may have made something else of them.
	 * @param mixed $query   Query, a `WP_Query`.
	 * @return mixed
	 */
	public static function arrange( mixed $clauses, mixed $query = null ): mixed {
		if ( ! $query instanceof WP_Query || true !== $query->get( self::VARIABLE ) || ! is_array( $clauses ) || ! is_string( $clauses['orderby'] ?? null ) ) {
			return $clauses;
		}
		$posts = DB::wpdb()->posts;
		if ( 1 === preg_match( "/\b$posts\.post_date (ASC|DESC)$/", $clauses['orderby'], $date ) && 1 !== preg_match( "/\b$posts\.ID (ASC|DESC)\b/", $clauses['orderby'] ) ) {
			$clauses['orderby'] .= ", $posts.ID $date[1]";
		}
		if ( in_array( $query->get( 'orderby' ), array( '', 'date', 'post_date' ), true ) && 'ASC' !== $query->get( 'order' ) ) {
			// The numbers are in the statement for everybody. Which of them somebody sees is decided by the other conditions.
			$first              = array_map( static fn ( array $ids ): string => "$posts.ID IN ( " . DB::numbers( $ids ) . ' ) DESC', array_filter( self::in_front() ) );
			$clauses['orderby'] = implode( ', ', array_filter( array( ...array_values( $first ), $clauses['orderby'] ) ) );
		}

		return $clauses;
	}

	/**
	 * Leaves out what has ended. A query that names a section gets its items only, also if it is no such list.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $clauses Parts of the statement.
	 * @param mixed $query   Query, a `WP_Query`.
	 * @return mixed
	 */
	public static function limit( mixed $clauses, mixed $query = null ): mixed {
		if ( ! $query instanceof WP_Query || ! is_array( $clauses ) ) {
			return $clauses;
		}
		$posts      = DB::wpdb()->posts;
		$conditions = array(
			true === $query->get( self::VARIABLE ) ? self::has_not_ended( $posts ) : '',
			'' !== $query->get( Sections::VARIABLE ) ? Sections::where( $query, $posts, self::in_front()['urgent'] ) : '',
		);
		foreach ( array_filter( $conditions ) as $condition ) {
			$clauses['join'] = DB::limit( $clauses['join'] ?? '', $condition );
		}

		return $clauses;
	}

	/**
	 * Leaves out what has ended, and private items, when WordPress looks for the item before or after one.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $join           Joins.
	 * @param mixed $in_same_term   Not used.
	 * @param mixed $excluded_terms Not used.
	 * @param mixed $taxonomy       Not used.
	 * @param mixed $post           Post it starts from, a `WP_Post`. Old themes ask without it.
	 * @return mixed
	 */
	public static function limit_neighbours( mixed $join, mixed $in_same_term = false, mixed $excluded_terms = '', mixed $taxonomy = '', mixed $post = null ): mixed {
		return $post instanceof WP_Post && Post_Type::NAME === $post->post_type ? DB::limit( $join, "p.post_status <> 'private' AND " . self::has_not_ended( 'p' ) ) : $join;
	}

	/**
	 * Leaves out what has ended in the list of the months, so that none of them leads to an empty page.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $join      Joins.
	 * @param mixed $arguments Arguments of `wp_get_archives()`.
	 * @return mixed
	 */
	public static function limit_archives( mixed $join, mixed $arguments = null ): mixed {
		return is_array( $arguments ) && Post_Type::NAME === ( $arguments['post_type'] ?? '' ) ? DB::limit( $join, self::has_not_ended( DB::wpdb()->posts ) ) : $join;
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
		return "$posts.ID NOT IN ( " . self::ended() . ' )';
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
		return "$posts.ID IN ( " . self::ended() . ' )';
	}

	/**
	 * Returns the statement for the IDs of the items whose end has passed. In a join MariaDB would ask `NOT EXISTS` for each row again.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private static function ended(): string {
		$wpdb = DB::wpdb();

		return (string) $wpdb->prepare( 'SELECT passed.post_id FROM %i AS passed WHERE passed.meta_key = %s AND passed.meta_value <= %s', $wpdb->postmeta, Field::End->key(), Details::moment( time() ) );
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
