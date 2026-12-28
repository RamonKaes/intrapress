<?php
/**
 * Rules for granted roles.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Assignments\Days;
use IntraPress\Database\Lookup;
use IntraPress\Organization\Departments;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says which grants are possible.
 *
 * As in the rules for assignments, a refusal is a `WP_Error` with a sentence for people, the status for the REST API and the field it is about, and what
 * exists is asked from the database itself.
 *
 * @since 0.1.0
 */
final class Rules {

	/**
	 * Checks the days before a grant is made of them.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $first_day First day.
	 * @param mixed $last_day  Last day, or an empty text for open.
	 * @return WP_Error|null
	 */
	public static function check_days( mixed $first_day, mixed $last_day ): ?WP_Error {
		if ( ! Days::is_valid( $first_day ) ) {
			return self::refuse( 'first_day', __( 'The first day is missing or is no day between 1900 and 2199.', 'intrapress' ) );
		}
		if ( '' !== $last_day && ! Days::is_valid( $last_day ) ) {
			return self::refuse( 'last_day', __( 'The last day is no day between 1900 and 2199. Leave it empty if the end is open.', 'intrapress' ) );
		}

		return '' !== $last_day && $last_day < $first_day ? self::refuse( 'last_day', __( 'The last day is before the first day.', 'intrapress' ) ) : null;
	}

	/**
	 * Checks a new grant before it is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant Grant.
	 * @return WP_Error|null Null if it is possible.
	 */
	public static function check( Grant $grant ): ?WP_Error {
		$role = Roles::get( $grant->role );
		if ( null === $role || array() === $role->scopes ) {
			return self::refuse( 'role', __( 'There is no such role that could be granted.', 'intrapress' ) );
		}
		if ( null === $grant->scope || ! $role->fits( $grant->scope ) ) {
			/* translators: %s: name of a role. */
			return self::refuse( 'scope', sprintf( __( 'The role %s cannot be granted for this kind of area.', 'intrapress' ), $role->label() ) );
		}

		return self::check_exists( 'user', Lookup::has_person( $grant->user_id ), __( 'There is no such person on this site.', 'intrapress' ) )
			?? self::check_place( $grant->scope );
	}

	/**
	 * Checks that a person does not have the same role in the same area already on one of the days.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant   $grant  Grant.
	 * @param Grant[] $others All other grants of the person.
	 * @return WP_Error|null
	 *
	 * @phpstan-param list<Grant> $others
	 */
	public static function check_others( Grant $grant, array $others ): ?WP_Error {
		foreach ( $others as $other ) {
			if ( $grant->is_same_role( $other ) && $grant->overlaps( $other ) ) {
				/* translators: %s: period, such as "since January 1, 2027". */
				return self::refuse( 'first_day', sprintf( __( 'The person already has this role in this area on some of these days: %s.', 'intrapress' ), $other->period() ), 409 );
			}
		}

		return null;
	}

	/**
	 * Checks that the place of an area exists.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $scope Area.
	 * @return WP_Error|null
	 */
	private static function check_place( Scope $scope ): ?WP_Error {
		$no_department = __( 'The department does not exist.', 'intrapress' );
		$no_location   = __( 'The location does not exist.', 'intrapress' );

		return match ( $scope->type ) {
			Scope_Type::Organization => null,
			Scope_Type::Location     => self::check_exists( 'location', self::has_location( $scope->location_id ), $no_location ),
			Scope_Type::Department   => self::check_exists( 'department', Lookup::has_term( $scope->id, Departments::NAME ), $no_department ),
			Scope_Type::Team         => self::check_exists( 'department', Lookup::has_term( $scope->id, Departments::NAME ), $no_department )
				?? self::check_exists( 'location', self::has_location( $scope->location_id ), $no_location )
				?? self::check_exists( 'location', Departments::is_at( $scope->id, $scope->location_id ), __( 'The department does not exist at this location.', 'intrapress' ) ),
			// Committees come with step 13, so there is none.
			Scope_Type::Committee    => self::refuse( 'scope', __( 'The committee does not exist.', 'intrapress' ) ),
			Scope_Type::Human_Resources => self::refuse( 'scope', __( 'This area cannot be granted. It comes with the role Human Resources.', 'intrapress' ) ),
			Scope_Type::Person       => self::refuse( 'scope', __( 'Everybody has the rights for their own data. They cannot be granted.', 'intrapress' ) ),
		};
	}

	/**
	 * Tells whether a location exists. A draft and one in the Trash do.
	 *
	 * @since 0.1.0
	 *
	 * @param int $location_id ID.
	 * @return bool|null Null if the database does not answer.
	 */
	private static function has_location( int $location_id ): ?bool {
		$status = Lookup::location_status( $location_id );

		return null === $status ? null : '' !== $status;
	}

	/**
	 * Refuses what does not exist, and everything if the database does not say so.
	 *
	 * @since 0.1.0
	 *
	 * @param string    $field  Field it is about.
	 * @param bool|null $exists Whether it exists, or null if the database did not answer.
	 * @param string    $reason Reason, a whole sentence.
	 * @return WP_Error|null
	 */
	private static function check_exists( string $field, ?bool $exists, string $reason ): ?WP_Error {
		return match ( $exists ) {
			true  => null,
			false => self::refuse( $field, $reason ),
			null  => new WP_Error( 'intrapress_grant_unknown', __( 'The database did not answer, so nothing was changed. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) ),
		};
	}

	/**
	 * Returns a refusal.
	 *
	 * @since 0.1.0
	 *
	 * @param string $field  Field it is about.
	 * @param string $reason Reason, a whole sentence.
	 * @param int    $status Status of the REST API.
	 * @return WP_Error
	 */
	public static function refuse( string $field, string $reason, int $status = 400 ): WP_Error {
		return new WP_Error(
			'intrapress_grant_refused',
			$reason,
			array(
				'status' => $status,
				'params' => array( $field => $reason ),
			)
		);
	}
}
