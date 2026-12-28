<?php
/**
 * Days of something that begins and ends.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

defined( 'ABSPATH' ) || exit;

/**
 * Answers when something holds that has a first and a last day, such as an assignment or a granted role.
 *
 * Whoever uses it has the properties `first_day`, `last_day`, `starts_at` and `ends_at`, see `Days`.
 *
 * @since 0.1.0
 */
trait Has_Days {

	/**
	 * Tells whether it holds at a time.
	 *
	 * @since 0.1.0
	 *
	 * @param int $time Unix time.
	 * @return bool
	 */
	public function holds_at( int $time ): bool {
		return Status::Current === $this->status( $time );
	}

	/**
	 * Returns its status at a time.
	 *
	 * @since 0.1.0
	 *
	 * @param int $time Unix time.
	 * @return Status
	 */
	public function status( int $time ): Status {
		$moment = gmdate( 'Y-m-d H:i:s', $time );
		if ( $this->starts_at > $moment ) {
			return Status::Future;
		}

		return null === $this->ends_at || $this->ends_at > $moment ? Status::Current : Status::Ended;
	}

	/**
	 * Tells whether it has a day in common with another.
	 *
	 * @since 0.1.0
	 *
	 * @param self $other Other one.
	 * @return bool
	 */
	public function overlaps( self $other ): bool {
		return ( null === $this->last_day || $other->first_day <= $this->last_day )
			&& ( null === $other->last_day || $this->first_day <= $other->last_day );
	}

	/**
	 * Tells whether another one has all of its days. They are compared as days, whatever the clock says at the two places.
	 *
	 * @since 0.1.0
	 *
	 * @param self $other Other one.
	 * @return bool
	 */
	public function is_within( self $other ): bool {
		return $this->first_day >= $other->first_day && ( null === $other->last_day || ( null !== $this->last_day && $this->last_day <= $other->last_day ) );
	}

	/**
	 * Returns its period as text for people.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function period(): string {
		$first = Days::text( $this->first_day );
		if ( null === $this->last_day ) {
			if ( Status::Future === $this->status( time() ) ) {
				/* translators: %s: day in the future. */
				return sprintf( __( 'from %s', 'intrapress' ), $first );
			}

			/* translators: %s: day in the past, or today. */
			return sprintf( __( 'since %s', 'intrapress' ), $first );
		}

		/* translators: 1: first day, 2: last day. */
		return sprintf( __( '%1$s to %2$s', 'intrapress' ), $first, Days::text( $this->last_day ) );
	}
}
