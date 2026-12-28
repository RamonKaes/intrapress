<?php
/**
 * Offer to take the role of the intranet administrator.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Capabilities;
use IntraPress\Permissions\Administrators;
use IntraPress\Permissions\Editor;
use IntraPress\User_Options;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Lets whoever manages the site in WordPress take the role of the intranet administrator, and reminds them on the dashboard that they do not have it.
 *
 * The two are separate: somebody who becomes administrator of WordPress later has no rights in the intranet until they decide to. It is an action
 * of its own with an entry of its own in the audit log. That is order and not security, see "Taking the role of the administrator" in
 * `docs/permissions.md`.
 *
 * @since 0.1.0
 */
final class Administrator_Offer {

	/**
	 * Name of the action to take the role, and of its nonce.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const TAKE = 'intrapress_take_administration';

	/**
	 * Name of the action to end the reminder, and of its nonce.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DISMISS = 'intrapress_dismiss_administrator_reminder';

	/**
	 * Name of the parameter that says that the role was taken.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const DONE = 'intrapress_administrator';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'admin_post_' . self::TAKE, array( self::class, 'take' ) );
		add_action( 'admin_post_' . self::DISMISS, array( self::class, 'dismiss' ) );
		add_action( 'admin_notices', array( self::class, 'show_notice' ) );
		add_filter( 'removable_query_args', array( self::class, 'add_removable' ) );
	}

	/**
	 * Lets WordPress take the message out of the address, so that it is not said again when the page is loaded once more.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $names Names of parameters; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function add_removable( mixed $names ): mixed {
		return is_array( $names ) ? array( ...$names, self::DONE ) : $names;
	}

	/**
	 * Gives whoever is logged in the role.
	 *
	 * @since 0.1.0
	 */
	public static function take(): void {
		check_admin_referer( self::TAKE );
		$taken = Editor::take( Capabilities::may_take() );
		if ( $taken instanceof WP_Error ) {
			$data = $taken->get_error_data();
			wp_die(
				esc_html( $taken->get_error_message() ),
				'',
				array(
					'response'  => is_array( $data ) && is_int( $data['status'] ?? null ) ? (int) $data['status'] : 500,
					'back_link' => true,
				)
			);
		}
		wp_safe_redirect( add_query_arg( self::DONE, '1', Settings_Screen::url() ) );
		exit;
	}

	/**
	 * Ends the reminder for whoever is logged in.
	 *
	 * @since 0.1.0
	 */
	public static function dismiss(): void {
		check_admin_referer( self::DISMISS );
		update_user_meta( get_current_user_id(), User_Options::NO_ADMINISTRATOR_REMINDER, '1' );
		wp_safe_redirect( admin_url() );
		exit;
	}

	/**
	 * Tells whether to remind whoever is logged in. A super admin of a network has all rights in the intranet anyway.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	private static function is_to_be_reminded(): bool {
		return ! ( is_multisite() && is_super_admin() ) && '1' !== get_user_meta( get_current_user_id(), User_Options::NO_ADMINISTRATOR_REMINDER, true ) && Administrators::can_take();
	}

	/**
	 * Shows the reminder on the dashboard, and on the settings what was done.
	 *
	 * @since 0.1.0
	 */
	public static function show_notice(): void {
		$screen = get_current_screen()?->id;
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Only whether it is there.
		if ( 'settings_page_' . Settings_Screen::PAGE === $screen && isset( $_GET[ self::DONE ] ) && ! Administrators::can_take() ) {
			wp_admin_notice(
				esc_html__( 'You are intranet administrator now.', 'intrapress' ),
				array(
					'type'        => 'success',
					'dismissible' => true,
				)
			);
		}
		if ( 'dashboard' !== $screen || ! self::is_to_be_reminded() ) {
			return;
		}
		wp_admin_notice(
			sprintf(
				'<p><strong>%1$s</strong> %2$s</p><p><a href="%3$s">%4$s</a> | <a href="%5$s">%6$s</a></p>',
				esc_html__( 'You are not an administrator of the intranet.', 'intrapress' ),
				esc_html__( 'You manage this site, but in IntraPress you can neither manage locations and departments nor grant roles. That is a role of its own, which you can take if you need it.', 'intrapress' ),
				esc_url( Settings_Screen::url() . '#' . self::TAKE ),
				esc_html__( 'Go to the settings of IntraPress', 'intrapress' ),
				esc_url( wp_nonce_url( add_query_arg( 'action', self::DISMISS, admin_url( 'admin-post.php' ) ), self::DISMISS ) ),
				esc_html__( 'Do not remind me again', 'intrapress' )
			),
			array(
				'type'           => 'info',
				'paragraph_wrap' => false,
			)
		);
	}

	/**
	 * Shows the offer on the settings.
	 *
	 * @since 0.1.0
	 */
	public static function show(): void {
		if ( ! Administrators::can_take() ) {
			return;
		}
		echo '<h2 id="' . esc_attr( self::TAKE ) . '">' . esc_html__( 'Intranet administrator', 'intrapress' ) . '</h2>';
		echo '<p>' . esc_html__( 'You manage this site in WordPress, but you are not an administrator of the intranet. As intranet administrator you manage locations, departments, positions and assignments, and you grant roles to others.', 'intrapress' ) . '</p>';
		echo '<p>' . esc_html__( 'If you take the role, it begins today and has no last day. The audit log says that you took it.', 'intrapress' ) . '</p>';
		echo '<form action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" method="post"><input type="hidden" name="action" value="' . esc_attr( self::TAKE ) . '" />';
		wp_nonce_field( self::TAKE );
		submit_button( __( 'Become Intranet Administrator', 'intrapress' ), 'secondary', self::TAKE . '_submit' );
		echo '</form>';
	}
}
