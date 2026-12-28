<?php
/**
 * Set of rules.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use IntraPress\Database\DB;

defined( 'ABSPATH' ) || exit;

/**
 * Says of a content whether all its rules are in a set, or all its senders, once in PHP and once in SQL. Both stand here next to each other, so that they stay the same.
 *
 * @since 0.1.0
 */
final class Rule_Set {

	/**
	 * Condition for a set with every content.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ALL = '1 = 1';

	/**
	 * Sets up a set.
	 *
	 * @since 0.1.0
	 *
	 * @param bool   $is_open  Whether every rule belongs to it but the ones named.
	 * @param int[]  $tt_ids   Rules, IDs of the terms in their taxonomy.
	 * @param string $taxonomy Taxonomy of the terms.
	 *
	 * @phpstan-param list<int> $tt_ids
	 */
	private function __construct( private readonly bool $is_open, private readonly array $tt_ids, private readonly string $taxonomy ) {}

	/**
	 * Returns a set of some rules. A content without a rule is not in it.
	 *
	 * @since 0.1.0
	 *
	 * @param int[]  $tt_ids   Rules.
	 * @param string $taxonomy Taxonomy of the terms.
	 * @return self
	 *
	 * @phpstan-param list<int> $tt_ids
	 */
	public static function only( array $tt_ids, string $taxonomy = Audiences::TAXONOMY ): self {
		return new self( false, $tt_ids, $taxonomy );
	}

	/**
	 * Returns a set of all rules but some. A content without a rule is in it.
	 *
	 * @since 0.1.0
	 *
	 * @param int[]  $tt_ids   Rules.
	 * @param string $taxonomy Taxonomy of the terms.
	 * @return self
	 *
	 * @phpstan-param list<int> $tt_ids
	 */
	public static function all_but( array $tt_ids, string $taxonomy = Audiences::TAXONOMY ): self {
		return new self( true, $tt_ids, $taxonomy );
	}

	/**
	 * Tells whether a content with these rules is in the set.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $tt_ids All rules of the content.
	 * @return bool
	 *
	 * @phpstan-param list<int> $tt_ids
	 */
	public function has( array $tt_ids ): bool {
		return $this->is_open ? array() === array_intersect( $tt_ids, $this->tt_ids ) : array() !== $tt_ids && array() === array_diff( $tt_ids, $this->tt_ids );
	}

	/**
	 * Returns the condition for contents that have a rule at all, for those in the set.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of the posts in the query.
	 * @return string Prepared SQL, or `ALL` if every content in the set has one.
	 */
	public function where_some( string $posts ): string {
		$wpdb = DB::wpdb();

		return ! $this->is_open ? self::ALL
			: (string) $wpdb->prepare( 'EXISTS ( SELECT 1 FROM %i AS chosen INNER JOIN %i AS kind ON kind.term_taxonomy_id = chosen.term_taxonomy_id WHERE chosen.object_id = %i.ID AND kind.taxonomy = %s )', $wpdb->term_relationships, $wpdb->term_taxonomy, $posts, $this->taxonomy );
	}

	/**
	 * Returns the condition for contents that are in the set.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of the posts in the query.
	 * @return string Prepared SQL.
	 */
	public function where( string $posts ): string {
		if ( array() === $this->tt_ids ) {
			return $this->is_open ? self::ALL : '1 = 0';
		}
		$wpdb = DB::wpdb();
		$in   = DB::numbers( $this->tt_ids );
		if ( $this->is_open ) {
			return $wpdb->prepare( '%i.ID NOT IN ( SELECT object_id FROM %i WHERE term_taxonomy_id IN ', $posts, $wpdb->term_relationships ) . "( $in ) )";
		}

		return $wpdb->prepare( '%i.ID IN ( SELECT inside.object_id FROM %i AS inside WHERE inside.term_taxonomy_id IN ', $posts, $wpdb->term_relationships )
			. "( $in )"
			. $wpdb->prepare( ' AND NOT EXISTS ( SELECT 1 FROM %i AS outside INNER JOIN %i AS kind ON kind.term_taxonomy_id = outside.term_taxonomy_id WHERE outside.object_id = inside.object_id AND kind.taxonomy = %s AND outside.term_taxonomy_id NOT IN ', $wpdb->term_relationships, $wpdb->term_taxonomy, $this->taxonomy )
			. "( $in ) ) )";
	}
}
