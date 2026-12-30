<?php
/**
 * Changes WordPress makes.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Database\DB;
use IntraPress\Database\Network;
use IntraPress\Options;
use IntraPress\Permissions\Module;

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
 * Single capabilities stand in the same user meta. What a role may do is an option of each site.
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
	 * Number of capabilities in one entry. The column has room for as many with names of 191 characters in any script, of which JSON makes up to 12
	 * bytes each.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const PER_ENTRY = 25;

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

		// The option with the roles has another name on each site.
		add_action( 'added_option', array( self::class, 'role_option_added' ), 10, 2 );
		add_action( 'updated_option', array( self::class, 'role_option_updated' ), 10, 3 );
		add_action( 'delete_option', array( self::class, 'role_option_deleted' ) );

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
			Options::AUDIENCE_REGIONS         => Field::Audience_Regions,
			Options::MODULE_NEWS              => Field::Module_News,
			Options::MODULE_INFO_PAGES        => Field::Module_Info_Pages,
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
		if ( null !== Network::site_of_roles( $meta_key ) ) {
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
	 * Records each role and all single capabilities that went or came, in the log of the site they are for.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id  User ID.
	 * @param string $meta_key Key of the meta.
	 * @param mixed  $before   Value before.
	 * @param mixed  $after    Value after.
	 */
	private static function roles_changed( int $user_id, string $meta_key, mixed $before, mixed $after ): void {
		$site_id = Network::site_of_roles( $meta_key );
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
		$single = static fn ( mixed $value ): array => array_diff_key( self::capabilities( $value ), array_flip( array( ...$old, ...$new ) ) );
		self::record_capabilities( Action::User_Capabilities_Removed, Action::User_Capabilities_Added, $user_id, $single( $before ), $single( $after ) );
		if ( $is_other_site ) {
			restore_current_blog();
		}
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
	 * Returns the capabilities in a user meta or a role, roles included, with whether they are given or denied.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Stored value.
	 * @return array<string, bool>
	 */
	private static function capabilities( mixed $value ): array {
		$found = array();
		foreach ( is_array( $value ) ? $value : array() as $name => $is_given ) {
			if ( '' !== (string) $name ) {
				$found[ (string) $name ] = (bool) $is_given;
			}
		}

		return $found;
	}

	/**
	 * Records the difference between two sets of capabilities.
	 *
	 * @since 0.1.0
	 *
	 * @param Action                $removed Action for what went.
	 * @param Action                $added   Action for what came.
	 * @param int                   $user_id ID of the user, 0 for a role.
	 * @param array<string, bool>   $before  Capabilities before.
	 * @param array<string, bool>   $after   Capabilities after.
	 * @param array<string, string> $about Values that say what it is about.
	 */
	private static function record_capabilities( Action $removed, Action $added, int $user_id, array $before, array $after, array $about = array() ): void {
		foreach ( array_chunk( array_diff_assoc( $before, $after ), self::PER_ENTRY, true ) as $part ) {
			Log::record( $removed, $user_id, $about + self::names( $part ), array() );
		}
		foreach ( array_chunk( array_diff_assoc( $after, $before ), self::PER_ENTRY, true ) as $part ) {
			Log::record( $added, $user_id, array(), $about + self::names( $part ) );
		}
	}

	/**
	 * Returns the values for the log.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, bool> $capabilities Capabilities.
	 * @return array<string, string>
	 */
	private static function names( array $capabilities ): array {
		$values = array();
		foreach ( array(
			Field::Capabilities->value        => true,
			Field::Denied_Capabilities->value => false,
		) as $field => $is_given ) {
			$names = array_map( static fn ( int|string $name ): string => mb_substr( (string) $name, 0, 191 ), array_keys( $capabilities, $is_given, true ) );
			sort( $names );
			if ( array() !== $names ) {
				$values[ $field ] = implode( ', ', $names );
			}
		}

		return $values;
	}

	/**
	 * Tells whether an option holds the roles of the current site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $option Option.
	 * @return bool
	 */
	private static function is_role_option( string $option ): bool {
		return DB::wpdb()->get_blog_prefix() . 'user_roles' === $option;
	}

	/**
	 * Records the first roles of a site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $option Option.
	 * @param mixed  $value  Value.
	 */
	public static function role_option_added( string $option, mixed $value ): void {
		self::role_option_updated( $option, array(), $value );
	}

	/**
	 * Records what the roles of WordPress may do now and could not before, and the other way around.
	 *
	 * @since 0.1.0
	 *
	 * @param string $option Option.
	 * @param mixed  $before Value before.
	 * @param mixed  $after  Value after.
	 */
	public static function role_option_updated( string $option, mixed $before, mixed $after ): void {
		if ( ! self::is_role_option( $option ) ) {
			return;
		}
		$before = is_array( $before ) ? $before : array();
		$after  = is_array( $after ) ? $after : array();
		foreach ( array_keys( $before + $after ) as $role ) {
			$old = is_array( $before[ $role ] ?? null ) ? $before[ $role ]['capabilities'] ?? array() : array();
			$new = is_array( $after[ $role ] ?? null ) ? $after[ $role ]['capabilities'] ?? array() : array();
			self::record_capabilities( Action::Role_Capabilities_Removed, Action::Role_Capabilities_Added, 0, self::capabilities( $old ), self::capabilities( $new ), array( Field::Role->value => (string) $role ) );
		}
	}

	/**
	 * Records that a site loses all roles. Fires for every option, before it is deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param string $option Option.
	 */
	public static function role_option_deleted( string $option ): void {
		if ( self::is_role_option( $option ) ) {
			self::role_option_updated( $option, wp_roles()->roles, array() );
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
		return match ( $option ) {
			Options::DELETE_DATA       => get_option( Options::DELETE_DATA ),
			Options::AUDIENCE_REGIONS  => get_option( Options::AUDIENCE_REGIONS ),
			Options::MODULE_NEWS       => get_option( Options::MODULE_NEWS ),
			Options::MODULE_INFO_PAGES => get_option( Options::MODULE_INFO_PAGES ),
			default                    => get_option( Options::AUDIT_LOG_RETENTION_DAYS ),
		};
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
		return match ( $field ) {
			Field::Retention_Days    => Retention::to_days( $value ),
			Field::Module_News       => Module::News->is_on_with( $value ),
			Field::Module_Info_Pages => Module::Info_Pages->is_on_with( $value ),
			default                  => Options::is_chosen( $value ),
		};
	}
}
