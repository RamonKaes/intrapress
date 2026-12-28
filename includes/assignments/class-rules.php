<?php
/**
 * Rules for assignments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use IntraPress\Database\DB;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says which assignments are possible. The form, the REST API and code all come through here.
 *
 * Every refusal is a `WP_Error` with a sentence for people, the status for the REST API, and the name of the field it is about.
 * What exists is asked from the database and not from a cache, since `Editor` holds the lock meanwhile.
 *
 * @since 0.1.0
 */
final class Rules {

	/**
	 * Brings values into their form: numbers for IDs, days as text, an empty text for an open end.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $values Values by field. A field that is missing is empty.
	 * @return array{user: int, department: int, location: int, position: int, main_task: bool, first_day: string, last_day: string}|WP_Error
	 */
	public static function values( array $values ): array|WP_Error {
		$ids = array();
		foreach ( array( 'user', 'department', 'location', 'position' ) as $name ) {
			$value = $values[ $name ] ?? 0;
			$id    = is_int( $value ) || is_string( $value ) ? filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) ) : false;
			if ( false === $id ) {
				return self::missing( $name );
			}
			$ids[ $name ] = $id;
		}

		$first = $values['first_day'] ?? '';
		if ( ! Days::is_valid( $first ) ) {
			return self::refuse( 'first_day', __( 'The first day is missing or is no day between 1900 and 2199.', 'intrapress' ) );
		}
		$last = $values['last_day'] ?? '';
		if ( '' !== $last && ! Days::is_valid( $last ) ) {
			return self::refuse( 'last_day', __( 'The last day is no day between 1900 and 2199. Leave it empty if the end is open.', 'intrapress' ) );
		}
		if ( '' !== $last && $last < $first ) {
			return self::refuse( 'last_day', __( 'The last day is before the first day.', 'intrapress' ) );
		}
		$main_task = $values['main_task'] ?? false;
		if ( ! is_bool( $main_task ) ) {
			return self::refuse( 'main_task', __( 'An assignment is the main task or not.', 'intrapress' ) );
		}

		return $ids + array(
			'main_task' => $main_task,
			'first_day' => $first,
			'last_day'  => $last,
		);
	}

	/**
	 * Checks an assignment before it is stored.
	 *
	 * What it keeps from before is not asked again: the location may be in the Trash and the department archived by now, and
	 * still somebody has to be able to end the assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment      $assignment Assignment.
	 * @param Assignment|null $before     The same one as it is stored, or null for a new one.
	 * @param Assignment[]    $others     All other assignments of the person.
	 * @return WP_Error|null Null if it is possible.
	 *
	 * @phpstan-param list<Assignment> $others
	 */
	public static function check( Assignment $assignment, ?Assignment $before, array $others ): ?WP_Error {
		return self::check_kind( $assignment, $before )
			?? ( null === $before ? self::check_person( $assignment->user_id ) : null )
			?? ( $assignment->department_id === $before?->department_id ? null : self::check_term( 'department', $assignment->department_id, Departments::NAME ) )
			?? ( $assignment->position_id === $before?->position_id ? null : self::check_term( 'position', $assignment->position_id, Positions::NAME ) )
			?? ( $assignment->location_id === $before?->location_id ? null : self::check_location( $assignment->location_id ) )
			?? ( array( $assignment->department_id, $assignment->location_id ) === array( $before?->department_id, $before?->location_id ) ? null : self::check_place( $assignment ) )
			?? self::check_others( $assignment, $others );
	}

	/**
	 * Checks that the values fit the kind, a task or a main location, and that the kind stays.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment      $assignment Assignment.
	 * @param Assignment|null $before     The same one as it is stored, or null for a new one.
	 * @return WP_Error|null
	 */
	private static function check_kind( Assignment $assignment, ?Assignment $before ): ?WP_Error {
		if ( null !== $before && $before->is_main_location() !== $assignment->is_main_location() ) {
			return self::refuse( 'department', __( 'A main location cannot become a task in a department, nor the other way around. Add a new assignment.', 'intrapress' ) );
		}
		if ( ! $assignment->is_main_location() ) {
			return null;
		}
		if ( 0 === $assignment->location_id ) {
			return self::refuse( 'location', __( 'Without a department this is the main location of the person, so it needs a location.', 'intrapress' ) );
		}
		if ( 0 !== $assignment->position_id ) {
			return self::refuse( 'position', __( 'A position needs a department.', 'intrapress' ) );
		}

		return $assignment->is_primary ? self::refuse( 'main_task', __( 'The main location is no task, so it cannot be the main task.', 'intrapress' ) ) : null;
	}

	/**
	 * Checks that the person has an account on this site.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return WP_Error|null
	 */
	private static function check_person( int $user_id ): ?WP_Error {
		$wpdb = DB::wpdb();
		// phpcs:disable WordPress.DB.DirectDatabaseQuery -- See above.
		$found = is_multisite()
			? $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE user_id = %d AND meta_key = %s', $wpdb->usermeta, $user_id, $wpdb->get_blog_prefix() . 'capabilities' ) )
			: $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE ID = %d', $wpdb->users, $user_id ) );
		// phpcs:enable

		return match ( $found ) {
			null    => self::unknown(),
			'0'     => self::missing( 'user' ),
			default => null,
		};
	}

	/**
	 * Checks that a department or position exists and is offered for new assignments.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name     Field, `department` or `position`.
	 * @param int    $term_id  ID, or 0 for none.
	 * @param string $taxonomy Taxonomy.
	 * @return WP_Error|null
	 */
	private static function check_term( string $name, int $term_id, string $taxonomy ): ?WP_Error {
		if ( 0 === $term_id ) {
			return null;
		}
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		$found = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_id = %d AND taxonomy = %s', $wpdb->term_taxonomy, $term_id, $taxonomy ) );
		if ( null === $found ) {
			return self::unknown();
		}
		if ( '0' === $found ) {
			return self::missing( $name );
		}
		if ( ! Archive::has( $term_id ) ) {
			return null;
		}

		return self::refuse( $name, 'department' === $name ? __( 'The department is archived, so nobody new can be assigned to it.', 'intrapress' ) : __( 'The position is archived, so nobody new can be assigned to it.', 'intrapress' ) );
	}

	/**
	 * Checks that a location exists and is active.
	 *
	 * @since 0.1.0
	 *
	 * @param int $location_id ID, or 0 for all.
	 * @return WP_Error|null
	 */
	private static function check_location( int $location_id ): ?WP_Error {
		if ( 0 === $location_id ) {
			return null;
		}
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- See above.
		$status = $wpdb->get_var( $wpdb->prepare( 'SELECT post_status FROM %i WHERE ID = %d AND post_type = %s', $wpdb->posts, $location_id, Post_Type::NAME ) );
		if ( '' !== $wpdb->last_error ) {
			return self::unknown();
		}
		if ( null === $status || 'auto-draft' === $status ) {
			return self::missing( 'location' );
		}

		return 'publish' === $status ? null : self::refuse( 'location', __( 'The location is a draft or in the Trash. Nobody new can be assigned to it until it is active.', 'intrapress' ) );
	}

	/**
	 * Checks that the department exists at the location. An assignment for all locations means all at which it exists.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @return WP_Error|null
	 */
	private static function check_place( Assignment $assignment ): ?WP_Error {
		$places = (array) Department_Field::Locations->of( $assignment->department_id );
		if ( $assignment->is_main_location() || 0 === $assignment->location_id || array() === $places || array( Department_Field::ALL ) === $places || in_array( $assignment->location_id, $places, true ) ) {
			return null;
		}

		return self::refuse( 'location', __( 'The department does not exist at this location. Choose another location, or add this one to the department first.', 'intrapress' ) );
	}

	/**
	 * Checks that the person has not the same assignment or another main location on one of the days.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment   $assignment Assignment.
	 * @param Assignment[] $others     All other assignments of the person.
	 * @return WP_Error|null
	 *
	 * @phpstan-param list<Assignment> $others
	 */
	private static function check_others( Assignment $assignment, array $others ): ?WP_Error {
		foreach ( $others as $other ) {
			if ( ! $assignment->overlaps( $other ) ) {
				continue;
			}
			if ( $assignment->is_main_location() && $other->is_main_location() ) {
				/* translators: %s: period, such as "since January 1, 2027". */
				return self::refuse( 'first_day', sprintf( __( 'The person already has a main location on some of these days: %s. Transfer or end that one instead.', 'intrapress' ), self::period( $other ) ), 409 );
			}
			if ( $assignment->is_same_work( $other ) ) {
				/* translators: %s: period, such as "since January 1, 2027". */
				return self::refuse( 'first_day', sprintf( __( 'The person already has the same assignment on some of these days: %s.', 'intrapress' ), self::period( $other ) ), 409 );
			}
		}

		return null;
	}

	/**
	 * Returns the period of an assignment as text for people.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @return string
	 */
	public static function period( Assignment $assignment ): string {
		$first = Days::text( $assignment->first_day );
		if ( null === $assignment->last_day ) {
			if ( Status::Future === $assignment->status( time() ) ) {
				/* translators: %s: day in the future. */
				return sprintf( __( 'from %s', 'intrapress' ), $first );
			}

			/* translators: %s: day in the past, or today. */
			return sprintf( __( 'since %s', 'intrapress' ), $first );
		}

		/* translators: 1: first day, 2: last day. */
		return sprintf( __( '%1$s to %2$s', 'intrapress' ), $first, Days::text( $assignment->last_day ) );
	}

	/**
	 * Returns a refusal.
	 *
	 * @since 0.1.0
	 *
	 * @param string $field  Field it is about, or an empty text.
	 * @param string $reason Reason, a whole sentence.
	 * @param int    $status Status of the REST API.
	 * @return WP_Error
	 */
	public static function refuse( string $field, string $reason, int $status = 400 ): WP_Error {
		return new WP_Error(
			'intrapress_assignment_refused',
			$reason,
			array(
				'status' => $status,
				'params' => array( $field => $reason ),
			)
		);
	}

	/**
	 * Returns the refusal for something that does not exist.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Field.
	 * @return WP_Error
	 */
	private static function missing( string $name ): WP_Error {
		return self::refuse(
			$name,
			match ( $name ) {
				'user'       => __( 'There is no such person on this site.', 'intrapress' ),
				'department' => __( 'The department does not exist.', 'intrapress' ),
				'position'   => __( 'The position does not exist.', 'intrapress' ),
				default      => __( 'The location does not exist.', 'intrapress' ),
			}
		);
	}

	/**
	 * Returns the error if the database does not say whether something exists.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	private static function unknown(): WP_Error {
		return new WP_Error( 'intrapress_assignment_unknown', __( 'The database did not answer, so nothing was changed. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) );
	}
}
