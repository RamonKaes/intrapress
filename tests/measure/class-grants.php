<?php
/**
 * Ways to store grants.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Measure;

use IntraPress\Database\Schema;
use WP_User;

/**
 * Stores who has which role where, and answers from it.
 *
 * - `table`: a row per grant, with a column for each part
 * - `meta`: a user meta per grant under one key, of fixed width, so that the database can compare its parts
 * - `meta by place`: the same with the place in the key, so that an index finds the grants of a place
 *
 * A grant is an array: person, role, scope, ID, location, start, end or null.
 */
final class Grants {

	public const KEY = 'intrapress_grant';

	private const FOREVER = '9999-12-31 00:00:00';

	/**
	 * Sets up the store.
	 *
	 * @param string $way One of the three ways.
	 * @param string $now Now, as text for the database.
	 */
	public function __construct( private string $way, private string $now ) {}

	/**
	 * Stores all grants.
	 *
	 * @param array<int, array{int, string, string, int, int, string, ?string}> $grants Grants.
	 */
	public function store( array $grants ): void {
		global $wpdb;
		$rows = array();
		foreach ( $grants as $index => $grant ) {
			$rows[] = 'table' === $this->way ? array( $index + 1, ...array_slice( $grant, 0, 5 ), ...self::days( $grant ), $grant[5], $grant[6], 1 ) : array( $grant[0], $this->key( $grant ), self::value( $grant ) );
		}
		if ( 'table' === $this->way ) {
			Rows::insert( $this->table(), 'id,user_id,role,scope,scope_id,location_id,first_day,last_day,starts_at,ends_at,granted_by', $rows );
		} else {
			Rows::insert( $wpdb->usermeta, 'user_id,meta_key,meta_value', $rows );
		}
	}

	/**
	 * Removes all grants.
	 */
	public function clear(): void {
		global $wpdb;
		$wpdb->query( 'table' === $this->way ? "TRUNCATE {$this->table()}" : "DELETE FROM $wpdb->usermeta WHERE meta_key LIKE '" . self::KEY . "%'" );
	}

	/**
	 * Returns the first and the last day of a grant. A place without a time zone of its own begins its days at midnight in UTC.
	 *
	 * @param array{int, string, string, int, int, string, ?string} $grant Grant.
	 * @return array{string, ?string}
	 */
	private static function days( array $grant ): array {
		return array( substr( $grant[5], 0, 10 ), null === $grant[6] ? null : gmdate( 'Y-m-d', (int) strtotime( "$grant[6] UTC -1 day" ) ) );
	}

	/**
	 * Returns the name of the table.
	 *
	 * @return string
	 */
	private function table(): string {
		return Schema::table( 'grants' );
	}

	/**
	 * Returns the key of a user meta.
	 *
	 * @param array{int, string, string, int, int, string, ?string} $grant Grant.
	 * @return string
	 */
	private function key( array $grant ): string {
		return 'meta' === $this->way ? self::KEY : self::KEY . '_' . self::place( $grant[2], $grant[3], $grant[4] );
	}

	/**
	 * Returns a place as text.
	 *
	 * @param string $scope    Scope.
	 * @param int    $id       ID.
	 * @param int    $location Location.
	 * @return string
	 */
	private static function place( string $scope, int $id, int $location ): string {
		return sprintf( '%s_%d_%d', $scope, $id, $location );
	}

	/**
	 * Returns the value of a user meta: start at 1, end at 21, person who granted it at 41, role at 52 and place at 73.
	 *
	 * @param array{int, string, string, int, int, string, ?string} $grant Grant.
	 * @return string
	 */
	private static function value( array $grant ): string {
		return sprintf( '%s|%s|%010d|%-20s|%s', $grant[5], $grant[6] ?? self::FOREVER, 1, $grant[1], self::place( $grant[2], $grant[3], $grant[4] ) );
	}

	/**
	 * Loads a person as WordPress does for each request, and returns what they may do now.
	 *
	 * @param int $person ID.
	 * @return string[] Roles with their places.
	 */
	public function own( int $person ): array {
		global $wpdb;
		$user  = new WP_User( $person );
		$found = array();
		if ( 'table' === $this->way ) {
			foreach ( $wpdb->get_results( "SELECT * FROM {$this->table()} WHERE user_id = $user->ID", ARRAY_A ) as $row ) {
				if ( $row['starts_at'] <= $this->now && ( null === $row['ends_at'] || $row['ends_at'] > $this->now ) ) {
					$found[] = $row['role'] . ' ' . self::place( $row['scope'], (int) $row['scope_id'], (int) $row['location_id'] );
				}
			}
		} else {
			$all = 'meta' === $this->way ? array( get_user_meta( $user->ID, self::KEY, false ) ) : array_filter( get_user_meta( $user->ID ), static fn ( string $key ): bool => str_starts_with( $key, self::KEY . '_' ), ARRAY_FILTER_USE_KEY );
			foreach ( array_merge( ...array_values( $all ) ) as $value ) {
				list( $start, $end, , $role, $place ) = explode( '|', $value );
				if ( $start <= $this->now && $end > $this->now ) {
					$found[] = trim( $role ) . ' ' . $place;
				}
			}
		}
		sort( $found );

		return $found;
	}

	/**
	 * Returns the people who have one of the roles at one of the places now.
	 *
	 * @param string[]                            $roles  Roles.
	 * @param array<int, array{string, int, int}> $places Places.
	 * @return int[]
	 */
	public function people( array $roles, array $places ): array {
		global $wpdb;
		$ids = array_map( 'intval', $wpdb->get_col( 'SELECT DISTINCT user_id FROM ' . $this->from() . ' WHERE ' . $this->at( $places ) . ' AND ' . $this->with( $roles ) . ' AND ' . $this->holds( $this->now ) ) );
		sort( $ids );

		return $ids;
	}

	/**
	 * Tells whether anything is or was granted at a place.
	 *
	 * @param array{string, int, int} $place Place.
	 * @return bool
	 */
	public function is_used( array $place ): bool {
		global $wpdb;

		return null !== $wpdb->get_var( 'SELECT 1 FROM ' . $this->from() . ' WHERE ' . $this->at( array( $place ) ) . ' LIMIT 1' );
	}

	/**
	 * Returns how many grants end until a day.
	 *
	 * @param string $day Day.
	 * @return int
	 */
	public function ending( string $day ): int {
		global $wpdb;
		$end   = 'table' === $this->way ? 'ends_at' : 'SUBSTR( meta_value, 21, 19 )';
		$where = 'table' === $this->way ? '1 = 1' : $this->all();

		return (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $this->from() . " WHERE $where AND $end > '$this->now' AND $end <= '$day'" );
	}

	/**
	 * Returns a page of 20 grants by the name of the person, and how many there are.
	 *
	 * @param int                                      $page   Page.
	 * @param string[]                                 $roles  Roles, or none for all.
	 * @param array<int, array{string, int, int}>|null $places Places, or null for all.
	 * @return array{int, string[]}
	 */
	public function page( int $page, array $roles, ?array $places ): array {
		global $wpdb;
		$where  = null === $places ? ( 'table' === $this->way ? '1 = 1' : $this->all() ) : $this->at( $places );
		$where .= array() === $roles ? '' : ' AND ' . $this->with( $roles );
		$from   = $this->from() . " JOIN $wpdb->users u ON u.ID = g.user_id WHERE $where";
		$total  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $from" );
		$start  = ( $page - 1 ) * 20;
		$fields = 'table' === $this->way ? 'g.starts_at AS begins, g.user_id' : 'SUBSTR( g.meta_value, 1, 19 ) AS begins, g.user_id';
		$rows   = $wpdb->get_results( "SELECT $fields FROM $from ORDER BY u.display_name, g.user_id, begins LIMIT $start, 20", ARRAY_N );

		return array( $total, array_map( static fn ( array $row ): string => implode( ' ', $row ), $rows ) );
	}

	/**
	 * Adds a grant, unless the person has the same one.
	 *
	 * @param array{int, string, string, int, int, string, ?string} $grant Grant.
	 * @return bool
	 */
	public function add( array $grant ): bool {
		global $wpdb;
		if ( 'table' === $this->way ) {
			return 1 === $wpdb->insert(
				$this->table(),
				array(
					'user_id'     => $grant[0],
					'role'        => $grant[1],
					'scope'       => $grant[2],
					'scope_id'    => $grant[3],
					'location_id' => $grant[4],
					'first_day'   => self::days( $grant )[0],
					'last_day'    => self::days( $grant )[1],
					'starts_at'   => $grant[5],
					'ends_at'     => $grant[6],
					'granted_by'  => 1,
				)
			);
		}
		$value = self::value( $grant );

		return ! in_array( $value, get_user_meta( $grant[0], $this->key( $grant ), false ), true ) && false !== add_user_meta( $grant[0], $this->key( $grant ), $value );
	}

	/**
	 * Returns the table to read from.
	 *
	 * @return string
	 */
	private function from(): string {
		global $wpdb;

		return ( 'table' === $this->way ? $this->table() : $wpdb->usermeta ) . ' g';
	}

	/**
	 * Returns the condition that a user meta is a grant.
	 *
	 * @return string
	 */
	private function all(): string {
		return 'meta' === $this->way ? "meta_key = '" . self::KEY . "'" : "meta_key LIKE '" . self::KEY . "\\_%'";
	}

	/**
	 * Returns the condition that a grant is for one of the places.
	 *
	 * @param array<int, array{string, int, int}> $places Places.
	 * @return string
	 */
	private function at( array $places ): string {
		if ( 'table' === $this->way ) {
			return '( ' . implode( ' OR ', array_map( static fn ( array $place ): string => "( scope = '$place[0]' AND scope_id = $place[1] AND location_id = $place[2] )", $places ) ) . ' )';
		}
		$places = array_map( static fn ( array $place ): string => self::place( ...$place ), $places );

		return 'meta' === $this->way ? $this->all() . ' AND SUBSTR( meta_value, 73 ) ' . Rows::in( $places ) : 'meta_key ' . Rows::in( array_map( static fn ( string $place ): string => self::KEY . "_$place", $places ) );
	}

	/**
	 * Returns the condition that a grant is for one of the roles.
	 *
	 * @param string[] $roles Roles.
	 * @return string
	 */
	private function with( array $roles ): string {
		return 'table' === $this->way ? 'role ' . Rows::in( $roles ) : 'SUBSTR( meta_value, 52, 20 ) ' . Rows::in( array_map( static fn ( string $role ): string => sprintf( '%-20s', $role ), $roles ) );
	}

	/**
	 * Returns the condition that a grant holds at a time.
	 *
	 * @param string $time Time.
	 * @return string
	 */
	private function holds( string $time ): string {
		return 'table' === $this->way ? "starts_at <= '$time' AND ( ends_at IS NULL OR ends_at > '$time' )" : "SUBSTR( meta_value, 1, 19 ) <= '$time' AND SUBSTR( meta_value, 21, 19 ) > '$time'";
	}
}
