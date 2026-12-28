<?php
/**
 * Terms of rules.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Database\DB;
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
	 * Returns the rules that are closed: those about a committee, and those this version does not know, since they could be about one.
	 *
	 * @since 0.1.0
	 *
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 */
	public static function closed(): array|WP_Error {
		return Term_Store::closed( Audiences::TAXONOMY, Rule::OPEN_KEYS, array( Rule::class, 'is_closed' ) );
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

		return Term_Store::within(
			Audiences::TAXONOMY,
			md5( (string) wp_json_encode( $areas ) ),
			static fn (): ?string => self::could_be_within( $areas ),
			static function ( array $keys ) use ( $areas ): array|WP_Error {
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
	 * Returns the condition for rules and senders that could lie within some areas, so that not every one has to be read. The keys of both name an area in the same way. It decides nothing: what is read for
	 * nothing is left out afterwards, and that none is missing is held by a test.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $areas Areas.
	 * @return string|null SQL about the row `term`. Null if the tree of the departments could not be read.
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	public static function could_be_within( array $areas ): ?string {
		$wpdb        = DB::wpdb();
		$departments = array();
		$likes       = array();
		$parts       = array();
		foreach ( $areas as $area ) {
			if ( $area->is_in_department() ) {
				$below = Inheritance::below( $area->id );
				if ( null === $below ) {
					return null;
				}
				array_push( $departments, $area->id, ...$below );
				continue;
			}
			if ( Scope_Type::Location !== $area->type ) {
				// It has no parts.
				$parts[] = (string) $wpdb->prepare( 'term.slug = %s', Senders::key( $area ) );
				continue;
			}
			// A rule about a department has its location in the middle or at the end.
			$part = "location-$area->location_id";
			array_push( $likes, $part, "$part-%", "%-$part", "%-$part-%" );
		}
		array_push( $parts, ...array_map( static fn ( string $like ): string => (string) $wpdb->prepare( 'term.slug LIKE %s', $like ), $likes ) );
		if ( array() !== $departments ) {
			// The key begins with the department.
			$in      = implode( ', ', array_fill( 0, count( $departments ), '%s' ) );
			$parts[] = (string) $wpdb->prepare( "( term.slug LIKE %s AND SUBSTRING_INDEX( SUBSTRING_INDEX( term.slug, '-', 2 ), '-', -1 ) IN ( $in ) )", 'department%', ...array_map( 'strval', $departments ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each department.
		}

		return array() === $parts ? '1 = 0' : '( ' . implode( ' OR ', $parts ) . ' )';
	}
}
