<?php
/**
 * Hidden taxonomies of contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Database\DB;
use IntraPress\Database\Term_Map;
use IntraPress\Organization\Hidden_Terms;
use IntraPress\Organization\Inheritance;
use WP_Error;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps what says for whom and in whose name a content is written, as terms of hidden taxonomies whose slug is a key.
 *
 * The keys name departments, locations and committees. So the terms are left out wherever WordPress shows, counts, exports or imports terms, and nobody has a right for them. **Every place that has to treat them in another way than
 * the terms of a category asks here,** so that a taxonomy that is added is protected everywhere at once.
 *
 * It knows no rules and asks for no rights: `Editor` and `Senders` do.
 *
 * @since 0.1.0
 */
final class Term_Store {

	/**
	 * Group in the object cache.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const GROUP = 'intrapress_audience';

	/**
	 * What `within()` has read last: when and for what, and the keys of each taxonomy.
	 *
	 * @since 0.1.0
	 *
	 * @var array{string, array<string, array<int, string>>}
	 */
	private static array $read = array( '', array() );

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// Before the post types, which name them.
		add_action( 'init', array( self::class, 'register_types' ), 5 );
		add_action( 'added_term_relationship', array( self::class, 'forget_queries' ), 10, 3 );
		add_action( 'deleted_term_relationships', array( self::class, 'forget_queries' ), 10, 3 );
		add_filter( 'request', array( self::class, 'leave_out_of_address' ) );
		add_filter( 'wp_import_post_terms', array( self::class, 'leave_out' ) );
		add_filter( 'terms_clauses', array( self::class, 'leave_out_of_lists' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Returns the names of the taxonomies.
	 *
	 * @since 0.1.0
	 *
	 * @return string[]
	 *
	 * @phpstan-return array{'intrapress_audience', 'intrapress_sender'}
	 */
	public static function names(): array {
		return array( Audiences::TAXONOMY, Senders::TAXONOMY );
	}

	/**
	 * Tells whether a taxonomy is one of them.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $name Name of a taxonomy.
	 * @return bool
	 */
	public static function has( mixed $name ): bool {
		return in_array( $name, self::names(), true );
	}

	/**
	 * Registers the taxonomies. The uninstall needs them as well.
	 *
	 * @since 0.1.0
	 */
	public static function register_types(): void {
		$texts = array(
			Audiences::TAXONOMY => array( _x( 'Audience', 'taxonomy general name', 'intrapress' ), __( 'Rules that say for whom a content is meant.', 'intrapress' ) ),
			Senders::TAXONOMY   => array( _x( 'Sender', 'taxonomy general name', 'intrapress' ), __( 'Area in whose name a content is written.', 'intrapress' ) ),
		);
		foreach ( self::names() as $name ) {
			register_taxonomy(
				$name,
				array(),
				array(
					'label'                 => $texts[ $name ][0] ?? $name,
					'description'           => $texts[ $name ][1] ?? '',
					'public'                => false,
					'show_ui'               => false,
					'show_tagcloud'         => false,
					'show_in_rest'          => false,
					// `the_taxonomies()` writes down the terms of every taxonomy a post has, and these are the keys.
					'template'              => ' ',
					'rewrite'               => false,
					'query_var'             => false,
					// Nobody sees the number. The usual way would look at every content for the whole organization with each change, see docs/data-model.md.
					'update_count_callback' => '_update_generic_term_count',
					'capabilities'          => array(
						'manage_terms' => 'do_not_allow',
						'edit_terms'   => 'do_not_allow',
						'delete_terms' => 'do_not_allow',
						'assign_terms' => 'do_not_allow',
					),
				)
			);
		}
	}

	/**
	 * Leaves out a question for the contents with one of these terms from the address of a list in the admin. Whoever tries the keys would learn sender and audience of a content they may only read. Everywhere else WordPress does the same for every taxonomy that is not public.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $variables Variables from the address.
	 * @return mixed
	 */
	public static function leave_out_of_address( mixed $variables ): mixed {
		if ( is_array( $variables ) && self::has( $variables['taxonomy'] ?? null ) ) {
			unset( $variables['taxonomy'], $variables['term'] );
		}

		return $variables;
	}

	/**
	 * Returns the content types that have a taxonomy.
	 *
	 * @since 0.1.0
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return list<string> Names of post types.
	 */
	public static function types( string $taxonomy ): array {
		$found = get_taxonomy( $taxonomy );

		return false === $found ? array() : array_values( array_filter( $found->object_type, 'post_type_exists' ) );
	}

	/**
	 * Returns the keys of a content.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $post_id  ID of the content.
	 * @param string $taxonomy Taxonomy.
	 * @return list<string>|WP_Error
	 */
	public static function keys( int $post_id, string $taxonomy ): array|WP_Error {
		// WordPress loads the terms of all posts of a list at once.
		$terms = get_object_term_cache( $post_id, $taxonomy );
		if ( array() === $terms ) {
			// It keeps the same if the database did not answer, see `term_ids()`.
			$ids = self::term_ids( $post_id, $taxonomy );
			if ( $ids instanceof WP_Error ) {
				return $ids;
			}
			$terms = array() === $ids ? array() : false;
		}

		return is_array( $terms ) ? array_values( array_map( static fn ( mixed $term ): string => $term instanceof WP_Term ? $term->slug : '', $terms ) ) : self::stored( $post_id, $taxonomy );
	}

	/**
	 * Returns the keys of a content as they are in the database now.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $post_id  ID of the content.
	 * @param string $taxonomy Taxonomy.
	 * @return list<string>|WP_Error
	 */
	public static function stored( int $post_id, string $taxonomy ): array|WP_Error {
		$wpdb = DB::wpdb();
		$rows = DB::rows( (string) $wpdb->prepare( 'SELECT term.slug FROM %i AS relation INNER JOIN %i AS kind ON kind.term_taxonomy_id = relation.term_taxonomy_id INNER JOIN %i AS term ON term.term_id = kind.term_id WHERE relation.object_id = %d AND kind.taxonomy = %s', $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, $post_id, $taxonomy ) );

		return null === $rows ? self::unreadable() : array_values( array_filter( array_column( $rows, 'slug' ), 'is_string' ) );
	}

	/**
	 * Returns the terms of a content as IDs, also those whose key this version does not know.
	 *
	 * WordPress keeps that a content has no terms, also if the database did not answer when it asked for them, such as for all posts of a list. A content without a term is open to more people
	 * than one of a committee, so that answer is checked.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $post_id  ID of the content.
	 * @param string $taxonomy Taxonomy.
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 */
	public static function term_ids( int $post_id, string $taxonomy ): array|WP_Error {
		$terms = get_object_term_cache( $post_id, $taxonomy );
		$known = is_array( $terms ) ? array_filter( $terms, static fn ( mixed $term ): bool => $term instanceof WP_Term ) : array();
		if ( array() !== $known && $known === $terms ) {
			return array_values( array_column( $known, 'term_taxonomy_id' ) );
		}
		// The stamp is taken before the tables are read. It changes with the terms of any content, see `forget_queries()`.
		$key   = "without:$taxonomy:$post_id";
		$stamp = wp_cache_get_last_changed( 'posts' );
		if ( wp_cache_get( $key, self::GROUP ) === $stamp ) {
			return array();
		}
		$wpdb = DB::wpdb();
		$rows = DB::rows( (string) $wpdb->prepare( 'SELECT relation.term_taxonomy_id AS id FROM %i AS relation INNER JOIN %i AS kind ON kind.term_taxonomy_id = relation.term_taxonomy_id WHERE relation.object_id = %d AND kind.taxonomy = %s', $wpdb->term_relationships, $wpdb->term_taxonomy, $post_id, $taxonomy ) );
		if ( null === $rows ) {
			return self::unreadable();
		}
		if ( array() === $rows ) {
			wp_cache_set( $key, $stamp, self::GROUP, DAY_IN_SECONDS );
		}

		return array_map( static fn ( array $row ): int => is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0, $rows );
	}

	/**
	 * Asks once for all contents of a list what `term_ids()` would ask for each of them: whether those without a term have none. What was begun and not finished has neither sender nor audience, and there can be many of them.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $post_ids IDs of the contents.
	 */
	public static function prime( array $post_ids ): void {
		$stamp = wp_cache_get_last_changed( 'posts' );
		$asked = array();
		foreach ( array_unique( $post_ids ) as $post_id ) {
			foreach ( self::names() as $taxonomy ) {
				if ( array() === get_object_term_cache( $post_id, $taxonomy ) && wp_cache_get( "without:$taxonomy:$post_id", self::GROUP ) !== $stamp ) {
					$asked[ $post_id ][ $taxonomy ] = true;
				}
			}
		}
		if ( array() === $asked ) {
			return;
		}
		$wpdb = DB::wpdb();
		$rows = DB::rows( (string) $wpdb->prepare( 'SELECT relation.object_id AS id, kind.taxonomy FROM %i AS relation INNER JOIN %i AS kind ON kind.term_taxonomy_id = relation.term_taxonomy_id WHERE kind.taxonomy IN ( %s, %s ) AND relation.object_id IN ( ', $wpdb->term_relationships, $wpdb->term_taxonomy, ...self::names() ) . DB::numbers( array_keys( $asked ) ) . ' )' ); // phpcs:ignore WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber -- The names are two.
		if ( null === $rows ) {
			// Each content is asked again, and says that it could not be read.
			return;
		}
		foreach ( $rows as $row ) {
			$post_id  = is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0;
			$taxonomy = is_string( $row['taxonomy'] ?? null ) ? $row['taxonomy'] : '';
			unset( $asked[ $post_id ][ $taxonomy ] );
		}
		foreach ( $asked as $post_id => $taxonomies ) {
			foreach ( array_keys( $taxonomies ) as $taxonomy ) {
				wp_cache_set( "without:$taxonomy:$post_id", $stamp, self::GROUP, DAY_IN_SECONDS );
			}
		}
	}

	/**
	 * Returns the keys for which a condition holds, also those no content has any more.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $taxonomies Taxonomies.
	 * @param string   $condition  Prepared SQL about the row `term`.
	 * @return array<string, array<int, string>>|WP_Error Each taxonomy to its keys by the ID of the term in the taxonomy.
	 */
	private static function listed( array $taxonomies, string $condition ): array|WP_Error {
		$wpdb = DB::wpdb();
		$in   = implode( ', ', array_fill( 0, count( $taxonomies ), '%s' ) );
		$rows = DB::rows( $wpdb->prepare( "SELECT kind.taxonomy, kind.term_taxonomy_id AS id, term.slug FROM %i AS term STRAIGHT_JOIN %i AS kind ON kind.term_id = term.term_id WHERE kind.taxonomy IN ( $in ) AND ", $wpdb->terms, $wpdb->term_taxonomy, ...array_values( $taxonomies ) ) . $condition ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each taxonomy.
		if ( null === $rows ) {
			return self::unreadable();
		}
		$keys = array_fill_keys( $taxonomies, array() );
		foreach ( $rows as $row ) {
			if ( is_string( $row['taxonomy'] ?? null ) && is_numeric( $row['id'] ?? null ) ) {
				$keys[ $row['taxonomy'] ][ (int) $row['id'] ] = is_string( $row['slug'] ?? null ) ? $row['slug'] : '';
			}
		}

		return $keys;
	}

	/**
	 * Returns the terms whose key names something in certain areas, such as a department.
	 *
	 * The same areas are looked for among the rules and among the senders, one after the other. The database reads the same rows for both, so it is asked once.
	 *
	 * @since 0.1.0
	 *
	 * @param string                                             $taxonomy  Taxonomy.
	 * @param string                                             $name      Name of the list.
	 * @param callable(): ?string                                $condition Returns prepared SQL about the row `term`, or null if the tree of the departments could not be read.
	 * @param callable(array<int, string>): (list<int>|WP_Error) $choose    Gets the keys and returns the IDs of those that belong to the list.
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 */
	public static function within( string $taxonomy, string $name, callable $condition, callable $choose ): array|WP_Error {
		return self::kept(
			"within:$taxonomy:$name",
			static function () use ( $taxonomy, $name, $condition, $choose ): array|WP_Error {
				$stamp = get_current_blog_id() . ":$name:" . Term_Map::stamp();
				if ( self::$read[0] !== $stamp ) {
					$sql  = $condition();
					$keys = null === $sql ? Inheritance::unreadable() : self::listed( self::names(), $sql );
					if ( $keys instanceof WP_Error ) {
						return $keys;
					}
					self::$read = array( $stamp, $keys );
				}

				return $choose( self::$read[1][ $taxonomy ] ?? array() );
			}
		);
	}

	/**
	 * Returns the terms that are closed: committees, and those this version does not know, since they could be one.
	 *
	 * Whoever wrote something or has a right for the whole organization needs them in every request. So the database leaves out what is known, and does not hand over thousands of keys.
	 *
	 * @since 0.1.0
	 *
	 * @param string                 $taxonomy Taxonomy.
	 * @param string                 $open     Regular expression for keys that are known and open.
	 * @param callable(string): bool $is       Whether a key that is left is closed.
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 */
	public static function closed( string $taxonomy, string $open, callable $is ): array|WP_Error {
		return self::kept(
			"closed:$taxonomy",
			static function () use ( $taxonomy, $open, $is ): array|WP_Error {
				$keys = self::listed( array( $taxonomy ), (string) DB::wpdb()->prepare( 'term.slug NOT REGEXP %s', $open ) );

				return $keys instanceof WP_Error ? $keys : array_keys( array_filter( $keys[ $taxonomy ] ?? array(), $is ) );
			}
		);
	}

	/**
	 * Keeps a list of terms until a term, a department or its inheritance changes.
	 *
	 * @since 0.1.0
	 *
	 * @param string                           $name Name of the list.
	 * @param callable(): (list<int>|WP_Error) $make Makes it.
	 * @return list<int>|WP_Error
	 */
	private static function kept( string $name, callable $make ): array|WP_Error {
		// The stamp is taken before the tables are read, see `Person_Table::prime()`.
		$key   = "$name:" . Term_Map::stamp();
		$known = wp_cache_get( $key, self::GROUP );
		if ( is_array( $known ) ) {
			return array_values( array_filter( $known, 'is_int' ) );
		}
		$list = $make();
		if ( ! $list instanceof WP_Error ) {
			wp_cache_set( $key, $list, self::GROUP, DAY_IN_SECONDS );
		}

		return $list;
	}

	/**
	 * Returns the keys that contents have, those in the Trash included.
	 *
	 * @since 0.1.0
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $like     Pattern for the key.
	 * @return list<string>|null Null if the database did not answer.
	 */
	public static function used( string $taxonomy, string $like ): ?array {
		$wpdb = DB::wpdb();
		$rows = DB::rows(
			(string) $wpdb->prepare(
				'SELECT term.slug FROM %i AS kind INNER JOIN %i AS term ON term.term_id = kind.term_id WHERE kind.taxonomy = %s AND term.slug LIKE %s AND EXISTS ( SELECT 1 FROM %i AS relation INNER JOIN %i AS post ON post.ID = relation.object_id WHERE relation.term_taxonomy_id = kind.term_taxonomy_id )',
				$wpdb->term_taxonomy,
				$wpdb->terms,
				$taxonomy,
				$like,
				$wpdb->term_relationships,
				$wpdb->posts
			)
		);

		return null === $rows ? null : array_values( array_filter( array_column( $rows, 'slug' ), 'is_string' ) );
	}

	/**
	 * Returns the term of a key, and adds it if no content had it before.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key      Key.
	 * @param string $taxonomy Taxonomy.
	 * @return int ID, or 0 if there is none with exactly this key.
	 */
	public static function term( string $key, string $taxonomy ): int {
		$found = get_term_by( 'slug', $key, $taxonomy );
		if ( false === $found ) {
			$added = wp_insert_term( $key, $taxonomy, array( 'slug' => $key ) );
			$found = is_array( $added ) ? get_term( $added['term_id'], $taxonomy ) : null;
		}

		// The slug decides who is meant, so one that a plugin has changed must not be used.
		return $found instanceof WP_Term && $found->slug === $key ? $found->term_id : 0;
	}

	/**
	 * Makes WordPress search for contents again after the terms of one have changed.
	 *
	 * It keeps the result of a query until a post changes, and only a query with `tax_query` until a term does.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $post_id  ID of the content.
	 * @param mixed  $tt_ids   ID of the term in its taxonomy, or a list of them.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function forget_queries( int $post_id, mixed $tt_ids, string $taxonomy ): void {
		if ( self::has( $taxonomy ) ) {
			wp_cache_set_posts_last_changed();
		}
	}

	/**
	 * Leaves the terms out when the importer of WordPress adds a content. The IDs in the keys are those of another site, where they stand
	 * for other departments and locations.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $terms Terms of the content.
	 * @return mixed
	 */
	public static function leave_out( mixed $terms ): mixed {
		return is_array( $terms ) ? array_values( array_filter( $terms, static fn ( mixed $term ): bool => ! is_array( $term ) || ! self::has( $term['domain'] ?? '' ) ) ) : $terms;
	}

	/**
	 * Leaves the terms of all contents out of lists of terms. Their keys would tell which committees and departments something is written for.
	 *
	 * WordPress asks for all terms of a taxonomy to show them. Those of certain contents and one with a certain key are still found. A query that names no taxonomy finds none of them, see `Hidden_Terms`.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $clauses    Parts of the query.
	 * @param mixed $taxonomies Taxonomies.
	 * @param mixed $arguments  Arguments of the query.
	 * @return mixed
	 */
	public static function leave_out_of_lists( mixed $clauses, mixed $taxonomies = array(), mixed $arguments = array() ): mixed {
		$taxonomies = (array) $taxonomies;
		$arguments  = (array) $arguments;
		// `term_exists()` asks for a term by its ID in this way. A block that names IDs does not.
		$is_certain = ! empty( $arguments['object_ids'] ) || ! empty( $arguments['slug'] ) || ( ! empty( $arguments['include'] ) && 'all' === ( $arguments['get'] ?? '' ) );
		$hidden     = array_filter( self::names(), static fn ( string $name ): bool => in_array( $name, $taxonomies, true ) );
		if ( $is_certain || ! is_array( $clauses ) || array() === $hidden ) {
			return $clauses;
		}

		return Hidden_Terms::without( $clauses, array_values( $hidden ) );
	}

	/**
	 * Returns the error for terms that cannot be read.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	public static function unreadable(): WP_Error {
		return Audiences::unreadable();
	}
}
