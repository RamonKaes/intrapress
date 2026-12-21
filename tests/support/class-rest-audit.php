<?php
/**
 * Tries the routes of a REST namespace for the guards.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use Throwable;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Takes the routes from the server, so that a new route is checked without being listed anywhere.
 *
 * Not seen: malformed values in the path, and code behind an object that does not exist, since
 * numbers in the path are filled in as 1.
 */
final class Rest_Audit {

	/**
	 * Values a parameter does not expect.
	 *
	 * @return array<string, mixed>
	 */
	private static function malformed(): array {
		return array(
			'nothing'      => '',
			'null'         => null,
			'list'         => array( 'x' ),
			'nested list'  => array( array( 'x' => array( 'y' ) ) ),
			'text'         => 'x',
			'negative'     => -1,
			'huge number'  => '99999999999999999999',
			'fraction'     => 1.5,
			'boolean'      => true,
			'not UTF-8'    => "\xC3\x28",
			'null byte'    => "a\0b",
			'search signs' => "%_'\"\\",
			'long text'    => str_repeat( 'x', 70000 ),
			'path upwards' => '../../wp-config.php',
		);
	}

	/**
	 * Sets up the audit.
	 *
	 * @param WP_REST_Server $server          Server with the routes.
	 * @param string         $route_namespace Namespace, such as `intrapress/v1`.
	 */
	public function __construct( private WP_REST_Server $server, private string $route_namespace ) {}

	/**
	 * Returns each route with each of its methods.
	 *
	 * @return array<string, array{route: string, method: string, path: string, handler: array<string, mixed>}>
	 */
	public function endpoints(): array {
		$endpoints = array();
		foreach ( $this->server->get_routes( $this->route_namespace ) as $route => $handlers ) {
			// WordPress adds the index of the namespace itself.
			if ( '/' . $this->route_namespace === $route ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				foreach ( array_keys( array_filter( $handler['methods'] ) ) as $method ) {
					$endpoints[ "$method $route" ] = array(
						'route'   => $route,
						'method'  => $method,
						'path'    => self::path( $route ),
						'handler' => $handler,
					);
				}
			}
		}

		return $endpoints;
	}

	/**
	 * Fills in the parameters of a route.
	 *
	 * @param string $route Route with patterns.
	 * @return string
	 */
	private static function path( string $route ): string {
		return (string) preg_replace_callback(
			'/\(\?P<\w+>((?:[^()]|\([^()]*\))*)\)/',
			static function ( array $part ): string {
				foreach ( array( '1', 'a', strtok( $part[1], '|' ) ) as $value ) {
					if ( 1 === preg_match( '#^(?:' . $part[1] . ')$#', (string) $value ) ) {
						return (string) $value;
					}
				}
				return '1';
			},
			$route
		);
	}

	/**
	 * Returns a value a parameter accepts.
	 *
	 * @param array<string, mixed> $argument Definition of the parameter.
	 * @return mixed
	 */
	private static function accepted( array $argument ): mixed {
		if ( isset( $argument['default'] ) ) {
			return $argument['default'];
		}
		if ( isset( $argument['enum'][0] ) ) {
			return $argument['enum'][0];
		}

		$type = (array) ( $argument['type'] ?? 'string' );

		return match ( $type[0] ) {
			'integer', 'number' => $argument['minimum'] ?? 1,
			'boolean'           => true,
			'array'             => array(),
			'object'            => array(),
			default             => match ( $argument['format'] ?? '' ) {
				'date-time' => '2026-01-01T00:00:00',
				'email'     => 'someone@example.org',
				'uri'       => 'https://example.org/',
				default     => 'text',
			},
		};
	}

	/**
	 * Builds a request with all required parameters.
	 *
	 * @param array{route: string, method: string, path: string, handler: array<string, mixed>} $endpoint Endpoint.
	 * @return WP_REST_Request
	 */
	private static function request( array $endpoint ): WP_REST_Request {
		$request = new WP_REST_Request( $endpoint['method'], $endpoint['path'] );
		foreach ( $endpoint['handler']['args'] as $name => $argument ) {
			if ( ! empty( $argument['required'] ) && ! str_contains( $endpoint['route'], "?P<$name>" ) ) {
				$request->set_param( $name, self::accepted( $argument ) );
			}
		}

		return $request;
	}

	/**
	 * Finds what is missing in the registration of the routes.
	 *
	 * @return string[]
	 */
	public function incomplete(): array {
		$found = array();
		foreach ( $this->endpoints() as $name => $endpoint ) {
			$check = $endpoint['handler']['permission_callback'] ?? null;
			if ( null === $check || ( is_string( $check ) && '__return_true' === ltrim( strtolower( $check ), '\\' ) ) ) {
				$found[] = "$name: no check of the permission";
			}
			if ( ! isset( $this->server->get_route_options( $endpoint['route'] )['schema'] ) ) {
				$found[] = "$name: no schema";
			}
			foreach ( $endpoint['handler']['args'] as $argument => $definition ) {
				if ( empty( $definition['type'] ) || empty( $definition['description'] ) ) {
					$found[] = "$name: $argument without type or description";
				}
			}
		}

		return $found;
	}

	/**
	 * Finds routes that do not refuse the current user with the expected status. The callbacks do
	 * not run: a request that would reach one is stopped there and counts as let through.
	 *
	 * @param int $expected Status of a refusal.
	 * @return string[]
	 */
	public function not_refused( int $expected ): array {
		$found = array();
		$stop  = static fn (): WP_REST_Response => new WP_REST_Response( null, 299 );
		add_filter( 'rest_dispatch_request', $stop, PHP_INT_MAX );
		foreach ( $this->endpoints() as $name => $endpoint ) {
			$status = $this->server->dispatch( self::request( $endpoint ) )->get_status();
			if ( $status !== $expected ) {
				$found[] = "$name: " . ( 299 === $status ? 'let through' : $status );
			}
		}
		remove_filter( 'rest_dispatch_request', $stop, PHP_INT_MAX );

		return $found;
	}

	/**
	 * Finds parameters with which a route fails instead of answering.
	 *
	 * @return string[]
	 */
	public function crashes(): array {
		$found = array();
		foreach ( $this->endpoints() as $name => $endpoint ) {
			foreach ( array_keys( $endpoint['handler']['args'] ) as $argument ) {
				if ( str_contains( $endpoint['route'], "?P<$argument>" ) ) {
					continue;
				}
				foreach ( self::malformed() as $kind => $value ) {
					$request = self::request( $endpoint );
					$request->set_param( $argument, $value );
					try {
						$status = $this->server->dispatch( $request )->get_status();
						if ( $status >= 500 ) {
							$found[] = "$name: $argument, $kind: $status";
						}
					} catch ( Throwable $error ) {
						$found[] = "$name: $argument, $kind: " . get_class( $error );
					}
				}
			}
		}

		return $found;
	}
}
