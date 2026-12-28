<?php
/**
 * Checks of rules.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Database\Lookup;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says which rules a content can get. The field of the editor, the REST API and code all come through here.
 *
 * Every refusal is a `WP_Error` with a sentence for people, the status for the REST API, and the place of the rule in the list. It does not name what the rule is
 * about: whoever has no right there would learn from it that it exists. The right is asked first for the same reason.
 *
 * What exists is asked from the database and not from a cache, since `Editor` holds the lock meanwhile.
 *
 * @since 0.1.0
 */
final class Rules {

	/**
	 * Checks the rules of a content before they are stored.
	 *
	 * Those it has already are not checked again: the location may be in the Trash by now, or somebody else may have chosen them. Whoever edits the content may take them away, but not one about a committee without a right there:
	 * it closes the content to others.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[]                                                     $rules  Rules.
	 * @param string[]                                                   $before Keys of those the content has.
	 * @param (callable(list<\IntraPress\Permissions\Scope>): bool)|null $may    Whether whoever wants it may write to all of these areas, or null for a change by the system.
	 * @return WP_Error|null Null if they are possible.
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	public static function check( array $rules, array $before, ?callable $may ): ?WP_Error {
		if ( count( $rules ) > Audiences::LIMIT ) {
			/* translators: %s: number. */
			return self::refuse( null, sprintf( __( 'An audience can have %s rules at most.', 'intrapress' ), number_format_i18n( Audiences::LIMIT ) ) );
		}
		foreach ( $rules as $index => $rule ) {
			if ( in_array( $rule->key(), $before, true ) ) {
				continue;
			}
			$error = self::check_right( $index, $rule, $may ) ?? self::check_parts( $index, $rule );
			if ( null !== $error ) {
				return $error;
			}
		}

		return self::check_gone( array_diff( $before, array_map( static fn ( Rule $rule ): string => $rule->key(), $rules ) ), $may );
	}

	/**
	 * Checks the right for closed rules that go. One this version does not know is not among them, since it stays, see `Editor`.
	 *
	 * @since 0.1.0
	 *
	 * @param string[]                                                   $gone Keys of the rules that go.
	 * @param (callable(list<\IntraPress\Permissions\Scope>): bool)|null $may  Whether whoever wants it may write to all of these areas.
	 * @return WP_Error|null
	 */
	private static function check_gone( array $gone, ?callable $may ): ?WP_Error {
		$areas = Areas::of( Audiences::rules( array_filter( $gone, array( Rule::class, 'is_closed' ) ) ) );
		if ( $areas instanceof WP_Error ) {
			return $areas;
		}

		return null === $may || array() === $areas || $may( $areas ) ? null : self::refuse( null, __( 'You are not allowed to take away a committee from the audience.', 'intrapress' ), rest_authorization_required_code() );
	}

	/**
	 * Checks the right for every area of a rule.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                                        $index Place of the rule in the list, from 0.
	 * @param Rule                                                       $rule  Rule.
	 * @param (callable(list<\IntraPress\Permissions\Scope>): bool)|null $may   Whether whoever wants it may write to all of these areas.
	 * @return WP_Error|null
	 */
	private static function check_right( int $index, Rule $rule, ?callable $may ): ?WP_Error {
		if ( null === $may ) {
			return null;
		}
		$areas = Areas::of( array( $rule ) );
		if ( $areas instanceof WP_Error ) {
			return $areas;
		}

		return $may( $areas ) ? null : self::refuse( $index, __( 'You are not allowed to write to everybody this rule reaches.', 'intrapress' ), rest_authorization_required_code() );
	}

	/**
	 * Checks that what a rule names exists and is offered for new contents.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $index Place of the rule in the list, from 0.
	 * @param Rule $rule  Rule.
	 * @return WP_Error|null
	 */
	private static function check_parts( int $index, Rule $rule ): ?WP_Error {
		foreach ( $rule->parts() as $name => $id ) {
			$error = match ( $name ) {
				'department' => self::check_term( $index, $id, Departments::NAME, __( 'The department does not exist.', 'intrapress' ), __( 'The department is archived, so no new content can be meant for it.', 'intrapress' ) ),
				'position'   => self::check_term( $index, $id, Positions::NAME, __( 'The position does not exist.', 'intrapress' ), __( 'The position is archived, so no new content can be meant for it.', 'intrapress' ) ),
				'location'   => self::check_location( $index, $id ),
				'region'     => Regions::is_on()
					? self::check_term( $index, $id, Post_Type::REGION, __( 'The region does not exist.', 'intrapress' ), '' )
					: self::refuse( $index, __( 'Regions are not used as audience on this site. The settings of IntraPress say so.', 'intrapress' ) ),
				default      => self::refuse( $index, __( 'There are no committees yet.', 'intrapress' ) ),
			};
			if ( null !== $error ) {
				return $error;
			}
		}

		return null;
	}

	/**
	 * Checks that a department, position or region exists and is not archived.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $index    Place of the rule in the list, from 0.
	 * @param int    $term_id  ID.
	 * @param string $taxonomy Taxonomy.
	 * @param string $missing  Refusal if it does not exist.
	 * @param string $archived Refusal if it is archived. Empty if it cannot be.
	 * @return WP_Error|null
	 */
	private static function check_term( int $index, int $term_id, string $taxonomy, string $missing, string $archived ): ?WP_Error {
		return match ( Lookup::has_term( $term_id, $taxonomy ) ) {
			null  => Audiences::unreadable(),
			false => self::refuse( $index, $missing ),
			true  => '' !== $archived && Archive::has( $term_id ) ? self::refuse( $index, $archived ) : null,
		};
	}

	/**
	 * Checks that a location exists and is active.
	 *
	 * @since 0.1.0
	 *
	 * @param int $index       Place of the rule in the list, from 0.
	 * @param int $location_id ID.
	 * @return WP_Error|null
	 */
	private static function check_location( int $index, int $location_id ): ?WP_Error {
		return match ( Lookup::location_status( $location_id ) ) {
			null      => Audiences::unreadable(),
			''        => self::refuse( $index, __( 'The location does not exist.', 'intrapress' ) ),
			'publish' => null,
			default   => self::refuse( $index, __( 'The location is a draft or in the Trash. No new content can be meant for it until it is active.', 'intrapress' ) ),
		};
	}

	/**
	 * Returns a refusal.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null $index  Place of the rule in the list, from 0, or null for the whole audience.
	 * @param string   $reason Reason, a whole sentence.
	 * @param int      $status Status of the REST API.
	 * @return WP_Error
	 */
	public static function refuse( ?int $index, string $reason, int $status = 400 ): WP_Error {
		return new WP_Error(
			'intrapress_audience_refused',
			/* translators: 1: place of the rule in the list, from 1. 2: reason, a whole sentence. */
			null === $index ? $reason : sprintf( __( 'Rule %1$s of the audience: %2$s', 'intrapress' ), number_format_i18n( $index + 1 ), $reason ),
			array(
				'status' => $status,
				'params' => array( null === $index ? 'audience' : "audience[$index]" => $reason ),
			)
		);
	}
}
