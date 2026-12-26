<?php
/**
 * Membership in an audience.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Permissions\Access;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Answers whether somebody belongs to the audience of a content, and why. The rules stand in docs/audiences.md.
 *
 * It says nothing about rights: whoever may edit a content because of a role need not belong to its audience, and the other way around.
 *
 * What it needs is cached where it is read, the assignments by person and the tree of the departments and regions once for all. What holds is decided when
 * somebody asks, so an assignment begins and ends here on time.
 *
 * If the database does not answer, there is a `WP_Error`. Whoever gets one has to refuse.
 *
 * @since 0.1.0
 */
final class Membership {

	/**
	 * Returns through which rules somebody belongs to an audience, and through which of their assignments.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id ID of the person, 0 for a visitor.
	 * @param Rule[]   $rules   Rules.
	 * @param int|null $time    Another time than now, as Unix time.
	 * @return list<array{rule: Rule, assignment: Assignment}>|WP_Error None if they do not belong to it.
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	public static function reasons( int $user_id, array $rules, ?int $time = null ): array|WP_Error {
		if ( array() === $rules || $user_id < 1 || ! Access::is_active( $user_id ) ) {
			return array();
		}
		$assignments = Assignments::current( $user_id, $time );
		if ( $assignments instanceof WP_Error || array() === $assignments ) {
			return $assignments;
		}

		$found = array();
		$error = null;
		foreach ( $rules as $rule ) {
			$unit = $rule->unit();
			if ( $unit instanceof WP_Error ) {
				$error = $unit;
				continue;
			}
			foreach ( array_filter( $assignments, array( $unit, 'has' ) ) as $assignment ) {
				$found[] = array(
					'rule'       => $rule,
					'assignment' => $assignment,
				);
			}
		}

		// Without the tree nobody knows whether a department belongs to a rule. What holds without it holds.
		return array() === $found && null !== $error ? $error : $found;
	}

	/**
	 * Tells whether somebody belongs to an audience. If the database does not answer, they do not.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id ID of the person, 0 for a visitor.
	 * @param Rule[]   $rules   Rules.
	 * @param int|null $time    Another time than now, as Unix time.
	 * @return bool
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	public static function has( int $user_id, array $rules, ?int $time = null ): bool {
		$reasons = self::reasons( $user_id, $rules, $time );

		return ! $reasons instanceof WP_Error && array() !== $reasons;
	}
}
