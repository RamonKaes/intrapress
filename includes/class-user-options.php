<?php
/**
 * Names of the settings of a user.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

use IntraPress\Info_Pages\Post_Type as Info_Pages;
use IntraPress\Locations\Post_Type;
use IntraPress\News\Channels;
use IntraPress\News\Post_Type as News;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;

defined( 'ABSPATH' ) || exit;

/**
 * Names everything the plugin, or WordPress for a screen of the plugin, stores about the way a user
 * wants to see the admin, so that the uninstall removes it.
 *
 * WordPress stores these as user meta without the prefix of a site: on a network they hold on all sites.
 *
 * @since 0.1.0
 */
final class User_Options {

	/**
	 * Number of entries per page of the audit log, set under Screen Options.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const AUDIT_LOG_PER_PAGE = 'intrapress_audit_log_per_page';

	/**
	 * Hidden columns of the audit log. WordPress makes the name from the ID of the screen.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const AUDIT_LOG_COLUMNS = 'managetools_page_intrapress-audit-logcolumnshidden';

	/**
	 * Assignments per page.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ASSIGNMENTS_PER_PAGE = 'intrapress_assignments_per_page';

	/**
	 * Hidden columns of the list of assignments.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ASSIGNMENTS_COLUMNS = 'manageintrapress_location_page_intrapress-assignmentscolumnshidden';

	/**
	 * Granted roles per page.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const GRANTS_PER_PAGE = 'intrapress_grants_per_page';

	/**
	 * Hidden columns of the list of granted roles.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const GRANTS_COLUMNS = 'manageintrapress_location_page_intrapress-grantscolumnshidden';

	/**
	 * Roles by position per page.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const POSITION_ROLES_PER_PAGE = 'intrapress_position_roles_per_page';

	/**
	 * Hidden columns of the list of roles by position.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const POSITION_ROLES_COLUMNS = 'manageintrapress_location_page_intrapress-position-rolescolumnshidden';

	/**
	 * Whether somebody does not want to be reminded that they are not administrator of the intranet, see `Administrator_Offer`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NO_ADMINISTRATOR_REMINDER = 'intrapress_no_administrator_reminder';

	/**
	 * Returns all names.
	 *
	 * @since 0.1.0
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array( self::AUDIT_LOG_PER_PAGE, self::AUDIT_LOG_COLUMNS, self::ASSIGNMENTS_PER_PAGE, self::ASSIGNMENTS_COLUMNS, self::GRANTS_PER_PAGE, self::GRANTS_COLUMNS, self::POSITION_ROLES_PER_PAGE, self::POSITION_ROLES_COLUMNS, self::NO_ADMINISTRATOR_REMINDER, ...self::of_post_type( Post_Type::NAME ), ...self::of_post_type( News::NAME ), ...self::of_post_type( Info_Pages::NAME ), ...self::of_list( Post_Type::REGION ), ...self::of_list( Departments::NAME ), ...self::of_list( Positions::NAME ), ...self::of_list( Channels::NAME ) );
	}

	/**
	 * Returns the names WordPress uses for the list and the form of a post type.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Name of the post type.
	 * @return string[]
	 */
	private static function of_post_type( string $type ): array {
		return array( ...self::of_list( $type ), "closedpostboxes_$type", "metaboxhidden_$type", "meta-box-order_$type", "screen_layout_$type" );
	}

	/**
	 * Returns the names WordPress uses for the list of a post type or taxonomy.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the post type or taxonomy.
	 * @return string[]
	 */
	private static function of_list( string $name ): array {
		return array( "edit_{$name}_per_page", "manageedit-{$name}columnshidden" );
	}
}
