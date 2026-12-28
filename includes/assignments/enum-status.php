<?php
/**
 * Statuses of an assignment.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

defined( 'ABSPATH' ) || exit;

/**
 * Whether an assignment holds. It follows from the time and is stored nowhere.
 *
 * @since 0.1.0
 */
enum Status: string {

	/**
	 * It holds now.
	 *
	 * @since 0.1.0
	 */
	case Current = 'current';

	/**
	 * It has not begun.
	 *
	 * @since 0.1.0
	 */
	case Future = 'future';

	/**
	 * It is over.
	 *
	 * @since 0.1.0
	 */
	case Ended = 'ended';

	/**
	 * Returns the name for people.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::Current => _x( 'Current', 'assignment', 'intrapress' ),
			self::Future  => _x( 'Upcoming', 'assignment', 'intrapress' ),
			self::Ended   => _x( 'Ended', 'assignment', 'intrapress' ),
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
