<?php
/**
 * Guards for the REST API.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Database\Schema;
use IntraPress\Locations\Field;
use IntraPress\Locations\Post_Type;
use IntraPress\News\Channels;
use IntraPress\News\Details;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\News;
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
	 * Every endpoint with the roles it lets through, each granted where the objects behind the routes are. A new endpoint is missing here,
	 * and the guard is red until somebody has decided who may use it.
	 */
	private const ROLES = array(
		'DELETE /intrapress/v1/assignments/(?P<id>[\d]+)'  => array( 'human_resources', 'administrator' ),
		'DELETE /intrapress/v1/channels/(?P<id>[\d]+)'     => array( 'administrator' ),
		'DELETE /intrapress/v1/confirmations/(?P<id>[\d]+)' => array( 'head_of_department', 'administrator' ),
		'DELETE /intrapress/v1/departments/(?P<id>[\d]+)'  => array( 'administrator' ),
		'DELETE /intrapress/v1/grants/(?P<id>[\d]+)'       => array( 'head_of_department', 'administrator' ),
		'DELETE /intrapress/v1/info-pages/(?P<id>[\d]+)'   => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'DELETE /intrapress/v1/info-pages/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)' => array(),
		'DELETE /intrapress/v1/locations/(?P<id>[\d]+)'    => array( 'administrator' ),
		// WordPress lets nobody delete a single revision.
		'DELETE /intrapress/v1/locations/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)' => array(),
		'DELETE /intrapress/v1/news/(?P<id>[\d]+)'         => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'DELETE /intrapress/v1/news/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)' => array(),
		'DELETE /intrapress/v1/positions/(?P<id>[\d]+)'    => array( 'administrator' ),
		'DELETE /intrapress/v1/regions/(?P<id>[\d]+)'      => array( 'administrator' ),
		// Those of others. That everybody may read their own holds AssignmentsControllerTest, and what heads get AssignmentListsTest.
		'GET /intrapress/v1/assignments'                   => array( 'team_lead', 'head_of_department', 'human_resources', 'administrator' ),
		'GET /intrapress/v1/assignments/(?P<id>[\d]+)'     => array( 'team_lead', 'head_of_department', 'human_resources', 'administrator' ),
		'GET /intrapress/v1/audit-log'                     => array( 'auditor', 'administrator' ),
		'GET /intrapress/v1/audit-log/(?P<id>[\d]+)'       => array( 'auditor', 'administrator' ),
		// Everybody reads the names of the channels.
		'GET /intrapress/v1/channels'                      => array( 'editor', 'team_lead', 'head_of_department', 'head_of_location', 'human_resources', 'auditor', 'administrator' ),
		'GET /intrapress/v1/channels/(?P<id>[\d]+)'        => array( 'editor', 'team_lead', 'head_of_department', 'head_of_location', 'human_resources', 'auditor', 'administrator' ),
		'GET /intrapress/v1/confirmations'                 => array( 'administrator' ),
		'GET /intrapress/v1/confirmations/(?P<id>[\d]+)'   => array( 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/departments'                   => array( 'human_resources', 'auditor', 'administrator' ),
		'GET /intrapress/v1/departments/(?P<id>[\d]+)'     => array( 'head_of_department', 'human_resources', 'auditor', 'administrator' ),
		// Of everything. That heads read what is in their area, and everybody their own, holds RolesControllerTest.
		'GET /intrapress/v1/grants'                        => array( 'administrator' ),
		'GET /intrapress/v1/grants/(?P<id>[\d]+)'          => array( 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/info-page-areas'               => array( 'editor', 'team_lead', 'head_of_department', 'head_of_location', 'human_resources', 'auditor', 'administrator' ),
		'GET /intrapress/v1/info-page-places'              => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/info-pages'                    => array( 'editor', 'team_lead', 'head_of_department', 'head_of_location', 'human_resources', 'auditor', 'administrator' ),
		'GET /intrapress/v1/info-pages/(?P<id>[\d]+)'      => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/info-pages/(?P<id>[\d]+)/autosaves' => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/info-pages/(?P<parent>[\d]+)/autosaves/(?P<id>[\d]+)' => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/info-pages/(?P<parent>[\d]+)/revisions' => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/info-pages/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)' => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/locations'                     => array( 'human_resources', 'auditor', 'administrator' ),
		'GET /intrapress/v1/locations/(?P<id>[\d]+)'       => array( 'head_of_location', 'human_resources', 'auditor', 'administrator' ),
		'GET /intrapress/v1/locations/(?P<parent>[\d]+)/revisions' => array( 'head_of_location', 'administrator' ),
		'GET /intrapress/v1/locations/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)' => array( 'head_of_location', 'administrator' ),
		// Everybody gets the items meant for them. Who gets which holds LeakTest.
		'GET /intrapress/v1/news'                          => array( 'editor', 'team_lead', 'head_of_department', 'head_of_location', 'human_resources', 'auditor', 'administrator' ),
		'GET /intrapress/v1/news/(?P<id>[\d]+)'            => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/news/(?P<id>[\d]+)/autosaves'  => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/news/(?P<parent>[\d]+)/autosaves/(?P<id>[\d]+)' => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/news/(?P<parent>[\d]+)/revisions' => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/news/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)' => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'GET /intrapress/v1/positions'                     => array( 'human_resources', 'auditor', 'administrator' ),
		'GET /intrapress/v1/positions/(?P<id>[\d]+)'       => array( 'human_resources', 'auditor', 'administrator' ),
		'GET /intrapress/v1/regions'                       => array( 'human_resources', 'auditor', 'administrator' ),
		'GET /intrapress/v1/regions/(?P<id>[\d]+)'         => array( 'human_resources', 'auditor', 'administrator' ),
		'PATCH /intrapress/v1/assignments/(?P<id>[\d]+)'   => array( 'team_lead', 'head_of_department', 'human_resources', 'administrator' ),
		'PATCH /intrapress/v1/channels/(?P<id>[\d]+)'      => array( 'administrator' ),
		'PATCH /intrapress/v1/confirmations/(?P<id>[\d]+)' => array( 'head_of_department', 'administrator' ),
		'PATCH /intrapress/v1/departments/(?P<id>[\d]+)'   => array( 'head_of_department', 'administrator' ),
		'PATCH /intrapress/v1/grants/(?P<id>[\d]+)'        => array( 'head_of_department', 'administrator' ),
		'PATCH /intrapress/v1/info-pages/(?P<id>[\d]+)'    => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'PATCH /intrapress/v1/locations/(?P<id>[\d]+)'     => array( 'head_of_location', 'administrator' ),
		'PATCH /intrapress/v1/news/(?P<id>[\d]+)'          => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'PATCH /intrapress/v1/positions/(?P<id>[\d]+)'     => array( 'administrator' ),
		'PATCH /intrapress/v1/regions/(?P<id>[\d]+)'       => array( 'administrator' ),
		'POST /intrapress/v1/assignments'                  => array( 'human_resources', 'administrator' ),
		'POST /intrapress/v1/assignments/(?P<id>[\d]+)'    => array( 'team_lead', 'head_of_department', 'human_resources', 'administrator' ),
		'POST /intrapress/v1/audience-reach'               => array( 'editor', 'team_lead', 'head_of_department', 'human_resources', 'administrator' ),
		'POST /intrapress/v1/channels'                     => array( 'administrator' ),
		'POST /intrapress/v1/channels/(?P<id>[\d]+)'       => array( 'administrator' ),
		'POST /intrapress/v1/confirmations/(?P<id>[\d]+)'  => array( 'head_of_department', 'administrator' ),
		'POST /intrapress/v1/departments'                  => array( 'administrator' ),
		'POST /intrapress/v1/departments/(?P<id>[\d]+)'    => array( 'head_of_department', 'administrator' ),
		'POST /intrapress/v1/grants'                       => array( 'administrator' ),
		'POST /intrapress/v1/grants/(?P<id>[\d]+)'         => array( 'head_of_department', 'administrator' ),
		'POST /intrapress/v1/info-page-audience'           => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'POST /intrapress/v1/info-pages'                   => array( 'editor', 'team_lead', 'head_of_department', 'head_of_location', 'human_resources', 'administrator' ),
		'POST /intrapress/v1/info-pages/(?P<id>[\d]+)'     => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'POST /intrapress/v1/info-pages/(?P<id>[\d]+)/autosaves' => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'POST /intrapress/v1/locations'                    => array( 'administrator' ),
		'POST /intrapress/v1/locations/(?P<id>[\d]+)'      => array( 'head_of_location', 'administrator' ),
		'POST /intrapress/v1/news'                         => array( 'editor', 'team_lead', 'head_of_department', 'head_of_location', 'human_resources', 'administrator' ),
		'POST /intrapress/v1/news/(?P<id>[\d]+)'           => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'POST /intrapress/v1/news/(?P<id>[\d]+)/autosaves' => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'POST /intrapress/v1/positions'                    => array( 'administrator' ),
		'POST /intrapress/v1/positions/(?P<id>[\d]+)'      => array( 'administrator' ),
		'POST /intrapress/v1/regions'                      => array( 'administrator' ),
		'POST /intrapress/v1/regions/(?P<id>[\d]+)'        => array( 'administrator' ),
		'PUT /intrapress/v1/assignments/(?P<id>[\d]+)'     => array( 'team_lead', 'head_of_department', 'human_resources', 'administrator' ),
		'PUT /intrapress/v1/channels/(?P<id>[\d]+)'        => array( 'administrator' ),
		'PUT /intrapress/v1/confirmations/(?P<id>[\d]+)'   => array( 'head_of_department', 'administrator' ),
		'PUT /intrapress/v1/departments/(?P<id>[\d]+)'     => array( 'head_of_department', 'administrator' ),
		'PUT /intrapress/v1/grants/(?P<id>[\d]+)'          => array( 'head_of_department', 'administrator' ),
		'PUT /intrapress/v1/info-pages/(?P<id>[\d]+)'      => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'PUT /intrapress/v1/locations/(?P<id>[\d]+)'       => array( 'head_of_location', 'administrator' ),
		'PUT /intrapress/v1/news/(?P<id>[\d]+)'            => array( 'editor', 'team_lead', 'head_of_department', 'administrator' ),
		'PUT /intrapress/v1/positions/(?P<id>[\d]+)'       => array( 'administrator' ),
		'PUT /intrapress/v1/regions/(?P<id>[\d]+)'         => array( 'administrator' ),
	);

	/**
	 * Areas of the objects behind the routes, by the kind of area.
	 *
	 * @var array<string, Scope[]>
	 */
	private array $areas = array();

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
	 * @param bool $in_use Whether somebody is assigned to them, so that they cannot be deleted.
	 * @return Rest_Audit
	 */
	private function audit( bool $in_use = false ): Rest_Audit {
		$entry    = Log_Data::add(
			array(
				'user_id'    => 1,
				'old_values' => '{"role":"author"}',
			)
		);
		$location = Locations::add( array( Field::Country->value => 'DE' ) );
		$region   = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
		wp_set_object_terms( $location, array( $region ), Post_Type::REGION );
		$revision = wp_save_post_revision( $location );
		$position = Departments::add_position();
		// With a department above it, so that no field is empty.
		$department = Departments::add( 'Field Sales', Departments::add(), array( 'locations' => array( $location ) ) );
		$place      = array( Departments::add( 'IT' ), Locations::add() );
		$assignment = Assignments::add(
			1,
			array(
				'department' => $place[0],
				'location'   => $place[1],
				'position'   => Departments::add_position( 'Deputy', 'team_lead' ),
				'main_task'  => true,
				'last_day'   => '2199-12-31',
			)
		);
		$grant      = Grants::add( Grants::person(), 'editor', Scope::team( ...$place ), '2020-01-01', '2199-12-31' );
		// In the name of a team for that team, so that the area of each role counts.
		$item    = News::add( "department-$place[0]-location-$place[1]", array( "department-$place[0]-location-$place[1]" ), array( 'post_author' => 1 ), new Details( true, true, '2199-12-31 22:59:00' ) );
		$channel = self::factory()->term->create( array( 'taxonomy' => Channels::NAME, 'description' => 'Note' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One channel.
		wp_set_object_terms( $item, array( $channel ), Channels::NAME );
		$version = (int) array_key_first( wp_get_post_revisions( $item ) );
		// With another one above it, so that no field is empty.
		$above         = Info_Pages::add( "department-$place[0]-location-$place[1]", array( "department-$place[0]-location-$place[1]" ) );
		$page          = Info_Pages::add( "department-$place[0]-location-$place[1]", array( "department-$place[0]-location-$place[1]" ), array( 'post_author' => 1, 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$page_version  = (int) array_key_first( wp_get_post_revisions( $page ) );
		$page_autosave = _wp_put_post_revision( array( 'post_title' => 'Later' ) + get_post( $page, ARRAY_A ), true );
		$autosave      = _wp_put_post_revision( array( 'post_title' => 'Later' ) + get_post( $item, ARRAY_A ), true );
		if ( $in_use ) {
			Locations::assign( $location );
			Departments::assign( $department, $position );
		}
		$this->areas = array(
			'organization' => array( Scope::organization() ),
			'location'     => array( Scope::location( $location ) ),
			'department'   => array( Scope::department( $department ), Scope::department( $place[0] ) ),
			'team'         => array( Scope::team( ...$place ) ),
		);
		$audit       = new Rest_Audit(
			rest_get_server(),
			'intrapress/',
			array(
				'/intrapress/v1/assignments/(?P<id>[\d]+)' => array( 'id' => $assignment->id ),
				'/intrapress/v1/audience-reach'            => array(
					'audience' => array(
						array(
							'type'       => 'place',
							'department' => $place[0],
							'location'   => $place[1],
						),
					),
				),
				'/intrapress/v1/audit-log/(?P<id>[\d]+)'   => array( 'id' => $entry ),
				'/intrapress/v1/channels/(?P<id>[\d]+)'    => array( 'id' => $channel ),
				'/intrapress/v1/confirmations/(?P<id>[\d]+)' => array( 'id' => $assignment->id ),
				'/intrapress/v1/grants/(?P<id>[\d]+)'      => array( 'id' => $grant->id ),
				'/intrapress/v1/locations/(?P<id>[\d]+)'   => array( 'id' => $location ),
				'/intrapress/v1/locations/(?P<parent>[\d]+)/revisions' => array( 'parent' => $location ),
				'/intrapress/v1/locations/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)' => array(
					'parent' => $location,
					'id'     => $revision,
				),
				'/intrapress/v1/regions/(?P<id>[\d]+)'     => array( 'id' => $region ),
				'/intrapress/v1/departments/(?P<id>[\d]+)' => array( 'id' => $department ),
				'/intrapress/v1/info-page-audience'        => array( 'area' => "department-$place[0]-location-$place[1]" ),
				'/intrapress/v1/info-page-places'          => array( 'area' => "department-$place[0]-location-$place[1]" ),
				'/intrapress/v1/info-pages/(?P<id>[\d]+)'  => array( 'id' => $page ),
				'/intrapress/v1/info-pages/(?P<id>[\d]+)/autosaves' => array( 'id' => $page ),
				'/intrapress/v1/info-pages/(?P<parent>[\d]+)/autosaves/(?P<id>[\d]+)' => array(
					'parent' => $page,
					'id'     => $page_autosave,
				),
				'/intrapress/v1/info-pages/(?P<parent>[\d]+)/revisions' => array( 'parent' => $page ),
				'/intrapress/v1/info-pages/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)' => array(
					'parent' => $page,
					'id'     => $page_version,
				),
				'/intrapress/v1/news/(?P<id>[\d]+)'        => array( 'id' => $item ),
				'/intrapress/v1/news/(?P<id>[\d]+)/autosaves' => array( 'id' => $item ),
				'/intrapress/v1/news/(?P<parent>[\d]+)/autosaves/(?P<id>[\d]+)' => array(
					'parent' => $item,
					'id'     => $autosave,
				),
				'/intrapress/v1/news/(?P<parent>[\d]+)/revisions' => array( 'parent' => $item ),
				'/intrapress/v1/news/(?P<parent>[\d]+)/revisions/(?P<id>[\d]+)' => array(
					'parent' => $item,
					'id'     => $version,
				),
				'/intrapress/v1/positions/(?P<id>[\d]+)'   => array( 'id' => $position ),
			)
		);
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
	 * Returns whether the objects are in use.
	 *
	 * @return array<string, array{bool}>
	 */
	public function data_in_use(): array {
		return array(
			'not in use' => array( false ),
			'in use'     => array( true ),
		);
	}

	/**
	 * What is in use cannot be deleted, and only those with the right may learn that reason.
	 *
	 * @dataProvider data_in_use
	 *
	 * @param bool $in_use Whether the objects are in use.
	 */
	public function test_no_refusal_tells_what_exists( bool $in_use ): void {
		$audit = $this->audit( $in_use );
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'editor' ) ), Grants::person( 'head_of_location', Scope::location( Locations::add() ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertSame( array(), $audit->tell_what_exists() );
		}
	}

	public function test_the_guard_sees_a_refusal_that_tells_what_exists(): void {
		wp_set_current_user( 0 );
		$route = static fn ( callable $check ): array => array(
			'callback'            => '__return_null',
			'permission_callback' => $check,
		);
		$audit = $this->fixture(
			array(
				'/tells/(?P<id>[\d]+)' => $route( static fn ( WP_REST_Request $request ): bool|WP_Error => '1' === $request['id'] ? false : new WP_Error( 'missing', 'Missing', array( 'status' => 404 ) ) ),
				'/quiet/(?P<id>[\d]+)' => $route( '__return_false' ),
			)
		);

		$this->assertSame( array( 'GET /' . self::FIXTURE . '/tells/(?P<id>[\d]+): id, 401 and 404' ), $audit->tell_what_exists() );
	}

	/**
	 * Finds endpoints that let somebody through.
	 *
	 * @param Rest_Audit         $audit  Audit.
	 * @param array<string, int> $people Names, such as those of their roles, to IDs.
	 * @return array<string, string[]> Endpoint to names, sorted.
	 */
	private function let_through( Rest_Audit $audit, array $people ): array {
		$through = array_fill_keys( array_keys( $audit->endpoints() ), array() );
		foreach ( $people as $name => $user_id ) {
			wp_set_current_user( $user_id );
			foreach ( $audit->not_refused( 403 ) as $breach ) {
				// For whom a content is not meant, it does not exist. That the answer is the same then holds `tell_what_exists()`.
				if ( 1 === preg_match( '#/(news|info-pages)/.+: 404$#', $breach ) ) {
					continue;
				}
				// What is in use because of the roles granted there is refused after the rights were checked.
				$endpoint = preg_replace( '/: (let through|409)$/', '', $breach );
				// Any other status than a refusal stands there as well and matches no endpoint.
				$through[ $endpoint ][] = $name;
			}
		}
		ksort( $through );

		return $through;
	}

	/**
	 * Returns a person for each role of WordPress, and one without.
	 *
	 * @return array<string, int>
	 */
	private function people_of_wordpress(): array {
		$people = array( 'no role' => self::factory()->user->create( array( 'role' => '' ) ) );
		foreach ( array_keys( wp_roles()->roles ) as $role ) {
			$people[ $role ] = self::factory()->user->create( array( 'role' => $role ) );
		}

		return $people;
	}

	/**
	 * Returns a person for each role that can be granted.
	 *
	 * @param array<string, Scope[]> $areas Areas by kind. A role is granted in all it can have.
	 * @return array<string, int>
	 */
	private function people( array $areas ): array {
		$people = array();
		foreach ( Roles::all() as $key => $role ) {
			$user_id = Grants::person();
			foreach ( array_merge( array(), ...array_values( $areas ) ) as $area ) {
				if ( $role->fits( $area ) ) {
					Grants::add( $user_id, $key, $area );
					$people[ $key ] = $user_id;
				}
			}
		}

		return $people;
	}

	public function test_each_role_is_let_through_or_refused_as_decided(): void {
		$audit  = $this->audit();
		$people = $this->people( $this->areas );
		$this->assertSame( array( 'editor', 'team_lead', 'head_of_department', 'head_of_location', 'human_resources', 'auditor', 'administrator' ), array_keys( $people ), 'Each role that can be granted.' );

		$this->assertSame( self::ROLES, $this->let_through( $audit, $people ) );
	}

	public function test_nobody_is_let_through_without_a_role_there(): void {
		$audit     = $this->audit();
		$elsewhere = array( Departments::add( 'Elsewhere' ), Locations::add() );
		$people    = $this->people(
			array(
				array( Scope::location( $elsewhere[1] ), Scope::department( $elsewhere[0] ), Scope::team( ...$elsewhere ) ),
			)
		);
		$this->assertSame( array( 'editor', 'team_lead', 'head_of_department', 'head_of_location' ), array_keys( $people ) );

		// Also not the administrator of WordPress.
		$people += $this->people_of_wordpress();
		// Heads get the list of assignments in their own area, which has nothing of the objects here. So do all with the news, and whoever writes them somewhere can add one.
		$expected                                       = array_fill_keys( array_keys( self::ROLES ), array() );
		$expected['GET /intrapress/v1/assignments']     = array( 'team_lead', 'head_of_department' );
		$everybody                                      = array( 'editor', 'team_lead', 'head_of_department', 'head_of_location', 'administrator', 'author', 'contributor', 'subscriber' );
		$expected['GET /intrapress/v1/news']            = $everybody;
		$expected['GET /intrapress/v1/info-pages']      = $everybody;
		$expected['GET /intrapress/v1/info-page-areas'] = $everybody;
		$expected['GET /intrapress/v1/channels']        = $everybody;
		$expected['GET /intrapress/v1/channels/(?P<id>[\d]+)'] = $everybody;
		$expected['POST /intrapress/v1/info-pages']            = array( 'editor', 'team_lead', 'head_of_department', 'head_of_location' );
		$expected['POST /intrapress/v1/news']                  = array( 'editor', 'team_lead', 'head_of_department', 'head_of_location' );
		$this->assertSame( $expected, $this->let_through( $audit, $people ) );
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
			$this->let_through( $audit, $this->people_of_wordpress() )
		);
	}

	public function test_every_answer_is_as_its_schema_says(): void {
		wp_set_current_user( Grants::administrator() );

		$this->assertSame( array(), $this->audit()->mismatches() );
	}

	public function test_the_guard_sees_answers_that_differ_from_their_schema(): void {
		wp_set_current_user( Grants::administrator() );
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

	public function test_the_guard_looks_at_every_context(): void {
		wp_set_current_user( Grants::administrator() );
		$audit = $this->fixture(
			array(
				'/contexts' => array(
					array(
						'callback'            => static fn (): array => array( 'id' => 1 ),
						'permission_callback' => 'is_user_logged_in',
						'args'                => array( 'context' => array( 'enum' => array( 'view', 'edit' ) ) ),
					),
					'schema' => static fn (): array => array(
						'type'       => 'object',
						'properties' => array(
							'id'  => array( 'type' => 'integer' ),
							'raw' => array(
								'type'    => 'string',
								'context' => array( 'edit' ),
							),
						),
					),
				),
			)
		);

		$this->assertSame( array( 'GET /' . self::FIXTURE . '/contexts (edit): raw is missing' ), $audit->mismatches() );
	}

	public function test_the_guard_takes_back_what_a_request_changes(): void {
		wp_set_current_user( Grants::administrator() );
		$post_id = self::factory()->post->create();
		$seen    = 0;
		$audit   = $this->fixture(
			array(
				'/delete' => array(
					'methods'             => 'DELETE',
					'callback'            => static function () use ( $post_id, &$seen ): void {
						$seen += false === wp_delete_post( $post_id, true ) || null === get_post( $post_id ) ? 1 : 0;
					},
					'permission_callback' => 'is_user_logged_in',
					'args'                => array( 'a' => array( 'type' => 'string' ) ),
				),
			)
		);

		$audit->crashes();
		$this->assertGreaterThan( 1, $seen );
		$this->assertNotNull( get_post( $post_id ) );
	}

	public function test_no_route_fails_on_malformed_values(): void {
		wp_set_current_user( Grants::administrator() );

		$this->assertSame( array(), $this->audit()->crashes() );
	}

	public function test_the_guard_sees_routes_that_fail_on_malformed_values(): void {
		wp_set_current_user( Grants::administrator() );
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
		$this->assertContains( 'GET /' . self::FIXTURE . '/items/(?P<id>[\d]+): 99999999999999999999 as id in the path: TypeError', $crashes );
		$this->assertSame( array(), preg_grep( '#/safe#', $crashes ) );
	}

	public function test_no_route_hides_that_the_database_does_not_answer(): void {
		wp_set_current_user( Grants::administrator() );

		$this->assertSame( array(), $this->audit()->silent() );
	}

	public function test_the_guard_sees_a_route_that_hides_an_error_of_the_database(): void {
		wp_set_current_user( Grants::administrator() );
		$count = static fn (): int => (int) $GLOBALS['wpdb']->get_var( 'SELECT COUNT(*) FROM ' . Schema::table( 'audit_log' ) );
		$route = static fn ( callable $callback ): array => array(
			'callback'            => $callback,
			'permission_callback' => 'is_user_logged_in',
		);
		$audit = $this->fixture(
			array(
				'/silent' => $route( $count ),
				'/other'  => $route( '__return_null' ),
				'/whole'  => $route(
					static function () use ( $count ): array {
						$count();
						return array( array( 'id' => 1 ) );
					}
				),
				'/honest' => $route(
					static function () use ( $count ): WP_Error {
						$count();
						return new WP_Error( 'broken', 'Broken', array( 'status' => 500 ) );
					}
				),
			)
		);

		$this->assertSame( array( 'GET /' . self::FIXTURE . '/silent, rights known: 200', 'GET /' . self::FIXTURE . '/silent, rights not known: 200' ), $audit->silent() );
	}
}
