<?php
/**
 * Ways through XML-RPC.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use Closure;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Senders;
use wp_xmlrpc_server;

/**
 * Calls every method WordPress has.
 *
 * A part of `Ways`.
 */
trait XMLRPC_Ways {

	/**
	 * Returns the methods of XML-RPC, each with an ID of the content at every place where one of them takes one.
	 *
	 * @return array<string, Closure>
	 */
	protected function xmlrpc(): array {
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		$login = wp_get_current_user()->user_login;
		$pass  = self::PASSWORD;
		$ways  = array();
		foreach ( self::sources() as $method => $source ) {
			if ( str_starts_with( $method, 'demo.' ) || str_contains( $method, 'uploadFile' ) || str_contains( $method, 'newMediaObject' ) || str_contains( $method, 'Blog' ) ) {
				continue;
			}
			$login_at = 1 === preg_match( '/\$username\s*=\s*\$args\[(\d)\]/', $source, $match ) ? (int) $match[1] : 0;
			foreach ( array( ...Secret::posts(), Secret::COMMENT ) as $id ) {
				$post   = array( 'title' => 'Mine', 'description' => 'Mine', 'post_title' => 'Mine', 'post_content' => 'Mine', 'content' => 'Mine', 'post_type' => $this->secret->type, 'post_status' => 'publish' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
				$filter = array( 'post_type' => $this->secret->type, 'post_id' => $id, 'number' => 100, 's' => 'leak', 'parent_id' => $id ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
				$places = match ( $login_at ) {
					1       => array(
						'after the login'    => array( 1, $login, $pass, $id, $post, $post ),
						'as the last one'    => array( 1, $login, $pass, $id ),
						'with all fields'    => array( 1, $login, $pass, $id, array( 'post', 'post_title', 'post_content', 'terms', 'custom_fields', 'enclosure', 'taxonomies' ) ),
						'as a filter'        => array( 1, $login, $pass, $filter ),
						'as a public filter' => array( 1, $login, $pass, array( 'status' => 'approve', 'post_id' => $id ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
						'as a parent'        => array( 1, $login, $pass, array( 'post_parent' => $id, 'wp_page_parent_id' => $id, 'post_thumbnail' => $id ) + $post ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
						'as a taxonomy'      => array( 1, $login, $pass, 'test_topic', 1 ),
						'as the rules'       => array( 1, $login, $pass, Audiences::TAXONOMY, array( 'hide_empty' => false ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
						'as the senders'     => array( 1, $login, $pass, Senders::TAXONOMY, array( 'hide_empty' => false ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
					) + ( str_contains( $source, '$args[0]' ) ? array( 'at the start' => array( $id, $login, $pass, $post, true ) ) : array() ),
					2       => array(
						'before the login'   => array( 1, $id, $login, $pass, $post, true ),
						'without an app key' => array( 'key', $id, $login, $pass, 'Mine', true ),
					),
					default => array( 'alone' => array( $id ) ),
				};
				foreach ( $places as $place => $arguments ) {
					$ways[ "change: $method $id $place" ] = static fn (): mixed => self::call( $method, $arguments );
				}
			}
			$ways[ "change: $method with addresses" ] = fn (): mixed => self::call( $method, array( home_url( '/' ), $this->address( Secret::CONTENT ) ) );
		}
		$ways['change: several at once'] = static fn (): mixed => self::call( 'system.multicall', array( array( array( 'methodName' => 'wp.getPost', 'params' => array( 1, $login, $pass, Secret::CONTENT ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.

		return $ways;
	}

	/**
	 * Returns the code of the methods as WordPress knows them, without a plugin around them. It says where each takes the login, so that none is asked in vain.
	 *
	 * @return array<string, string> Name of the method to its code, empty for one that is no method of the server.
	 */
	private static function sources(): array {
		$filters = $GLOBALS['wp_filter']['xmlrpc_methods'] ?? null;
		unset( $GLOBALS['wp_filter']['xmlrpc_methods'] );
		$methods = ( new wp_xmlrpc_server() )->methods;
		if ( null !== $filters ) {
			$GLOBALS['wp_filter']['xmlrpc_methods'] = $filters; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
		}
		$lines = array();

		return array_map(
			static function ( mixed $method ) use ( &$lines ): string {
				if ( ! is_string( $method ) || ! str_starts_with( $method, 'this:' ) ) {
					return '';
				}
				$code                            = new \ReflectionMethod( wp_xmlrpc_server::class, substr( $method, 5 ) );
				$lines[ $code->getFileName() ] ??= file( $code->getFileName() );

				return implode( '', array_slice( $lines[ $code->getFileName() ], $code->getStartLine() - 1, $code->getEndLine() - $code->getStartLine() + 1 ) );
			},
			$methods
		);
	}

	/**
	 * Returns the server as it is when a request begins.
	 *
	 * @return wp_xmlrpc_server
	 */
	private static function server(): wp_xmlrpc_server {
		$server = new wp_xmlrpc_server();
		// What `serve_request()` does, without reading a request.
		$server->IXR_Server( $server->methods, false, true );

		return $server;
	}

	/**
	 * Calls a method. Nobody is logged in when a request begins.
	 *
	 * @param string  $method    Name.
	 * @param mixed[] $arguments Arguments.
	 * @return mixed
	 */
	private static function call( string $method, array $arguments ): mixed {
		wp_set_current_user( 0 );
		$server                      = self::server();
		$GLOBALS['wp_xmlrpc_server'] = $server; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in a request.
		try {
			$answer = $server->call( $method, $arguments );
		} catch ( \Error $error ) {
			$answer = 'Refused by PHP.';
		} finally {
			unset( $GLOBALS['wp_xmlrpc_server'] );
		}

		return $answer;
	}
}
