<?php
/**
 * Tries the routes of a REST namespace for the guards.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Permissions\Grants;
use Throwable;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Takes the routes from the server, so that a new route is checked without being listed anywhere.
 *
 * Not seen: code behind an object that does not exist. Numbers in the path are filled in as 1, or as
 * the IDs set for the route. What a request changes is taken back, so that it does not hide anything from
 * the next one.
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
	 * @param WP_REST_Server                      $server          Server with the routes.
	 * @param string                              $route_namespace Start of the namespaces, such as `intrapress/`.
	 * @param array<string, array<string, mixed>> $ids           Route to its parameters with IDs that exist, in the path or in what is sent.
	 */
	public function __construct( private WP_REST_Server $server, private string $route_namespace, private array $ids = array() ) {}

	/**
	 * Returns each route with each of its methods.
	 *
	 * @return array<string, array{route: string, method: string, path: string, handler: array<string, mixed>}>
	 */
	public function endpoints(): array {
		$endpoints  = array();
		$namespaces = array_filter( $this->server->get_namespaces(), fn ( string $name ): bool => str_starts_with( $name, $this->route_namespace ) );
		foreach ( array_merge( array(), ...array_values( array_map( array( $this->server, 'get_routes' ), $namespaces ) ) ) as $route => $handlers ) {
			// WordPress adds the index of the namespace itself.
			if ( in_array( substr( $route, 1 ), $namespaces, true ) ) {
				continue;
			}
			foreach ( $handlers as $handler ) {
				foreach ( array_keys( array_filter( $handler['methods'] ) ) as $method ) {
					$endpoints[ "$method $route" ] = array(
						'route'   => $route,
						'method'  => $method,
						'path'    => self::path( $route, $this->ids[ $route ] ?? array() ),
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
	 * @param string                    $route  Route with patterns.
	 * @param array<string, int|string> $values Parameter to value. The others get one that fits their pattern.
	 * @return string
	 */
	private static function path( string $route, array $values ): string {
		return (string) preg_replace_callback(
			'/\(\?P<(\w+)>((?:[^()]|\([^()]*\))*)\)/',
			static function ( array $part ) use ( $values ): string {
				foreach ( array( $values[ $part[1] ] ?? '1', '1', 'a', strtok( $part[2], '|' ) ) as $value ) {
					if ( 1 === preg_match( '#^(?:' . $part[2] . ')$#', (string) $value ) ) {
						return (string) $value;
					}
				}
				return '1';
			},
			$route
		);
	}

	/**
	 * Returns the paths of an endpoint with one of its IDs replaced, for each of them.
	 *
	 * @param string $route Route.
	 * @param string $value Value.
	 * @return array<string, string> Name of the parameter to the path.
	 */
	private function paths_with( string $route, string $value ): array {
		preg_match_all( '/\?P<(\w+)>/', $route, $names );
		$paths = array();
		foreach ( $names[1] as $name ) {
			$path = self::path( $route, array( $name => $value ) + ( $this->ids[ $route ] ?? array() ) );
			if ( str_contains( $path, $value ) ) {
				$paths[ $name ] = $path;
			}
		}

		return $paths;
	}

	/**
	 * Sends a request and takes back what it changes.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	private function send( WP_REST_Request $request ): WP_REST_Response {
		if ( 'GET' === $request->get_method() ) {
			return $this->server->dispatch( $request );
		}
		global $wpdb;
		$wpdb->query( 'SAVEPOINT intrapress_probe' );
		try {
			return $this->server->dispatch( $request );
		} finally {
			$wpdb->query( 'ROLLBACK TO SAVEPOINT intrapress_probe' );
			wp_cache_flush();
		}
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
	private function request( array $endpoint ): WP_REST_Request {
		$request = new WP_REST_Request( $endpoint['method'], $endpoint['path'] );
		foreach ( $endpoint['handler']['args'] as $name => $argument ) {
			if ( ! empty( $argument['required'] ) && ! str_contains( $endpoint['route'], "?P<$name>" ) ) {
				$request->set_param( $name, $this->ids[ $endpoint['route'] ][ $name ] ?? self::accepted( $argument ) );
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
			$status = $this->send( $this->request( $endpoint ) )->get_status();
			if ( $status !== $expected ) {
				$found[] = "$name: " . ( 299 === $status ? 'let through' : $status );
			}
		}
		remove_filter( 'rest_dispatch_request', $stop, PHP_INT_MAX );

		return $found;
	}

	/**
	 * Finds routes that refuse the current user, but with another answer if the object does not exist. That
	 * tells which ones do. Whoever may read the object itself learns nothing by it.
	 *
	 * @return string[]
	 */
	public function tell_what_exists(): array {
		$found  = array();
		$answer = function ( array $endpoint ): string {
			$response = $this->send( $this->request( $endpoint ) );
			return $response->get_status() . ' ' . wp_json_encode( $response->get_data() );
		};
		foreach ( $this->endpoints() as $name => $endpoint ) {
			$there = $answer( $endpoint );
			if ( ! str_starts_with( $there, '40' ) || str_starts_with( $answer( array( 'method' => 'GET' ) + $endpoint ), '200' ) ) {
				continue;
			}
			foreach ( $this->paths_with( $endpoint['route'], '99999999' ) as $parameter => $path ) {
				$missing = $answer( array( 'path' => $path ) + $endpoint );
				if ( $missing !== $there ) {
					$found[] = "$name: $parameter, " . strtok( $there, ' ' ) . ' and ' . strtok( $missing, ' ' );
				}
			}
		}

		return $found;
	}

	/**
	 * Finds parameters, also in the path, with which a route fails instead of answering. An error of
	 * the database counts as well: the answer to it would be an empty list.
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
					$request = $this->request( $endpoint );
					$request->set_param( $argument, $value );
					$found[] = $this->failure( $request, "$name: $argument, $kind" );
				}
			}
			foreach ( array( '0', '99999999999999999999' ) as $value ) {
				foreach ( $this->paths_with( $endpoint['route'], $value ) as $parameter => $path ) {
					$found[] = $this->failure( $this->request( array( 'path' => $path ) + $endpoint ), "$name: $value as $parameter in the path" );
				}
			}
		}

		return array_values( array_filter( $found ) );
	}

	/**
	 * Returns the routes that hide it if the tables of the plugin cannot be read.
	 *
	 * An answer without entries would say that there are none, and a refusal that somebody has no right. So each route is asked twice, with the
	 * rights of the current user in the cache and without. An answer that has everything all the same hides nothing. The guard does not see what a
	 * route reads through other tables.
	 *
	 * @return string[]
	 */
	public function silent(): array {
		global $wpdb;
		$found    = array();
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		foreach ( $this->endpoints() as $name => $endpoint ) {
			foreach ( array( 'rights known', 'rights not known' ) as $state ) {
				Grants::forget();
				if ( 'rights known' === $state ) {
					remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
					Grants::of( get_current_user_id() );
					add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
				}
				$errors = count( (array) $GLOBALS['EZSQL_ERROR'] );
				$answer = $this->send( $this->request( $endpoint ) );
				$status = $answer->get_status();
				if ( $status < 500 && count( (array) $GLOBALS['EZSQL_ERROR'] ) > $errors && ! $this->is_complete( $endpoint, $answer ) ) {
					$found[] = "$name, $state: $status";
				}
			}
		}
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		Grants::forget();
		$wpdb->suppress_errors( $suppress );

		return $found;
	}

	/**
	 * Tells whether an answer without the tables has everything that the one with them has. The links may differ: they only say what else the
	 * user may do, and WordPress leaves out what it does not know.
	 *
	 * @param array{route: string, path: string, method: string, handler: array<string, mixed>} $endpoint Endpoint.
	 * @param WP_REST_Response                                                                  $answer   Answer.
	 * @return bool
	 */
	private function is_complete( array $endpoint, WP_REST_Response $answer ): bool {
		if ( 'GET' !== $endpoint['method'] || 200 !== $answer->get_status() ) {
			return false;
		}
		$content = static function ( WP_REST_Response $response ): string {
			$data = $response->get_data();
			foreach ( is_array( $data ) ? array_keys( $data ) : array() as $key ) {
				if ( is_array( $data[ $key ] ) ) {
					unset( $data[ $key ]['_links'] );
				}
			}

			return (string) wp_json_encode( $data );
		};
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		Grants::forget();
		$whole = $content( $this->send( $this->request( $endpoint ) ) );
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );

		return $content( $answer ) === $whole;
	}

	/**
	 * Sends a request and says how it failed.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Name for the message.
	 * @return string Empty if it was answered.
	 */
	private function failure( WP_REST_Request $request, string $name ): string {
		global $wpdb, $EZSQL_ERROR; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- WordPress collects the errors of the database there.
		$errors   = count( (array) $EZSQL_ERROR ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		$suppress = $wpdb->suppress_errors();
		try {
			$status = $this->send( $request )->get_status();
			// 501 is how WordPress says that something has no Trash.
			$failure = $status >= 500 && 501 !== $status ? (string) $status : '';
		} catch ( Throwable $error ) {
			$failure = get_class( $error );
		}
		$wpdb->suppress_errors( $suppress );
		if ( '' === $failure && count( (array) $EZSQL_ERROR ) > $errors ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName
			$failure = 'error of the database';
		}

		return '' === $failure ? '' : "$name: $failure";
	}

	/**
	 * Finds answers that are not as their schema says, in each context a route offers. Only reading is tried.
	 *
	 * @return string[]
	 */
	public function mismatches(): array {
		$found = array();
		foreach ( $this->endpoints() as $name => $endpoint ) {
			if ( 'GET' !== $endpoint['method'] ) {
				continue;
			}
			$schema = call_user_func( $this->server->get_route_options( $endpoint['route'] )['schema'] );
			foreach ( $endpoint['handler']['args']['context']['enum'] ?? array( '' ) as $context ) {
				$request = $this->request( $endpoint );
				$in      = '';
				if ( '' !== $context ) {
					$request->set_param( 'context', $context );
					$in = 'view' === $context ? '' : " ($context)";
				}
				$expected = array_filter( $schema['properties'], static fn ( array $property ): bool => '' === $context || ! isset( $property['context'] ) || in_array( $context, $property['context'], true ) );
				$data     = $this->server->dispatch( $request )->get_data();
				$items    = is_array( $data ) && array_is_list( $data ) ? $data : array( $data );
				if ( array() === $items ) {
					$found[] = "$name$in: no item to look at";
				}
				foreach ( $items as $item ) {
					// The links are part of every answer.
					unset( $item['_links'] );
					$valid = rest_validate_value_from_schema( $item, $schema, 'item' );
					if ( is_wp_error( $valid ) ) {
						$found[] = "$name$in: " . $valid->get_error_message();
					}
					foreach ( array_keys( array_diff_key( $item, $expected ) ) as $extra ) {
						$found[] = "$name$in: $extra is not in the schema";
					}
					foreach ( array_keys( array_diff_key( $expected, $item ) ) as $missing ) {
						$found[] = "$name$in: $missing is missing";
					}
				}
			}
		}

		return array_values( array_unique( $found ) );
	}
}
