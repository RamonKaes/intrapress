<?php
/**
 * Audiences of contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use Closure;
use IntraPress\Database\DB;
use IntraPress\Permissions\Module;
use stdClass;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Knows the rules of each content. They are terms of a hidden taxonomy, one for each rule, whose slug is the key of the rule.
 *
 * That form was measured, see docs/data-model.md. `Term_Store` keeps and protects them. Nobody may assign them in a way of WordPress, since the right depends on the rule: `Editor`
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
	 * Number of rules a content can have.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const LIMIT = 50;

	/**
	 * Returns the content types that have an audience.
	 *
	 * @since 0.1.0
	 *
	 * @return list<string> Names of post types.
	 */
	public static function types(): array {
		return Term_Store::types( self::TAXONOMY );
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
		$keys = Term_Store::keys( $post_id, self::TAXONOMY );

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
		return Term_Store::stored( $post_id, self::TAXONOMY );
	}

	/**
	 * Returns all rules of a content as IDs, also those this version does not know.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 */
	public static function term_ids( int $post_id ): array|WP_Error {
		return Term_Store::term_ids( $post_id, self::TAXONOMY );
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
	 * Returns a function that works out all rules a content has then from those it has at that moment, for `Editor`. It asks for them under its lock.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[]   $added Rules it gets.
	 * @param string[] $gone  Keys of rules that go.
	 * @return Closure(string[]): list<Rule>
	 *
	 * @phpstan-param list<Rule> $added
	 */
	public static function chosen( array $added, array $gone ): Closure {
		return static fn ( array $before ): array => array( ...self::rules( array_diff( array_filter( $before, 'is_string' ), $gone ) ), ...$added );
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
		$keys = Term_Store::used( self::TAXONOMY, "%$part%-" . ( 0 === $id ? '' : $id ) . '%' );
		if ( null === $keys ) {
			return null;
		}
		$ids = array_map( static fn ( Rule $rule ): int => $rule->parts()[ $part ] ?? 0, self::rules( $keys ) );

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
