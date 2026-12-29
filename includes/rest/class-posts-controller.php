<?php
/**
 * REST API for the post types of the plugin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use WP_Post;
use WP_Query;
use WP_REST_Posts_Controller;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * The controller of WordPress, with the right to read asked for also if a post is published.
 *
 * @since 0.1.0
 */
class Posts_Controller extends WP_REST_Posts_Controller {

	use Hidden_Objects;

	/**
	 * Name of the query variable for a list that somebody edits.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const FOR_EDITING = 'intrapress_for_editing';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'the_posts', array( self::class, 'keep_editable' ), PHP_INT_MAX, 2 );
	}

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
	 * Returns the arguments of the query for a list, and marks the one for a list for editing.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed>                               $prepared_args Arguments.
	 * @param WP_REST_Request<array<string, mixed>>|null $request       Request.
	 * @return array<mixed>
	 */
	protected function prepare_items_query( $prepared_args = array(), $request = null ) {
		$arguments = parent::prepare_items_query( $prepared_args, $request );

		return 'edit' === ( $request['context'] ?? '' ) ? array( self::FOR_EDITING => true ) + $arguments : $arguments;
	}

	/**
	 * Leaves out of a list for editing what the current user may not change. It has the text as it was written, and who else has a content.
	 *
	 * WordPress does it as well in later versions. In 6.7 whoever may change one content gets all of the type they may read.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $posts Posts.
	 * @param mixed $query Query.
	 * @return mixed
	 */
	public static function keep_editable( mixed $posts, mixed $query ): mixed {
		if ( ! is_array( $posts ) || ! $query instanceof WP_Query || true !== $query->get( self::FOR_EDITING ) ) {
			return $posts;
		}

		return array_values( array_filter( $posts, static fn ( mixed $post ): bool => $post instanceof WP_Post && current_user_can( 'edit_post', $post->ID ) ) );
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
