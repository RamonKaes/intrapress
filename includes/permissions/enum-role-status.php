<?php
/**
 * Status of a role that comes with a position.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what can have become of such a role.
 *
 * @since 0.1.0
 */
enum Role_Status: string {

	/**
	 * Somebody still has to decide, about all days or some of them.
	 *
	 * @since 0.1.0
	 */
	case Waiting = 'waiting';

	/**
	 * It holds on every day of the assignment.
	 *
	 * @since 0.1.0
	 */
	case Confirmed = 'confirmed';

	/**
	 * Somebody decided that it does not hold, or not on more days.
	 *
	 * @since 0.1.0
	 */
	case Declined = 'declined';

	/**
	 * Returns the label.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::Waiting   => _x( 'Waiting', 'role by position', 'intrapress' ),
			self::Confirmed => _x( 'Confirmed', 'role by position', 'intrapress' ),
			self::Declined  => _x( 'Declined', 'role by position', 'intrapress' ),
		};
	}

	/**
	 * Returns all names.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string> Key to name.
	 */
	public static function labels(): array {
		return array_combine( array_column( self::cases(), 'value' ), array_map( static fn ( self $status ): string => $status->label(), self::cases() ) );
	}
}
