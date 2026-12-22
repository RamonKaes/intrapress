<?php
/**
 * REST API for the revisions of the post types of the plugin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use WP_REST_Revisions_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * The controller of WordPress, without telling those who may not read which posts exist.
 *
 * @since 0.1.0
 */
class Revisions_Controller extends WP_REST_Revisions_Controller {

	use Hidden_Objects;

	/**
	 * Name of the post type.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private string $type;

	/**
	 * Sets up the controller.
	 *
	 * @since 0.1.0
	 *
	 * @param string $parent_post_type Name of the post type.
	 */
	public function __construct( $parent_post_type ) {
		parent::__construct( $parent_post_type );
		// WordPress keeps it to itself.
		$this->type = $parent_post_type;
	}

	/**
	 * Returns the right to read posts of the type.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	protected function read_capability(): string {
		$right = get_post_type_object( $this->type )?->cap->read;

		return is_string( $right ) ? $right : 'do_not_allow';
	}
}
