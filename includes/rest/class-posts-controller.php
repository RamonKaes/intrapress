<?php
/**
 * REST API for the post types of the plugin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use WP_Post;
use WP_REST_Posts_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * The controller of WordPress, with the right to read asked for also if a post is published.
 *
 * @since 0.1.0
 */
class Posts_Controller extends WP_REST_Posts_Controller {

	use Hidden_Objects;

	/**
	 * Returns the post type.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	protected function content_type(): string {
		return $this->post_type;
	}

	/**
	 * Returns the right to read posts of the type.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	protected function read_capability(): string {
		$right = get_post_type_object( $this->post_type )?->cap->read;

		return is_string( $right ) ? $right : 'do_not_allow';
	}

	/**
	 * Tells whether the current user may read a post. WordPress lets everybody read what is published.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public function check_read_permission( $post ) {
		return parent::check_read_permission( $post ) && current_user_can( 'read_post', $post->ID );
	}
}
