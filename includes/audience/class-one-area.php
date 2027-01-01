<?php
/**
 * Lists of an area.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Database\DB;
use IntraPress\Permissions\Scope;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps contents with several senders out of the lists of each of them.
 *
 * Readers are not told who the senders of such a content are, and a list of one area would say it. It belongs to none of them until somebody has chosen one.
 *
 * @since 0.1.0
 */
final class One_Area {

	/**
	 * Query variable that says so.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const VARIABLE = 'intrapress_one_area';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'posts_clauses_request', array( self::class, 'limit' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Returns the arguments of a query for the contents of an area.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area Area.
	 * @return array{tax_query: list<array{taxonomy: string, field: string, terms: string}>, intrapress_one_area: true}
	 */
	public static function arguments( Scope $area ): array {
		return array(
			'tax_query'    => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- The contents of one area, for a form or a list of the admin.
				array(
					'taxonomy' => Senders::TAXONOMY,
					'field'    => 'slug',
					'terms'    => Senders::key( $area ),
				),
			),
			self::VARIABLE => true,
		);
	}

	/**
	 * Adds the condition to the queries that ask for it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $clauses Parts of the statement; another plugin may have made something else of them.
	 * @param mixed $query   Query, a `WP_Query`.
	 * @return mixed
	 */
	public static function limit( mixed $clauses, mixed $query = null ): mixed {
		if ( is_array( $clauses ) && $query instanceof WP_Query && true === $query->get( self::VARIABLE ) ) {
			$clauses['join'] = DB::limit( $clauses['join'] ?? '', self::condition( DB::wpdb()->posts ) );
		}

		return $clauses;
	}

	/**
	 * Returns the condition that a content has one sender or none.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of posts in the statement.
	 * @return string Prepared SQL.
	 */
	public static function condition( string $posts ): string {
		$wpdb = DB::wpdb();

		return (string) $wpdb->prepare(
			'( SELECT COUNT(*) FROM %i AS area INNER JOIN %i AS kind ON kind.term_taxonomy_id = area.term_taxonomy_id WHERE area.object_id = %i.ID AND kind.taxonomy = %s ) < 2',
			$wpdb->term_relationships,
			$wpdb->term_taxonomy,
			$posts,
			Senders::TAXONOMY
		);
	}

	/**
	 * Returns the same condition for a list of one area that can have thousands of contents.
	 *
	 * With 50,000 news, half of them of one area, counting them took 94 ms without it, 99 with it and 297 with the other one. For an area with 80 all take less than 4 ms.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of posts in the statement.
	 * @param int    $term  ID of the term of the area in its taxonomy.
	 * @return string Prepared SQL.
	 */
	public static function without_others( string $posts, int $term ): string {
		$wpdb = DB::wpdb();

		return (string) $wpdb->prepare(
			'%i.ID NOT IN ( SELECT area.object_id FROM %i AS kind INNER JOIN %i AS area ON area.term_taxonomy_id = kind.term_taxonomy_id WHERE kind.taxonomy = %s AND kind.term_taxonomy_id <> %d )',
			$posts,
			$wpdb->term_taxonomy,
			$wpdb->term_relationships,
			Senders::TAXONOMY,
			$term
		);
	}
}
