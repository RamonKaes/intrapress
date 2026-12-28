<?php
/**
 * Ways to store assignments and memberships.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Measure;

/**
 * Stores who works where, and answers from it.
 *
 * - `tables`: a row per assignment and per membership, with a column for each part
 * - `meta`: a user meta per assignment and per membership, of fixed width, so that the database can
 *   compare its parts
 * - `terms`: the same user meta, and a hidden taxonomy of the users with three terms for each
 *   combination, which begin with the department, the location and the position, so that an index
 *   finds the people. The dates cannot be in a term relationship; the user meta has
 *   them.
 */
final class People {

	public const TAXONOMY = 'measure_assignment';

	private const FOREVER = '9999-12-31 00:00:00';

	/**
	 * Sets up the store.
	 *
	 * @param Stock  $stock Test data; only the tree of departments is read from it for an answer.
	 * @param string $way   One of the three ways.
	 */
	public function __construct( private Stock $stock, private string $way ) {}

	/**
	 * Stores all people.
	 */
	public function store(): void {
		global $wpdb;
		$assignments = array();
		$members     = array();
		$meta        = array();
		$terms       = array();
		foreach ( $this->stock->assignments as $person => $own ) {
			foreach ( $own as $index => $row ) {
				$slug = sprintf( '%010d-%010d-%010d', $row[0], $row[1], $row[2] );

				$assignments[ "$person $slug $row[3]" ] = array( $person, $row[0], $row[1], $row[2], (int) ( 1 === $index ), substr( $row[3], 0, 10 ), null === $row[4] ? null : substr( $row[4], 0, 10 ), $row[3], $row[4] );
				$terms[ "$person d$slug" ]              = array( $person, "d$slug" );
				$terms[ "$person l$slug" ]              = array( $person, sprintf( 'l%010d-%010d-%010d', $row[1], $row[0], $row[2] ) );
				$terms[ "$person p$slug" ]              = array( $person, sprintf( 'p%010d-%010d-%010d', $row[2], $row[0], $row[1] ) );
				$meta[]                                 = array( $person, 'intrapress_assignment', "$slug|$row[3]|" . ( $row[4] ?? self::FOREVER ) );
			}
			foreach ( $this->stock->memberships[ $person ] as $row ) {
				$members[] = array( $row[0], $person, 'member', $row[1], $row[2] );
				$meta[]    = array( $person, 'intrapress_committee', sprintf( '%010d|%s|%s', $row[0], $row[1], $row[2] ?? self::FOREVER ) );
			}
		}

		if ( 'tables' === $this->way ) {
			Rows::insert( "{$wpdb->prefix}intrapress_assignments", 'user_id,department_id,location_id,position_id,is_primary,first_day,last_day,starts_at,ends_at', $assignments );
			Rows::insert( "{$wpdb->prefix}intrapress_committee_members", 'committee_id,user_id,duty,starts_at,ends_at', $members );
		} elseif ( 'meta' === $this->way ) {
			Rows::insert( $wpdb->usermeta, 'user_id,meta_key,meta_value', $meta );
		} else {
			Rows::relate( self::TAXONOMY, $terms );
		}
	}

	/**
	 * Returns what a person has now.
	 *
	 * @param int $person ID.
	 * @return array{array<int, array{int, int, int}>, int[]} Department, location and position of each assignment, and the committees.
	 */
	public function own( int $person ): array {
		global $wpdb;
		if ( 'tables' === $this->way ) {
			$holds = "user_id = $person AND " . self::holds( 'starts_at', 'ends_at' );
			return array(
				array_map(
					static fn ( array $row ): array => array_map( 'intval', $row ),
					$wpdb->get_results( "SELECT department_id, location_id, position_id FROM {$wpdb->prefix}intrapress_assignments WHERE $holds", ARRAY_N )
				),
				array_map( 'intval', $wpdb->get_col( "SELECT committee_id FROM {$wpdb->prefix}intrapress_committee_members WHERE $holds" ) ),
			);
		}

		$found = array( array(), array() );
		foreach ( array( 'intrapress_assignment', 'intrapress_committee' ) as $index => $key ) {
			foreach ( get_user_meta( $person, $key, false ) as $value ) {
				list( $parts, $start, $end ) = explode( '|', $value );
				if ( Stock::holds( $start, $end ) ) {
					$found[ $index ][] = 0 === $index ? array_map( 'intval', explode( '-', $parts ) ) : (int) $parts;
				}
			}
		}

		return $found;
	}

	/**
	 * Returns the condition that a period holds now.
	 *
	 * @param string $start SQL of the start.
	 * @param string $end   SQL of the end.
	 * @return string
	 */
	private static function holds( string $start, string $end ): string {
		$now = Stock::NOW;

		return 'ends_at' === $end ? "$start <= '$now' AND ( $end IS NULL OR $end > '$now' )" : "$start <= '$now' AND $end > '$now'";
	}

	/**
	 * Returns a query for the IDs of the people rules address.
	 *
	 * @param array<int, array{int, int, int, int}> $rules Rules, none of which addresses everyone.
	 * @return string SQL with the column `user_id`.
	 */
	private function addressed( array $rules ): string {
		global $wpdb;
		$parts = array();
		foreach ( $rules as list( $department, $location, $position, $committee ) ) {
			$departments = 0 === $department ? array() : $this->stock->with_descendants( $department );
			$locations   = 0 === $department ? array( $location ) : array( 0, $location );
			if ( 'tables' === $this->way ) {
				$where = self::holds( 'starts_at', 'ends_at' );
				if ( 0 !== $committee ) {
					$parts[] = "SELECT user_id FROM {$wpdb->prefix}intrapress_committee_members WHERE committee_id = $committee AND $where";
					continue;
				}
				$where  .= 0 === $department ? '' : ' AND department_id ' . Rows::in( $departments );
				$where  .= 0 === $location ? '' : ' AND location_id ' . Rows::in( $locations );
				$where  .= 0 === $position ? '' : " AND position_id = $position";
				$parts[] = "SELECT user_id FROM {$wpdb->prefix}intrapress_assignments WHERE $where";
				continue;
			}

			if ( 0 !== $committee ) {
				$parts[] = "SELECT user_id FROM {$wpdb->usermeta} WHERE meta_key = 'intrapress_committee' AND meta_value LIKE '" . sprintf( '%010d', $committee ) . "|%' AND " . self::holds( 'SUBSTR(meta_value, 12, 19)', 'SUBSTR(meta_value, 32, 19)' );
				continue;
			}
			$pad   = static fn ( array $ids ): string => Rows::in( array_map( static fn ( int $id ): string => sprintf( '%010d', $id ), $ids ) );
			$from  = $wpdb->usermeta . ' m';
			$where = "m.meta_key = 'intrapress_assignment' AND " . self::holds( 'SUBSTR(m.meta_value, 34, 19)', 'SUBSTR(m.meta_value, 54, 19)' );
			if ( 'terms' === $this->way ) {
				// The start of the slug finds the terms through their index; the order of the tables is
				// the one in which the database reads the least.
				$from   = "{$wpdb->terms} t STRAIGHT_JOIN {$wpdb->term_taxonomy} tt ON tt.term_id = t.term_id AND tt.taxonomy = '" . self::TAXONOMY . "' STRAIGHT_JOIN {$wpdb->term_relationships} r ON r.term_taxonomy_id = tt.term_taxonomy_id STRAIGHT_JOIN {$wpdb->usermeta} m ON m.user_id = r.object_id";
				$starts = array_map( static fn ( int $id ): string => sprintf( "t.slug LIKE 'd%010d-%%'", $id ), $departments );
				if ( 0 === $department ) {
					$starts = array( 0 === $location ? sprintf( "t.slug LIKE 'p%010d-%%'", $position ) : sprintf( "t.slug LIKE 'l%010d-%%'", $location ) );
				}
				$where .= ' AND ( ' . implode( ' OR ', $starts ) . ' )';
			}
			$where  .= 0 === $department ? '' : ' AND SUBSTR(m.meta_value, 1, 10) ' . $pad( $departments );
			$where  .= 0 === $location ? '' : ' AND SUBSTR(m.meta_value, 12, 10) ' . $pad( $locations );
			$where  .= 0 === $position ? '' : ' AND SUBSTR(m.meta_value, 23, 10) ' . $pad( array( $position ) );
			$parts[] = "SELECT m.user_id FROM $from WHERE $where";
		}

		return implode( ' UNION ', $parts );
	}

	/**
	 * Counts the people rules address.
	 *
	 * @param array<int, array{int, int, int, int}> $rules Rules, none of which addresses everyone.
	 * @return int
	 */
	public function reach( array $rules ): int {
		global $wpdb;

		return (int) $wpdb->get_var( 'SELECT COUNT(DISTINCT user_id) FROM ( ' . $this->addressed( $rules ) . ' ) people' );
	}

	/**
	 * Lists the first 20 of the people in a department at a location by name, and counts all.
	 *
	 * @param int $department ID.
	 * @param int $location   ID, or 0 for all.
	 * @return array{int[], int}
	 */
	public function directory( int $department, int $location ): array {
		global $wpdb;
		// WP_User_Query would do the same with this condition added in `pre_user_query`.
		$people = $wpdb->get_col( "SELECT SQL_CALC_FOUND_ROWS u.ID FROM {$wpdb->users} u WHERE u.ID IN ( SELECT user_id FROM ( " . $this->addressed( array( array( $department, $location, 0, 0 ) ) ) . ' ) people ) ORDER BY u.display_name, u.ID LIMIT 20' );

		return array( array_map( 'intval', $people ), (int) $wpdb->get_var( 'SELECT FOUND_ROWS()' ) );
	}
}
