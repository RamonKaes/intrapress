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
 * Should the condition be missing all the same, or somebody else answer instead of the database, the query finds nothing.
 *
 * A feed has no contents of the intranet at all: programs read it without a login, keep it and pass it on.
 *
 * @since 0.1.0
 */
final class Queries {

	/**
	 * Conditions the running queries were given.
	 *
	 * @since 0.1.0
	 *
	 * @var WeakMap<WP_Query, string>|null
	 */
	private static ?WeakMap $conditions = null;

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
	 * Registers the hooks. They come last, so that nobody takes the condition out again.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'pre_get_posts', array( self::class, 'let_filters_in' ), PHP_INT_MAX );
		add_filter( 'posts_where', array( self::class, 'limit_posts' ), PHP_INT_MAX, 2 );
		add_filter( 'posts_pre_query', array( self::class, 'insist' ), PHP_INT_MAX, 2 );
		add_filter( 'comment_feed_where', array( self::class, 'limit_comment_feed' ), PHP_INT_MAX );
		add_filter( 'get_previous_post_where', array( self::class, 'limit_neighbours' ), PHP_INT_MAX, 5 );
		add_filter( 'get_next_post_where', array( self::class, 'limit_neighbours' ), PHP_INT_MAX, 5 );
		add_filter( 'getarchives_where', array( self::class, 'limit_archives' ), PHP_INT_MAX, 2 );
		add_action( 'pre_get_comments', array( self::class, 'separate_comments' ), PHP_INT_MAX );
		add_filter( 'comments_clauses', array( self::class, 'limit_comments' ), PHP_INT_MAX, 2 );
		// WordPress saves a revision at 10 or, since version 6.4, at 9.
		add_action( 'post_updated', array( self::class, 'begin_saving' ), 9 );
		add_action( 'post_updated', array( self::class, 'end_saving' ), 11, 0 );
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
		$is_saving = array( 'revision' ) === self::types( $query ) && $query->get( 'post_parent' ) > 0 && in_array( $query->get( 'post_parent' ), self::$saved, true );

		return ! $is_saving && Reader::concerns( self::types( $query ) );
	}

	/**
	 * Returns the post types a query names.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 * @return list<string> Empty if it names none.
	 */
	private static function types( WP_Query $query ): array {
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
	 * Has WordPress ask the filters for a query that can find contents.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 */
	public static function let_filters_in( WP_Query $query ): void {
		if ( self::concerns( $query ) ) {
			$query->set( 'suppress_filters', false );
		}
	}

	/**
	 * Adds the condition to a query.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed    $where Conditions so far.
	 * @param WP_Query $query Query.
	 * @return mixed
	 */
	public static function limit_posts( mixed $where, WP_Query $query ): mixed {
		if ( ! self::concerns( $query ) ) {
			return $where;
		}
		$condition                  = self::condition( $query );
		self::$conditions         ??= new WeakMap();
		self::$conditions[ $query ] = $condition;

		return ( is_string( $where ) ? $where : '' ) . " AND $condition";
	}

	/**
	 * Finds nothing if the condition did not get into the query, and lets nobody else answer. A search service knows no audience, and its number of
	 * hits would tell that there is more.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed    $posts Answer of somebody else, or null.
	 * @param WP_Query $query Query.
	 * @return mixed
	 */
	public static function insist( mixed $posts, WP_Query $query ): mixed {
		if ( ! self::concerns( $query ) ) {
			return $posts;
		}
		$condition            = self::$conditions[ $query ] ?? '';
		$query->found_posts   = 0;
		$query->max_num_pages = 0;

		return '' !== $condition && str_contains( (string) $query->request, $condition ) ? null : array();
	}

	/**
	 * Leaves comments on contents out of the comment feeds.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $where Conditions so far, with the word `WHERE`.
	 * @return mixed
	 */
	public static function limit_comment_feed( mixed $where ): mixed {
		// Whatever another plugin leaves of it, this condition stands there.
		return ( is_string( $where ) && '' !== trim( $where ) ? "$where AND " : 'WHERE ' ) . Reader::nobody()->where_comment( DB::wpdb()->comments );
	}

	/**
	 * Skips contents somebody does not see on the way to the previous or the next one.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $where          Conditions so far. The posts are called `p` there.
	 * @param mixed   $in_same_term   Not used.
	 * @param mixed   $excluded_terms Not used.
	 * @param mixed   $taxonomy       Not used.
	 * @param WP_Post $post           Post to start from.
	 * @return mixed
	 */
	public static function limit_neighbours( mixed $where, mixed $in_same_term, mixed $excluded_terms, mixed $taxonomy, WP_Post $post ): mixed {
		return is_string( $where ) && Reader::concerns( array( $post->post_type ) ) ? $where . ' AND ' . Reader::of( get_current_user_id() )->where( 'p', array( $post->post_type ) ) : $where;
	}

	/**
	 * Leaves contents somebody does not see out of the list of months, years or titles.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $where     Conditions so far.
	 * @param mixed[] $arguments Arguments of `wp_get_archives()`.
	 * @return mixed
	 */
	public static function limit_archives( mixed $where, array $arguments ): mixed {
		$type = $arguments['post_type'] ?? '';

		return is_string( $where ) && is_string( $type ) && Reader::concerns( array( $type ) ) ? $where . ' AND ' . Reader::of( get_current_user_id() )->where( DB::wpdb()->posts, array( $type ) ) : $where;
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
		$where            = is_string( $clauses['where'] ?? null ) ? $clauses['where'] : '';
		$asked            = $query instanceof WP_Comment_Query ? $query->query_vars : array();
		$is_few           = array() !== array_filter( array_intersect_key( $asked, array_flip( array( 'post_id', 'post__in', 'comment__in' ) ) ) );
		$clauses['where'] = ( '' === $where ? '' : "$where AND " ) . Reader::of( get_current_user_id() )->where_comment( DB::wpdb()->comments, $is_few );

		return $clauses;
	}
}
