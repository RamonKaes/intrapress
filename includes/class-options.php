<?php
/**
 * Names of the options.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

use IntraPress\Locations\Post_Type;
use IntraPress\News\Channels;
use IntraPress\Organization\Departments;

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
	 * Lock of a running change of the organization, see `Database\Lock`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ORGANIZATION_LOCK = 'intrapress_organization.lock';

	/**
	 * Whether deleting the plugin deletes the data of the site: `1` for yes, anything else for no.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DELETE_DATA = 'intrapress_delete_data_on_uninstall';

	/**
	 * Days after which entries of the audit log are deleted.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const AUDIT_LOG_RETENTION_DAYS = 'intrapress_audit_log_retention_days';

	/**
	 * Time at which an entry of the audit log could last not be written.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const AUDIT_LOG_FAILED = 'intrapress_audit_log_failed';

	/**
	 * ID of the location that is the headquarters, see `Locations\Headquarters`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const HEADQUARTERS = 'intrapress_headquarters';

	/**
	 * Whether a content can be meant for a region: `1` for yes, anything else for no. See `Audience\Regions`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const AUDIENCE_REGIONS = 'intrapress_audience_regions';

	/**
	 * Whether the module for news is on: `0` for no, and yes as long as nobody has chosen. See `Permissions\Module::is_on()`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const MODULE_NEWS = 'intrapress_module_news';

	/**
	 * Whether the module for info pages is on: `1` for yes, anything else for no. It has no switch in the settings yet.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const MODULE_INFO_PAGES = 'intrapress_module_info_pages';

	/**
	 * Whether the news are sorted into channels: `1` for yes, anything else for no. See `News\Channels`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NEWS_CHANNELS = 'intrapress_news_channels';

	/**
	 * Which regions contain which, made by WordPress for every hierarchical taxonomy.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const REGION_CHILDREN = Post_Type::REGION . '_children';

	/**
	 * Which departments contain which, made by WordPress as well.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DEPARTMENT_CHILDREN = Departments::NAME . '_children';

	/**
	 * Which channels contain which.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const CHANNEL_CHILDREN = Channels::NAME . '_children';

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
		return array( self::DB_VERSION, self::DB_UPGRADE_FAILED, self::DB_UPGRADE_LOCK, self::ORGANIZATION_LOCK, self::DELETE_DATA, self::AUDIT_LOG_RETENTION_DAYS, self::AUDIT_LOG_FAILED, self::HEADQUARTERS, self::AUDIENCE_REGIONS, self::MODULE_NEWS, self::MODULE_INFO_PAGES, self::NEWS_CHANNELS, self::REGION_CHILDREN, self::DEPARTMENT_CHILDREN, self::CHANNEL_CHILDREN );
	}

	/**
	 * Tells whether the stored value of a choice is a yes. It is compared strictly: nothing that is stored by mistake may delete an intranet, or
	 * open a content to a region.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Stored value.
	 * @return bool
	 */
	public static function is_chosen( mixed $value ): bool {
		return in_array( $value, array( '1', 1, true ), true );
	}
}
