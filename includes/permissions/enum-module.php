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
	 * News.
	 *
	 * @since 0.1.0
	 */
	case News = 'news';

	/**
	 * Info pages. They are not finished, see `is_offered()`.
	 *
	 * @since 0.1.0
	 */
	case Info_Pages = 'info_pages';

	/**
	 * Returns the modules whose contents are written in the name of an area and meant for an audience. A role has the same rights in each of them.
	 *
	 * @since 0.1.0
	 *
	 * @return list<self>
	 */
	public static function with_contents(): array {
		return array_values( array_filter( self::cases(), static fn ( self $module ): bool => $module->is_content() ) );
	}

	/**
	 * Tells whether one of these is on.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public static function has_contents(): bool {
		return array() !== array_filter( self::with_contents(), static fn ( self $module ): bool => $module->is_on() );
	}

	/**
	 * Tells whether the module is one of these. To publish or approve something in it takes a right for the sender and for each area of the audience, see `Publishing`.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_content(): bool {
		return match ( $this ) {
			self::News, self::Info_Pages => true,
			default                      => false,
		};
	}

	/**
	 * Returns the option that switches the module off. The organization and its rights are what everything else stands on, so they have none.
	 *
	 * @since 0.1.0
	 *
	 * @return string|null Name, or null if the module is always on.
	 */
	public function option(): ?string {
		return match ( $this ) {
			self::News       => Options::MODULE_NEWS,
			self::Info_Pages => Options::MODULE_INFO_PAGES,
			default          => null,
		};
	}

	/**
	 * Tells whether the module is finished. One that is not has no switch in the settings, and is off as long as nobody stores a yes in its option.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_offered(): bool {
		return self::Info_Pages !== $this;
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
		$default = $this->is_offered() ? '1' : '0';

		return match ( $this ) {
			self::News       => Options::is_chosen( get_option( Options::MODULE_NEWS, $default ) ),
			self::Info_Pages => Options::is_chosen( get_option( Options::MODULE_INFO_PAGES, $default ) ),
			default          => true,
		};
	}

	/**
	 * Tells whether the module was on with a value that is not the one of today, as the audit log has them.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value of its option, null if nothing is stored.
	 * @return bool
	 */
	public function is_on_with( mixed $value ): bool {
		return null === $value ? $this->is_offered() : Options::is_chosen( $value );
	}
}
