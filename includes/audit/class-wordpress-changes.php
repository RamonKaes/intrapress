<?php
/**
 * Changes WordPress makes.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Database\DB;
use IntraPress\Options;
use IntraPress\Uninstaller;

defined( 'ABSPATH' ) || exit;

/**
 * Records changes of rights that WordPress makes itself, and those of the settings of the plugin.
 *
 * The roles of WordPress decide who may do what on the site, and who reads the audit log.
 *
 * WordPress stores the roles of a user as a user meta for each site. The hooks of the meta see every
 * change, and for which site. Those for roles, `add_user_role` and `remove_user_role`, do not say the
 * site, and do not fire if all roles go at once: `WP_User::remove_all_caps()`, a deleted user, or one
 * who is removed from a site.
 *
 * Not recorded: a single capability somebody gives a user in code, and a change of what a role may do.
 *
 * @since 0.1.0
 */
final class WordPress_Changes {

	/**
	 * Values of the user metas with roles that are being changed, by user and key.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, mixed>
	 */
	private static array $before = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'added_user_meta', array( self::class, 'capabilities_added' ), 10, 4 );
		add_action( 'update_user_meta', array( self::class, 'capabilities_will_change' ), 10, 3 );
		add_action( 'updated_user_meta', array( self::class, 'capabilities_updated' ), 10, 4 );
		add_action( 'delete_user_meta', array( self::class, 'capabilities_will_change' ), 10, 3 );
		add_action( 'deleted_user_meta', array( self::class, 'capabilities_deleted' ), 10, 3 );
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
	 * Remembers the roles before their user meta is changed or deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_id  ID of the meta, or a list of them.
	 * @param int    $user_id  User ID.
	 * @param string $meta_key Key of the meta.
	 */
	public static function capabilities_will_change( mixed $meta_id, int $user_id, string $meta_key ): void {
		if ( null !== self::site_of( $meta_key ) ) {
			self::$before[ "$user_id $meta_key" ] = get_user_meta( $user_id, $meta_key, true );
		}
	}

	/**
	 * Records the first roles of a user on a site.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $meta_id  ID of the meta.
	 * @param int    $user_id  User ID.
	 * @param string $meta_key Key of the meta.
	 * @param mixed  $value    New value.
	 */
	public static function capabilities_added( int $meta_id, int $user_id, string $meta_key, mixed $value ): void {
		self::roles_changed( $user_id, $meta_key, array(), $value );
	}

	/**
	 * Records the difference to the roles from before.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $meta_id  ID of the meta.
	 * @param int    $user_id  User ID.
	 * @param string $meta_key Key of the meta.
	 * @param mixed  $value    New value.
	 */
	public static function capabilities_updated( int $meta_id, int $user_id, string $meta_key, mixed $value ): void {
		$before = self::$before[ "$user_id $meta_key" ] ?? null;
		unset( self::$before[ "$user_id $meta_key" ] );
		if ( null !== $before ) {
			self::roles_changed( $user_id, $meta_key, $before, $value );
		}
	}

	/**
	 * Records the loss of every role on a site.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_ids IDs of the metas.
	 * @param int    $user_id  User ID.
	 * @param string $meta_key Key of the meta.
	 */
	public static function capabilities_deleted( mixed $meta_ids, int $user_id, string $meta_key ): void {
		self::capabilities_updated( 0, $user_id, $meta_key, array() );
	}

	/**
	 * Records each role that went or came, in the log of the site it is for.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id  User ID.
	 * @param string $meta_key Key of the meta.
	 * @param mixed  $before   Value before.
	 * @param mixed  $after    Value after.
	 */
	private static function roles_changed( int $user_id, string $meta_key, mixed $before, mixed $after ): void {
		$site_id = self::site_of( $meta_key );
		if ( null === $site_id ) {
			return;
		}

		$is_other_site = get_current_blog_id() !== $site_id;
		if ( $is_other_site ) {
			switch_to_blog( $site_id );
		}
		$old = self::roles( $before );
		$new = self::roles( $after );
		foreach ( array_diff( $old, $new ) as $role ) {
			Log::record( Action::User_Role_Removed, $user_id, array( Field::Role->value => $role ), array() );
		}
		foreach ( array_diff( $new, $old ) as $role ) {
			Log::record( Action::User_Role_Added, $user_id, array(), array( Field::Role->value => $role ) );
		}
		if ( $is_other_site ) {
			restore_current_blog();
		}
	}

	/**
	 * Returns the site whose roles a user meta holds.
	 *
	 * @since 0.1.0
	 *
	 * @param string $meta_key Key of the meta.
	 * @return ?int Site ID, or null if the meta is another one, or the site is gone.
	 */
	private static function site_of( string $meta_key ): ?int {
		$wpdb = DB::wpdb();
		if ( $wpdb->get_blog_prefix() . 'capabilities' === $meta_key ) {
			return get_current_blog_id();
		}
		if ( ! is_multisite() || 1 !== preg_match( '/^' . preg_quote( $wpdb->base_prefix, '/' ) . '(?:(\d+)_)?capabilities$/', $meta_key, $part ) ) {
			return null;
		}
		$site_id = (int) ( $part[1] ?? 1 );

		return null === get_site( $site_id ) ? null : $site_id;
	}

	/**
	 * Returns the roles in the user meta, as `WP_User::get_role_caps()` does.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $capabilities Value of the meta.
	 * @return string[]
	 */
	private static function roles( mixed $capabilities ): array {
		return is_array( $capabilities ) ? array_filter( array_map( 'strval', array_keys( $capabilities ) ), array( wp_roles(), 'is_role' ) ) : array();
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
