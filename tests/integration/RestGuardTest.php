<?php
/**
 * Guards for the REST API.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Tests\Support\Rest_Audit;
use WP_Error;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Holds rules for every route of `intrapress/v1`, read from the server. What the audit does not
 * see stands at `Rest_Audit`.
 *
 * The routes of the fixture break each rule once, so that the guards are known to see a breach
 * while the plugin has few routes or none.
 *
 * @coversNothing
 */
final class RestGuardTest extends WP_UnitTestCase {

	private const FIXTURE = 'intrapress-fixture/v1';

	public function set_up(): void {
		parent::set_up();
		// A new server, so that the routes of one test do not reach the next.
		$GLOBALS['wp_rest_server'] = null;
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	private function audit(): Rest_Audit {
		return new Rest_Audit( rest_get_server(), 'intrapress/v1' );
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

	public function test_no_route_fails_on_malformed_values(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );

		$this->assertSame( array(), $this->audit()->crashes() );
	}

	public function test_the_guard_sees_routes_that_fail_on_malformed_values(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$audit = $this->fixture(
			array(
				'/safe'   => array(
					'callback'            => static fn ( WP_REST_Request $request ): string => trim( $request['a'] ),
					'permission_callback' => 'is_user_logged_in',
					'args'                => array(
						'a' => array(
							'type'    => 'string',
							'default' => '',
						),
					),
				),
				'/unsafe' => array(
					'callback'            => static fn ( WP_REST_Request $request ): string => trim( $request['a'] ),
					'permission_callback' => 'is_user_logged_in',
					'args'                => array( 'a' => array() ),
				),
			)
		);

		$crashes = $audit->crashes();
		$this->assertContains( 'GET /' . self::FIXTURE . '/unsafe: a, list: TypeError', $crashes );
		$this->assertSame( array(), preg_grep( '#/safe#', $crashes ) );
	}
}
