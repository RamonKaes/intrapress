<?php
/**
 * REST API for info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Info pages at `/intrapress/v1/info-pages`, as pages at `/wp/v2/pages`.
 *
 * @since 0.1.0
 */
final class Info_Pages_Controller extends Contents_Controller {

	/**
	 * Says that a page needs nothing besides title, sender and audience.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the page, or 0 for a new one.
	 * @param int|null        $start   Moment at which it goes live, as Unix time, or null if it is out already.
	 * @return null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function missing( WP_REST_Request $request, int $post_id, ?int $start ): ?WP_Error {
		return null;
	}

	/**
	 * Stores nothing: a page has no fields of its own yet.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the page.
	 * @return null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function store( WP_REST_Request $request, int $post_id ): ?WP_Error {
		return null;
	}
}
