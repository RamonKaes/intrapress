<?php
/**
 * Modules with rights.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Options;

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

	/**
	 * Returns the option that switches the module off. The organization and its rights are what everything else stands on, so they have none.
	 *
	 * @since 0.1.0
	 *
	 * @return string|null Name, or null if the module is always on.
	 */
	public function option(): ?string {
		return match ( $this ) {
			self::News => Options::MODULE_NEWS,
			default    => null,
		};
	}

	/**
	 * Tells whether the module is on, as it is until somebody switches it off.
	 *
	 * While it is off, nobody has a right in it (`Access`) and nobody sees its contents (`Visibility\Reader`). Its content types stay registered and connected to the audience: WordPress
	 * takes a file or comment on a content of a type it does not know for one that belongs to nothing, and shows it.
	 *
	 * @since 0.1.0
	 *
	 * @return bool False as well if the stored value is no choice.
	 */
	public function is_on(): bool {
		return match ( $this ) {
			self::News => Options::is_chosen( get_option( Options::MODULE_NEWS, '1' ) ),
			default    => true,
		};
	}
}
