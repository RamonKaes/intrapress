<?php
/**
 * REST API for the autosaves of the post types of the plugin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use WP_REST_Autosaves_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * The controller of WordPress, without telling visitors which posts exist. A single autosave is asked for at `Revisions_Controller`.
 *
 * @since 0.1.0
 */
class Autosaves_Controller extends WP_REST_Autosaves_Controller {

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
	 * Returns the post type.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	protected function content_type(): string {
		return $this->type;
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
