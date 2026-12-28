<?php
/**
 * Tests for who changes the time zone of a location.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Location_Form;
use IntraPress\Locations\Field;
use IntraPress\Locations\Post_Type;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification -- The tests fill in what a browser sends.

/**
 * Holds that a Head of Location changes their location, but not when a day begins there, on any way WordPress has.
 *
 * @covers \IntraPress\Locations\Field
 * @covers \IntraPress\Locations\Post_Type
 * @covers \IntraPress\REST\Locations_Controller
 * @covers \IntraPress\Admin\Location_Form
 */
final class TimeZoneRightTest extends WP_UnitTestCase {

	private const PASSWORD = 'intrapress-test';

	/**
	 * Location.
	 *
	 * @var int
	 */
	private int $hamburg;

	/**
	 * Its head.
	 *
	 * @var int
	 */
	private int $head;

	/**
	 * Administrator of the intranet.
	 *
	 * @var int
	 */
	private int $administrator;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->hamburg       = Locations::add(
			array(
				'time_zone' => 'Europe/Berlin',
				'country'   => 'DE',
			),
			array( 'post_title' => 'Hamburg' )
		);
		$this->head          = Grants::person(
			'head_of_location',
			Scope::location( $this->hamburg ),
			array(
				'user_login' => 'hanna',
				'user_pass'  => self::PASSWORD,
			)
		);
		$this->administrator = Grants::administrator(
			array(
				'user_login' => 'ada',
				'user_pass'  => self::PASSWORD,
			)
		);
		wp_set_current_user( $this->head );
	}

	public function tear_down(): void {
		$_POST    = array();
		$_REQUEST = array();
		$_GET     = array();
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Returns what is stored.
	 *
	 * @return string Time zone and country.
	 */
	private function stored(): string {
		return Field::Time_Zone->of( $this->hamburg ) . ' ' . Field::Country->of( $this->hamburg );
	}

	/**
	 * Returns the ID of the post meta.
	 *
	 * @return int
	 */
	private function meta_id(): int {
		$wpdb = $GLOBALS['wpdb'];

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE post_id = %d AND meta_key = %s', $wpdb->postmeta, $this->hamburg, Field::Time_Zone->key() ) );
	}

	/**
	 * Saves the form as `wp-admin/post.php` does.
	 *
	 * @param array<string, string> $fields Fields.
	 * @return string Address of the next page.
	 */
	private function save( array $fields ): string {
		$_POST    = wp_slash(
			array(
				'post_ID'                   => $this->hamburg,
				'post_type'                 => Post_Type::NAME,
				'post_title'                => 'Hamburg',
				'intrapress_location'       => $fields,
				'intrapress_location_nonce' => wp_create_nonce( "intrapress_location_$this->hamburg" ),
			)
		);
		$_REQUEST = $_POST;
		edit_post();

		return apply_filters( 'redirect_post_location', 'post.php', $this->hamburg ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
	}

	/**
	 * Shows the fields of the form.
	 *
	 * @return string HTML.
	 */
	private function form(): string {
		ob_start();
		Location_Form::show_fields( get_post( $this->hamburg ) );

		return (string) ob_get_clean();
	}

	/**
	 * Sends the metas to the REST API.
	 *
	 * @param array<string, mixed> $meta  Metas.
	 * @param string               $route Rest of the route.
	 * @return WP_REST_Response
	 */
	private function patch( array $meta, string $route = '' ): WP_REST_Response {
		$request = new WP_REST_Request( '' === $route ? 'PATCH' : 'POST', "/intrapress/v1/locations/$this->hamburg$route" );
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( (string) wp_json_encode( array( 'meta' => $meta ) ) );

		return rest_do_request( $request );
	}

	public function test_the_form_shows_it_as_text_and_does_not_store_it(): void {
		$html = $this->form();
		$this->assertStringContainsString( '<th scope="row">Time zone</th><td>Europe/Berlin<p', $html );
		$this->assertStringNotContainsString( 'intrapress_location[time_zone]', $html );
		$this->assertSame( 'post.php', $this->save( array( 'country' => 'AT' ) ) );
		$this->assertSame( 'Europe/Berlin AT', $this->stored() );
		$this->assertSame(
			'post.php',
			$this->save(
				array(
					'country'   => 'DE',
					'time_zone' => 'Europe/Berlin',
				)
			),
			'The value as it was is no reason to complain.'
		);
		$next = $this->save(
			array(
				'country'   => 'CH',
				'time_zone' => 'Asia/Tokyo',
			)
		);
		$this->assertStringContainsString( 'intrapress_refused=right', $next );
		$this->assertSame( 'Europe/Berlin CH', $this->stored() );
		$_GET = array( 'intrapress_refused' => 'right' );
		set_current_screen( Post_Type::NAME );
		ob_start();
		Location_Form::show_refused();
		$this->assertStringContainsString( 'Only intranet administrators change the time zone.', (string) ob_get_clean() );

		delete_metadata_by_mid( 'post', $this->meta_id() );
		$this->assertStringContainsString( 'Same as the site', $this->form() );

		wp_set_current_user( $this->administrator );
		$this->assertStringContainsString( 'intrapress_location[time_zone]', $this->form() );
		$this->save( array( 'time_zone' => 'Asia/Tokyo' ) );
		$this->assertSame( 'Asia/Tokyo CH', $this->stored() );
	}

	public function test_the_rest_api_refuses_another_one_and_takes_the_same(): void {
		foreach ( array( 'Asia/Tokyo', '', null ) as $zone ) {
			$answer = $this->patch(
				array(
					'time_zone' => $zone,
					'country'   => 'AT',
				)
			);
			$this->assertSame( 403, $answer->get_status() );
			$this->assertSame( 'rest_cannot_update', $answer->get_data()['code'] );
			$this->assertSame( 'Europe/Berlin DE', $this->stored(), 'Nothing of the request is stored.' );
		}
		$answer = $this->patch(
			array(
				'time_zone' => 'Europe/Berlin',
				'country'   => 'AT',
			)
		);
		$this->assertSame( 200, $answer->get_status() );
		$this->assertSame( 'Europe/Berlin', $answer->get_data()['meta']['time_zone'] );
		$this->assertSame( 'Europe/Berlin AT', $this->stored() );
		$this->assertSame( 400, $this->patch( array( 'time_zone' => 'UTC+2' ) )->get_status(), 'What is no time zone at all is said first.' );

		wp_set_current_user( $this->administrator );
		$this->assertSame( 200, $this->patch( array( 'time_zone' => null ) )->get_status() );
		$this->assertSame( ' AT', $this->stored() );
		wp_set_current_user( $this->head );
		foreach ( array( '', null ) as $none ) {
			$this->assertSame( 200, $this->patch( array( 'time_zone' => $none ) )->get_status(), 'Without one, "none" is what it was.' );
		}
		$this->assertSame( 403, $this->patch( array( 'time_zone' => 'Asia/Tokyo' ) )->get_status() );
		$this->assertSame( ' AT', $this->stored() );
	}

	/**
	 * Every other way of WordPress, for the head and for somebody with the right. The second shows that the way leads there at all.
	 */
	public function test_no_other_way_changes_it(): void {
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		$key  = Field::Time_Zone->key();
		$ways = array(
			'right to the post meta'    => function () use ( $key ): void {
				foreach ( array( 'add', 'edit', 'delete' ) as $does ) {
					$this->assertSame( get_current_user_id() === $this->administrator, current_user_can( "{$does}_post_meta", $this->hamburg, $key ), $does );
				}
			},
			'XML-RPC'                   => function () use ( $key ): void {
				$server = new \wp_xmlrpc_server();
				$fields = array(
					array(
						'id'    => $this->meta_id(),
						'key'   => $key,
						'value' => 'Asia/Tokyo',
					),
				);
				$server->wp_editPost( array( 1, wp_get_current_user()->user_login, self::PASSWORD, $this->hamburg, array( 'custom_fields' => $fields ) ) );
			},
			'values with the post'      => fn () => wp_update_post(
				array(
					'ID'         => $this->hamburg,
					'meta_input' => array( $key => 'Asia/Tokyo' ),
				)
			),
			'post meta'                 => fn () => update_post_meta( $this->hamburg, $key, 'Asia/Tokyo' ),
			'post meta that is deleted' => fn () => delete_post_meta( $this->hamburg, $key ),
			'an earlier revision'       => function (): void {
				$revisions = wp_get_post_revisions( $this->hamburg );
				$this->assertNotEmpty( $revisions );
				wp_restore_post_revision( end( $revisions ) );
			},
		);
		foreach ( $ways as $name => $way ) {
			foreach ( array( $this->administrator, $this->head ) as $user_id ) {
				// By the system, for which nobody is logged in: a revision with Tokyo, then Berlin again.
				wp_set_current_user( 0 );
				update_post_meta( $this->hamburg, $key, 'Asia/Tokyo' );
				array_map( 'wp_delete_post_revision', wp_get_post_revisions( $this->hamburg ) );
				wp_save_post_revision( $this->hamburg );
				update_post_meta( $this->hamburg, $key, 'Europe/Berlin' );
				$this->assertSame( 'Europe/Berlin', Field::Time_Zone->of( $this->hamburg ) );

				wp_set_current_user( $user_id );
				$way();
				if ( $user_id === $this->head ) {
					$this->assertSame( 'Europe/Berlin', Field::Time_Zone->of( $this->hamburg ), $name );
				} elseif ( 'right to the post meta' !== $name ) {
					$this->assertNotSame( 'Europe/Berlin', Field::Time_Zone->of( $this->hamburg ), "$name leads there" );
				}
			}
		}
	}
}
