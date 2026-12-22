<?php
/**
 * Guards for the REST API.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Database\Schema;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Rest_Audit;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Holds rules for every route whose namespace starts with `intrapress/`, read from the server. What the audit does not
 * see stands at `Rest_Audit`.
 *
 * The routes of the fixture break each rule once, so that the guards are known to see a breach
 * while the plugin has few routes or none.
 *
 * @coversNothing
 */
final class RestGuardTest extends WP_UnitTestCase {

	private const FIXTURE = 'intrapress-fixture/v1';

	/**
	 * Every endpoint with the roles of WordPress it lets through. A new one is missing here, and the
	 * guard is red until somebody has decided who may use it.
	 */
	private const ROLES = array(
		'GET /intrapress/v1/audit-log'               => array( 'administrator' ),
		'GET /intrapress/v1/audit-log/(?P<id>[\d]+)' => array( 'administrator' ),
	);

	public function set_up(): void {
		parent::set_up();
		// A new server, so that the routes of one test do not reach the next.
		$GLOBALS['wp_rest_server'] = null;
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Returns the audit of the plugin, with objects behind its routes.
	 *
	 * @return Rest_Audit
	 */
	private function audit(): Rest_Audit {
		$entry = Log_Data::add(
			array(
				'user_id'    => 1,
				'old_values' => '{"role":"author"}',
			)
		);
		$audit = new Rest_Audit( rest_get_server(), 'intrapress/', array( '/intrapress/v1/audit-log/(?P<id>[\d]+)' => $entry ) );
		$this->assertNotEmpty( $audit->endpoints(), 'A guard without routes sees nothing.' );

		return $audit;
	}

	public function test_the_guard_sees_routes_of_every_version(): void {
		add_action(
			'rest_api_init',
			static function (): void {
				foreach ( array( 'intrapress-fixture/v1', 'intrapress-fixture/v2' ) as $version ) {
					register_rest_route(
						$version,
						'/a',
						array(
							'callback'            => '__return_null',
							'permission_callback' => 'is_user_logged_in',
						)
					);
				}
			}
		);

		$this->assertSame( array( 'GET /intrapress-fixture/v1/a', 'GET /intrapress-fixture/v2/a' ), array_keys( ( new Rest_Audit( rest_get_server(), 'intrapress-fixture/' ) )->endpoints() ) );
	}

	/**
	 * Registers routes in the namespace of the fixture.
	 *
	 * @param array<string, array<string, mixed>> $routes Route to its arguments.
	 * @return Rest_Audit
	 */
	private function fixture( array $routes ): Rest_Audit {
		add_action(
			'rest_api_init',
			static function () use ( $routes ): void {
				foreach ( $routes as $route => $arguments ) {
					register_rest_route( self::FIXTURE, $route, $arguments );
				}
			}
		);

		return new Rest_Audit( rest_get_server(), self::FIXTURE );
	}

	public function test_every_route_is_registered_completely(): void {
		$this->assertSame( array(), $this->audit()->incomplete() );
	}

	public function test_the_guard_sees_incomplete_routes(): void {
		$schema = static fn (): array => array( 'type' => 'object' );
		$audit  = $this->fixture(
			array(
				'/open'   => array(
					array(
						'callback'            => '__return_null',
						'permission_callback' => '__return_true',
					),
					'schema' => $schema,
				),
				'/args'   => array(
					array(
						'callback'            => '__return_null',
						'permission_callback' => 'is_user_logged_in',
						'args'                => array( 'a' => array( 'type' => 'string' ) ),
					),
					'schema' => $schema,
				),
				'/schema' => array(
					'callback'            => '__return_null',
					'permission_callback' => 'is_user_logged_in',
				),
			)
		);

		$this->assertSame(
			array(
				'GET /' . self::FIXTURE . '/open: no check of the permission',
				'GET /' . self::FIXTURE . '/args: a without type or description',
				'GET /' . self::FIXTURE . '/schema: no schema',
			),
			$audit->incomplete()
		);
	}

	public function test_no_route_answers_without_a_login(): void {
		wp_set_current_user( 0 );

		$this->assertSame( array(), $this->audit()->not_refused( 401 ) );
	}

	public function test_the_guard_sees_routes_open_to_visitors(): void {
		wp_set_current_user( 0 );
		$ran   = 0;
		$audit = $this->fixture(
			array(
				'/closed/(?P<id>[\d]+)'   => array(
					'methods'             => 'POST',
					'callback'            => '__return_null',
					'permission_callback' => 'is_user_logged_in',
					'args'                => array(
						'title' => array(
							'type'     => 'string',
							'required' => true,
						),
					),
				),
				'/open/(?P<name>one|two)' => array(
					'methods'             => 'GET, DELETE',
					'callback'            => static function () use ( &$ran ): void {
						++$ran;
					},
					'permission_callback' => '__return_true',
				),
				'/late'                   => array(
					'callback'            => static fn (): WP_Error => new WP_Error( 'late', 'Late', array( 'status' => 401 ) ),
					'permission_callback' => '__return_true',
				),
			)
		);

		$this->assertSame(
			array(
				'GET /' . self::FIXTURE . '/open/(?P<name>one|two): let through',
				'DELETE /' . self::FIXTURE . '/open/(?P<name>one|two): let through',
				'GET /' . self::FIXTURE . '/late: let through',
			),
			$audit->not_refused( 401 )
		);
		$this->assertSame( 0, $ran, 'The probe runs no callback.' );
	}

	/**
	 * Finds endpoints that let somebody through, for each role.
	 *
	 * @param Rest_Audit $audit Audit.
	 * @return array<string, string[]> Endpoint to roles, sorted.
	 */
	private function roles_let_through( Rest_Audit $audit ): array {
		$through = array_fill_keys( array_keys( $audit->endpoints() ), array() );
		foreach ( array( '', ...array_keys( wp_roles()->roles ) ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			foreach ( $audit->not_refused( 403 ) as $breach ) {
				$endpoint = preg_replace( '/: let through$/', '', $breach );
				// Any other status than a refusal stands there as well and matches no endpoint.
				$through[ $endpoint ][] = '' === $role ? 'no role' : $role;
			}
		}
		ksort( $through );

		return $through;
	}

	public function test_each_role_is_let_through_or_refused_as_decided(): void {
		$this->assertSame( self::ROLES, $this->roles_let_through( $this->audit() ) );
	}

	public function test_the_guard_sees_a_route_open_to_other_roles(): void {
		$audit = $this->fixture(
			array(
				'/editors' => array(
					'callback'            => '__return_null',
					'permission_callback' => static fn (): bool => current_user_can( 'edit_others_posts' ),
				),
				'/members' => array(
					'callback'            => '__return_null',
					'permission_callback' => 'is_user_logged_in',
				),
			)
		);

		$this->assertSame(
			array(
				'GET /' . self::FIXTURE . '/editors' => array( 'administrator', 'editor' ),
				'GET /' . self::FIXTURE . '/members' => array( 'no role', 'administrator', 'editor', 'author', 'contributor', 'subscriber' ),
			),
			$this->roles_let_through( $audit )
		);
	}

	public function test_every_answer_is_as_its_schema_says(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( array(), $this->audit()->mismatches() );
	}

	public function test_the_guard_sees_answers_that_differ_from_their_schema(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$route = static fn ( mixed $answer ): array => array(
			array(
				'callback'            => static fn (): mixed => $answer,
				'permission_callback' => 'is_user_logged_in',
			),
			'schema' => static fn (): array => array(
				'type'       => 'object',
				'properties' => array(
					'id'   => array( 'type' => 'integer' ),
					'name' => array( 'type' => 'string' ),
				),
			),
		);
		$good  = array(
			'id'   => 1,
			'name' => 'a',
		);
		$audit = $this->fixture(
			array(
				'/good'    => $route( array( $good ) ),
				'/type'    => $route( array( 'id' => 'x' ) + $good ),
				'/extra'   => $route( array( $good + array( 'secret' => 1 ) ) ),
				'/missing' => $route( array( 'id' => 1 ) ),
				'/empty'   => $route( array() ),
			)
		);

		$this->assertSame(
			array(
				'GET /' . self::FIXTURE . '/type: item[id] is not of type integer.',
				'GET /' . self::FIXTURE . '/extra: secret is not in the schema',
				'GET /' . self::FIXTURE . '/missing: name is missing',
				'GET /' . self::FIXTURE . '/empty: no item to look at',
			),
			$audit->mismatches()
		);
	}

	public function test_no_route_fails_on_malformed_values(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( array(), $this->audit()->crashes() );
	}

	public function test_the_guard_sees_routes_that_fail_on_malformed_values(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$audit = $this->fixture(
			array(
				'/safe'                => array(
					'callback'            => static fn ( WP_REST_Request $request ): string => trim( $request['a'] ),
					'permission_callback' => 'is_user_logged_in',
					'args'                => array(
						'a' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				),
				'/unsafe'              => array(
					'callback'            => static fn ( WP_REST_Request $request ): string => trim( $request['a'] ),
					'permission_callback' => 'is_user_logged_in',
					'args'                => array( 'a' => array() ),
				),
				'/query'               => array(
					'callback'            => static fn ( WP_REST_Request $request ): array => array( $GLOBALS['wpdb']->get_col( "SELECT 1 LIMIT 1 OFFSET {$request['offset']}" ), get_option( 'not_there' ) ),
					'permission_callback' => 'is_user_logged_in',
					'args'                => array(
						'offset' => array(
							'type'    => 'integer',
							'default' => 0,
						),
					),
				),
				'/items/(?P<id>[\d]+)' => array(
					'callback'            => static fn ( WP_REST_Request $request ): int => $request['id'],
					'permission_callback' => 'is_user_logged_in',
				),
			)
		);

		$crashes = $audit->crashes();
		$this->assertContains( 'GET /' . self::FIXTURE . '/unsafe: a, list: TypeError', $crashes );
		$this->assertContains( 'GET /' . self::FIXTURE . '/query: offset, negative: error of the database', $crashes );
		$this->assertContains( 'GET /' . self::FIXTURE . '/items/(?P<id>[\d]+): 99999999999999999999 in the path: TypeError', $crashes );
		$this->assertSame( array(), preg_grep( '#/safe#', $crashes ) );
	}

	public function test_no_route_hides_that_the_database_does_not_answer(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( array(), $this->audit()->silent() );
	}

	public function test_the_guard_sees_a_route_that_hides_an_error_of_the_database(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$count = static fn (): int => (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'audit_log' ) );
		$route = static fn ( callable $callback ): array => array(
			'callback'            => $callback,
			'permission_callback' => 'is_user_logged_in',
		);
		$audit = $this->fixture(
			array(
				'/silent' => $route( $count ),
				'/other'  => $route( '__return_null' ),
				'/honest' => $route(
					static function () use ( $count ): WP_Error {
						$count();
						return new WP_Error( 'broken', 'Broken', array( 'status' => 500 ) );
					}
				),
			)
		);

		$this->assertSame( array( 'GET /' . self::FIXTURE . '/silent: 200' ), $audit->silent() );
	}
}
