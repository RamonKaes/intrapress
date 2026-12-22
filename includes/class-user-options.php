<?php
/**
 * Names of the settings of a user.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

defined( 'ABSPATH' ) || exit;

/**
 * Names everything the plugin, or WordPress for a screen of the plugin, stores about the way a user
 * wants to see a screen, so that the uninstall removes it.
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
	 * Returns all names.
	 *
	 * @since 0.1.0
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array( self::AUDIT_LOG_PER_PAGE, self::AUDIT_LOG_COLUMNS );
	}
}
