<?php
/**
 * Changes WordPress makes.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Options;
use IntraPress\Uninstaller;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Records changes of rights that WordPress makes itself, and those of the settings of the plugin.
 *
 * The roles of WordPress decide who may do what on the site, and who reads the audit log.
 *
 * Not recorded, because WordPress has no hook for it: a single capability somebody gives a user in
 * code, and a change of what a role may do.
 *
 * @since 0.1.0
 */
final class WordPress_Changes {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// WP_User::set_role() fires these two as well, for each role that goes or comes.
		add_action( 'add_user_role', array( self::class, 'role_added' ), 10, 2 );
		add_action( 'remove_user_role', array( self::class, 'role_removed' ), 10, 2 );
		// Here the roles go without them.
		add_action( 'deleted_user', array( self::class, 'user_deleted' ), 10, 3 );
		add_action( 'remove_user_from_blog', array( self::class, 'user_removed_from_site' ) );
		add_action( 'granted_super_admin', array( self::class, 'super_admin_granted' ) );
		add_action( 'revoked_super_admin', array( self::class, 'super_admin_revoked' ) );

		foreach ( self::settings() as $option => $field ) {
			add_action( "add_option_$option", array( self::class, 'setting_added' ), 10, 2 );
			add_action( "update_option_$option", array( self::class, 'setting_updated' ), 10, 3 );
		}
		add_action( 'delete_option', array( self::class, 'setting_deleted' ) );
	}

	/**
	 * Returns the options that are choices of the site, with their fields.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, Field>
	 */
	private static function settings(): array {
		return array(
			Options::AUDIT_LOG_RETENTION_DAYS => Field::Retention_Days,
			Options::DELETE_DATA              => Field::Delete_Data,
		);
	}

	/**
	 * Records a new role.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    Role.
	 */
	public static function role_added( int $user_id, string $role ): void {
		Log::record( Action::User_Role_Added, $user_id, array(), array( Field::Role->value => $role ) );
	}

	/**
	 * Records the loss of a role.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id User ID.
	 * @param string $role    Role.
	 */
	public static function role_removed( int $user_id, string $role ): void {
		Log::record( Action::User_Role_Removed, $user_id, array( Field::Role->value => $role ), array() );
	}

	/**
	 * Records that a deleted user lost all roles.
	 *
	 * On a network WordPress takes the user from each site first, so nothing is left to record here.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $user_id  User ID.
	 * @param ?int    $reassign User who gets the contents.
	 * @param WP_User $user     User as it was.
	 */
	public static function user_deleted( int $user_id, ?int $reassign, WP_User $user ): void {
		if ( ! is_multisite() ) {
			self::all_roles_removed( $user );
		}
	}

	/**
	 * Records that a user who leaves a site of the network loses all roles there. WordPress has
	 * switched to that site.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id User ID.
	 */
	public static function user_removed_from_site( int $user_id ): void {
		$user = get_userdata( $user_id );
		if ( $user instanceof WP_User ) {
			self::all_roles_removed( $user );
		}
	}

	/**
	 * Records the loss of every role.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_User $user User.
	 */
	private static function all_roles_removed( WP_User $user ): void {
		foreach ( $user->roles as $role ) {
			self::role_removed( $user->ID, $role );
		}
	}

	/**
	 * Records a new super admin.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id User ID.
	 */
	public static function super_admin_granted( int $user_id ): void {
		self::super_admin( Action::Super_Admin_Granted, $user_id, true );
	}

	/**
	 * Records that somebody is no longer super admin.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id User ID.
	 */
	public static function super_admin_revoked( int $user_id ): void {
		self::super_admin( Action::Super_Admin_Revoked, $user_id, false );
	}

	/**
	 * Records a change of a super admin. It holds on the whole network, so it goes to the main site.
	 *
	 * @since 0.1.0
	 *
	 * @param Action $action  Action.
	 * @param int    $user_id User ID.
	 * @param bool   $after   Whether the user is super admin now.
	 */
	private static function super_admin( Action $action, int $user_id, bool $after ): void {
		switch_to_blog( get_main_site_id() );
		Log::record( $action, $user_id, array( Field::Super_Admin->value => ! $after ), array( Field::Super_Admin->value => $after ) );
		restore_current_blog();
	}

	/**
	 * Records the first choice of a setting.
	 *
	 * @since 0.1.0
	 *
	 * @param string $option Option.
	 * @param mixed  $value  New value.
	 */
	public static function setting_added( string $option, mixed $value ): void {
		self::setting_updated( null, $value, $option );
	}

	/**
	 * Records the change of a setting.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $old_value Old value.
	 * @param mixed  $value     New value.
	 * @param string $option    Option.
	 */
	public static function setting_updated( mixed $old_value, mixed $value, string $option ): void {
		$field = self::settings()[ $option ];
		Log::record( Action::Setting_Changed, 0, array( $field->value => self::effect( $field, $old_value ) ), array( $field->value => self::effect( $field, $value ) ) );
	}

	/**
	 * Records that a setting goes back to its default. Fires for every option, before it is deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param string $option Option.
	 */
	public static function setting_deleted( string $option ): void {
		if ( isset( self::settings()[ $option ] ) ) {
			self::setting_updated( self::stored( $option ), null, $option );
		}
	}

	/**
	 * Returns what a setting is stored as.
	 *
	 * @since 0.1.0
	 *
	 * @param string $option Option.
	 * @return mixed
	 */
	private static function stored( string $option ): mixed {
		return Options::DELETE_DATA === $option ? get_option( Options::DELETE_DATA ) : get_option( Options::AUDIT_LOG_RETENTION_DAYS );
	}

	/**
	 * Returns what a stored value means. Values that mean the same are no change.
	 *
	 * @since 0.1.0
	 *
	 * @param Field $field Field.
	 * @param mixed $value Stored value.
	 * @return int|bool
	 */
	private static function effect( Field $field, mixed $value ): int|bool {
		return Field::Delete_Data === $field ? Uninstaller::is_chosen( $value ) : Retention::to_days( $value );
	}
}
