<?php
/**
 * Audiences of contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Database\DB;
use IntraPress\Permissions\Module;
use stdClass;
use WP_Error;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Knows the rules of each content. They are terms of a hidden taxonomy, one for each rule, whose slug is the key of the rule.
 *
 * That form was measured, see docs/data-model.md. Nobody may assign the terms in a way of WordPress, since the right depends on the rule: `Editor`
 * writes them. A content without a rule is for nobody.
 *
 * @since 0.1.0
 */
final class Audiences {

	/**
	 * Name of the taxonomy. A content type that has an audience names it in `taxonomies` when it is registered.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const TAXONOMY = 'intrapress_audience';

	/**
	 * Group in the object cache.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const GROUP = 'intrapress_audience';

	/**
	 * Number of rules a content can have.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const LIMIT = 50;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// Before the post types, which name it.
		add_action( 'init', array( self::class, 'register_type' ), 5 );
		add_action( 'added_term_relationship', array( self::class, 'forget_queries' ), 10, 3 );
		add_action( 'deleted_term_relationships', array( self::class, 'forget_queries' ), 10, 3 );
		add_filter( 'wp_import_post_terms', array( self::class, 'leave_out' ) );
		add_filter( 'terms_clauses', array( self::class, 'leave_out_of_lists' ), PHP_INT_MAX, 3 );
	}

	/**
	 * Registers the taxonomy. The uninstall needs it as well.
	 *
	 * @since 0.1.0
	 */
	public static function register_type(): void {
		register_taxonomy(
			self::TAXONOMY,
			array(),
			array(
				'label'                 => _x( 'Audience', 'taxonomy general name', 'intrapress' ),
				'description'           => __( 'Rules that say for whom a content is meant.', 'intrapress' ),
				'public'                => false,
				'show_ui'               => false,
				'show_tagcloud'         => false,
				'show_in_rest'          => false,
				// `the_taxonomies()` writes down the terms of every taxonomy a post has, and these are the keys of the rules.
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

	/**
	 * Returns the content types that have an audience.
	 *
	 * @since 0.1.0
	 *
	 * @return list<string> Names of post types.
	 */
	public static function types(): array {
		$taxonomy = get_taxonomy( self::TAXONOMY );

		return false === $taxonomy ? array() : array_values( array_filter( $taxonomy->object_type, 'post_type_exists' ) );
	}

	/**
	 * Returns those of the content types whose module is switched off. They are among `types()` as well, or their files and comments would belong to nothing and be open to everybody.
	 *
	 * @since 0.1.0
	 *
	 * @return list<string> Names of post types.
	 */
	public static function switched_off(): array {
		return array_values( array_filter( self::types(), static fn ( string $type ): bool => false === self::module( $type )?->is_on() ) );
	}

	/**
	 * Returns the rules of a content. A rule this version does not know is not among them; nobody belongs to it.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return list<Rule>|WP_Error
	 */
	public static function of( int $post_id ): array|WP_Error {
		// WordPress loads the terms of all posts of a list at once.
		$terms = get_object_term_cache( $post_id, self::TAXONOMY );

		return is_array( $terms ) ? self::rules( array_map( static fn ( mixed $term ): string => $term instanceof WP_Term ? $term->slug : '', $terms ) ) : self::read( $post_id );
	}

	/**
	 * Returns the rules of a content as they are in the database now.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return list<Rule>|WP_Error
	 */
	private static function read( int $post_id ): array|WP_Error {
		$keys = self::keys( $post_id );

		return $keys instanceof WP_Error ? $keys : self::rules( $keys );
	}

	/**
	 * Returns the keys of the rules of a content as they are in the database now, also of those this version does not know.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return list<string>|WP_Error
	 */
	public static function keys( int $post_id ): array|WP_Error {
		$wpdb = DB::wpdb();
		$rows = DB::rows( (string) $wpdb->prepare( 'SELECT term.slug FROM %i AS relation INNER JOIN %i AS kind ON kind.term_taxonomy_id = relation.term_taxonomy_id INNER JOIN %i AS term ON term.term_id = kind.term_id WHERE relation.object_id = %d AND kind.taxonomy = %s', $wpdb->term_relationships, $wpdb->term_taxonomy, $wpdb->terms, $post_id, self::TAXONOMY ) );

		return null === $rows ? self::unreadable() : array_values( array_filter( array_column( $rows, 'slug' ), 'is_string' ) );
	}

	/**
	 * Returns all rules of a content as IDs, also those this version does not know.
	 *
	 * WordPress keeps that a content has no terms, also if the database did not answer when it asked for them, such as for all posts of a list. A content without a rule is open to more people
	 * than one of a committee, so that answer is checked.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 */
	public static function term_ids( int $post_id ): array|WP_Error {
		$terms = get_object_term_cache( $post_id, self::TAXONOMY );
		$known = is_array( $terms ) ? array_filter( $terms, static fn ( mixed $term ): bool => $term instanceof WP_Term ) : array();
		if ( array() !== $known && $known === $terms ) {
			return array_values( array_column( $known, 'term_taxonomy_id' ) );
		}
		// The stamp is taken before the tables are read. It changes with the rules of any content, see `forget_queries()`.
		$key   = "without_rules:$post_id";
		$stamp = wp_cache_get_last_changed( 'posts' );
		if ( wp_cache_get( $key, self::GROUP ) === $stamp ) {
			return array();
		}
		$wpdb = DB::wpdb();
		$rows = DB::rows( (string) $wpdb->prepare( 'SELECT relation.term_taxonomy_id AS id FROM %i AS relation INNER JOIN %i AS kind ON kind.term_taxonomy_id = relation.term_taxonomy_id WHERE relation.object_id = %d AND kind.taxonomy = %s', $wpdb->term_relationships, $wpdb->term_taxonomy, $post_id, self::TAXONOMY ) );
		if ( null === $rows ) {
			return self::unreadable();
		}
		if ( array() === $rows ) {
			wp_cache_set( $key, $stamp, self::GROUP, DAY_IN_SECONDS );
		}

		return array_map( static fn ( array $row ): int => is_numeric( $row['id'] ?? null ) ? (int) $row['id'] : 0, $rows );
	}

	/**
	 * Returns the module whose rights count for a content type. It is named when the type is registered, as `intrapress_module`.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Name of the post type.
	 * @return Module|null Null if none is named. No right opens such a content then, only the audience and having written it.
	 */
	public static function module( string $type ): ?Module {
		$name = get_object_vars( get_post_type_object( $type ) ?? new stdClass() )['intrapress_module'] ?? null;

		return is_string( $name ) ? Module::tryFrom( $name ) : null;
	}

	/**
	 * Makes rules from keys. One that this version does not know is left out.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $keys Keys.
	 * @return list<Rule> The same order each time.
	 */
	public static function rules( array $keys ): array {
		$keys = array_filter( $keys, 'is_string' );
		natsort( $keys );

		return array_values( array_filter( array_map( array( Rule::class, 'from_key' ), $keys ) ) );
	}

	/**
	 * Returns what the rules of all contents name, contents in the Trash included. For whoever wants to delete one of these.
	 *
	 * @since 0.1.0
	 *
	 * @param string $part `department`, `location`, `region`, `position` or `committee`.
	 * @param int    $id   ID to look for, or 0 for all.
	 * @return list<int>|null IDs. Null if the database did not answer.
	 */
	public static function named( string $part, int $id = 0 ): ?array {
		$wpdb = DB::wpdb();
		$rows = DB::rows(
			(string) $wpdb->prepare(
				'SELECT term.slug FROM %i AS kind INNER JOIN %i AS term ON term.term_id = kind.term_id WHERE kind.taxonomy = %s AND term.slug LIKE %s AND EXISTS ( SELECT 1 FROM %i AS relation INNER JOIN %i AS post ON post.ID = relation.object_id WHERE relation.term_taxonomy_id = kind.term_taxonomy_id )',
				$wpdb->term_taxonomy,
				$wpdb->terms,
				self::TAXONOMY,
				"%$part%-" . ( 0 === $id ? '' : $id ) . '%',
				$wpdb->term_relationships,
				$wpdb->posts
			)
		);
		if ( null === $rows ) {
			return null;
		}
		$ids = array_map( static fn ( Rule $rule ): int => $rule->parts()[ $part ] ?? 0, self::rules( array_column( $rows, 'slug' ) ) );

		return array_values( array_unique( array_filter( $ids, static fn ( int $found ): bool => $found > 0 && in_array( $id, array( 0, $found ), true ) ) ) );
	}

	/**
	 * Returns how many contents have a rule that names something of a kind, contents in the Trash included.
	 *
	 * @since 0.1.0
	 *
	 * @param string $part `department`, `location`, `region`, `position` or `committee`.
	 * @return int|null Null if the database did not answer.
	 */
	public static function count_contents( string $part ): ?int {
		$wpdb = DB::wpdb();
		$rows = DB::rows(
			(string) $wpdb->prepare(
				'SELECT COUNT( DISTINCT post.ID ) AS total FROM %i AS kind INNER JOIN %i AS term ON term.term_id = kind.term_id INNER JOIN %i AS relation ON relation.term_taxonomy_id = kind.term_taxonomy_id INNER JOIN %i AS post ON post.ID = relation.object_id WHERE kind.taxonomy = %s AND term.slug LIKE %s',
				$wpdb->term_taxonomy,
				$wpdb->terms,
				$wpdb->term_relationships,
				$wpdb->posts,
				self::TAXONOMY,
				"%$part%-%"
			)
		);

		return is_numeric( $rows[0]['total'] ?? null ) ? (int) $rows[0]['total'] : null;
	}

	/**
	 * Tells whether a rule of any content names something.
	 *
	 * @since 0.1.0
	 *
	 * @param string $part `department`, `location`, `region`, `position` or `committee`.
	 * @param int    $id   ID.
	 * @return bool|null Null if the database did not answer. That is no proof that none does.
	 */
	public static function have( string $part, int $id ): ?bool {
		$found = self::named( $part, $id );

		return null === $found ? null : array() !== $found;
	}

	/**
	 * Makes WordPress search for contents again after the audience of one has changed.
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
		if ( self::TAXONOMY === $taxonomy ) {
			wp_cache_set_posts_last_changed();
		}
	}

	/**
	 * Leaves the audience out when the importer of WordPress adds a content. The IDs in the rules are those of another site, where they stand
	 * for other departments and locations.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $terms Terms of the content.
	 * @return mixed
	 */
	public static function leave_out( mixed $terms ): mixed {
		return is_array( $terms ) ? array_values( array_filter( $terms, static fn ( mixed $term ): bool => ! is_array( $term ) || self::TAXONOMY !== ( $term['domain'] ?? '' ) ) ) : $terms;
	}

	/**
	 * Leaves the rules of all contents out of lists of terms. Their keys would tell which committees and departments something is written for.
	 *
	 * WordPress asks for all terms of a taxonomy, or of every one, to show them. The rules of certain contents and a rule with a certain key are still found.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $clauses    Parts of the query.
	 * @param mixed $taxonomies Taxonomies, none for all.
	 * @param mixed $arguments  Arguments of the query.
	 * @return mixed
	 */
	public static function leave_out_of_lists( mixed $clauses, mixed $taxonomies = array(), mixed $arguments = array() ): mixed {
		$taxonomies = (array) $taxonomies;
		$arguments  = (array) $arguments;
		// `term_exists()` asks for a term by its ID in this way. A block that names IDs does not.
		$is_certain = ! empty( $arguments['object_ids'] ) || ! empty( $arguments['slug'] ) || ( ! empty( $arguments['include'] ) && 'all' === ( $arguments['get'] ?? '' ) );
		if ( $is_certain || ! is_array( $clauses ) || ( array() !== $taxonomies && ! in_array( self::TAXONOMY, $taxonomies, true ) ) ) {
			return $clauses;
		}
		$where            = is_string( $clauses['where'] ?? null ) ? $clauses['where'] : '';
		$clauses['where'] = ( '' === $where ? '' : "$where AND " ) . DB::wpdb()->prepare( 'tt.taxonomy != %s', self::TAXONOMY );

		return $clauses;
	}

	/**
	 * Returns the error for rules that cannot be read.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	public static function unreadable(): WP_Error {
		return new WP_Error( 'intrapress_audience_unreadable', __( 'The audience could not be read. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) );
	}
}
