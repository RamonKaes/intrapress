<?php
/**
 * State of a request that saves a content.
 *
 * @package IntraPress
 * @since   0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Audience\Exchange;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * What `Contents_Controller` knows about a request while WordPress carries it out. Each request has one of its own, since another plugin can send a second one in between.
 *
 * @since 0.1.0
 */
final class Content_Save {

	/**
	 * Level of the hooks in which WordPress saves the text, see `Exchange::level()`. 0 as long as it has not begun.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public int $level = 0;

	/**
	 * Whether the text is stored.
	 *
	 * @since 0.1.0
	 *
	 * @var bool
	 */
	public bool $is_stored = false;

	/**
	 * Why sender, audience or a field could not be stored.
	 *
	 * @since 0.1.0
	 *
	 * @var WP_Error|null
	 */
	public ?WP_Error $failure = null;

	/**
	 * Notes a request.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request  Request.
	 * @param int             $post_id  ID of the content, or 0 until a new one has one.
	 * @param string          $wanted   Status it gets.
	 * @param bool            $is_held  Whether it is a draft until everything is stored.
	 * @param Exchange        $exchange Change of its audience.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function __construct(
		public readonly WP_REST_Request $request,
		public int $post_id,
		public readonly string $wanted,
		public readonly bool $is_held,
		public readonly Exchange $exchange,
	) {}
}
