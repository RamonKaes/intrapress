<?php
/**
 * Contents below others.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use IntraPress\Database\DB;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Says what stands above a content, as somebody sees it: the next one above that they see. This is the only place that decides it.
 *
 * A content that somebody does not see looks as if it had been deleted. `wp_delete_post()` moves what stood below it one level up, and that is where it is shown, however many hidden ones stand one above the other. The database
 * keeps the true place, and the ID of a hidden content never comes out of here except for a statement to the database, see `stored_parents()`.
 *
 * If the database does not answer, a content stands at the top.
 *
 * @since 0.1.0
 */
final class Tree {

	/**
	 * What is known of posts that stand above others, for one reader: whether they see it, whether it is no longer there, and what stands above it.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, array{is_seen: bool, is_gone: bool, above: int}>
	 */
	private static array $known = array();

	/**
	 * The reader for whom that was asked last.
	 *
	 * @since 0.1.0
	 *
	 * @var Reader|null
	 */
	private static ?Reader $reader = null;

	/**
	 * Their condition for the database.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private static string $where = '';

	/**
	 * What that depends on: the condition, and the state of the posts.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private static string $key = '';

	/**
	 * Returns the content types in which one can stand below another one.
	 *
	 * @since 0.1.0
	 *
	 * @return list<string>
	 */
	public static function types(): array {
		return array_values( array_filter( Audiences::types(), 'is_post_type_hierarchical' ) );
	}

	/**
	 * Tells whether a post is such a content.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post Post.
	 * @return bool
	 *
	 * @phpstan-assert-if-true =WP_Post $post
	 */
	public static function has( mixed $post ): bool {
		return $post instanceof WP_Post && in_array( $post->post_type, self::types(), true );
	}

	/**
	 * Tells whether a query for posts of some types can find such contents. It finds none of a module that is off, so nothing has to be done for them.
	 *
	 * The settings are read only if it asks for such a type: another plugin can ask for posts while it answers for a setting.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $types Names of post types. None and `any` stand for all of them, as in `WP_Query`.
	 * @return bool
	 */
	public static function concerns( array $types ): bool {
		$is_any = array() === $types || array() !== array_intersect( $types, array( '', 'any' ) );
		$asked  = $is_any ? self::types() : array_intersect( $types, self::types() );

		return array() !== $asked && array() !== array_diff( $asked, Audiences::switched_off() );
	}

	/**
	 * Returns the next one above a content that whoever is logged in sees.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Content.
	 * @return int|null ID, 0 if it stands at the top for them, or null if the database does not answer.
	 */
	public static function above( WP_Post $post ): ?int {
		// The object at hand can be a result of a query, which has the shown one already. WordPress takes 0 for the post of the loop.
		$id     = (int) $post->ID;
		$stored = (int) ( ( $id > 0 ? get_post( $id ) : null ) ?? $post )->post_parent;

		return self::look_up( array( $stored ) ) ? self::shown( array( $id => $stored ) )[ $id ] : null;
	}

	/**
	 * Returns all of them above a content, the next one first.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Content.
	 * @return list<int<1, max>> IDs.
	 */
	public static function all_above( WP_Post $post ): array {
		return self::all_above_each( array( (int) $post->ID ) )[ (int) $post->ID ];
	}

	/**
	 * Returns the same for several contents. The database is asked once for each level, however many contents there are.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs of the contents.
	 * @return array<int, list<int<1, max>>> For the ID of each content those above it.
	 */
	public static function all_above_each( array $ids ): array {
		$found = array_fill_keys( $ids, array() );
		$next  = array_combine( $ids, $ids );
		while ( array() !== $next ) {
			self::look_up( array_values( $next ) );
			$next = self::shown( array_map( static fn ( int $id ): int => self::$known[ $id ]['above'] ?? 0, $next ) );
			foreach ( $next as $id => $above ) {
				// Two requests at once could have made a circle.
				if ( $above < 1 || in_array( $above, $found[ $id ], true ) ) {
					unset( $next[ $id ] );
				} else {
					$found[ $id ][] = $above;
				}
			}
		}

		return $found;
	}

	/**
	 * Returns those of several contents that whoever is logged in sees.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs of the contents.
	 * @return int[]|null IDs, or null if the database does not answer.
	 */
	public static function seen( array $ids ): ?array {
		return self::look_up( $ids ) ? array_filter( $ids, static fn ( int $id ): bool => self::$known[ $id ]['is_seen'] ?? false ) : null;
	}

	/**
	 * Returns for several contents what stands above each of them, as whoever is logged in sees it. The database is asked once for each level that is hidden, however many contents there are.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, int> $stored For the ID of a content that of what the database has above it.
	 * @param int[]           $seen   IDs of contents they are known to see, such as those a query has found.
	 * @return array<int, int<0, max>> For the ID of each content that of what is shown above it, or 0.
	 */
	public static function shown( array $stored, array $seen = array() ): array {
		// Another plugin can put a post without a parent into a result.
		$stored = array_map( 'intval', $stored );
		$seen   = array_flip( $seen );
		self::look_up( array_values( array_diff( $stored, array_keys( $seen ) ) ) );
		$shown = array();
		foreach ( $stored as $id => $above ) {
			$passed = array();
			while ( $above > 0 && ! isset( $seen[ $above ] ) && ! ( self::$known[ $above ]['is_seen'] ?? false ) ) {
				$next             = isset( $passed[ $above ] ) ? 0 : self::$known[ $above ]['above'] ?? 0;
				$passed[ $above ] = true;
				$above            = $next;
			}
			$shown[ $id ] = $above > 0 && $above !== $id ? $above : 0;
		}

		return $shown;
	}

	/**
	 * Returns the parents the database has for what is shown below some posts: these posts, and the hidden contents below them with nothing in between that whoever is logged in sees. For a statement only, since it has IDs of hidden contents.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs of the posts, 0 for the top.
	 * @return list<int> IDs. Without a hidden content somebody asks for, as nothing is shown below it.
	 */
	public static function stored_parents( array $ids ): array {
		self::look_up( $ids );
		// Below one that is gone other posts can stand, and another plugin may look for them.
		$parents = array_values( array_unique( array_filter( $ids, static fn ( int $id ): bool => $id < 1 || ( self::$known[ $id ]['is_seen'] ?? false ) || ( self::$known[ $id ]['is_gone'] ?? false ) ) ) );
		$posts   = DB::wpdb()->posts;
		$type    = self::is_content( $posts );
		$hidden  = 'NOT ' . Reader::of( get_current_user_id() )->where( $posts, self::types() );
		$number  = static fn ( mixed $value ): int => is_numeric( $value ) ? (int) $value : 0;
		$next    = $parents;
		$below   = in_array( 0, $parents, true ) ? array() : null;
		if ( null !== $below ) {
			// Most of the hidden ones belong to the top, so all of them are read at once. What stands below one that is gone is shown there as well.
			$rows = DB::rows( "SELECT $posts.ID, $posts.post_parent, $hidden AS is_hidden, above.ID IS NULL AS is_gone FROM $posts LEFT JOIN $posts AS above ON above.ID = $posts.post_parent WHERE $type HAVING is_hidden = 1 OR ( post_parent > 0 AND is_gone = 1 )" );
			foreach ( $rows ?? array() as $row ) {
				$parent = $number( $row['post_parent'] ?? 0 );
				if ( ! empty( $row['is_hidden'] ) ) {
					$below[ $parent ][] = $number( $row['ID'] ?? 0 );
				}
				if ( ! empty( $row['is_gone'] ) ) {
					$next[] = $parent;
				}
			}
		}
		$found = array();
		while ( array() !== $next ) {
			$found += array_fill_keys( $next, true );
			$lower  = null === $below
				? array_map( $number, array_column( DB::rows( "SELECT $posts.ID FROM $posts WHERE $posts.post_parent IN ( " . DB::numbers( $next ) . " ) AND $type AND $hidden" ) ?? array(), 'ID' ) )
				: array_merge( ...array_map( static fn ( int $id ): array => $below[ $id ] ?? array(), array_values( array_unique( $next ) ) ) );
			$next   = array_filter( $lower, static fn ( int $id ): bool => ! isset( $found[ $id ] ) );
		}

		return array_keys( $found );
	}

	/**
	 * Returns the condition for contents that can stand below others.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of the posts in the statement.
	 * @return string Prepared SQL.
	 */
	public static function is_content( string $posts ): string {
		$types = self::types();

		return array() === $types ? '1 = 0' : (string) DB::wpdb()->prepare( '%i.post_type IN ( ' . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' )', $posts, ...$types ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each type.
	}

	/**
	 * Finds out about posts whether whoever is logged in sees them, and what stands above those that are hidden, up to one that is not.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs.
	 * @return bool False if the database does not answer.
	 */
	private static function look_up( array $ids ): bool {
		$posts  = DB::wpdb()->posts;
		$reader = Reader::of( get_current_user_id() );
		// It is another one after each change of the posts or of what somebody may see, but also in each new second.
		if ( self::$reader !== $reader ) {
			self::$reader = $reader;
			self::$where  = $reader->where( $posts );
			// Another audience counts as a change of the posts, see `Term_Store::forget_queries()`.
			$key         = md5( self::$where . wp_cache_get_last_changed( 'posts' ) );
			self::$known = self::$key === $key ? self::$known : array();
			self::$key   = $key;
		}
		$where = self::$where;
		$next  = self::unknown( $ids );
		while ( array() !== $next ) {
			$rows = DB::rows( "SELECT $posts.ID, $posts.post_parent, $where AS is_seen FROM $posts WHERE $posts.ID IN ( " . DB::numbers( $next ) . ' )' );
			if ( null === $rows ) {
				// What is known of a hidden one without the one above it would look like an answer to the next who asks.
				self::$known = array();

				return false;
			}
			$above = array_column( $rows, 'post_parent', 'ID' );
			$seen  = array_column( $rows, 'is_seen', 'ID' );
			foreach ( $next as $id ) {
				// One that is gone counts as hidden.
				self::$known[ $id ] = array(
					'is_seen' => ! empty( $seen[ $id ] ),
					'is_gone' => ! isset( $seen[ $id ] ),
					'above'   => is_numeric( $above[ $id ] ?? null ) ? (int) $above[ $id ] : 0,
				);
			}
			$hidden = array_filter( $next, static fn ( int $id ): bool => ! self::$known[ $id ]['is_seen'] );
			$next   = self::unknown( array_map( static fn ( int $id ): int => self::$known[ $id ]['above'], $hidden ) );
		}

		return true;
	}

	/**
	 * Returns the IDs nothing is known of yet, each once.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs, 0 for none.
	 * @return list<int>
	 */
	private static function unknown( array $ids ): array {
		return array_values( array_unique( array_filter( $ids, static fn ( int $id ): bool => $id > 0 && ! isset( self::$known[ $id ] ) ) ) );
	}
}
