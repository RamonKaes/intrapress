<?php
/**
 * Tests of the field for the audience: REST API, block editor and classic editor.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Audience_Box;
use IntraPress\Admin\Content_Form;
use IntraPress\Admin\Audience_Choices;
use IntraPress\Admin\Audience_Panel;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Field;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use IntraPress\Organization\Archive;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use IntraPress\REST\Audience_Reach_Controller;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Meanwhile;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Holds that every way to choose an audience ends at the same check, and that nobody is offered or told of more than their areas.
 *
 * @covers \IntraPress\Audience\Field
 * @covers \IntraPress\REST\Audience_Reach_Controller
 * @covers \IntraPress\Admin\Audience_Choices
 * @covers \IntraPress\Admin\Audience_Panel
 * @covers \IntraPress\Admin\Audience_Box
 * @covers \IntraPress\Admin\Content_Form
 */
final class AudienceFieldTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		Notices::register();
		$GLOBALS['wp_rest_server'] = null;
	}

	public function tear_down(): void {
		Notices::unregister();
		$GLOBALS['wp_rest_server'] = null;
		unset( $_GET['intrapress_audience_refused'], $GLOBALS['post'], $GLOBALS['wp_scripts'] );
		$_POST = array();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Logs in somebody who may edit the contents, with a role in the intranet.
	 *
	 * @param string     $role  Key of the role, or empty for none.
	 * @param Scope|null $scope Area, or null for the whole organization.
	 * @return int ID.
	 */
	private function log_in( string $role = 'editor', ?Scope $scope = null ): int {
		$user_id = Grants::person( $role, $scope, array( 'role' => 'editor' ) );
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Sends a request.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $values Values.
	 * @return WP_REST_Response
	 */
	private function send( string $method, string $route, array $values = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		if ( 'GET' === $method ) {
			$request->set_query_params( $values );
		} else {
			$request->set_header( 'Content-Type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $values ) );
		}

		return rest_do_request( $request );
	}

	public function test_the_rest_api_stores_and_returns_the_rules(): void {
		$this->log_in();
		$sales   = Departments::add( 'Sales' );
		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$created = $this->send(
			'POST',
			'/wp/v2/notices',
			array(
				'title'    => 'Trade fair',
				'status'   => 'publish',
				'audience' => array(
					array(
						'type'       => 'place',
						'department' => $sales,
						'location'   => $hamburg,
					),
					array( 'type' => 'organization' ),
				),
			)
		);
		$this->assertSame( 201, $created->get_status(), (string) wp_json_encode( $created->get_data() ) );
		$id    = $created->get_data()['id'];
		$rules = array(
			array(
				'type'            => 'place',
				'department'      => $sales,
				'sub_departments' => true,
				'location'        => $hamburg,
				'region'          => 0,
				'position'        => 0,
				'committee'       => 0,
				'label'           => 'Sales with sub-departments, Hamburg',
				'text'            => 'Sales with sub-departments at Hamburg',
			),
			array(
				'type'            => 'organization',
				'department'      => 0,
				'sub_departments' => false,
				'location'        => 0,
				'region'          => 0,
				'position'        => 0,
				'committee'       => 0,
				'label'           => 'The whole organization',
				'text'            => 'The whole organization',
			),
		);
		$this->assertSame( $rules, $created->get_data()['audience'] );
		$this->assertSame( array( "departments-$sales-location-$hamburg", 'organization' ), Notices::keys( $id ) );
		$this->assertSame( $rules, $this->send( 'GET', "/wp/v2/notices/$id", array( 'context' => 'edit' ) )->get_data()['audience'] );

		// What was read can be sent back, and a content that is saved without the field keeps its rules.
		$this->assertSame( $rules, $this->send( 'POST', "/wp/v2/notices/$id", array( 'audience' => $rules ) )->get_data()['audience'] );
		$this->assertSame( $rules, $this->send( 'POST', "/wp/v2/notices/$id", array( 'title' => 'Fair' ) )->get_data()['audience'] );
		$this->assertSame( $rules, $this->send( 'POST', "/wp/v2/notices/$id", array( 'audience' => null ) )->get_data()['audience'] );
		$this->assertSame( array(), $this->send( 'POST', "/wp/v2/notices/$id", array( 'audience' => array() ) )->get_data()['audience'] );
	}

	public function test_readers_do_not_learn_who_else_gets_a_content(): void {
		$id     = Notices::add( array( 'organization' ) );
		$reader = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		Assignments::add( $reader, array( 'location' => Locations::add() ) );
		wp_set_current_user( $reader );
		$this->assertArrayNotHasKey( 'audience', $this->send( 'GET', "/wp/v2/notices/$id" )->get_data() );
		$this->assertArrayNotHasKey( 'audience', $this->send( 'GET', '/wp/v2/notices' )->get_data()[0] );
		$this->assertSame( 403, $this->send( 'GET', "/wp/v2/notices/$id", array( 'context' => 'edit' ) )->get_status() );
		$this->assertArrayNotHasKey( 'intrapress_audience', $this->send( 'GET', "/wp/v2/notices/$id" )->get_data(), 'Nor as a taxonomy.' );
		$this->assertNotContains( 'intrapress_audience', array_keys( $this->send( 'GET', '/wp/v2/taxonomies' )->get_data() ) );
	}

	public function test_a_refused_rule_keeps_the_whole_content_from_being_saved(): void {
		$sales = Departments::add( 'Sales' );
		$it    = Departments::add( 'IT' );
		$this->log_in( 'head_of_department', Scope::department( $sales ) );
		$rule    = static fn ( int $department ): array => array(
			'type'       => 'place',
			'department' => $department,
		);
		$before  = (int) wp_count_posts( Notices::TYPE )->publish;
		$refused = $this->send(
			'POST',
			'/wp/v2/notices',
			array(
				'title'    => 'For IT',
				'status'   => 'publish',
				'audience' => array( $rule( $sales ), $rule( $it ) ),
			)
		);
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( 'intrapress_audience_refused', $refused->get_data()['code'] );
		$this->assertSame( 'Rule 2 of the audience: You are not allowed to write to everybody this rule reaches.', $refused->get_data()['message'] );
		$this->assertSame( array( 'audience[1]' ), array_keys( $refused->get_data()['data']['params'] ) );
		wp_cache_flush();
		$this->assertSame( $before, (int) wp_count_posts( Notices::TYPE )->publish );

		$id      = Notices::add( array( "departments-$sales" ), array( 'post_title' => 'Old' ) );
		$refused = $this->send(
			'POST',
			"/wp/v2/notices/$id",
			array(
				'title'    => 'New',
				'audience' => array( $rule( $sales ), $rule( $sales ), $rule( $it ) ),
			)
		);
		$this->assertSame( 403, $refused->get_status() );
		$this->assertSame( array( 'audience[2]' ), array_keys( $refused->get_data()['data']['params'] ), 'The place in what was sent, also if a rule is there twice.' );
		$this->assertSame( 'Old', get_post( $id )->post_title );
		$this->assertSame( array( "departments-$sales" ), Notices::keys( $id ) );
	}

	/**
	 * Returns values that are no rule.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function data_no_rules(): array {
		return array(
			'no list'                     => array( 'organization' ),
			'no kind'                     => array( array( array( 'department' => 1 ) ) ),
			'an unknown kind'             => array( array( array( 'type' => 'everybody' ) ) ),
			'a place that says nothing'   => array( array( array( 'type' => 'place' ) ) ),
			'a negative number'           => array(
				array(
					array(
						'type'       => 'place',
						'department' => -1,
					),
				),
			),
			'a word'                      => array(
				array(
					array(
						'type'       => 'place',
						'department' => 'all',
					),
				),
			),
			'an unknown part'             => array(
				array(
					array(
						'type'       => 'place',
						'department' => 1,
						'project'    => 5,
					),
				),
			),
			'more than the organization'  => array(
				array(
					array(
						'type'       => 'organization',
						'department' => 1,
					),
				),
			),
			'location and region'         => array(
				array(
					array(
						'type'     => 'place',
						'location' => 1,
						'region'   => 1,
					),
				),
			),
			'a place with a committee'    => array(
				array(
					array(
						'type'       => 'place',
						'department' => 1,
						'committee'  => 1,
					),
				),
			),
			'a committee with a location' => array(
				array(
					array(
						'type'      => 'committee',
						'committee' => 1,
						'location'  => 1,
					),
				),
			),
			'a committee'                 => array(
				array(
					array(
						'type'      => 'committee',
						'committee' => 1,
					),
				),
			),
			'too many'                    => array( array_fill( 0, 51, array( 'type' => 'organization' ) ) ),
		);
	}

	/**
	 * A part that got lost would open the content to more people than was said.
	 *
	 * @dataProvider data_no_rules
	 *
	 * @param mixed $audience Value.
	 */
	public function test_what_is_no_rule_is_refused_and_not_mended( mixed $audience ): void {
		$this->log_in();
		$id       = Notices::add( array( 'organization' ) );
		$response = $this->send( 'POST', "/wp/v2/notices/$id", compact( 'audience' ) );
		$this->assertContains( $response->get_status(), array( 400, 403 ), (string) wp_json_encode( $response->get_data() ) );
		$this->assertSame( array( 'organization' ), Notices::keys( $id ) );
		$this->assertContains( $this->send( 'POST', '/intrapress/v1/audience-reach', compact( 'audience' ) )->get_status(), array( 200 === $response->get_status() ? 200 : 400, 403 ) );
	}

	public function test_an_audience_that_cannot_be_read_is_not_shown_as_none(): void {
		global $wpdb;
		$id = Notices::add( array( 'organization' ) );
		wp_cache_flush();
		$suppress = $wpdb->suppress_errors();
		$break    = Table_Audit::breaks_terms_of( Audiences::TAXONOMY );
		add_filter( 'query', $break );
		$this->assertNull( Field::get( array( 'id' => $id ) ) );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		$this->assertCount( 1, Field::get( array( 'id' => $id ) ) );
	}

	/**
	 * The REST API refuses most of it by the schema, but others may call this as well.
	 */
	public function test_a_rule_with_a_wrong_part_is_none_without_the_schema_too(): void {
		foreach ( array( '1.5', 'x', -1, array( 1 ) ) as $value ) {
			$this->assertInstanceOf(
				WP_Error::class,
				Field::parse(
					array(
						array(
							'type'       => 'place',
							'department' => 1,
							'location'   => $value,
						),
					)
				),
				(string) wp_json_encode( $value )
			);
		}
		$this->assertInstanceOf(
			WP_Error::class,
			Field::parse(
				array(
					array(
						'type'      => 'committee',
						'committee' => 1,
						'location'  => 1,
					),
				)
			)
		);
	}

	/**
	 * Something can change between the check of a request and the moment at which the rules are stored.
	 */
	public function test_what_goes_wrong_while_storing_is_an_error_of_the_request(): void {
		global $wpdb;
		$this->log_in();
		$id       = Notices::add( array(), array( 'post_title' => 'Before' ) );
		$rules    = array( array( 'type' => 'organization' ) );
		$break    = static function ( int $time ): callable {
			$seen = 0;
			return static function ( string $query ) use ( $time, &$seen ): string {
				return str_contains( $query, 'SELECT term.slug FROM' ) && ++$seen === $time ? 'SELECT NOTHING FROM' : $query;
			};
		};
		$suppress = $wpdb->suppress_errors();
		// Before the content is stored and again under the lock, first the rules it has and then its sender. Without the sender nobody knows whether somebody may.
		foreach ( array(
			1 => array( 'Before', 'intrapress_audience_unreadable' ),
			2 => array( 'Before', 'intrapress_audience_refused' ),
			3 => array( 'After', 'intrapress_audience_unreadable' ),
			4 => array( 'After', 'intrapress_audience_refused' ),
		) as $time => list( $title, $code ) ) {
			wp_update_post(
				array(
					'ID'         => $id,
					'post_title' => 'Before',
				)
			);
			$filter = $break( $time );
			add_filter( 'query', $filter );
			$response = $this->send(
				'POST',
				"/wp/v2/notices/$id",
				array(
					'title'    => 'After',
					'audience' => $rules,
				)
			);
			remove_filter( 'query', $filter );
			$this->assertSame( $code, $response->get_data()['code'] ?? '' );
			$this->assertSame( $title, get_post( $id )->post_title );
			$this->assertSame( array(), Notices::keys( $id ) );
		}
		$wpdb->suppress_errors( $suppress );

		wp_set_current_user( Grants::person( 'head_of_department', Scope::department( Departments::add( 'Sales' ) ), array( 'role' => 'editor' ) ) );
		$request = new WP_REST_Request( 'POST', "/wp/v2/notices/$id" );
		$request->set_param( 'audience', $rules );
		$this->assertSame( 403, Field::update( $rules, get_post( $id ), 'audience', $request )->get_error_data()['status'], 'The right is asked again under the lock.' );
		$request = new WP_REST_Request( 'POST', '/intrapress/v1/audience-reach' );
		$request->set_param( 'audience', $rules );
		$this->assertSame( 403, ( new Audience_Reach_Controller() )->create_item_permissions_check( $request )->get_error_data()['status'] );
	}

	public function test_the_reach_is_told_before_the_content_is_saved(): void {
		$sales = Departments::add( 'Sales' );
		for ( $count = 0; $count < 12; $count++ ) {
			Assignments::add( self::factory()->user->create(), array( 'department' => $sales ) );
		}
		$ask = fn ( array $rule ): WP_REST_Response => $this->send( 'POST', '/intrapress/v1/audience-reach', array( 'audience' => array( $rule ) ) );
		$in  = array(
			'type'       => 'place',
			'department' => $sales,
		);

		$this->log_in();
		$this->assertSame(
			array(
				'people'   => 10,
				'is_exact' => false,
				'text'     => 'Reaches at least 10 people now.',
			),
			$ask( $in )->get_data()
		);
		$this->log_in( 'head_of_department', Scope::department( $sales ) );
		$this->assertSame( 12, $ask( $in )->get_data()['people'] );
		$this->assertSame( 403, $ask( array( 'type' => 'organization' ) )->get_status() );
		// Whose name it is counts as for publishing.
		$in_name = fn ( mixed $sender ): WP_REST_Response => $this->send( 'POST', '/intrapress/v1/audience-reach', array( 'audience' => array( array( 'type' => 'organization' ) ), 'sender' => $sender ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 403, 403 ), array( $in_name( "department-$sales" )->get_status(), $in_name( 'human_resources' )->get_status() ) );
		$this->log_in();
		$this->assertSame( array( 200, 200 ), array( $in_name( "department-$sales" )->get_status(), $in_name( 'human_resources' )->get_status() ) );
		foreach ( array( 'person-1', 'committee-0', array( 'organization' ) ) as $wrong ) {
			$response = $in_name( $wrong );
			$this->assertSame( 400, $response->get_status() );
			$this->assertArrayHasKey( 'sender', $response->get_data()['data']['params'] );
		}
		$this->assertSame( 403, $in_name( 'committee-5' )->get_status() );
		$this->log_in( '' );
		$this->assertSame( 'intrapress_cannot_read_reach', $ask( $in )->get_data()['code'], 'Nobody without an area gets as far as the rules.' );
		wp_set_current_user( 0 );
		$this->assertSame( 401, $ask( $in )->get_status() );
	}

	/**
	 * Returns what is offered to somebody.
	 *
	 * @param int $user_id ID.
	 * @return array{string, string, string, string, bool, bool, bool} Names of departments, locations, regions and positions, and whether all departments, all locations and the organization can be chosen.
	 */
	private function offered( int $user_id ): array {
		$choices = Audience_Choices::of( $user_id, Module::News );
		$names   = static fn ( array $offered ): string => implode( ', ', array_column( array_filter( $offered, static fn ( array $choice ): bool => ! $choice['disabled'] ), 'name' ) );

		return array( $names( $choices->departments ), $names( $choices->locations ), $names( $choices->regions ), $names( $choices->positions ), $choices->has_all_departments, $choices->has_all_locations, $choices->has_organization );
	}

	public function test_only_areas_are_offered_for_which_somebody_may_write(): void {
		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$munich  = Locations::add( array(), array( 'post_title' => 'Munich' ) );
		Locations::add(
			array(),
			array(
				'post_title'  => 'Planned',
				'post_status' => 'draft',
			)
		);
		$sales = Departments::add( 'Sales', 0, array( 'locations' => array( $hamburg, $munich ) ) );
		Departments::add( 'Field', $sales, array( 'locations' => array( $hamburg ) ) );
		$it  = Departments::add( 'IT', 0, array( 'locations' => array( $munich ) ) );
		$old = Departments::add( 'Old' );
		update_term_meta( $old, Archive::KEY, true );
		Departments::add_position( 'Team Lead', 'team_lead' );
		self::factory()->term->create(
			array(
				'taxonomy' => Post_Type::REGION,
				'name'     => 'North',
			)
		);
		$all  = 'Field (Sales), IT, Sales';
		$sort = static function ( array $offered ): array {
			$names = explode( ', ', $offered[0] );
			sort( $names );
			$offered[0] = implode( ', ', $names );
			return $offered;
		};

		$this->assertSame( array( $all, 'Hamburg, Munich', '', 'Team Lead', true, true, true ), $sort( $this->offered( Grants::person( 'editor' ) ) ) );
		$this->assertSame( array( 'Field (Sales), Sales', 'Hamburg, Munich', '', 'Team Lead', false, true, false ), $sort( $this->offered( Grants::person( 'head_of_department', Scope::department( $sales ) ) ) ) );
		$this->assertSame( array( 'Field (Sales), Sales', 'Hamburg', '', 'Team Lead', false, false, false ), $sort( $this->offered( Grants::person( 'team_lead', Scope::team( $sales, $hamburg ) ) ) ) );
		$this->assertSame( array( 'IT, Sales', 'Munich', '', 'Team Lead', true, false, false ), $sort( $this->offered( Grants::person( 'head_of_location', Scope::location( $munich ) ) ) ) );
		$this->assertSame( array( '', '', '', '', false, false, false ), $this->offered( Grants::person( 'auditor' ) ) );
		$this->assertSame( array( $all, 'Hamburg, Munich', '', 'Team Lead', true, true, true ), $sort( $this->offered( Grants::person( 'human_resources' ) ) ), 'In their own name.' );
		$this->assertTrue( Audience_Choices::of( Grants::person( 'editor' ), Module::Locations )->has_organization === false && Audience_Choices::of( Grants::person( 'editor' ), null )->is_empty(), 'Rights belong to a module.' );
		$this->assertTrue( Audience_Choices::of( Grants::person(), Module::News )->is_empty() );
		$this->assertSame( array( 'Team Lead' ), array_column( Audience_Choices::of( Grants::person( 'editor' ), Module::News )->positions, 'label' ), 'Which role comes with it is not said.' );

		update_option( Options::AUDIENCE_REGIONS, '1' );
		$this->assertSame( 'North', $this->offered( Grants::person( 'head_of_department', Scope::department( $it ) ) )[2], 'A department in a region.' );
		$this->assertSame( '', $this->offered( Grants::person( 'head_of_location', Scope::location( $munich ) ) )[2] );

		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		$break    = static fn ( string $query ): string => str_contains( $query, 'intrapress_grants' ) ? 'SELECT NOTHING FROM' : $query;
		$editor   = Grants::person( 'editor' );
		add_filter( 'query', $break );
		$this->assertInstanceOf( WP_Error::class, Audience_Choices::of( $editor, Module::News ), 'Not known is not nothing.' );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );

		// A department at all locations is not all departments.
		$legal = Departments::add( 'Legal' );
		$this->assertSame( array( 'Legal', 'Hamburg, Munich', 'North', 'Team Lead', false, true, false ), $this->offered( Grants::person( 'head_of_department', Scope::department( $legal ) ) ) );
	}

	public function test_the_block_editor_gets_the_panel_only_for_contents_with_an_audience(): void {
		$this->log_in();
		$load = static function ( string $screen ): bool {
			$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh list.
			set_current_screen( $screen );
			Audience_Panel::enqueue();
			return wp_script_is( Audience_Panel::SCRIPT );
		};
		$this->assertFalse( $load( 'post' ) );
		$this->assertFalse( $load( 'edit-' . Notices::TYPE ) );
		$name = Departments::add( '</script><b>Sales & more</b>' );
		Locations::add( array(), array( 'post_title' => '</script><i>Hamburg</i>' ) );
		$this->assertTrue( $load( Notices::TYPE ) );
		$script   = wp_scripts()->registered[ Audience_Panel::SCRIPT ];
		$settings = implode( '', array_filter( (array) $script->extra['before'] ) );
		$this->assertFileExists( str_replace( plugins_url( '', \IntraPress\PLUGIN_FILE ), \IntraPress\PLUGIN_DIR, $script->src ) );
		$this->assertStringContainsString( 'Hamburg', $settings );
		$this->assertStringNotContainsString( '<', $settings );
		$this->assertStringContainsString( '"value":' . $name, $settings );
		$this->assertStringContainsString( '"type":"' . Notices::TYPE . '"', $settings, 'With another type the script shows nothing.' );
		foreach ( $script->deps as $handle ) {
			$this->assertTrue( wp_script_is( $handle, 'registered' ), $handle );
		}
		$this->log_in( '' );
		$this->assertSame( array( null, null, true ), array( $this->panel()['all'], $this->panel()['own'], ( $this->panel()['reason'] ?? '' ) === Audience_Choices::nothing() ) );

		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		$break    = static fn ( string $query ): string => str_contains( $query, 'intrapress_grants' ) ? 'SELECT NOTHING FROM' : $query;
		$this->log_in();
		add_filter( 'query', $break );
		$this->assertSame( array( null, null, Audiences::unreadable()->get_error_message() ), array( $this->panel()['all'] ?? null, $this->panel()['own'] ?? null, $this->panel()['reason'] ), 'Not known is not nothing.' );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Returns what the panel of the block editor gets for whoever is logged in.
	 *
	 * @return array<string, mixed>
	 */
	private function panel(): array {
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh list.
		set_current_screen( Notices::TYPE );
		Audience_Panel::enqueue();
		$script = implode( '', array_filter( (array) wp_scripts()->registered[ Audience_Panel::SCRIPT ]->extra['before'] ) );

		return json_decode( substr( $script, strlen( 'window.intrapressAudience = ' ), -1 ), true );
	}

	public function test_the_block_editor_offers_an_audience_for_each_sender(): void {
		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$sales   = Departments::add( 'Sales & more' );
		Departments::add( 'IT' );
		$names = static fn ( ?array $choices ): array => array_column( $choices['departments'] ?? array(), 'name' );

		$user = $this->log_in( 'team_lead', Scope::team( $sales, $hamburg ) );
		$this->assertSame( array( false, array( 'Sales &amp; more' ), "department-$sales-location-$hamburg" ), array( $this->panel()['own']['hasOrganization'], $names( $this->panel()['own'] ), $this->panel()['senders']['only'] ) );
		$this->assertSame( $this->panel()['all'], $this->panel()['own'], 'Nobody else to write to.' );

		// In the name of human resources they write to everybody, and in that of their team only to it.
		Grants::add( $user, 'human_resources' );
		$panel = $this->panel();
		$this->assertSame( array( 'human_resources' ), $panel['everybody'] );
		$this->assertSame( array( true, array( 'IT', 'Sales &amp; more' ) ), array( $panel['all']['hasOrganization'], $names( $panel['all'] ) ) );
		$this->assertSame( array( false, array( 'Sales &amp; more' ) ), array( $panel['own']['hasOrganization'], $names( $panel['own'] ) ) );
		$this->assertSame(
			array(
				array(
					'value' => 'human_resources',
					'label' => Senders::name( Scope::human_resources() ),
				),
			),
			$panel['senders']['whole']
		);
		$this->assertSame( array( array( $sales ), array(), array( $hamburg ), false, '' ), array( array_column( $panel['senders']['departments'], 'value' ), $panel['senders']['locations'], array_column( $panel['senders']['places'], 'value' ), $panel['senders']['hasAllPlaces'], $panel['senders']['only'] ) );

		$this->log_in( 'human_resources' );
		$this->assertSame( array( null, 'human_resources' ), array( $this->panel()['own'], $this->panel()['senders']['only'] ), 'In another name they write to nobody.' );
		$this->assertTrue( $this->panel()['all']['hasOrganization'] );

		$this->log_in( 'editor' );
		$this->assertSame( $this->panel()['all'], $this->panel()['own'] );
		$this->assertSame( array( 'organization', 'human_resources' ), array_column( $this->panel()['senders']['whole'], 'value' ) );
	}

	/**
	 * Shows the box of the classic editor.
	 *
	 * @param int $post_id ID of the content.
	 * @return string HTML.
	 */
	private function box( int $post_id ): string {
		ob_start();
		Audience_Box::show( get_post( $post_id ) );

		return (string) ob_get_clean();
	}

	/**
	 * Saves the box and returns the address WordPress goes to.
	 *
	 * @param int                  $post_id ID of the content.
	 * @param array<string, mixed> $sent    What was sent.
	 * @return string What the next page says, without tags.
	 */
	private function submit( int $post_id, array $sent ): string {
		$_POST = array(
			'intrapress_audience'       => wp_slash( $sent ),
			'intrapress_audience_nonce' => wp_create_nonce( "intrapress_audience_$post_id" ),
		);
		wp_update_post( array( 'ID' => $post_id, 'post_ID' => $post_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- As the form does.
		$_POST = array();
		parse_str( (string) wp_parse_url( apply_filters( 'redirect_post_location', 'http://example.org/?message=1', $post_id ), PHP_URL_QUERY ), $query ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$_GET['intrapress_audience_refused'] = $query['intrapress_audience_refused'] ?? null;
		$GLOBALS['post']                     = get_post( $post_id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		set_current_screen( Notices::TYPE );
		ob_start();
		Content_Form::show_refused();

		return trim( wp_strip_all_tags( (string) ob_get_clean() ) );
	}

	public function test_the_classic_editor_has_a_box_that_changes_only_what_was_shown(): void {
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$this->log_in();
		$sales   = Departments::add( 'Sales' );
		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$region  = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
		$lead    = Departments::add_position();
		$id      = Notices::add();
		$this->assertStringContainsString( 'Nobody yet.', $this->box( $id ) );
		$this->assertStringContainsString( '<optgroup label="Regions">', $this->box( $id ) );
		$new = static fn ( array $values = array() ): array => $values + array(
			'department'      => '',
			'sub_departments' => '1',
			'place'           => '',
			'position'        => '',
		);

		$this->assertSame( '', $this->submit( $id, $new() ) );
		$this->assertSame( array(), Notices::keys( $id ), 'Nothing chosen is no rule.' );
		$this->assertSame(
			'',
			$this->submit(
				$id,
				$new(
					array(
						'department' => (string) $sales,
						'place'      => "location-$hamburg",
						'position'   => (string) $lead,
					)
				)
			)
		);
		$this->submit(
			$id,
			array(
				'department' => (string) $sales,
				'place'      => "region-$region",
			)
		);
		$this->submit( $id, $new( array( 'organization' => '1' ) ) );
		$keys = array( "department-$sales-region-$region", "departments-$sales-location-$hamburg-position-$lead", 'organization' );
		$this->assertSame( $keys, Notices::keys( $id ) );
		$html = $this->box( $id );
		foreach ( $keys as $key ) {
			$this->assertStringContainsString( "name=\"intrapress_audience[kept][]\" value=\"$key\" checked", $html );
		}
		$this->assertStringNotContainsString( 'Add the whole organization', $html );

		// Somebody else adds one while the form is open, and takes one away.
		$form = $new(
			array(
				'shown' => array( $keys[0], $keys[1], 'location-999999' ),
				'kept'  => array( $keys[1], 'location-999999' ),
			)
		);
		$this->assertSame( '', $this->submit( $id, $form ) );
		$this->assertSame( array( $keys[1], 'organization' ), Notices::keys( $id ) );
	}

	/**
	 * Two people save the same content. The second one waits until the first one is done, and what was read before that is old.
	 */
	public function test_the_box_keeps_what_somebody_else_changes_while_it_waits(): void {
		$this->log_in();
		list( $gone, $kept, $new ) = array_map( static fn ( string $name ): string => 'departments-' . Departments::add( $name ), array( 'Gone', 'Kept', 'New' ) );
		$id                        = Notices::add( array( $gone, $kept ) );
		$notice                    = Meanwhile::change(
			static function () use ( $id, $gone, $new ): void {
				wp_remove_object_terms( $id, $gone, Audiences::TAXONOMY );
				Notices::force( $id, $new );
			},
			fn (): string => $this->submit(
				$id,
				array(
					'organization' => '1',
					'shown'        => array( $gone, $kept ),
					'kept'         => array( $gone, $kept ),
				)
			)
		);
		$this->assertSame( '', $notice );
		$this->assertSame( array( $kept, $new, 'organization' ), Notices::keys( $id ) );
	}

	public function test_the_box_says_why_nothing_was_changed(): void {
		$sales = Departments::add( 'Sales' );
		$it    = Departments::add( 'IT' );
		$id    = Notices::add( array( "departments-$it" ) );
		$this->log_in();
		$this->assertStringContainsString( 'Reaches fewer than 10 people now, or nobody.', $this->box( $id ) );
		$this->log_in( 'head_of_department', Scope::department( $sales ) );
		// They see it, since they wrote it.
		wp_update_post( array( 'ID' => $id, 'post_author' => get_current_user_id() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertStringNotContainsString( 'Reaches', $this->box( $id ), 'How many people an audience has is told only to those who may write to it.' );
		$this->assertSame(
			'Sender and audience were not changed. You are not allowed to write to everybody this rule reaches.',
			$this->submit(
				$id,
				array(
					'organization' => '1',
					'shown'        => array( "departments-$it" ),
				)
			)
		);
		$this->assertSame( array( "departments-$it" ), Notices::keys( $id ), 'Neither is the other one removed.' );
		$this->assertSame(
			'Sender and audience were not changed. The department does not exist.',
			( function () use ( $id ): string {
				$this->log_in();

				return $this->submit( $id, array( 'department' => '999999' ) );
			} )()
		);
	}

	/**
	 * The classic editor asks nothing before it publishes. It says in the box what is stored, and above the form what has just gone out.
	 */
	public function test_the_form_warns_whoever_publishes_for_nobody(): void {
		$sales = Departments::add( 'Sales' );
		$id    = Notices::add( array( "departments-$sales" ) );
		$text  = 'Reaches nobody now. Whoever belongs to the audience later will see it.';
		$warn  = static function ( string $query = 'message=6', bool $has_blocks = false ) use ( $id ): string {
			set_current_screen( 'post' );
			get_current_screen()->is_block_editor( $has_blocks );
			$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the form.
			wp_parse_str( $query, $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- As in the address of the form.
			ob_start();
			Audience_Box::warn();
			$_GET = array();

			return trim( wp_strip_all_tags( (string) ob_get_clean() ) );
		};
		// May write to everybody, but not see who works where.
		$this->log_in();
		$this->assertStringContainsString( 'Reaches fewer than 10 people now, or nobody.', $this->box( $id ) );
		wp_publish_post( $id );
		$this->assertSame( '', $warn(), 'That it is nobody is not said to whoever may not know it.' );

		Grants::add( get_current_user_id(), 'human_resources', Scope::organization() );
		$rules = wp_get_object_terms( $id, Audiences::TAXONOMY, array( 'fields' => 'ids' ) );
		wp_set_object_terms( $id, array(), Audiences::TAXONOMY );
		$this->assertSame( '', $warn(), 'Without an audience nobody belongs to it later.' );
		wp_set_object_terms( $id, $rules, Audiences::TAXONOMY );
		$this->assertStringContainsString( $text, $this->box( $id ) );
		$this->assertStringContainsString( 'notice-warning', $this->box( $id ) );
		$this->assertSame( $text, $warn() );
		$this->assertSame( '', $warn( '' ), 'Only after it was saved.' );
		$this->assertSame( '', $warn( 'message=6', true ), 'The block editor says it before.' );
		$this->assertSame( 10, has_action( 'admin_notices', array( Audience_Box::class, 'warn' ) ) );
		wp_update_post( array( 'ID' => $id, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( '', $warn( 'message=10' ), 'The box says it for a draft.' );

		wp_publish_post( $id );
		Assignments::add( self::factory()->user->create(), array( 'department' => $sales ) );
		$this->assertStringContainsString( 'Reaches 1 person now.', $this->box( $id ) );
		$this->assertSame( '', $warn() );
	}

	public function test_the_box_says_that_a_committee_stays(): void {
		$sales  = Departments::add( 'Sales' );
		$member = $this->log_in();
		Assignments::add( $member, array( 'department' => $sales ) );
		$id = Notices::add( array( "departments-$sales" ), array( 'post_status' => 'publish' ) );
		Notices::force( $id, 'committee-4' );
		$sent = array(
			'shown' => array( 'committee-4', "departments-$sales" ),
			'kept'  => array( "departments-$sales" ),
		);
		$this->assertStringContainsString( 'value="committee-4"', $this->box( $id ), 'They belong to the audience, so they see it.' );
		$this->assertSame( 'Sender and audience were not changed. You are not allowed to take away a committee from the audience.', $this->submit( $id, $sent ) );
		$this->assertSame( array( 'committee-4', "departments-$sales" ), Notices::keys( $id ) );
	}

	/**
	 * Saving the title is no change of the audience, and neither is an answer the database did not give.
	 */
	public function test_the_box_leaves_alone_what_it_does_not_know(): void {
		global $wpdb;
		$this->log_in();
		$id = Notices::add();
		Notices::force( $id, 'project-group-4' );
		$this->assertSame( '', $this->submit( $id, array( 'sub_departments' => '1' ) ) );
		$this->assertSame( array( 'project-group-4' ), Notices::keys( $id ) );

		$rule     = 'location-' . Locations::add();
		$id       = Notices::add( array( $rule ) );
		$suppress = $wpdb->suppress_errors();
		$seen     = 0;
		$break    = static function ( string $query ) use ( &$seen ): string {
			return str_contains( $query, 'SELECT term.slug FROM' ) && 1 === ++$seen ? 'SELECT NOTHING FROM' : $query;
		};
		add_filter( 'query', $break );
		$this->assertSame( 'Sender and audience were not changed. Please try again.', $this->submit( $id, array( 'organization' => '1' ) ) );
		remove_filter( 'query', $break );
		$this->assertSame( array( $rule ), Notices::keys( $id ) );

		wp_cache_flush();
		$break = Table_Audit::breaks_terms_of( Audiences::TAXONOMY );
		add_filter( 'query', $break );
		$html = $this->box( $id );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		$this->assertStringContainsString( 'The audience could not be read.', $html );
		$this->assertStringNotContainsString( '<input', $html );
		$this->assertStringNotContainsString( 'Nobody yet.', $html );
	}

	public function test_a_refusal_is_told_once_and_only_where_it_belongs(): void {
		$this->log_in( 'head_of_department', Scope::department( Departments::add( 'Sales' ) ) );
		$id     = Notices::add();
		$notice = static function (): string {
			ob_start();
			Content_Form::show_refused();
			return (string) ob_get_clean();
		};
		$this->assertNotSame( '', $this->submit( $id, array( 'organization' => '1' ) ) );
		$this->assertNotSame( '', $notice() );
		$_GET['intrapress_audience_refused'] = '0,organization';
		set_current_screen( 'edit-' . Notices::TYPE );
		$this->assertSame( '', $notice(), 'Not above the list.' );
		$page            = self::factory()->post->create();
		$GLOBALS['post'] = get_post( $page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		set_current_screen( 'post' );
		$this->assertSame( '', $notice(), 'Not at a content without an audience.' );
		$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		set_current_screen( Notices::TYPE );
		$this->assertNotSame( '', $notice() );
		wp_set_current_user( Grants::person( 'editor' ) );
		$this->assertSame( '', $notice(), 'Not to somebody who may not edit it.' );

		// The next save in the same request is fine, and other contents have nothing to do with it.
		$this->log_in();
		$this->assertSame( '', $this->submit( $id, array( 'organization' => '1' ) ) );
		$this->assertSame( '', $this->submit( $page, array( 'organization' => '1' ) ) );
		$this->assertStringNotContainsString( 'intrapress_audience_refused', apply_filters( 'redirect_post_location', 'http://example.org/', $page ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
	}

	public function test_the_box_stores_nothing_without_its_nonce_or_the_right_to_edit(): void {
		$id = Notices::add();
		$this->log_in();
		$_POST = array( 'intrapress_audience' => array( 'organization' => '1' ) );
		wp_update_post( array( 'ID' => $id, 'post_ID' => $id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- As the form does.
		$this->assertSame( array(), Notices::keys( $id ) );
		$user_id = Grants::person( 'editor' );
		wp_set_current_user( $user_id );
		$this->submit( $id, array( 'organization' => '1' ) );
		$this->assertSame( array(), Notices::keys( $id ), 'A right to publish is no right to edit this content.' );

		// The box is there where the block editor is not.
		$this->log_in();
		do_action( 'add_meta_boxes', Notices::TYPE, get_post( $id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		do_action( 'add_meta_boxes', 'post', get_post( self::factory()->post->create() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertTrue( $GLOBALS['wp_meta_boxes'][ Notices::TYPE ]['side']['core']['intrapress-audience']['args']['__back_compat_meta_box'] );
		$this->assertArrayNotHasKey( 'post', $GLOBALS['wp_meta_boxes'] );
	}
}
