<?php
/**
 * Decision about the role of an assignment.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

defined( 'ABSPATH' ) || exit;

/**
 * Says whether somebody has confirmed the role that comes with the position, for which days, or declined it.
 *
 * It is stored in the row of the assignment, so that place and decision are always written together. It says which role it was about: if the position
 * gets another one, the decision counts no longer. What follows from it is said by `Role_By_Position`.
 *
 * @since 0.1.0
 */
final class Decision {

	/**
	 * Sets up a decision.
	 *
	 * @since 0.1.0
	 *
	 * @param string      $role        Key of the role it is about, or an empty text if nobody has decided.
	 * @param string|null $first_day   First confirmed day, or null for none.
	 * @param string|null $last_day    Last confirmed day, or null for open.
	 * @param bool        $is_declined Whether the days that are not confirmed were declined.
	 * @param int         $decided_by  ID of whoever decided, or 0.
	 */
	public function __construct(
		public readonly string $role = '',
		public readonly ?string $first_day = null,
		public readonly ?string $last_day = null,
		public readonly bool $is_declined = false,
		public readonly int $decided_by = 0,
	) {}

	/**
	 * Makes a decision from a row of the assignments. Before version 5 of the tables there is none.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string> $row Row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		$is_declined = '1' === ( $row['role_declined'] ?? '' );

		return new self(
			$row['role'] ?? '',
			$row['role_first_day'] ?? null,
			$row['role_last_day'] ?? null,
			$is_declined,
			(int) ( $row['role_decided_by'] ?? 0 )
		);
	}

	/**
	 * Returns the columns to store.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, int|string|null>
	 */
	public function to_row(): array {
		return array(
			'role'            => $this->role,
			'role_first_day'  => $this->first_day,
			'role_last_day'   => $this->last_day,
			'role_declined'   => (int) $this->is_declined,
			'role_decided_by' => $this->decided_by,
		);
	}

	/**
	 * Returns what is left of the decision after the assignment was changed.
	 *
	 * Another place or position is something nobody has decided about. Confirmed days that the assignment no longer has are gone, and do not come back
	 * with it: otherwise somebody whose role was ended could bring it back by changing the last day. New days were not declined.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $before Assignment before, with the decision.
	 * @param Assignment $after  Assignment after.
	 * @return self
	 */
	public static function after( Assignment $before, Assignment $after ): self {
		$old = $before->decision;
		if ( '' === $old->role || ! $after->is_same_work( $before ) ) {
			return new self();
		}
		$is_declined = $old->is_declined && $after->is_within( $before );
		$first       = null === $old->first_day ? null : max( $old->first_day, $after->first_day );
		$ends        = array_filter( array( $old->last_day, $after->last_day ), 'is_string' );
		$last        = array() === $ends ? null : min( $ends );
		if ( null === $first || ( null !== $last && $last < $first ) ) {
			return $is_declined ? new self( $old->role, null, null, true, $old->decided_by ) : new self();
		}

		return new self( $old->role, $first, $last, $is_declined, $old->decided_by );
	}
}
