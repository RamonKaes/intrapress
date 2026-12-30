<?php
/**
 * Fields of the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Assignments\Days;
use IntraPress\Locations\Time_Zones;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope_Type;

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
	 * Pattern of the key of a rule or a sender: fixed words and numbers. A later version can have words of its own.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const KEY = '[a-z_]{1,20}(-[a-z0-9]{1,20}){0,11}';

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
	 * Whether a location is the headquarters.
	 *
	 * @since 0.1.0
	 */
	case Headquarters = 'headquarters';

	/**
	 * Time zone of a location or of the site, as WordPress stores it: a name or an offset. Empty for a location that has that of the site.
	 *
	 * @since 0.1.0
	 */
	case Time_Zone = 'time_zone';

	/**
	 * ID of the department another one belongs to, 0 for none.
	 *
	 * @since 0.1.0
	 */
	case Parent_Department = 'parent_department';

	/**
	 * Whether the rights for a department also hold for its sub-departments.
	 *
	 * @since 0.1.0
	 */
	case Inheritance = 'inheritance';

	/**
	 * ID of the department of an assignment or a granted role, 0 for a main location.
	 *
	 * @since 0.1.0
	 */
	case Department = 'department';

	/**
	 * ID of the location of an assignment or a granted role, 0 for all.
	 *
	 * @since 0.1.0
	 */
	case Location = 'location';

	/**
	 * ID of the position of an assignment, 0 for none.
	 *
	 * @since 0.1.0
	 */
	case Position = 'position';

	/**
	 * Whether an assignment is marked as main task.
	 *
	 * @since 0.1.0
	 */
	case Main_Task = 'main_task';

	/**
	 * First day of an assignment or a granted role.
	 *
	 * @since 0.1.0
	 */
	case First_Day = 'first_day';

	/**
	 * Last day of an assignment or a granted role, empty for open.
	 *
	 * @since 0.1.0
	 */
	case Last_Day = 'last_day';

	/**
	 * Names of capabilities of WordPress, joined by a comma.
	 *
	 * @since 0.1.0
	 */
	case Capabilities = 'capabilities';

	/**
	 * Names of capabilities that are denied, whatever a role gives. WordPress stores them with the value `false`.
	 *
	 * @since 0.1.0
	 */
	case Denied_Capabilities = 'denied_capabilities';

	/**
	 * Role in the intranet, empty for a position that comes with none.
	 *
	 * @since 0.1.0
	 */
	case Granted_Role = 'granted_role';

	/**
	 * Kind of the area in which a granted role holds. Department and location say which one.
	 *
	 * @since 0.1.0
	 */
	case Scope = 'scope';

	/**
	 * ID of a region of a location.
	 *
	 * @since 0.1.0
	 */
	case Region = 'region';

	/**
	 * ID of the region another one belongs to, 0 for none.
	 *
	 * @since 0.1.0
	 */
	case Parent_Region = 'parent_region';

	/**
	 * Whether a content can be meant for a region.
	 *
	 * @since 0.1.0
	 */
	case Audience_Regions = 'audience_regions';

	/**
	 * Whether the module for news is on.
	 *
	 * @since 0.1.0
	 */
	case Module_News = 'module_news';

	/**
	 * Whether the module for info pages is on.
	 *
	 * @since 0.1.0
	 */
	case Module_Info_Pages = 'module_info_pages';

	/**
	 * Keys of the rules that say for whom a content is meant, joined by a comma. Empty for nobody. They have numbers and fixed words only.
	 *
	 * @since 0.1.0
	 */
	case Audience = 'audience';

	/**
	 * Key of the area in whose name a content is written. Empty for none.
	 *
	 * @since 0.1.0
	 */
	case Sender = 'sender';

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
			self::Role, self::Status, self::Scope => is_string( $value ) && '' !== $value ? mb_substr( $value, 0, 191 ) : null,
			self::Granted_Role => is_string( $value ) ? mb_substr( $value, 0, 191 ) : null,
			// `WordPress_Changes` limits how many there are in an entry.
			self::Capabilities, self::Denied_Capabilities => is_string( $value ) && '' !== $value ? $value : null,
			self::Super_Admin, self::Delete_Data, self::Headquarters, self::Inheritance, self::Main_Task, self::Audience_Regions, self::Module_News, self::Module_Info_Pages => is_bool( $value ) ? $value : null,
			self::Retention_Days, self::Parent_Department, self::Department, self::Location, self::Position, self::Region, self::Parent_Region => is_int( $value ) ? $value : null,
			self::First_Day, self::Last_Day => '' === $value || Days::is_valid( $value ) ? $value : null,
			self::Audience, self::Sender => self::keys( $value ),
			self::Time_Zone => is_string( $value ) && ( '' === $value || Time_Zones::is_valid( $value ) || 1 === preg_match( '/^[+-]\d\d:\d\d$/D', $value ) ) ? $value : null,
		};
	}

	/**
	 * Returns the keys of an audience or of a sender if they are nothing else.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return string|null
	 */
	private static function keys( mixed $value ): ?string {
		return is_string( $value ) && 1 === preg_match( '/^(' . self::KEY . '(, ' . self::KEY . ')*)?$/D', $value ) ? $value : null;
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
			self::Headquarters => __( 'Headquarters', 'intrapress' ),
			self::Time_Zone => __( 'Time zone', 'intrapress' ),
			self::Parent_Department => __( 'Parent Department', 'intrapress' ),
			self::Inheritance => __( 'Inheritance', 'intrapress' ),
			self::Department => __( 'Department', 'intrapress' ),
			self::Location => __( 'Location', 'intrapress' ),
			self::Position => __( 'Position', 'intrapress' ),
			self::Main_Task => __( 'Main task', 'intrapress' ),
			self::First_Day => __( 'First day', 'intrapress' ),
			self::Last_Day => __( 'Last day', 'intrapress' ),
			self::Capabilities => __( 'Capabilities', 'intrapress' ),
			self::Denied_Capabilities => __( 'Denied capabilities', 'intrapress' ),
			self::Granted_Role => __( 'Role', 'intrapress' ),
			self::Scope => __( 'Area', 'intrapress' ),
			self::Region => __( 'Region', 'intrapress' ),
			self::Parent_Region => __( 'Parent Region', 'intrapress' ),
			self::Audience_Regions => __( 'Regions as audience', 'intrapress' ),
			self::Module_News => __( 'Module for news', 'intrapress' ),
			self::Module_Info_Pages => __( 'Module for info pages', 'intrapress' ),
			self::Audience => __( 'Audience', 'intrapress' ),
			self::Sender => __( 'Sender', 'intrapress' ),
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
		if ( self::Granted_Role === $this ) {
			return '' === $value ? __( 'None', 'intrapress' ) : Roles::label( (string) $value );
		}
		if ( self::Scope === $this ) {
			return Scope_Type::tryFrom( (string) $value )?->label() ?? (string) $value;
		}
		if ( self::Status === $this ) {
			return match ( $value ) {
				'publish' => __( 'Active', 'intrapress' ),
				'draft'   => __( 'Draft', 'intrapress' ),
				'trash'   => __( 'Trash', 'intrapress' ),
				default   => (string) $value,
			};
		}
		if ( in_array( $this, array( self::Parent_Department, self::Department, self::Location, self::Position, self::Region, self::Parent_Region ), true ) ) {
			if ( 0 === $value ) {
				return self::Location === $this ? __( 'All locations', 'intrapress' ) : __( 'None', 'intrapress' );
			}

			/* translators: %d: ID of a department, location, region or position. */
			return sprintf( __( 'ID %d', 'intrapress' ), $value );
		}
		if ( in_array( $this, array( self::First_Day, self::Last_Day ), true ) ) {
			return '' === $value ? __( 'Open', 'intrapress' ) : Days::text( (string) $value );
		}
		if ( self::Audience === $this && '' === $value ) {
			return __( 'Nobody', 'intrapress' );
		}
		if ( self::Sender === $this && '' === $value ) {
			return __( 'None', 'intrapress' );
		}
		if ( self::Time_Zone === $this ) {
			return '' === $value ? __( 'Same as the site', 'intrapress' ) : Time_Zones::text( (string) $value );
		}
		if ( is_bool( $value ) ) {
			return $value ? __( 'Yes', 'intrapress' ) : __( 'No', 'intrapress' );
		}

		return is_int( $value ) ? number_format_i18n( $value ) : (string) $value;
	}
}
