<?php
/**
 * Test for Site Health.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Audit\Log;
use IntraPress\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Tells in Tools > Site Health whether the audit log is complete.
 *
 * @since 0.1.0
 */
final class Site_Health {

	/**
	 * Name of the test.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const TEST = 'intrapress_audit_log';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'site_status_tests', array( self::class, 'add_test' ) );
	}

	/**
	 * Adds the test.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $tests Tests; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function add_test( mixed $tests ): mixed {
		if ( is_array( $tests ) && is_array( $tests['direct'] ?? null ) ) {
			$tests['direct'][ self::TEST ] = array(
				'label' => __( 'IntraPress audit log', 'intrapress' ),
				'test'  => array( self::class, 'run' ),
			);
		}

		return $tests;
	}

	/**
	 * Says what is wrong with the log.
	 *
	 * @since 0.1.0
	 *
	 * @return string Empty if all is well.
	 */
	public static function problem(): string {
		if ( ! Log::exists() ) {
			return __( 'The table of the audit log is missing, so changes of rights are not recorded. IntraPress tries to create it again every hour, and at once if you deactivate and activate the plugin. The log of the server says why it failed.', 'intrapress' );
		}

		$failure = Log::last_failure();

		return null === $failure ? '' : sprintf(
			/* translators: 1: date, 2: time. */
			__( 'Entries are missing: a change could last not be recorded on %1$s at %2$s. The log of the server says why.', 'intrapress' ),
			(string) wp_date( Audit_Log_Screen::format( 'date_format' ), $failure ),
			(string) wp_date( Audit_Log_Screen::format( 'time_format' ), $failure )
		);
	}

	/**
	 * Runs the test.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed>
	 */
	public static function run(): array {
		$problem = self::problem();

		return array(
			'label'       => '' === $problem ? __( 'The audit log of IntraPress is complete', 'intrapress' ) : __( 'The audit log of IntraPress is not complete', 'intrapress' ),
			'status'      => '' === $problem ? 'good' : 'critical',
			'badge'       => array(
				'label' => __( 'Security' ), // phpcs:ignore WordPress.WP.I18n.MissingArgDomain -- The badge of WordPress, with its translation.
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html( '' === $problem ? __( 'Every change of rights has to be recorded, so that it can be proven later who had which rights.', 'intrapress' ) : $problem ) . '</p>',
			'actions'     => current_user_can( Capabilities::READ_AUDIT_LOG ) ? sprintf( '<p><a href="%1$s">%2$s</a></p>', esc_url( Audit_Log_Screen::url() ), esc_html__( 'Open the audit log', 'intrapress' ) ) : '',
			'test'        => self::TEST,
		);
	}
}
