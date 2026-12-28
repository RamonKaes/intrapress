<?php
/**
 * Method of XML-RPC.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use wp_xmlrpc_server;

defined( 'ABSPATH' ) || exit;

/**
 * Calls a method of WordPress with the IDs somebody may know.
 *
 * @since 0.1.0
 */
final class XMLRPC_Method {

	/**
	 * Sets up a method.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the method of the server.
	 */
	public function __construct( private readonly string $name ) {}

	/**
	 * Calls it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $arguments Arguments.
	 * @return mixed Answer of WordPress.
	 */
	public function call( mixed $arguments ): mixed {
		$server = $GLOBALS['wp_xmlrpc_server'] ?? null;

		return $server instanceof wp_xmlrpc_server ? $server->{$this->name}( XMLRPC_Requests::replace( $this->name, $arguments ) ) : null;
	}
}
