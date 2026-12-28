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
 * an empty one. Here `null` is the same as nothing said, but for the date of a post: there it means that the post has none until it is published.
 *
 * @since 0.1.0
 */
final class Null_Parameters {

	/**
	 * Parameters for which `null` is a value.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private const WITH_NULL = array( 'date', 'date_gmt' );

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
			foreach ( array_diff( array_keys( $request->get_params(), null, true ), self::WITH_NULL ) as $name ) {
				unset( $request[ $name ] );
			}
		}

		return $result;
	}
}
