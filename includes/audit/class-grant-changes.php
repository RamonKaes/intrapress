<?php
/**
 * Changes of granted roles in the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Permissions\Grant;

defined( 'ABSPATH' ) || exit;

/**
 * Records who got which role where, from whom, and who took it back.
 *
 * Nothing is recorded when a grant begins or ends on its day: the entry about its days said so in advance. About a role in a protected
 * area the log says that something changed and for whom, but not what.
 *
 * @since 0.1.0
 */
final class Grant_Changes {

	/**
	 * Returns the recorded values. Department and location are only there if the area has them, and an open end is an empty text.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant Grant.
	 * @return array<string, int|string>
	 */
	public static function values( Grant $grant ): array {
		$scope  = $grant->scope;
		$values = array(
			Field::Granted_Role->value => $grant->role,
			Field::Scope->value        => $scope?->type->value,
			Field::Department->value   => $scope?->id,
			Field::Location->value     => $scope?->location_id,
		);

		return array_filter( $values ) + array(
			Field::First_Day->value => $grant->first_day,
			Field::Last_Day->value  => (string) $grant->last_day,
		);
	}

	/**
	 * Records a change.
	 *
	 * @since 0.1.0
	 *
	 * @param Action     $action Action.
	 * @param Grant|null $before Grant before.
	 * @param Grant|null $after  Grant after.
	 */
	private static function record( Action $action, ?Grant $before, ?Grant $after ): void {
		$grant = $after ?? $before;
		if ( null !== $grant ) {
			Log::record( $action, $grant->id, null === $before ? array() : self::values( $before ), null === $after ? array() : self::values( $after ), $grant->user_id, true === $grant->scope?->type->is_protected() );
		}
	}

	/**
	 * Records a new grant.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant Grant.
	 */
	public static function added( Grant $grant ): void {
		self::record( Action::Grant_Added, null, $grant );
	}

	/**
	 * Records that somebody took the role of the administrator. It is no grant like others: nobody gave it to them.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant Grant.
	 */
	public static function taken( Grant $grant ): void {
		self::record( Action::Administrator_Taken, null, $grant );
	}

	/**
	 * Records other days.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $before Grant before.
	 * @param Grant $after  Grant after.
	 */
	public static function changed( Grant $before, Grant $after ): void {
		self::record( Action::Grant_Changed, $before, $after );
	}

	/**
	 * Records that a role was taken back.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant Grant.
	 */
	public static function deleted( Grant $grant ): void {
		self::record( Action::Grant_Deleted, $grant, null );
	}
}
