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
		add_action( 'rest_api_init', array( self::class, 'watch_lists' ) );
		add_action( 'pre_get_posts', array( self::class, 'let_filters_in' ), PHP_INT_MAX );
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
	 * Watches the lists of all post types, since another plugin can put contents of ours into any of them.
	 *
	 * @since 0.1.0
	 */
	public static function watch_lists(): void {
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			add_filter( "rest_{$type}_query", array( self::class, 'mark_for_editing' ), PHP_INT_MAX, 2 );
		}
	}

	/**
	 * Marks the query of a list for editing. The mark is on the query, so what a plugin asks for in between does not have it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $arguments Arguments.
	 * @param mixed $request   Request.
	 * @return mixed
	 */
	public static function mark_for_editing( mixed $arguments, mixed $request ): mixed {
		if ( ! is_array( $arguments ) || ! $request instanceof WP_REST_Request || 'edit' !== $request['context'] ) {
			return $arguments;
		}

		return array( self::FOR_EDITING => true ) + $arguments;
	}

	/**
	 * Has WordPress ask the filters for a list for editing with contents of ours, or nobody would take anything out of it. Lists of other types stay as they are.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 */
	public static function let_filters_in( WP_Query $query ): void {
		if ( true === $query->get( self::FOR_EDITING ) && array() !== array_filter( (array) $query->get( 'post_type' ), static fn ( mixed $type ): bool => is_string( $type ) && self::is_ours( $type ) ) ) {
			$query->set( 'suppress_filters', false );
		}
	}

	/**
	 * Leaves out of a list for editing what the current user may not change. It has the text as it was written, and who else has a content.
	 *
	 * WordPress does it as well in later versions. In 6.7 whoever may change one content gets all of the type they may read. Contents of other plugins stay as WordPress has them.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $posts Posts. Another plugin may have added some by their IDs or as other objects, which WordPress takes as well.
	 * @param mixed $query Query.
	 * @return mixed
	 */
	public static function keep_editable( mixed $posts, mixed $query ): mixed {
		if ( ! is_array( $posts ) || ! $query instanceof WP_Query || true !== $query->get( self::FOR_EDITING ) ) {
			return $posts;
		}

		$kept = array();
		foreach ( $posts as $post ) {
			$id    = is_object( $post ) ? $post->ID ?? null : $post;
			$found = $post instanceof WP_Post || ! is_numeric( $id ) ? $post : get_post( (int) $id );
			if ( ! $found instanceof WP_Post || ! self::is_ours( $found->post_type ) || current_user_can( 'edit_post', $found->ID ) ) {
				$kept[] = $post;
			}
		}

		return $kept;
	}

	/**
	 * Tells whether a post type is one of this plugin, which all have a controller made from this one.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Name of the post type.
	 * @return bool
	 */
	private static function is_ours( string $type ): bool {
		$controller = get_post_type_object( $type )?->rest_controller_class;

		return is_string( $controller ) && is_a( $controller, self::class, true );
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
