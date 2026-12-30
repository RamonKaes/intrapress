<?php
/**
 * Queries that ask for what stands below something, or say it.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Database\DB;
use WeakMap;
use WP_Comment_Query;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Has every query work with the tree as somebody sees it, see `Tree`. Which contents a query finds at all is decided by `Queries`.
 *
 * Somebody asks for what they see below something, and the database knows another place for it. So a query is given the parents of the database, WordPress writes the condition for them, and everybody else finds
 * in the query what was asked for. The answers name the parents somebody sees.
 *
 * @since 0.1.0
 */
final class Tree_Queries {

	/**
	 * Name of the property with which each content in a result says what it is shown below. If somebody saves it like that, it stays where it is, see `Tree_Changes`.
	 *
	 * It is there also if nothing is hidden, or it would tell that something is.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SHOWN = 'intrapress_shown_parent';

	/**
	 * What somebody asked for, as long as other IDs stand in its place, and these.
	 *
	 * @since 0.1.0
	 *
	 * @var WeakMap<WP_Query, array{asked: array{post_parent: mixed, post_parent__in: mixed, post_parent__not_in: mixed}, given: array{post_parent: mixed, post_parent__in: mixed, post_parent__not_in: mixed}}>|null
	 */
	private static ?WeakMap $asked = null;

	/**
	 * Registers the hooks. They come last, so that what other plugins ask for is covered as well.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		foreach ( Queries::LAST as $priority ) {
			add_action( 'pre_get_posts', array( self::class, 'ask' ), $priority );
			add_filter( 'the_posts', array( self::class, 'show' ), $priority );
		}
		// The last hook for the parts of a statement, together with the condition of the audience.
		add_filter( 'posts_clauses_request', array( self::class, 'sort' ), PHP_INT_MAX - 1, 2 );
		// Only here is it known whether another plugin has WordPress split the query anyway.
		add_filter( 'split_the_query', array( self::class, 'read_ids_first' ), PHP_INT_MAX, 4 );
		add_action( 'pre_get_comments', array( self::class, 'ask_for_comments' ), PHP_INT_MAX );
	}

	/**
	 * Puts the parents of the database in the place of those somebody asks for, until WordPress has written the statement.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $query Query, a `WP_Query`.
	 */
	public static function ask( mixed $query ): void {
		if ( ! $query instanceof WP_Query || ! Tree::concerns( Queries::types( $query ) ) ) {
			return;
		}
		$asked  = self::parents( $query );
		$before = self::$asked[ $query ] ?? null;
		if ( null !== $before ) {
			// This runs twice.
			if ( $before['given'] === $asked ) {
				return;
			}
			// Another plugin has asked for something else in between. What it left alone is what was asked for before, but a single parent went into the list.
			$is_list_new = $before['given']['post_parent__in'] !== $asked['post_parent__in'];
			foreach ( $asked as $name => $value ) {
				$is_new         = $before['given'][ $name ] !== $value || ( 'post_parent' === $name && $is_list_new );
				$asked[ $name ] = $is_new ? $value : $before['asked'][ $name ];
				$query->set( $name, $asked[ $name ] );
			}
			unset( self::$asked[ $query ] );
		}
		// WordPress takes the first one that says something, and reads the IDs in lists without a sign.
		$name = match ( true ) {
			is_numeric( $asked['post_parent'] )                                                 => 'post_parent',
			is_array( $asked['post_parent__in'] ) && array() !== $asked['post_parent__in']         => 'post_parent__in',
			is_array( $asked['post_parent__not_in'] ) && array() !== $asked['post_parent__not_in'] => 'post_parent__not_in',
			default                                                                             => null,
		};
		if ( null === $name ) {
			return;
		}
		$ids    = is_numeric( $asked[ $name ] ) ? array( (int) $asked[ $name ] ) : array_map( static fn ( mixed $id ): int => is_scalar( $id ) ? absint( $id ) : 0, (array) $asked[ $name ] );
		$stored = Tree::stored_parents( $ids );
		if ( 'post_parent__not_in' === $name ) {
			$query->set( $name, $stored );
		} elseif ( $stored !== $ids ) {
			$query->set( 'post_parent', '' );
			$query->set( 'post_parent__in', array() === $stored ? array( Known_Ids::NONE ) : $stored );
		}
		self::$asked         ??= new WeakMap();
		self::$asked[ $query ] = array(
			'asked' => $asked,
			'given' => self::parents( $query ),
		);
	}

	/**
	 * Returns what a query says about the parents of what it looks for.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 * @return array{post_parent: mixed, post_parent__in: mixed, post_parent__not_in: mixed}
	 */
	private static function parents( WP_Query $query ): array {
		return array(
			'post_parent'         => $query->get( 'post_parent' ),
			'post_parent__in'     => $query->get( 'post_parent__in' ),
			'post_parent__not_in' => $query->get( 'post_parent__not_in' ),
		);
	}

	/**
	 * Puts the parents of the database in the place of those of which somebody wants the comments. WordPress keeps the answer for these.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $query Query, a `WP_Comment_Query`.
	 */
	public static function ask_for_comments( mixed $query ): void {
		if ( ! $query instanceof WP_Comment_Query || empty( $query->query_vars['post_parent'] ) || ! Tree::concerns( array_filter( (array) ( $query->query_vars['post_type'] ?? '' ), 'is_string' ) ) ) {
			return;
		}
		$stored = Tree::stored_parents( array_map( 'intval', array_filter( (array) $query->query_vars['post_parent'], 'is_numeric' ) ) );

		$query->query_vars['post_parent'] = array() === $stored ? array( Known_Ids::NONE ) : $stored;
		// The same order, but named, and WordPress adds the ID to it. For comments of the same second it would depend on where the contents stand.
		if ( '' === ( $query->query_vars['orderby'] ?? '' ) ) {
			$query->query_vars['orderby'] = 'comment_date_gmt';
		}
	}

	/**
	 * Says again in the query what somebody asked for, and takes the parent out of the order: it is a number, and that of a hidden content would tell when it was written.
	 *
	 * The ID comes last, so that contents that are the same in everything else always have the same order.
	 *
	 * The finished order is searched for the column, not the argument `orderby` for its names. WordPress writes the column from a word, a list, an array and `post_parent__in`, and other plugins add it by themselves. Besides,
	 * a query for contents and pages together still sorts the pages by their parent, which the argument could not say. A text in the order, such as a slug somebody asks for, is no column.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $clauses Parts of the query.
	 * @param mixed $query   Query, a `WP_Query`.
	 * @return mixed
	 */
	public static function sort( mixed $clauses, mixed $query = null ): mixed {
		if ( ! $query instanceof WP_Query ) {
			return $clauses;
		}
		foreach ( self::$asked[ $query ]['asked'] ?? array() as $name => $value ) {
			$query->set( $name, $value );
		}
		unset( self::$asked[ $query ] );
		$types = Queries::types( $query );
		$order = is_array( $clauses ) ? $clauses['orderby'] ?? '' : '';
		if ( ! is_string( $order ) || '' === trim( $order ) || ! Tree::concerns( $types ) ) {
			return $clauses;
		}
		$posts  = DB::wpdb()->posts;
		$parent = '~\'(?:[^\'\\\\]++|\\\\.)*+\'(*SKIP)(*FAIL)|(?<![\w.`])(?:`?' . preg_quote( $posts, '~' ) . '`?\s*\.\s*)?`?\bpost_parent\b`?~i';
		$order  = (string) preg_replace( $parent, '( CASE WHEN ' . Tree::is_content( $posts ) . " THEN 0 ELSE $posts.post_parent END )", $order );
		if ( array() !== array_intersect( $types, array( 'any', ...Tree::types() ) ) ) {
			$order .= ", $posts.ID " . ( 1 === preg_match( '/\bDESC\s*$/i', $order ) ? 'DESC' : 'ASC' );
		}

		return array( 'orderby' => $order ) + $clauses;
	}

	/**
	 * Has WordPress read the IDs first and the posts from its cache. It would read all of them once more otherwise, since the results are copies.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $is_split  Whether it does so anyway.
	 * @param mixed $query     Query, a `WP_Query`.
	 * @param mixed $statement Statement of WordPress for the whole posts.
	 * @param mixed $clauses   Parts of it.
	 * @return mixed
	 */
	public static function read_ids_first( mixed $is_split, mixed $query = null, mixed $statement = '', mixed $clauses = array() ): mixed {
		// Not if somebody wants other columns, or has another statement.
		return $is_split || ( $query instanceof WP_Query && $query->request === $statement && is_array( $clauses ) && DB::wpdb()->posts . '.*' === ( $clauses['fields'] ?? '' ) && Tree::concerns( Queries::types( $query ) ) );
	}

	/**
	 * Says of each content in a result what stands above it as somebody sees it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $posts Posts.
	 * @return mixed
	 */
	public static function show( mixed $posts ): mixed {
		/**
		 * Contents, see `Tree::has()`.
		 *
		 * @var array<WP_Post> $contents
		 */
		$contents = is_array( $posts ) ? array_filter( $posts, array( Tree::class, 'has' ) ) : array();
		if ( ! is_array( $posts ) || array() === $contents ) {
			return $posts;
		}
		$stored = array();
		foreach ( $contents as $post ) {
			$stored[ (int) $post->ID ] = $post->post_parent;
		}
		$shown = Tree::shown( $stored, array_keys( $stored ) );
		foreach ( $contents as $index => $post ) {
			// A copy, since WordPress keeps the object itself for everybody.
			$place           = array_fill_keys( array( 'post_parent', self::SHOWN ), $shown[ (int) $post->ID ] );
			$posts[ $index ] = new WP_Post( (object) ( $place + get_object_vars( $post ) ) );
		}

		return $posts;
	}

	/**
	 * Says the same of rows that have an ID and a parent only. WordPress has no hook for them.
	 *
	 * @since 0.1.0
	 *
	 * @param object[] $rows         Rows of the database.
	 * @param bool     $are_contents Whether it is known that they are contents that can stand below others.
	 * @return list<object>
	 *
	 * @phpstan-return list<object{ID: int, post_parent: int}&\stdClass>
	 */
	public static function show_rows( array $rows, bool $are_contents ): array {
		$stored = array();
		foreach ( $rows as $row ) {
			if ( isset( $row->ID, $row->post_parent ) && is_numeric( $row->ID ) && is_numeric( $row->post_parent ) ) {
				$stored[ (int) $row->ID ] = (int) $row->post_parent;
			}
		}
		// WordPress keeps the parents it gets for everybody, but not if it has them already.
		wp_cache_add_multiple( array_combine( array_map( static fn ( int $id ): string => "post_parent:$id", array_keys( $stored ) ), $stored ), 'posts' );
		$contents = $stored;
		if ( ! $are_contents && array() !== $stored ) {
			$posts    = DB::wpdb()->posts;
			$contents = array_intersect_key( $stored, array_column( DB::rows( "SELECT $posts.ID FROM $posts WHERE $posts.ID IN ( " . DB::numbers( array_keys( $stored ) ) . ' ) AND ' . Tree::is_content( $posts ) ) ?? array(), 'ID', 'ID' ) );
		}
		$shown = Tree::shown( $contents, array_keys( $stored ) ) + $stored;

		return array_map(
			static fn ( int $id ): object => (object) array(
				'ID'          => $id,
				'post_parent' => $shown[ $id ],
			),
			array_keys( $stored )
		);
	}
}
