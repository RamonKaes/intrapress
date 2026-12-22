<?php
/**
 * REST API for positions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Positions under `/intrapress/v1/positions`, as tags under `/wp/v2/tags`.
 *
 * @since 0.1.0
 */
final class Positions_Controller extends Terms_Controller {

	/**
	 * Returns the right to read positions.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	protected function read_capability(): string {
		return Capabilities::READ_POSITIONS;
	}
}
