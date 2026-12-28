<?php
/**
 * Terms of rules.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Database\DB;
use IntraPress\Database\Term_Map;
use IntraPress\Organization\Inheritance;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the rules that lie within the areas of a right, and those that nobody gets past with a right for the whole organization.
 *
 * Every rule is a term, so both are lists of terms, which a query can compare. `Contents` has the third list, that of the rules a person belongs to.
 *
 * @since 0.1.0
 */
final class Rule_Terms {

	/**
	 * Group of the object cache.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const GROUP = 'intrapress_audience';

	/**
	 * Returns the rules that are closed: those about a committee, and those this version does not know, since they could be about one.
	 *
	 * @since 0.1.0
	 *
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 */
	public static function closed(): array|WP_Error {
		return self::cached(
			'closed',
			static function (): array|WP_Error {
				$keys = self::read( '1 = 1' );

				return $keys instanceof WP_Error ? $keys : array_keys( array_filter( $keys, array( Rule::class, 'is_closed' ) ) );
			}
		);
	}

	/**
	 * Returns the rules that lie completely within some areas: whoever has a right there has it for everybody the rule names.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $areas Areas. That of the whole organization is not looked at, since it has every rule but the closed ones.
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	public static function within( array $areas ): array|WP_Error {
		$areas = array_values( array_filter( $areas, static fn ( Scope $area ): bool => Scope_Type::Organization !== $area->type ) );
		if ( array() === $areas ) {
			return array();
		}

		return self::cached(
			'within:' . md5( (string) wp_json_encode( $areas ) ),
			static function () use ( $areas ): array|WP_Error {
				$condition = self::could_be_within( $areas );
				$keys      = null === $condition ? Inheritance::unreadable() : self::read( $condition );
				if ( $keys instanceof WP_Error ) {
					return $keys;
				}
				$found = array();
				$known = array();
				foreach ( $keys as $tt_id => $key ) {
					$rule = Rule::from_key( $key );
					// Whoever has all of a department has each part of it, so its thousand rules need one question.
					$whole     = null === $rule ? null : Rule::place( $rule->department_id, with_sub_departments: $rule->with_sub_departments );
					$is_within = null === $whole ? false : $known[ $whole->key() ] ??= self::is_within( $whole, $areas );
					if ( false === $is_within && null !== $rule ) {
						$is_within = self::is_within( $rule, $areas );
					}
					if ( $is_within instanceof WP_Error ) {
						return $is_within;
					}
					if ( $is_within ) {
						$found[] = $tt_id;
					}
				}

				return $found;
			}
		);
	}

	/**
	 * Tells whether a rule lies completely within some areas.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule    $rule  Rule.
	 * @param Scope[] $areas Areas.
	 * @return bool|WP_Error
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	private static function is_within( Rule $rule, array $areas ): bool|WP_Error {
		$needed = Areas::of( array( $rule ) );
		if ( $needed instanceof WP_Error ) {
			return $needed;
		}
		$reached = array_map( static fn ( Scope $target ): ?bool => Access::reach( $areas, $target ), $needed );

		return in_array( null, $reached, true ) ? Inheritance::unreadable() : array() !== $reached && ! in_array( false, $reached, true );
	}

	/**
	 * Returns the condition for rules that could lie within some areas, so that not every rule has to be read. It decides nothing: a rule that is read for
	 * nothing is left out afterwards, and that none is missing is held by a test.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $areas Areas.
	 * @return string|null SQL about the row `term`. Null if the tree of the departments could not be read.
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	private static function could_be_within( array $areas ): ?string {
		$wpdb        = DB::wpdb();
		$departments = array();
		$likes       = array();
		foreach ( $areas as $area ) {
			if ( $area->is_in_department() ) {
				$below = Inheritance::below( $area->id );
				if ( null === $below ) {
					return null;
				}
				array_push( $departments, $area->id, ...$below );
				continue;
			}
			// A rule about a department has its location in the middle or at the end.
			$part = Scope_Type::Committee === $area->type ? "committee-$area->id" : "location-$area->location_id";
			array_push( $likes, $part, "$part-%", "%-$part", "%-$part-%" );
		}
		$parts = array_map( static fn ( string $like ): string => (string) $wpdb->prepare( 'term.slug LIKE %s', $like ), $likes );
		if ( array() !== $departments ) {
			// The key begins with the department.
			$in      = implode( ', ', array_fill( 0, count( $departments ), '%s' ) );
			$parts[] = (string) $wpdb->prepare( "( term.slug LIKE %s AND SUBSTRING_INDEX( SUBSTRING_INDEX( term.slug, '-', 2 ), '-', -1 ) IN ( $in ) )", 'department%', ...array_map( 'strval', $departments ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each department.
		}

		return array() === $parts ? '1 = 0' : '( ' . implode( ' OR ', $parts ) . ' )';
	}

	/**
	 * Reads the keys of rules.
	 *
	 * @since 0.1.0
	 *
	 * @param string $condition Prepared SQL about the row `term`.
	 * @return array<int, string>|WP_Error ID of the term in its taxonomy to the key.
	 */
	private static function read( string $condition ): array|WP_Error {
		$wpdb = DB::wpdb();
		$rows = DB::rows( $wpdb->prepare( 'SELECT kind.term_taxonomy_id AS id, term.slug FROM %i AS kind INNER JOIN %i AS term ON term.term_id = kind.term_id WHERE kind.taxonomy = %s AND ', $wpdb->term_taxonomy, $wpdb->terms, Audiences::TAXONOMY ) . $condition );
		if ( null === $rows ) {
			return Audiences::unreadable();
		}
		$keys = array();
		foreach ( $rows as $row ) {
			if ( is_numeric( $row['id'] ?? null ) ) {
				$keys[ (int) $row['id'] ] = is_string( $row['slug'] ?? null ) ? $row['slug'] : '';
			}
		}

		return $keys;
	}

	/**
	 * Keeps a list until a rule, a department or its inheritance changes.
	 *
	 * @since 0.1.0
	 *
	 * @param string                           $name Name of the list.
	 * @param callable(): (list<int>|WP_Error) $make Makes it.
	 * @return list<int>|WP_Error
	 */
	private static function cached( string $name, callable $make ): array|WP_Error {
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
}
