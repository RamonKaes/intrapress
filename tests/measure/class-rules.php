<?php
/**
 * Ways to store audience rules.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Measure;

/**
 * Stores whom contents address, and limits a WP_Query to what a person may see.
 *
 * - `table`: a row per rule, with a column for each part
 * - `terms`: a hidden taxonomy with a term per rule
 * - `meta`: a post meta per rule
 *
 * A term and a meta value hold a whole rule, `department-location-position-committee`, since a
 * person must meet all parts of the same rule; one value per part would mix the rules of a content.
 */
final class Rules {

	public const TAXONOMY = 'measure_audience';

	private const KEY = 'intrapress_audience';

	/**
	 * Condition for the next WP_Query.
	 *
	 * @var string
	 */
	private string $condition = '';

	/**
	 * Sets up the store.
	 *
	 * @param Stock  $stock Test data; only the tree of departments is read from it for an answer.
	 * @param string $way   One of the three ways.
	 * @param bool   $core  Whether to use the arguments of WP_Query instead of a condition of our own.
	 *                      The condition has the database walk along the dates of the contents, whose
	 *                      index has all it needs, and look each up in the contents of the person;
	 *                      otherwise it may read every one of those from the disk to sort them.
	 */
	public function __construct( private Stock $stock, private string $way, private bool $core = false ) {}

	/**
	 * Stores the rules of contents.
	 *
	 * @param int[] $contents IDs.
	 */
	public function store( array $contents ): void {
		global $wpdb;
		$rows  = array();
		$pairs = array();
		foreach ( $contents as $content ) {
			foreach ( $this->stock->rules[ $content ] as $rule ) {
				$rows[]  = array( $content, ...$rule );
				$pairs[] = array( $content, implode( '-', $rule ) );
			}
		}

		if ( 'table' === $this->way ) {
			Rows::insert( "{$wpdb->prefix}intrapress_audience_rules", 'post_id,department_id,location_id,position_id,committee_id', $rows );
		} elseif ( 'terms' === $this->way ) {
			Rows::relate( self::TAXONOMY, $pairs );
		} else {
			Rows::insert( $wpdb->postmeta, 'post_id,meta_key,meta_value', array_map( static fn ( array $pair ): array => array( $pair[0], self::KEY, $pair[1] ), $pairs ) );
		}
	}

	/**
	 * Lists contents for a person, the newest first.
	 *
	 * @param array{array<int, array{int, int, int}>, int[]} $own       What the person has, see People::own().
	 * @param array<string, mixed>                           $arguments Arguments for WP_Query.
	 * @return array{int[], int} IDs and total, which is 0 if the query does not count.
	 */
	public function contents( array $own, array $arguments ): array {
		if ( ! $this->core ) {
			$this->condition = 'table' === $this->way ? $this->condition_on_table( $own ) : $this->condition_on_terms( $own );
			add_filter( 'posts_where', array( $this, 'where' ) );
			if ( ! isset( $arguments['post__in'] ) ) {
				add_filter( 'posts_distinct', array( $this, 'order_of_tables' ) );
			}
		} elseif ( 'terms' === $this->way ) {
			$arguments['tax_query'] = array(
				array(
					'taxonomy'         => self::TAXONOMY,
					'field'            => 'slug',
					'terms'            => $this->matching( $own ),
					'include_children' => false,
				),
			);
		} else {
			$arguments['meta_query'] = array(
				array(
					'key'     => self::KEY,
					'value'   => $this->matching( $own ),
					'compare' => 'IN',
				),
			);
		}

		$query = new \WP_Query(
			$arguments + array(
				'post_type'              => 'measure_news',
				'post_status'            => 'publish',
				'posts_per_page'         => 10,
				'fields'                 => 'ids',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		remove_filter( 'posts_where', array( $this, 'where' ) );
		remove_filter( 'posts_distinct', array( $this, 'order_of_tables' ) );

		return array( array_map( 'intval', $query->posts ), (int) $query->found_posts );
	}

	/**
	 * Adds the condition to a WP_Query.
	 *
	 * @param string $where SQL.
	 * @return string
	 */
	public function where( string $where ): string {
		return $where . ' AND ' . $this->condition;
	}

	/**
	 * Has the database read the tables in the order in which the query names them.
	 *
	 * @return string
	 */
	public function order_of_tables(): string {
		return 'STRAIGHT_JOIN';
	}

	/**
	 * Returns the condition for the table. Each part gives all columns of the index `audience`
	 * from the left, so that the database reads the matching rules only.
	 *
	 * @param array{array<int, array{int, int, int}>, int[]} $own What the person has.
	 * @return string
	 */
	private function condition_on_table( array $own ): string {
		global $wpdb;
		$none = 'committee_id = 0 AND department_id = 0 AND location_id = 0 AND position_id = 0';
		$any  = array( $none );
		foreach ( $own[0] as list( $department, $location, $position ) ) {
			$departments = $this->stock->with_ancestors( $department );
			$positions   = 'position_id ' . Rows::in( array( 0, $position ) );
			if ( 0 !== $location ) {
				$any[] = 'committee_id = 0 AND department_id ' . Rows::in( array( 0, ...$departments ) ) . ' AND location_id ' . Rows::in( array( 0, $location ) ) . " AND $positions";
				continue;
			}
			$any[] = "committee_id = 0 AND department_id = 0 AND location_id = 0 AND $positions";
			if ( array() !== $departments ) {
				$any[] = 'committee_id = 0 AND department_id ' . Rows::in( $departments ) . " AND $positions";
			}
		}
		if ( array() !== $own[1] ) {
			$any[] = 'committee_id ' . Rows::in( $own[1] );
		}

		return "{$wpdb->posts}.ID IN ( SELECT post_id FROM {$wpdb->prefix}intrapress_audience_rules WHERE ( " . implode( ' ) OR ( ', $any ) . ' ) )';
	}

	/**
	 * Returns the condition for the taxonomy.
	 *
	 * @param array{array<int, array{int, int, int}>, int[]} $own What the person has.
	 * @return string
	 */
	private function condition_on_terms( array $own ): string {
		global $wpdb;
		$terms = get_terms(
			array(
				'taxonomy'               => self::TAXONOMY,
				'slug'                   => $this->matching( $own ),
				'fields'                 => 'tt_ids',
				'hide_empty'             => false,
				'orderby'                => 'none',
				'update_term_meta_cache' => false,
			)
		);

		return "{$wpdb->posts}.ID IN ( SELECT object_id FROM {$wpdb->term_relationships} WHERE term_taxonomy_id " . Rows::in( array( 0, ...$terms ) ) . ' )';
	}

	/**
	 * Returns every rule that would address a person.
	 *
	 * @param array{array<int, array{int, int, int}>, int[]} $own What the person has.
	 * @return string[]
	 */
	private function matching( array $own ): array {
		$found = array( '0-0-0-0' => true );
		foreach ( $own[0] as list( $department, $location, $position ) ) {
			foreach ( array( 0, ...$this->stock->with_ancestors( $department ) ) as $of ) {
				foreach ( 0 === $location && 0 !== $of ? range( 0, Stock::LOCATIONS ) : array( 0, $location ) as $at ) {
					$found[ "$of-$at-0-0" ]         = true;
					$found[ "$of-$at-$position-0" ] = true;
				}
			}
		}
		foreach ( $own[1] as $committee ) {
			$found[ "0-0-0-$committee" ] = true;
		}

		return array_keys( $found );
	}
}
