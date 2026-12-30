<?php
/**
 * Queries for contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use Closure;
use IntraPress\Audience\Audiences;
use IntraPress\Database\DB;
use WeakMap;
use WP_Comment_Query;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Puts the condition of the `Reader` into every query with which WordPress looks for posts and comments.
 *
 * `WP_Query` leaves its filters out if somebody asks with `suppress_filters`, as `get_posts()` does. So that is switched off for queries that can find contents.
 * Another plugin may add what it likes to the conditions, before or after this one: see `DB::limit()`. In a query for contents only WordPress and the database answer, with the statement
 * WordPress wrote. Should the condition be missing there all the same, the query finds nothing. A query for other posts finds no contents, whatever somebody adds to it.
 *
 * A feed has no contents of the intranet at all: programs read it without a login, keep it and pass it on.
 *
 * @since 0.1.0
 */
final class Queries {

	/**
	 * Priorities of a function that has to come last. It stands there twice: if another function takes itself off a hook while it runs, WordPress can leave out the next priority.
	 *
	 * @since 0.1.0
	 */
	public const LAST = array( PHP_INT_MAX - 1, PHP_INT_MAX );

	/**
	 * What is known of the queries for contents: the join with their condition, the statements WordPress wrote for them by the hook it hands them to, how many contents the database counted, and the rows of a query for IDs with their parents.
	 *
	 * @since 0.1.0
	 *
	 * @var WeakMap<WP_Query, array{join: string, statements: array<string, string>, total: int|null, rows: list<object>|null}>|null
	 */
	private static ?WeakMap $known = null;

	/**
	 * IDs of the posts WordPress is saving at the moment. A revision is a post as well and is saved while its content is.
	 *
	 * @since 0.1.0
	 *
	 * @var list<int>
	 */
	private static array $saved = array();

	/**
	 * Whether a query for comments finds all of them.
	 *
	 * @since 0.1.0
	 *
	 * @var bool
	 */
	private static bool $has_all_comments = false;

	/**
	 * Registers the hooks. They come last, so that nobody takes the condition out again, but for those that keep what WordPress wrote or counted before others change it. Only the lists of news add theirs after it, which puts them before it in the statement: MariaDB begins with the last join, and the audience leaves out more than an end does.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		foreach ( self::LAST as $priority ) {
			add_action( 'pre_get_posts', array( self::class, 'let_filters_in' ), $priority );
		}
		add_filter( 'posts_clauses_request', array( self::class, 'limit_posts' ), PHP_INT_MAX - 1, 2 );
		add_filter( 'posts_request', array( self::class, 'keep_statement' ), PHP_INT_MIN, 2 );
		add_filter( 'posts_request_ids', array( self::class, 'keep_statement' ), PHP_INT_MIN, 2 );
		add_filter( 'found_posts_query', array( self::class, 'count' ), PHP_INT_MIN, 2 );
		self::come_last();
		add_filter( 'comment_feed_join', array( self::class, 'limit_comment_feed' ), PHP_INT_MAX );
		add_filter( 'get_previous_post_join', array( self::class, 'limit_neighbours' ), PHP_INT_MAX, 5 );
		add_filter( 'get_next_post_join', array( self::class, 'limit_neighbours' ), PHP_INT_MAX, 5 );
		add_filter( 'getarchives_join', array( self::class, 'limit_archives' ), PHP_INT_MAX, 2 );
		add_action( 'pre_get_comments', array( self::class, 'separate_comments' ), PHP_INT_MAX );
		add_filter( 'comments_clauses', array( self::class, 'limit_comments' ), PHP_INT_MAX, 2 );
		// WordPress saves a revision at 9.
		add_action( 'wp_after_insert_post', array( self::class, 'begin_saving' ), 8 );
		add_action( 'wp_after_insert_post', array( self::class, 'end_saving' ), 10, 0 );
	}

	/**
	 * Lets WordPress find the revisions of a post it is saving. It compares with the last one and deletes the oldest, also in a task in the background without a person.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID of the post.
	 */
	public static function begin_saving( mixed $post_id ): void {
		self::$saved[] = is_numeric( $post_id ) ? (int) $post_id : 0;
	}

	/**
	 * Limits the revisions again.
	 *
	 * @since 0.1.0
	 */
	public static function end_saving(): void {
		array_pop( self::$saved );
	}

	/**
	 * Has a function find all comments, for the tools that export and erase what a person wrote.
	 *
	 * @since 0.1.0
	 *
	 * @param Closure $ask Function that returns a list.
	 * @return mixed[] What it returned.
	 *
	 * @phpstan-param Closure(): array<mixed> $ask
	 */
	public static function among_all_comments( Closure $ask ): array {
		self::$has_all_comments = true;
		try {
			return $ask();
		} finally {
			self::$has_all_comments = false;
		}
	}

	/**
	 * Tells whether a query can find contents.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 * @return bool
	 */
	private static function concerns( WP_Query $query ): bool {
		return Reader::concerns( self::types( $query ) ) && ! self::is_saving( $query );
	}

	/**
	 * Tells whether WordPress looks for the revisions of the content it is saving.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 * @return bool
	 */
	private static function is_saving( WP_Query $query ): bool {
		return array( 'revision' ) === self::types( $query ) && $query->get( 'post_parent' ) > 0 && in_array( $query->get( 'post_parent' ), self::$saved, true );
	}

	/**
	 * Returns the post types a query names.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 * @return list<string> Empty if it names none.
	 */
	public static function types( WP_Query $query ): array {
		return array_values( array_filter( (array) $query->get( 'post_type' ), 'is_string' ) );
	}

	/**
	 * Returns the condition for a query of somebody who is logged in or not, which is one for nobody in a feed.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 * @return string
	 */
	private static function condition( WP_Query $query ): string {
		$main   = $GLOBALS['wp_query'] ?? null;
		$reader = $query->is_feed || ( $main instanceof WP_Query && $main->is_feed ) ? Reader::nobody() : Reader::of( get_current_user_id() );

		return $reader->where( DB::wpdb()->posts, self::types( $query ) );
	}

	/**
	 * Has WordPress ask the filters for a query that can find contents, and forgets what the same object has asked before.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 */
	public static function let_filters_in( WP_Query $query ): void {
		unset( self::$known[ $query ] );
		self::come_last();
		if ( self::concerns( $query ) ) {
			$query->set( 'suppress_filters', false );
		}
	}

	/**
	 * Puts the functions for the finished statement and what comes after it behind those somebody has added since. On a hook that is running they would get lost.
	 *
	 * @since 0.1.0
	 */
	private static function come_last(): void {
		$last = array(
			'posts_pre_query'   => 'insist',
			'posts_request_ids' => 'ask_for_ids',
			'found_posts'       => 'limit_total',
		);
		foreach ( $last as $hook => $method ) {
			if ( ! doing_filter( $hook ) ) {
				foreach ( self::LAST as $priority ) {
					remove_filter( $hook, array( self::class, $method ), $priority );
					add_filter( $hook, array( self::class, $method ), $priority, 2 );
				}
			}
		}
	}

	/**
	 * Adds the condition to a query.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $clauses Parts of the query.
	 * @param mixed $query   Query, a `WP_Query`. Other plugins ask these hooks for queries of their own as well. Without one it can be for any posts.
	 * @return mixed
	 */
	public static function limit_posts( mixed $clauses, mixed $query = null ): mixed {
		$query = $query instanceof WP_Query ? $query : new WP_Query();
		if ( array() === Audiences::types() || self::is_saving( $query ) ) {
			return $clauses;
		}
		$concerns        = self::concerns( $query );
		$condition       = $concerns ? self::condition( $query ) : Reader::where_other( DB::wpdb()->posts );
		$clauses         = (array) $clauses;
		$join            = DB::join( $clauses['join'] ?? '', $condition );
		$clauses['join'] = DB::limit( $clauses['join'] ?? '', $condition );
		if ( $concerns ) {
			self::$known         ??= new WeakMap();
			self::$known[ $query ] = array(
				'join'       => $join,
				'statements' => array(),
				'total'      => null,
				'rows'       => null,
			);
		}

		return $clauses;
	}

	/**
	 * Remembers a statement as WordPress wrote it. What others make of it does not count for contents. There is no telling what it finds then, and whoever wants another order or less has hooks for the parts of it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $statement Statement for the posts or for their IDs.
	 * @param mixed $query     Query, a `WP_Query`.
	 * @return mixed The same.
	 */
	public static function keep_statement( mixed $statement, mixed $query = null ): mixed {
		if ( $query instanceof WP_Query && isset( self::$known[ $query ] ) ) {
			$known = self::$known[ $query ];
			// The first one stays: others ask the hook by themselves.
			$known['statements']  += array( (string) current_filter() => (string) $query->request );
			self::$known[ $query ] = $known;
			self::come_last();
		}

		return $statement;
	}

	/**
	 * Asks for the IDs of contents with the statement of WordPress as well.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $statement Statement for the IDs of the posts.
	 * @param mixed $query     Query, a `WP_Query`.
	 * @return mixed
	 */
	public static function ask_for_ids( mixed $statement, mixed $query = null ): mixed {
		return $query instanceof WP_Query ? self::$known[ $query ]['statements']['posts_request_ids'] ?? $statement : $statement;
	}

	/**
	 * Keeps how many contents the database counted. It has to be asked before somebody else asks it anything, since it tells the number of the last statement only.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $statement Statement for the number of the posts.
	 * @param mixed $query     Query, a `WP_Query`.
	 * @return mixed
	 */
	public static function count( mixed $statement, mixed $query = null ): mixed {
		if ( ! $query instanceof WP_Query || ! isset( self::$known[ $query ] ) ) {
			return $statement;
		}
		$total                 = self::$known[ $query ]['total'] ?? (int) DB::wpdb()->get_var( 'SELECT FOUND_ROWS()' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The question of WordPress.
		self::$known[ $query ] = array( 'total' => $total ) + self::$known[ $query ];

		return "SELECT $total";
	}

	/**
	 * Has the database answer a query for contents, with the statement of WordPress, and nobody else. A search service knows no audience, and its number of
	 * hits would tell that there is more. Without the condition the query finds nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $posts Answer of somebody else, or null.
	 * @param mixed $query Query, a `WP_Query`.
	 * @return mixed
	 */
	public static function insist( mixed $posts, mixed $query = null ): mixed {
		if ( ! $query instanceof WP_Query || ( ! isset( self::$known[ $query ] ) && ! self::concerns( $query ) ) ) {
			return $posts;
		}
		$known                = self::$known[ $query ] ?? null;
		$statement            = $known['statements']['posts_request'] ?? '';
		$query->found_posts   = 0;
		$query->max_num_pages = 0;
		if ( null === $known || ! str_contains( $statement, $known['join'] ) ) {
			return array();
		}
		$query->request = $statement;

		if ( 'id=>parent' !== $query->get( 'fields' ) || ! Tree::concerns( self::types( $query ) ) ) {
			return null;
		}
		// This runs twice.
		$rows                  = $known['rows'] ?? self::rows( $query, $statement );
		self::$known[ $query ] = array( 'rows' => $rows ) + self::$known[ $query ];

		return $rows;
	}

	/**
	 * Asks the database for IDs with their parents, in the place of WordPress. It has no hook between the answer and whoever asked, and the parents have to be those somebody sees.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query     Query.
	 * @param string   $statement Statement of WordPress.
	 * @return list<object>
	 */
	private static function rows( WP_Query $query, string $statement ): array {
		$types = self::types( $query );
		$wpdb  = DB::wpdb();
		$rows  = (array) $wpdb->get_results( $statement ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter -- The question of WordPress, which prepared it.
		if ( str_contains( $statement, 'SQL_CALC_FOUND_ROWS' ) && isset( self::$known[ $query ] ) ) {
			// WordPress asks for it later. The database tells the number of the last statement only, and more follow here.
			self::$known[ $query ] = array( 'total' => (int) $wpdb->get_var( 'SELECT FOUND_ROWS()' ) ) + self::$known[ $query ]; // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- As in `count()`.
		}

		return Tree_Queries::show_rows( $rows, array() !== $types && array() === array_diff( $types, Tree::types() ) );
	}

	/**
	 * Lets nobody make the number of contents higher than the database counted. Somebody who skips the first ones takes them off here.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $total Number of posts.
	 * @param mixed $query Query, a `WP_Query`.
	 * @return mixed
	 */
	public static function limit_total( mixed $total, mixed $query = null ): mixed {
		return $query instanceof WP_Query && isset( self::$known[ $query ] ) ? min( is_numeric( $total ) ? (int) $total : 0, self::$known[ $query ]['total'] ?? count( (array) $query->posts ) ) : $total;
	}

	/**
	 * Leaves comments on contents out of the comment feeds.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $join Joins so far.
	 * @return mixed
	 */
	public static function limit_comment_feed( mixed $join ): mixed {
		return DB::limit( $join, Reader::nobody()->where_comment( DB::wpdb()->comments ) );
	}

	/**
	 * Skips contents somebody does not see on the way to the previous or the next one.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $join           Joins so far. The posts are called `p` there.
	 * @param mixed $in_same_term   Not used.
	 * @param mixed $excluded_terms Not used.
	 * @param mixed $taxonomy       Not used.
	 * @param mixed $post           Post to start from, a `WP_Post`. Old themes ask without it.
	 * @return mixed
	 */
	public static function limit_neighbours( mixed $join, mixed $in_same_term = false, mixed $excluded_terms = '', mixed $taxonomy = '', mixed $post = null ): mixed {
		return self::limit_type( $join, 'p', $post instanceof WP_Post ? $post->post_type : '' );
	}

	/**
	 * Leaves contents somebody does not see out of the list of months, years or titles.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $join      Joins so far.
	 * @param mixed $arguments Arguments of `wp_get_archives()`.
	 * @return mixed
	 */
	public static function limit_archives( mixed $join, mixed $arguments = null ): mixed {
		$type = is_array( $arguments ) ? $arguments['post_type'] ?? '' : '';

		return self::limit_type( $join, DB::wpdb()->posts, is_string( $type ) ? $type : '' );
	}

	/**
	 * Adds the condition to a query for the posts of one type.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $join  Joins so far.
	 * @param string $posts Name of the table of the posts in the query, or its alias.
	 * @param string $type  Post type. Empty for all of them.
	 * @return mixed
	 */
	private static function limit_type( mixed $join, string $posts, string $type ): mixed {
		if ( array() === Audiences::types() ) {
			return $join;
		}

		return DB::limit( $join, Reader::concerns( array( $type ) ) ? Reader::of( get_current_user_id() )->where( $posts, array( $type ) ) : Reader::where_other( $posts ) );
	}

	/**
	 * Has WordPress keep the comments it found for each reader on their own. It keeps them by the question alone and would give the next one the same.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Comment_Query $query Query.
	 */
	public static function separate_comments( WP_Comment_Query $query ): void {
		if ( ! self::$has_all_comments && Reader::concerns( array() ) ) {
			$domain                            = $query->query_vars['cache_domain'] ?? '';
			$query->query_vars['cache_domain'] = ( is_string( $domain ) ? $domain : '' ) . ':' . md5( Reader::of( get_current_user_id() )->where( 'commented' ) . wp_cache_get_last_changed( 'posts' ) );
		}
	}

	/**
	 * Leaves comments on contents somebody does not see out of a query.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $clauses Parts of the query.
	 * @param mixed $query   Query, a `WP_Comment_Query`.
	 * @return mixed
	 */
	public static function limit_comments( mixed $clauses, mixed $query = null ): mixed {
		if ( self::$has_all_comments || ! is_array( $clauses ) || ! Reader::concerns( array() ) ) {
			return $clauses;
		}
		$asked           = $query instanceof WP_Comment_Query ? $query->query_vars : array();
		$is_few          = array() !== array_filter( array_intersect_key( $asked, array_flip( array( 'post_id', 'post__in', 'comment__in' ) ) ) );
		$clauses['join'] = DB::limit( $clauses['join'] ?? '', Reader::of( get_current_user_id() )->where_comment( DB::wpdb()->comments, $is_few ) );

		return $clauses;
	}
}
