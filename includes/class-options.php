<?php
/**
 * Names of the options.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

defined( 'ABSPATH' ) || exit;

/**
 * Names every option of the plugin, so that the uninstall removes all of them and nothing else.
 *
 * @since 0.1.0
 */
final class Options {

	/**
	 * Version of the tables of the site.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DB_VERSION = 'intrapress_db_version';

	/**
	 * Time of the last upgrade of the tables that could not be finished.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DB_UPGRADE_FAILED = 'intrapress_db_upgrade_failed';

	/**
	 * Lock of a running upgrade, set by `WP_Upgrader::create_lock()`, which adds `.lock`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DB_UPGRADE_LOCK = 'intrapress_db_upgrade.lock';

	/**
	 * Whether deleting the plugin deletes the data of the site: `1` for yes, anything else for no.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DELETE_DATA = 'intrapress_delete_data_on_uninstall';

	/**
	 * Start of the names of the network options that note the sites with tables; the site ID follows.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SITE_PREFIX = 'intrapress_site_';

	/**
	 * Returns the names of all options of a site.
	 *
	 * @since 0.1.0
	 *
	 * @return string[]
	 */
	public static function names(): array {
		return array( self::DB_VERSION, self::DB_UPGRADE_FAILED, self::DB_UPGRADE_LOCK, self::DELETE_DATA );
	}
}
