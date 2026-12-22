<?php
/**
 * Parameters without a value.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Takes parameters that are `null` out of the requests to the routes of the plugin.
 *
 * A body in JSON can have them. WordPress checks no parameter that is `null`, but its controllers work with it as
 * if it were checked: a list with `per_page` as `null` ends in a division by zero, a new name as `null` in
 * an empty one. Here `null` is the same as nothing said.
 *
 * @since 0.1.0
 */
final class Null_Parameters {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'rest_pre_dispatch', array( self::class, 'remove' ), 10, 3 );
	}

	/**
	 * Removes the parameters before WordPress adds the defaults.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed           $result  Answer, if there is one already.
	 * @param mixed           $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function remove( mixed $result, mixed $server, WP_REST_Request $request ): mixed {
		if ( str_starts_with( $request->get_route(), '/intrapress/' ) ) {
			foreach ( array_keys( $request->get_params(), null, true ) as $name ) {
				unset( $request[ $name ] );
			}
		}

		return $result;
	}
}
