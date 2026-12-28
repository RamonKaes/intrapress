<?php
/**
 * Refusals because the database does not answer.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Permissions\Access;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Says so if a request to a route of the plugin was refused only because the rights could not be read.
 *
 * `current_user_can()` answers with no then, and can give no reason. A program would take that for a decision and not ask again.
 *
 * @since 0.1.0
 */
final class Unreadable_Rights {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'rest_request_after_callbacks', array( self::class, 'explain' ), 10, 3 );
	}

	/**
	 * Replaces a refusal by the error of the database.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed           $response Answer.
	 * @param mixed           $handler  Handler of the route.
	 * @param WP_REST_Request $request  Request.
	 * @return mixed
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function explain( mixed $response, mixed $handler, WP_REST_Request $request ): mixed {
		if ( ! $response instanceof WP_Error || ! str_starts_with( $request->get_route(), '/intrapress/' ) ) {
			return $response;
		}
		$data = $response->get_error_data();
		if ( rest_authorization_required_code() !== ( is_array( $data ) ? $data['status'] ?? 0 : 0 ) ) {
			return $response;
		}
		$rights = Access::permissions( get_current_user_id() );

		return $rights instanceof WP_Error ? $rights : $response;
	}
}
