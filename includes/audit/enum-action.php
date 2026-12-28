<?php
/**
 * Changes in the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the changes the audit log records. What is not in this list cannot be recorded.
 *
 * The database stores the key, which never changes; the label is translated when it is shown. A
 * case is added with the change it stands for, and stays as long as entries with it can exist.
 *
 * @since 0.1.0
 */
enum Action: string {

	/**
	 * A user got a role of WordPress.
	 *
	 * @since 0.1.0
	 */
	case User_Role_Added = 'user_role_added';

	/**
	 * A user lost a role of WordPress.
	 *
	 * @since 0.1.0
	 */
	case User_Role_Removed = 'user_role_removed';

	/**
	 * A user became super admin of the network.
	 *
	 * @since 0.1.0
	 */
	case Super_Admin_Granted = 'super_admin_granted';

	/**
	 * A user is no longer super admin of the network.
	 *
	 * @since 0.1.0
	 */
	case Super_Admin_Revoked = 'super_admin_revoked';

	/**
	 * A setting of the plugin was changed.
	 *
	 * @since 0.1.0
	 */
	case Setting_Changed = 'setting_changed';

	/**
	 * Returns what the change is about.
	 *
	 * @since 0.1.0
	 *
	 * @return Object_Type
	 */
	public function object_type(): Object_Type {
		return match ( $this ) {
			self::User_Role_Added, self::User_Role_Removed, self::Super_Admin_Granted, self::Super_Admin_Revoked => Object_Type::User,
			self::Setting_Changed => Object_Type::Setting,
		};
	}

	/**
	 * Returns the fields the change can have.
	 *
	 * @since 0.1.0
	 *
	 * @return Field[]
	 */
	public function fields(): array {
		return match ( $this ) {
			self::User_Role_Added, self::User_Role_Removed         => array( Field::Role ),
			self::Super_Admin_Granted, self::Super_Admin_Revoked => array( Field::Super_Admin ),
			self::Setting_Changed                                => array( Field::Retention_Days, Field::Delete_Data ),
		};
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
			self::User_Role_Added     => __( 'Role added', 'intrapress' ),
			self::User_Role_Removed   => __( 'Role removed', 'intrapress' ),
			self::Super_Admin_Granted => __( 'Super Admin privileges granted', 'intrapress' ),
			self::Super_Admin_Revoked => __( 'Super Admin privileges removed', 'intrapress' ),
			self::Setting_Changed     => __( 'Setting changed', 'intrapress' ),
		};
	}
}
