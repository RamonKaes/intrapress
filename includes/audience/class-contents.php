<?php
/**
 * Contents for a person.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Database\DB;
use IntraPress\Database\Term_Map;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Inheritance;
use IntraPress\Permissions\Access;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says to the database which contents are meant for somebody.
 *
 * It looks among the rules that contents have for those that fit the person, by the same `Unit` as `Membership`, and gives the condition that a content has
 * one of them. `where()` belongs into the filter `posts_where`, together with `STRAIGHT_JOIN` in `posts_distinct`: only so the database walks along the index by date, see
 * docs/data-model.md. In `tax_query` it would be a leak, since WordPress leaves that out when it asks for a single post.
 *
 * Which rules fit is kept for each person, until an assignment, a department, a region or a rule changes, or one of their assignments begins or ends.
 *
 * @since 0.1.0
 */
final class Contents {

	/**
	 * Group of the object cache.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const GROUP = 'intrapress_audience';

	/**
	 * Returns the condition for contents that are meant for somebody.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id ID of the person, 0 for a visitor.
	 * @param int|null $time    Another time than now, as Unix time.
	 * @return string SQL about the table of the posts. If the database does not answer, no content fits.
	 */
	public static function where( int $user_id, ?int $time = null ): string {
		$tt_ids = self::terms( $user_id, $time );
		if ( $tt_ids instanceof WP_Error || array() === $tt_ids ) {
			return '1 = 0';
		}
		$wpdb = DB::wpdb();
		$in   = implode( ', ', array_fill( 0, count( $tt_ids ), '%d' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each number.
		return (string) $wpdb->prepare( "%i.ID IN ( SELECT object_id FROM %i WHERE term_taxonomy_id IN ( $in ) )", $wpdb->posts, $wpdb->term_relationships, ...$tt_ids );
	}

	/**
	 * Returns the rules that contents have and that fit a person.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id ID of the person, 0 for a visitor.
	 * @param int|null $time    Another time than now, as Unix time.
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 */
	public static function terms( int $user_id, ?int $time = null ): array|WP_Error {
		if ( $user_id < 1 || ! Access::is_active( $user_id ) ) {
			return array();
		}
		$moment = gmdate( 'Y-m-d H:i:s', $time ?? time() );
		// The stamps are taken before the tables are read, see `Person_Table::prime()`.
		$key   = implode( ':', array( $user_id, (int) Regions::is_on(), Assignments::stamp(), Term_Map::stamp() ) );
		$known = wp_cache_get( $key, self::GROUP );
		if ( is_array( $known ) && is_array( $known['terms'] ?? null ) && $moment >= ( $known['from'] ?? '~' ) && $moment < ( $known['until'] ?? '' ) ) {
			return array_values( array_filter( $known['terms'], 'is_int' ) );
		}

		$all = Assignments::of( $user_id );
		if ( $all instanceof WP_Error ) {
			return $all;
		}
		$terms = self::find( array_values( array_filter( $all, static fn ( Assignment $assignment ): bool => $assignment->starts_at <= $moment && ( null === $assignment->ends_at || $assignment->ends_at > $moment ) ) ) );
		if ( $terms instanceof WP_Error ) {
			return $terms;
		}
		// It holds from the last moment at which something began or ended to the next one. As text a digit is less than `~`.
		$moments = array_filter( array( ...array_column( $all, 'starts_at' ), ...array_column( $all, 'ends_at' ) ) );
		$value   = array(
			'terms' => $terms,
			'from'  => max( array( '', ...array_filter( $moments, static fn ( string $other ): bool => $other <= $moment ) ) ),
			'until' => min( array( '~', ...array_filter( $moments, static fn ( string $other ): bool => $other > $moment ) ) ),
		);
		wp_cache_set( $key, $value, self::GROUP, DAY_IN_SECONDS );

		return $terms;
	}

	/**
	 * Finds the rules that fit one of some assignments.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment[] $assignments Assignments that hold.
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 *
	 * @phpstan-param list<Assignment> $assignments
	 */
	private static function find( array $assignments ): array|WP_Error {
		if ( array() === $assignments ) {
			return array();
		}
		$starts = self::starts( $assignments );
		if ( null === $starts ) {
			return Inheritance::unreadable();
		}
		$wpdb  = DB::wpdb();
		$likes = array();
		foreach ( $starts as $start ) {
			$likes[] = (string) $wpdb->prepare( 'term.slug LIKE %s', $wpdb->esc_like( $start ) . '-%' );
		}
		$in = implode( ', ', array_fill( 0, count( $starts ), '%s' ) );
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each start, and the rest is prepared above.
		$rows = DB::rows( $wpdb->prepare( "SELECT kind.term_taxonomy_id AS id, term.slug FROM %i AS term INNER JOIN %i AS kind ON kind.term_id = term.term_id WHERE kind.taxonomy = %s AND ( term.slug IN ( $in )", $wpdb->terms, $wpdb->term_taxonomy, Audiences::TAXONOMY, ...$starts ) . ' OR ' . implode( ' OR ', $likes ) . ' )' );
		if ( null === $rows ) {
			return Audiences::unreadable();
		}

		$found = array();
		foreach ( $rows as $row ) {
			$rule = is_string( $row['slug'] ?? null ) ? Rule::from_key( $row['slug'] ) : null;
			$unit = $rule?->unit();
			if ( $unit instanceof WP_Error ) {
				return $unit;
			}
			if ( null !== $unit && is_numeric( $row['id'] ?? null ) && array() !== array_filter( $assignments, array( $unit, 'has' ) ) ) {
				$found[] = (int) $row['id'];
			}
		}
		sort( $found );

		return $found;
	}

	/**
	 * Returns how the keys of rules begin that could fit, so that not every rule has to be read. It decides nothing: a rule that is read for nothing
	 * does not fit, and that none is missing is held by a test.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment[] $assignments Assignments that hold.
	 * @return list<string>|null Null if the database did not answer.
	 *
	 * @phpstan-param list<Assignment> $assignments
	 */
	private static function starts( array $assignments ): ?array {
		$parents = Term_Map::parents( Departments::NAME );
		if ( null === $parents ) {
			return null;
		}
		// There are few rules with a region alone.
		$starts = array( Rule_Type::Organization->value, 'region' );
		foreach ( $assignments as $assignment ) {
			if ( ! $assignment->is_main_location() ) {
				$starts[] = "department-$assignment->department_id";
				foreach ( array( $assignment->department_id, ...Term_Map::above( $parents, $assignment->department_id ) ) as $id ) {
					$starts[] = "departments-$id";
				}
			}
			if ( $assignment->location_id > 0 ) {
				$starts[] = "location-$assignment->location_id";
			}
			if ( $assignment->position_id > 0 ) {
				$starts[] = "position-$assignment->position_id";
			}
		}

		return array_values( array_unique( $starts ) );
	}
}
