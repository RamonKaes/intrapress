<?php
/**
 * Ways a change can be made.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Says how a change was made, because a change without a person needs another explanation.
 *
 * It is no more precise than that: no address, no browser, no page.
 *
 * @since 0.1.0
 */
enum Origin: string {

	/**
	 * A request, from a screen or the REST API.
	 *
	 * @since 0.1.0
	 */
	case Web = 'web';

	/**
	 * WP-CLI.
	 *
	 * @since 0.1.0
	 */
	case CLI = 'cli';

	/**
	 * A scheduled task.
	 *
	 * @since 0.1.0
	 */
	case Cron = 'cron';

	/**
	 * Returns how the current change is made.
	 *
	 * @since 0.1.0
	 *
	 * @return self
	 */
	public static function current(): self {
		if ( wp_doing_cron() ) {
			return self::Cron;
		}

		return defined( 'WP_CLI' ) && WP_CLI ? self::CLI : self::Web;
	}

	/**
	 * Returns the label.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::Web  => __( 'Not logged in', 'intrapress' ),
			self::CLI  => __( 'WP-CLI', 'intrapress' ),
			self::Cron => __( 'Scheduled task', 'intrapress' ),
		};
	}
}
