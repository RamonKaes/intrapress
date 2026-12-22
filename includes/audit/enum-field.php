<?php
/**
 * Fields of the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the fields whose value before and after a change the audit log keeps.
 *
 * Each field accepts one kind of value and nothing else. There is none for free text, and there
 * must not be one: a text can hold content. A person is no value either, but has a column of the
 * entry; only so the privacy tools find every entry about somebody.
 *
 * @since 0.1.0
 */
enum Field: string {

	/**
	 * Role of a user in WordPress.
	 *
	 * @since 0.1.0
	 */
	case Role = 'role';

	/**
	 * Super admin of the network, or not.
	 *
	 * @since 0.1.0
	 */
	case Super_Admin = 'super_admin';

	/**
	 * Days after which entries of the audit log are deleted.
	 *
	 * @since 0.1.0
	 */
	case Retention_Days = 'audit_log_retention_days';

	/**
	 * Whether deleting the plugin deletes the data.
	 *
	 * @since 0.1.0
	 */
	case Delete_Data = 'delete_data_on_uninstall';

	/**
	 * Status of a post, such as a location.
	 *
	 * @since 0.1.0
	 */
	case Status = 'status';

	/**
	 * ID of the department another one belongs to, 0 for none.
	 *
	 * @since 0.1.0
	 */
	case Parent_Department = 'parent_department';

	/**
	 * Whether rights and content of a department also hold for its sub-departments.
	 *
	 * @since 0.1.0
	 */
	case Inheritance = 'inheritance';

	/**
	 * Brings a value into the form the log keeps.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return string|int|bool|null Null if the field does not accept it.
	 */
	public function normalize( mixed $value ): string|int|bool|null {
		return match ( $this ) {
			// WordPress does not limit the names of roles, but nothing longer than the key of a meta is one. A status of a post has at most 20 characters.
			self::Role, self::Status             => is_string( $value ) && '' !== $value ? mb_substr( $value, 0, 191 ) : null,
			self::Super_Admin, self::Delete_Data, self::Inheritance => is_bool( $value ) ? $value : null,
			self::Retention_Days, self::Parent_Department => is_int( $value ) ? $value : null,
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
			self::Role           => __( 'Role', 'intrapress' ),
			self::Super_Admin    => __( 'Super Admin', 'intrapress' ),
			self::Retention_Days => __( 'Days to keep entries of the audit log', 'intrapress' ),
			self::Status         => __( 'Status', 'intrapress' ),
			self::Parent_Department => __( 'Parent Department', 'intrapress' ),
			self::Inheritance => __( 'Inheritance', 'intrapress' ),
			self::Delete_Data    => __( 'Delete all data with the plugin', 'intrapress' ),
		};
	}

	/**
	 * Returns a value as text for people.
	 *
	 * @since 0.1.0
	 *
	 * @param string|int|bool|null $value Value.
	 * @return string
	 */
	public function format( string|int|bool|null $value ): string {
		if ( self::Role === $this ) {
			// A role that no longer exists keeps its key.
			$name = wp_roles()->role_names[ $value ] ?? $value;

			return translate_user_role( is_string( $name ) ? $name : (string) $value );
		}
		if ( self::Status === $this ) {
			return match ( $value ) {
				'publish' => __( 'Active', 'intrapress' ),
				'draft'   => __( 'Draft', 'intrapress' ),
				'trash'   => __( 'Trash', 'intrapress' ),
				default   => (string) $value,
			};
		}
		if ( self::Parent_Department === $this ) {
			/* translators: %d: ID of a department. */
			return 0 === $value ? __( 'None', 'intrapress' ) : sprintf( __( 'ID %d', 'intrapress' ), $value );
		}
		if ( is_bool( $value ) ) {
			return $value ? __( 'Yes', 'intrapress' ) : __( 'No', 'intrapress' );
		}

		return is_int( $value ) ? number_format_i18n( $value ) : (string) $value;
	}
}
