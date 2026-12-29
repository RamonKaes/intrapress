<?php
/**
 * REST API for the channels of the news.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

defined( 'ABSPATH' ) || exit;

/**
 * Channels under `/intrapress/v1/channels`, as categories under `/wp/v2/categories`, for everybody with an account that may use the site.
 *
 * The number of items is always 0, see `Visibility\Term_Counts`.
 *
 * @since 0.1.0
 */
final class Channels_Controller extends Terms_Controller {

	/**
	 * Returns the right to read channels.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	protected function read_capability(): string {
		return 'read';
	}
}
