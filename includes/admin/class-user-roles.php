<?php
/**
 * Roles on the screens of users.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Capabilities;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Shows people their own roles in the intranet in their profile, and leads from the list of users to the roles of a person.
 *
 * @since 0.1.0
 */
final class User_Roles {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// After the assignments, from which some of the roles come.
		add_action( 'show_user_profile', array( self::class, 'show' ), 11 );
		add_action( 'edit_user_profile', array( self::class, 'show' ), 11 );
		add_filter( 'user_row_actions', array( self::class, 'add_link' ), 11, 2 );
	}

	/**
	 * Shows the roles of a person on their profile.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_User $user Person.
	 */
	public static function show( WP_User $user ): void {
		if ( ! current_user_can( Capabilities::READ_GRANTS, $user->ID ) || is_network_admin() || is_user_admin() ) {
			return;
		}
		// WordPress has a field "Role" above, which is something else.
		echo '<h2>' . esc_html__( 'Roles in the Intranet', 'intrapress' ) . '</h2><p>' . esc_html__( 'What somebody may do in the intranet, and where.', 'intrapress' );
		if ( current_user_can( Capabilities::READ_GRANTS ) ) {
			printf( ' <a href="%1$s">%2$s</a>', esc_url( Grants_Screen::url( array( 'user' => $user->ID ) ) ), esc_html__( 'Manage roles', 'intrapress' ) );
		}
		echo '</p>';
		$table = new User_Roles_List_Table( $user->ID );
		$table->prepare_items();
		$table->display();
	}

	/**
	 * Adds a link to the roles of a person.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $actions Links of the row; another plugin may have made something else of them.
	 * @param WP_User $user    Person.
	 * @return mixed
	 */
	public static function add_link( mixed $actions, WP_User $user ): mixed {
		if ( is_array( $actions ) && current_user_can( Capabilities::READ_GRANTS ) ) {
			$actions['intrapress_roles'] = sprintf(
				'<a href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url( Grants_Screen::url( array( 'user' => $user->ID ) ) ),
				/* translators: %s: name of a person. */
				esc_attr( sprintf( __( 'Roles of %s in the intranet', 'intrapress' ), $user->display_name ) ),
				esc_html__( 'Intranet Roles', 'intrapress' )
			);
		}

		return $actions;
	}
}
