<?php
/**
 * Assignments for tests.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments as Reader;
use IntraPress\Assignments\Editor;
use WP_Error;

/**
 * Adds assignments the way the forms and the REST API do.
 */
final class Assignments {

	/**
	 * Adds an assignment and stops the test if it is refused.
	 *
	 * @param int                  $user_id ID of the person.
	 * @param array<string, mixed> $values  Values by field.
	 * @return Assignment
	 * @throws \RuntimeException If it is refused.
	 */
	public static function add( int $user_id, array $values = array() ): Assignment {
		$added = Editor::add( array( 'user' => $user_id ) + $values + array( 'first_day' => '2020-01-01' ) );
		if ( $added instanceof WP_Error ) {
			throw new \RuntimeException( $added->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read by developers only.
		}

		return $added;
	}

	/**
	 * Returns the day some days from now in the time zone of the site.
	 *
	 * @param int $days Number of days, negative for the past.
	 * @return string
	 */
	public static function day( int $days ): string {
		return gmdate( 'Y-m-d', strtotime( current_time( 'Y-m-d' ) . ' UTC' ) + $days * DAY_IN_SECONDS );
	}

	/**
	 * Returns the periods of a person as they are in the database.
	 *
	 * @param int $user_id ID of the person.
	 * @return string[] Such as "12 at 34 as 0: 2020-01-01 to open", with " main" for the mark.
	 */
	public static function of( int $user_id ): array {
		return array_map(
			static fn ( Assignment $it ): string => "$it->department_id at $it->location_id as $it->position_id: $it->first_day to " . ( $it->last_day ?? 'open' ) . ( $it->is_primary ? ' main' : '' ),
			Reader::read( array( $user_id ) )
		);
	}
}
