<?php
/**
 * Modules with rights.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the parts of the intranet that have rights of their own.
 *
 * @since 0.1.0
 */
enum Module: string {

	/**
	 * Locations and regions.
	 *
	 * @since 0.1.0
	 */
	case Locations = 'locations';

	/**
	 * Departments.
	 *
	 * @since 0.1.0
	 */
	case Departments = 'departments';

	/**
	 * Positions.
	 *
	 * @since 0.1.0
	 */
	case Positions = 'positions';

	/**
	 * Assignments of people.
	 *
	 * @since 0.1.0
	 */
	case Assignments = 'assignments';

	/**
	 * Roles of people in the intranet, granted or by position.
	 *
	 * @since 0.1.0
	 */
	case Grants = 'grants';

	/**
	 * Audit log.
	 *
	 * @since 0.1.0
	 */
	case Audit_Log = 'audit_log';

	/**
	 * News. The module itself is not there yet.
	 *
	 * @since 0.1.0
	 */
	case News = 'news';
}
