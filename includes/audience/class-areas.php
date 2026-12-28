<?php
/**
 * Areas of rules.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Organization\Inheritance;
use IntraPress\Permissions\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says for which areas somebody needs a right to write to an audience.
 *
 * An area is never smaller than what the rule reaches, also not later: a region gets other locations and a position other people, so neither makes an area
 * smaller. A right comes down to sub-departments only as far as the inheritance lets it, while a rule reaches all of them. So those the right
 * does not reach are areas of their own.
 *
 * @since 0.1.0
 */
final class Areas {

	/**
	 * Returns the areas of rules, each once.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[] $rules Rules.
	 * @return list<Scope>|WP_Error
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	public static function of( array $rules ): array|WP_Error {
		$found = array();
		foreach ( $rules as $rule ) {
			$scopes = self::of_rule( $rule );
			if ( $scopes instanceof WP_Error ) {
				return $scopes;
			}
			foreach ( $scopes as $scope ) {
				$found[ $scope->type->value . ' ' . $scope->id . ' ' . $scope->location_id ] = $scope;
			}
		}

		return array_values( $found );
	}

	/**
	 * Returns the areas a content is meant for, as it is in the database now. For whoever asks for a right for all of them at once, such as when it is published or gets another sender.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return list<Scope>|WP_Error Empty if it has no rule. An error if it has one this version does not know, since nobody can have a right for that.
	 */
	public static function of_content( int $post_id ): array|WP_Error {
		$keys = Audiences::keys( $post_id );
		if ( $keys instanceof WP_Error ) {
			return $keys;
		}
		$rules = Audiences::rules( $keys );

		return count( $rules ) === count( $keys ) ? self::of( $rules )
			: new WP_Error( 'intrapress_audience_unclear', __( 'This content has a rule for its audience that this version does not know.', 'intrapress' ), array( 'status' => 500 ) );
	}

	/**
	 * Returns the areas of a rule.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule $rule Rule.
	 * @return list<Scope>|WP_Error
	 */
	private static function of_rule( Rule $rule ): array|WP_Error {
		if ( Rule_Type::Committee === $rule->type ) {
			return array( Scope::committee( $rule->committee_id ) );
		}
		if ( 0 === $rule->department_id ) {
			return array( 0 === $rule->location_id ? Scope::organization() : Scope::location( $rule->location_id ) );
		}
		$departments = $rule->departments();
		$inherited   = Inheritance::below( $rule->department_id );
		if ( null === $departments || null === $inherited ) {
			return Inheritance::unreadable();
		}
		if ( $departments instanceof WP_Error ) {
			return $departments;
		}

		return array_map(
			static fn ( int $id ): Scope => Scope::of_place( $id, $rule->location_id ),
			array_values( array_diff( $departments, $inherited ) )
		);
	}
}
