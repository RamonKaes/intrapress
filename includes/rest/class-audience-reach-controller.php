<?php
/**
 * REST API for the reach of an audience.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Audience\Field;
use IntraPress\Audience\Reach;
use IntraPress\Capabilities;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Tells an author how many people an audience has, before the content is saved.
 *
 * It changes nothing. It is `POST` because the rules can be too long for an address, as in the block renderer of WordPress. Who may know the number is decided by `Reach`.
 *
 * @since 0.1.0
 */
final class Audience_Reach_Controller extends WP_REST_Controller {

	/**
	 * Namespace of the route.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const ROUTES = 'intrapress/v1';

	/**
	 * Base of the route.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const BASE = 'audience-reach';

	/**
	 * Sets up the controller.
	 *
	 * @since 0.1.0
	 */
	public function __construct() {
		$this->namespace = self::ROUTES;
		$this->rest_base = self::BASE;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( new self(), 'register_routes' ) );
	}

	/**
	 * Registers the route.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		register_rest_route(
			self::ROUTES,
			'/' . self::BASE,
			array(
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => array(
						Field::NAME => array(
							'type'     => 'array',
							'required' => true,
						) + Field::schema(),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Checks whether somebody writes contents, and to the areas they ask about. What is no rule is refused later, with the reason.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item_permissions_check( $request ) {
		if ( ! current_user_can( Capabilities::PUBLISH_SOME_NEWS ) ) {
			return new WP_Error( 'intrapress_cannot_read_reach', __( 'Sorry, you are not allowed to know how many people an audience has.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
		}
		$rules    = Field::parse( $request[ Field::NAME ] );
		$is_exact = $rules instanceof WP_Error ? null : Reach::is_exact_for( get_current_user_id(), $rules, Capabilities::may_address() );

		return $is_exact instanceof WP_Error ? $is_exact : true;
	}

	/**
	 * Returns the number.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item( $request ) {
		$rules = Field::parse( $request[ Field::NAME ] );
		$reach = $rules instanceof WP_Error ? $rules : Reach::for_user( get_current_user_id(), $rules, Capabilities::may_address() );
		if ( $reach instanceof WP_Error ) {
			return $reach;
		}

		return new WP_REST_Response(
			array(
				'people'   => $reach->people,
				'is_exact' => $reach->is_exact,
				'text'     => $reach->text(),
			)
		);
	}

	/**
	 * Returns the schema of an answer.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => 'audience-reach',
			'type'       => 'object',
			'properties' => array(
				'people'   => array(
					'description' => __( 'The number of people who belong to the audience now, each counted once. If it is not exact, it is rounded down to tens.', 'intrapress' ),
					'type'        => 'integer',
					'readonly'    => true,
				),
				'is_exact' => array(
					'description' => __( 'Whether the number is exact. It is for those who may see the assignments there.', 'intrapress' ),
					'type'        => 'boolean',
					'readonly'    => true,
				),
				'text'     => array(
					'description' => __( 'The number as a sentence.', 'intrapress' ),
					'type'        => 'string',
					'readonly'    => true,
				),
			),
		);
	}
}
