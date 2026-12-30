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
	 * A setting of the plugin was changed, or the time zone of the site.
	 *
	 * @since 0.1.0
	 */
	case Setting_Changed = 'setting_changed';

	/**
	 * A location was added.
	 *
	 * @since 0.1.0
	 */
	case Location_Added = 'location_added';

	/**
	 * A location became active or a draft, or was moved to the Trash or restored.
	 *
	 * @since 0.1.0
	 */
	case Location_Status_Changed = 'location_status_changed';

	/**
	 * A location became the headquarters, or no longer is.
	 *
	 * @since 0.1.0
	 */
	case Location_Headquarters_Changed = 'location_headquarters_changed';

	/**
	 * A location got another time zone, by which roles begin and end there.
	 *
	 * @since 0.1.0
	 */
	case Location_Time_Zone_Changed = 'location_time_zone_changed';

	/**
	 * A location was deleted for good.
	 *
	 * @since 0.1.0
	 */
	case Location_Deleted = 'location_deleted';

	/**
	 * A department was added.
	 *
	 * @since 0.1.0
	 */
	case Department_Added = 'department_added';

	/**
	 * A department was moved within the tree, or its inheritance was switched.
	 *
	 * @since 0.1.0
	 */
	case Department_Changed = 'department_changed';

	/**
	 * A department was deleted.
	 *
	 * @since 0.1.0
	 */
	case Department_Deleted = 'department_deleted';

	/**
	 * A position was added.
	 *
	 * @since 0.1.0
	 */
	case Position_Added = 'position_added';

	/**
	 * Another role comes with a position, or none any more.
	 *
	 * @since 0.1.0
	 */
	case Position_Changed = 'position_changed';

	/**
	 * A position was deleted.
	 *
	 * @since 0.1.0
	 */
	case Position_Deleted = 'position_deleted';

	/**
	 * Somebody was assigned to a department or a main location.
	 *
	 * @since 0.1.0
	 */
	case Assignment_Added = 'assignment_added';

	/**
	 * An assignment was corrected or ended, or lost the mark of the main task to another.
	 *
	 * @since 0.1.0
	 */
	case Assignment_Changed = 'assignment_changed';

	/**
	 * An assignment was deleted, by hand or with the account.
	 *
	 * @since 0.1.0
	 */
	case Assignment_Deleted = 'assignment_deleted';

	/**
	 * A user got single capabilities of WordPress, or was denied some.
	 *
	 * @since 0.1.0
	 */
	case User_Capabilities_Added = 'user_capabilities_added';

	/**
	 * A user lost single capabilities of WordPress, or is no longer denied some.
	 *
	 * @since 0.1.0
	 */
	case User_Capabilities_Removed = 'user_capabilities_removed';

	/**
	 * A role of WordPress may do more, or was denied something. A new role is one that may do more.
	 *
	 * @since 0.1.0
	 */
	case Role_Capabilities_Added = 'role_capabilities_added';

	/**
	 * A role of WordPress may do less, or is no longer denied something, or was deleted.
	 *
	 * @since 0.1.0
	 */
	case Role_Capabilities_Removed = 'role_capabilities_removed';

	/**
	 * A person got a role in the intranet.
	 *
	 * @since 0.1.0
	 */
	case Grant_Added = 'grant_added';

	/**
	 * The days of a granted role were changed.
	 *
	 * @since 0.1.0
	 */
	case Grant_Changed = 'grant_changed';

	/**
	 * A granted role was withdrawn, by hand or with the account.
	 *
	 * @since 0.1.0
	 */
	case Grant_Deleted = 'grant_deleted';

	/**
	 * An administrator of WordPress took the role of the intranet administrator.
	 *
	 * @since 0.1.0
	 */
	case Administrator_Taken = 'administrator_taken';

	/**
	 * Somebody confirmed the role that comes with the position of a person, or confirmed it for more days or another place.
	 *
	 * @since 0.1.0
	 */
	case Position_Role_Confirmed = 'position_role_confirmed';

	/**
	 * Somebody declined such a role before it held, or declined more days of it.
	 *
	 * @since 0.1.0
	 */
	case Position_Role_Declined = 'position_role_declined';

	/**
	 * Such a role holds no longer: somebody withdrew it, or the place or the position of the person was changed.
	 *
	 * @since 0.1.0
	 */
	case Position_Role_Withdrawn = 'position_role_withdrawn';

	/**
	 * A location came into a region. Its region decides who sees a content that is meant for it.
	 *
	 * @since 0.1.0
	 */
	case Location_Region_Added = 'location_region_added';

	/**
	 * A location left a region.
	 *
	 * @since 0.1.0
	 */
	case Location_Region_Removed = 'location_region_removed';

	/**
	 * A region was added.
	 *
	 * @since 0.1.0
	 */
	case Region_Added = 'region_added';

	/**
	 * A region got another parent.
	 *
	 * @since 0.1.0
	 */
	case Region_Moved = 'region_moved';

	/**
	 * A region was deleted. Those below it moved up to its parent.
	 *
	 * @since 0.1.0
	 */
	case Region_Deleted = 'region_deleted';

	/**
	 * A content is meant for other people.
	 *
	 * @since 0.1.0
	 */
	case Audience_Changed = 'audience_changed';

	/**
	 * A content is written in the name of another area.
	 *
	 * @since 0.1.0
	 */
	case Sender_Changed = 'sender_changed';

	/**
	 * Returns what the change is about.
	 *
	 * @since 0.1.0
	 *
	 * @return Object_Type
	 */
	public function object_type(): Object_Type {
		return match ( $this ) {
			self::User_Role_Added, self::User_Role_Removed, self::User_Capabilities_Added, self::User_Capabilities_Removed, self::Super_Admin_Granted, self::Super_Admin_Revoked => Object_Type::User,
			self::Role_Capabilities_Added, self::Role_Capabilities_Removed => Object_Type::Role,
			self::Setting_Changed => Object_Type::Setting,
			self::Location_Added, self::Location_Status_Changed, self::Location_Headquarters_Changed, self::Location_Time_Zone_Changed, self::Location_Deleted, self::Location_Region_Added, self::Location_Region_Removed => Object_Type::Location,
			self::Region_Added, self::Region_Moved, self::Region_Deleted => Object_Type::Region,
			self::Audience_Changed, self::Sender_Changed => Object_Type::Content,
			self::Department_Added, self::Department_Changed, self::Department_Deleted => Object_Type::Department,
			self::Position_Added, self::Position_Changed, self::Position_Deleted => Object_Type::Position,
			self::Assignment_Added, self::Assignment_Changed, self::Assignment_Deleted, self::Position_Role_Confirmed, self::Position_Role_Declined, self::Position_Role_Withdrawn => Object_Type::Assignment,
			self::Grant_Added, self::Grant_Changed, self::Grant_Deleted, self::Administrator_Taken => Object_Type::Grant,
		};
	}

	/**
	 * Returns the fields the change can have. Without any, what was done says everything.
	 *
	 * @since 0.1.0
	 *
	 * @return Field[]
	 */
	public function fields(): array {
		return match ( $this ) {
			self::User_Role_Added, self::User_Role_Removed         => array( Field::Role ),
			self::User_Capabilities_Added, self::User_Capabilities_Removed => array( Field::Capabilities, Field::Denied_Capabilities ),
			self::Role_Capabilities_Added, self::Role_Capabilities_Removed => array( Field::Role, Field::Capabilities, Field::Denied_Capabilities ),
			self::Super_Admin_Granted, self::Super_Admin_Revoked => array( Field::Super_Admin ),
			self::Setting_Changed                                => array( Field::Retention_Days, Field::Delete_Data, Field::Time_Zone, Field::Audience_Regions, Field::Module_News, Field::Module_Info_Pages ),
			self::Location_Added, self::Location_Status_Changed, self::Location_Deleted => array( Field::Status ),
			self::Location_Headquarters_Changed                  => array( Field::Headquarters ),
			self::Location_Time_Zone_Changed                     => array( Field::Time_Zone ),
			self::Location_Region_Added, self::Location_Region_Removed => array( Field::Region ),
			self::Region_Added, self::Region_Moved, self::Region_Deleted => array( Field::Parent_Region ),
			self::Audience_Changed                               => array( Field::Audience ),
			self::Sender_Changed                                 => array( Field::Sender ),
			self::Department_Added, self::Department_Changed, self::Department_Deleted => array( Field::Parent_Department, Field::Inheritance ),
			// Its name is free text. It gets its role after it was added, which is a change.
			self::Position_Added => array(),
			self::Position_Changed, self::Position_Deleted => array( Field::Granted_Role ),
			self::Assignment_Added, self::Assignment_Changed, self::Assignment_Deleted => array( Field::Department, Field::Location, Field::Position, Field::Main_Task, Field::First_Day, Field::Last_Day ),
			self::Grant_Added, self::Grant_Changed, self::Grant_Deleted, self::Administrator_Taken, self::Position_Role_Confirmed, self::Position_Role_Declined, self::Position_Role_Withdrawn => array( Field::Granted_Role, Field::Scope, Field::Department, Field::Location, Field::First_Day, Field::Last_Day ),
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
			self::Location_Added      => __( 'Location added', 'intrapress' ),
			self::Location_Status_Changed => __( 'Status of a location changed', 'intrapress' ),
			self::Location_Headquarters_Changed => __( 'Headquarters changed', 'intrapress' ),
			self::Location_Time_Zone_Changed => __( 'Time zone of a location changed', 'intrapress' ),
			self::Location_Deleted    => __( 'Location deleted', 'intrapress' ),
			self::Department_Added => __( 'Department added', 'intrapress' ),
			self::Department_Changed => __( 'Department changed', 'intrapress' ),
			self::Department_Deleted => __( 'Department deleted', 'intrapress' ),
			self::Position_Added => __( 'Position added', 'intrapress' ),
			self::Position_Changed => __( 'Role of a position changed', 'intrapress' ),
			self::Position_Deleted => __( 'Position deleted', 'intrapress' ),
			self::Assignment_Added => __( 'Assignment added', 'intrapress' ),
			self::Assignment_Changed => __( 'Assignment changed', 'intrapress' ),
			self::Assignment_Deleted => __( 'Assignment deleted', 'intrapress' ),
			self::User_Capabilities_Added => __( 'Single capabilities added', 'intrapress' ),
			self::User_Capabilities_Removed => __( 'Single capabilities removed', 'intrapress' ),
			self::Role_Capabilities_Added => __( 'Capabilities added to a role of WordPress', 'intrapress' ),
			self::Role_Capabilities_Removed => __( 'Capabilities removed from a role of WordPress', 'intrapress' ),
			self::Grant_Added => __( 'Intranet role granted', 'intrapress' ),
			self::Grant_Changed => __( 'Days of an intranet role changed', 'intrapress' ),
			self::Grant_Deleted => __( 'Intranet role withdrawn', 'intrapress' ),
			self::Administrator_Taken => __( 'Role of the intranet administrator taken', 'intrapress' ),
			self::Position_Role_Confirmed => __( 'Role by position confirmed', 'intrapress' ),
			self::Position_Role_Declined => __( 'Role by position declined', 'intrapress' ),
			self::Position_Role_Withdrawn => __( 'Role by position withdrawn', 'intrapress' ),
			self::Location_Region_Added => __( 'Location added to a region', 'intrapress' ),
			self::Location_Region_Removed => __( 'Location removed from a region', 'intrapress' ),
			self::Region_Added => __( 'Region added', 'intrapress' ),
			self::Region_Moved => __( 'Region moved', 'intrapress' ),
			self::Region_Deleted => __( 'Region deleted', 'intrapress' ),
			self::Audience_Changed => __( 'Audience changed', 'intrapress' ),
			self::Sender_Changed => __( 'Sender changed', 'intrapress' ),
		};
	}
}
