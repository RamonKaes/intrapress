<?php
/**
 * Tests for the REST API of the audit log.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audit\People;
use IntraPress\Capabilities;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Query_Count;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Covers what the guards of `RestGuardTest` do not know: the meaning of the parameters.
 *
 * @covers \IntraPress\REST\Audit_Log_Controller
 * @covers \IntraPress\Capabilities
 */
final class AuditLogControllerTest extends WP_UnitTestCase {

	/**
	 * User who reads the log.
	 *
	 * @var int
	 */
	private int $reader;

	public function set_up(): void {
		parent::set_up();
		$GLOBALS['wp_rest_server'] = null;
		$this->reader              = Grants::administrator();
		wp_set_current_user( $this->reader );
		Log_Data::clear();
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Sends a request.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @param string               $path   Path below the collection.
	 * @param string               $method Method.
	 * @return WP_REST_Response
	 */
	private function get( array $params = array(), string $path = '', string $method = 'GET' ): WP_REST_Response {
		$request = new WP_REST_Request( $method, '/intrapress/v1/audit-log' . $path );
		$request->set_query_params( $params );

		return rest_get_server()->dispatch( $request );
	}

	/**
	 * Returns the IDs a request finds.
	 *
	 * @param array<string, mixed> $params Parameters.
	 * @return int[]
	 */
	private function ids( array $params ): array {
		return array_column( $this->get( $params )->get_data(), 'id' );
	}

	public function test_the_right_is_a_meta_capability_nobody_has_stored(): void {
		$this->assertTrue( current_user_can( Capabilities::READ_AUDIT_LOG ) );
		$this->assertArrayNotHasKey( Capabilities::READ_AUDIT_LOG, wp_get_current_user()->allcaps );
		foreach ( wp_roles()->roles as $role ) {
			$this->assertArrayNotHasKey( Capabilities::READ_AUDIT_LOG, $role['capabilities'] );
		}
		$this->assertFalse( user_can( 0, Capabilities::READ_AUDIT_LOG ) );
		$this->assertSame( array( 'edit_posts' ), map_meta_cap( 'edit_posts', 1 ), 'Other capabilities stay as they are.' );
	}

	public function test_an_entry_has_ids_and_keys_and_no_names(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$id = Log_Data::add(
			array(
				'actor_id'   => $this->reader,
				'user_id'    => 7,
				'created_at' => gmdate( 'Y' ) . '-01-01 11:00:00',
				'old_values' => '{"role":"author"}',
			)
		);

		$response = $this->get( array(), "/$id" );
		$this->assertSame(
			array(
				'id'          => $id,
				'date'        => gmdate( 'Y' ) . '-01-01T12:00:00',
				'date_gmt'    => gmdate( 'Y' ) . '-01-01T11:00:00',
				'actor'       => $this->reader,
				'origin'      => 'web',
				'action'      => 'user_role_added',
				'object_type' => 'user',
				'object_id'   => 7,
				'user'        => 7,
				'changes'     => array(
					array(
						'field'  => 'role',
						'before' => 'author',
						'after'  => 'editor',
					),
				),
			),
			$response->get_data()
		);
		$links = $response->get_links();
		$this->assertSame( array( 'self', 'collection' ), array_keys( $links ), 'The account is younger than the entry, so it is not that of the author.' );
	}

	public function test_an_entry_links_to_the_account_of_who_made_it(): void {
		Log_Data::add( array( 'actor_id' => $this->reader ) );
		$data = rest_get_server()->response_to_data( $this->get(), true );

		$this->assertStringEndsWith( "/wp/v2/users/{$this->reader}", $data[0]['_links']['author'][0]['href'] );
		$this->assertSame( $this->reader, $data[0]['_embedded']['author'][0]['id'] );
	}

	public function test_an_entry_that_is_over_or_never_was_is_not_found(): void {
		$old = Log_Data::add( array(), 400 );

		foreach ( array( $old, 987654 ) as $id ) {
			$response = $this->get( array(), "/$id" );
			$this->assertSame( array( 404, 'rest_audit_log_invalid_id' ), array( $response->get_status(), $response->get_data()['code'] ) );
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		$this->assertSame( 403, $this->get( array(), "/$old" )->get_status(), 'Who may not read does not learn what exists.' );
	}

	public function test_parameters_limit_the_entries(): void {
		$anna = self::factory()->user->create( array( 'display_name' => 'Anna Unique' ) );
		Log_Data::clear();
		$a = Log_Data::add(
			array(
				'actor_id' => $anna,
				'user_id'  => 987654,
			),
			3
		);
		$b = Log_Data::add(
			array(
				'user_id' => $anna,
				'action'  => 'user_role_removed',
			),
			2
		);
		$c = Log_Data::add(
			array(
				'action'      => 'setting_changed',
				'object_type' => 'setting',
			),
			1
		);

		$this->assertSame( array( $c, $b, $a ), $this->ids( array() ) );
		$this->assertSame( array( $a, $b, $c ), $this->ids( array( 'order' => 'asc' ) ) );
		$this->assertSame( array( $a ), $this->ids( array( 'actor' => $anna ) ) );
		$this->assertSame( array( $c, $b ), $this->ids( array( 'actor' => 0 ) ) );
		$this->assertSame( array( $b ), $this->ids( array( 'user' => $anna ) ) );
		$this->assertSame( array( $b ), $this->ids( array( 'action' => 'user_role_removed' ) ) );
		$this->assertSame( array( $b, $a ), $this->ids( array( 'search' => ' unique ' ) ) );
		$this->assertSame( array(), $this->ids( array( 'search' => 'nobody has this name' ) ) );
		$this->assertSame( array( $c, $b, $a ), $this->ids( array( 'search' => ' ' ) ) );
		$this->assertSame(
			array( $c ),
			$this->ids(
				array(
					'object_type' => 'setting',
					'object_id'   => 0,
				)
			)
		);
		$this->assertSame( 400, $this->get( array( 'object_type' => 'user' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'object_id' => 5 ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'action' => 'invented' ) )->get_status() );
	}

	public function test_dates_leave_out_the_moment_itself_and_know_time_zones(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		Log_Data::clear();
		$year = gmdate( 'Y' );
		$id   = Log_Data::add( array( 'created_at' => "$year-01-01 11:00:00" ) );

		$this->assertSame( array( $id ), $this->ids( array( 'after' => "$year-01-01T11:59:59" ) ) );
		$this->assertSame( array(), $this->ids( array( 'after' => "$year-01-01T12:00:00" ) ) );
		$this->assertSame( array( $id ), $this->ids( array( 'before' => "$year-01-01T12:00:01" ) ) );
		$this->assertSame( array(), $this->ids( array( 'before' => "$year-01-01T12:00:00" ) ) );
		$this->assertSame( array( $id ), $this->ids( array( 'after' => "$year-01-01T10:59:59Z" ) ) );
		$this->assertSame( array(), $this->ids( array( 'after' => "$year-01-01T11:00:00Z" ) ) );
	}

	public function test_pages_have_the_headers_of_wordpress(): void {
		for ( $count = 0; $count < 5; $count++ ) {
			Log_Data::add();
		}

		$response = $this->get(
			array(
				'per_page' => 2,
				'page'     => 2,
				'action'   => 'user_role_added',
			)
		);
		$headers  = $response->get_headers();
		$this->assertCount( 2, $response->get_data() );
		$this->assertSame( array( '5', '3' ), array( $headers['X-WP-Total'], $headers['X-WP-TotalPages'] ) );
		$this->assertMatchesRegularExpression( '/&page=1&action=user_role_added>; rel="prev".*&page=3&action=user_role_added>; rel="next"/', $headers['Link'] );

		$beyond = $this->get(
			array(
				'per_page' => 2,
				'page'     => 4,
			)
		);
		$this->assertSame( array( 400, 'rest_audit_log_invalid_page_number' ), array( $beyond->get_status(), $beyond->get_data()['code'] ) );

		Log_Data::clear();
		$empty = $this->get();
		$this->assertSame( array( 200, array(), '0', '0' ), array( $empty->get_status(), $empty->get_data(), $empty->get_headers()['X-WP-Total'], $empty->get_headers()['X-WP-TotalPages'] ) );
	}

	public function test_a_head_request_has_the_headers_only(): void {
		Log_Data::add();
		$response = $this->get( array(), '', 'HEAD' );

		$this->assertSame( array( array(), '1' ), array( $response->get_data(), $response->get_headers()['X-WP-Total'] ) );
	}

	public function test_fields_and_context_are_those_of_wordpress(): void {
		Log_Data::add();

		$this->assertSame( array( 'id', 'date_gmt' ), array_keys( $this->get( array( '_fields' => 'id,date_gmt' ) )->get_data()[0] ) );
		$this->assertSame( 200, $this->get( array( 'context' => 'embed' ) )->get_status() );
		$this->assertSame( 400, $this->get( array( 'context' => 'edit' ) )->get_status(), 'There is nothing to edit.' );
	}

	public function test_a_search_that_matches_too_many_is_refused_with_a_reason(): void {
		global $wpdb;
		for ( $count = 0; $count <= People::SEARCH_LIMIT; $count++ ) {
			$wpdb->insert( $wpdb->users, array( 'display_name' => "crowd$count" ) );
			Log_Data::add( array( 'user_id' => $wpdb->insert_id ) );
		}

		$response = $this->get( array( 'search' => 'crowd' ) );
		$this->assertSame( array( 400, 'rest_audit_log_search_too_wide' ), array( $response->get_status(), $response->get_data()['code'] ) );
	}

	public function test_nobody_can_write(): void {
		$id = Log_Data::add();

		foreach ( array( 'POST', 'PUT', 'PATCH', 'DELETE' ) as $method ) {
			$this->assertSame( array( 404, 404 ), array( $this->get( array(), '', $method )->get_status(), $this->get( array(), "/$id", $method )->get_status() ) );
		}
	}

	public function test_more_entries_need_no_more_queries(): void {
		$run = fn () => $this->get( array( 'per_page' => 100 ) );
		$add = static function ( int $count ): void {
			foreach ( self::factory()->user->create_many( $count ) as $id ) {
				Log_Data::add(
					array(
						'actor_id' => $id,
						'user_id'  => 1,
					)
				);
			}
		};

		$add( 2 );
		$few = Query_Count::of( $run );
		$add( 20 );
		$many = Query_Count::of( $run );
		$this->assertCount( 44, $this->get( array( 'per_page' => 100 ) )->get_data() );
		$this->assertSame( array(), Query_Count::grown( $few, $many ) );
		$this->assertSame( array( '0 to 2: b' ), Query_Count::grown( array( 'a' => 1 ), array( 'a' => 1, 'b' => 2 ) ), 'Growth is seen.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
	}

	public function test_the_end_of_the_calendar_is_no_beginning(): void {
		update_option( 'timezone_string', 'America/New_York' );
		Log_Data::clear();
		Log_Data::add();
		$total = static function ( string $name ): int {
			$request = new \WP_REST_Request( 'GET', '/intrapress/v1/audit-log' );
			$request->set_param( $name, '9999-12-31T23:59:59' );
			return (int) rest_do_request( $request )->get_headers()['X-WP-Total'];
		};

		$this->assertSame( 1, $total( 'before' ) );
		$this->assertSame( 0, $total( 'after' ) );
	}
}
