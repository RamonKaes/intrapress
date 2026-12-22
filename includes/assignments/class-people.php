<?php
/**
 * People of units.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use IntraPress\Database\DB;
use IntraPress\Database\Schema;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Answers who belongs to units of the organization, and how many they are.
 *
 * The answers depend on the time, so they are not cached: they take a few milliseconds with 5,000 people. This class
 * asks for no rights. A number alone can tell something as well; whoever shows it has to ask.
 *
 * @since 0.1.0
 */
final class People {

	/**
	 * Returns the people who belong to at least one unit, by name.
	 *
	 * @since 0.1.0
	 *
	 * @param Unit[]   $units    Units.
	 * @param int      $page     Number of the page, from 1.
	 * @param int      $per_page People per page.
	 * @param int|null $time     Another time than now, as Unix time.
	 * @return array{ids: list<int>, total: int}|WP_Error
	 *
	 * @phpstan-param list<Unit> $units
	 */
	public static function find( array $units, int $page = 1, int $per_page = 20, ?int $time = null ): array|WP_Error {
		$total  = self::count( $units, $time );
		$offset = ( max( 1, $page ) - 1 ) * max( 1, $per_page );
		if ( $total instanceof WP_Error || $offset >= $total ) {
			return $total instanceof WP_Error ? $total : array(
				'ids'   => array(),
				'total' => $total,
			);
		}
		$wpdb = DB::wpdb();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A table of the plugin; belonging() is prepared.
		$ids = $wpdb->get_col(
			$wpdb->prepare( 'SELECT person.ID FROM %i AS person INNER JOIN ', $wpdb->users ) . self::belonging( $units, $time ?? time() )
			. $wpdb->prepare( ' ON unit.user_id = person.ID ORDER BY person.display_name, person.ID LIMIT %d OFFSET %d', $per_page, $offset )
		);
		// phpcs:enable

		return '' === $wpdb->last_error ? array(
			'ids'   => array_values( array_map( 'intval', $ids ) ),
			'total' => $total,
		) : Assignments::unreadable();
	}

	/**
	 * Returns how many people belong to at least one unit. Somebody with two assignments counts once.
	 *
	 * @since 0.1.0
	 *
	 * @param Unit[]   $units Units.
	 * @param int|null $time  Another time than now, as Unix time.
	 * @return int|WP_Error
	 *
	 * @phpstan-param list<Unit> $units
	 */
	public static function count( array $units, ?int $time = null ): int|WP_Error {
		if ( array() === $units ) {
			return 0;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter -- A table of the plugin; belonging() is prepared.
		$total = DB::wpdb()->get_var( 'SELECT COUNT(*) FROM ' . self::belonging( $units, $time ?? time() ) );

		return null === $total ? Assignments::unreadable() : (int) $total;
	}

	/**
	 * Returns a derived table with the ID of everybody who belongs to at least one unit, each once.
	 *
	 * One query per unit, joined with UNION: each finds its rows in a key, which one condition with OR does not in every database.
	 *
	 * @since 0.1.0
	 *
	 * @param Unit[] $units Units, at least one.
	 * @param int    $time  Unix time.
	 * @return string Prepared SQL.
	 *
	 * @phpstan-param list<Unit> $units
	 */
	private static function belonging( array $units, int $time ): string {
		$wpdb   = DB::wpdb();
		$moment = gmdate( 'Y-m-d H:i:s', $time );
		$from   = (string) $wpdb->prepare( 'SELECT DISTINCT user_id FROM %i WHERE starts_at <= %s AND ( ends_at IS NULL OR ends_at > %s ) AND ', Schema::table( 'assignments' ), $moment, $moment );

		return '( ' . implode( ' UNION ', array_map( static fn ( Unit $unit ): string => $from . $unit->condition(), $units ) ) . ' ) AS unit';
	}
}
