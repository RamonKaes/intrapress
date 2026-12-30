<?php
/**
 * REST API for the reach of an audience.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use Closure;
use IntraPress\Audience\Field;
use IntraPress\Audience\Reach;
use IntraPress\Audience\Senders;
use IntraPress\Capabilities;
use IntraPress\Permissions\Scope;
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
						'sender'    => array(
							'description' => __( 'Area in whose name the content is written, as key. Without it the right for each area is needed.', 'intrapress' ),
							'type'        => 'string',
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Checks whether somebody writes contents of any kind, and to the areas they ask about. What is no rule is refused later, with the reason.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item_permissions_check( $request ) {
		if ( ! Capabilities::may_publish_somewhere() ) {
			return new WP_Error( 'intrapress_cannot_read_reach', __( 'Sorry, you are not allowed to know how many people an audience has.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
		}
		$rules    = Field::parse( $request[ Field::NAME ] );
		$may      = self::question( $request );
		$is_exact = $rules instanceof WP_Error || $may instanceof WP_Error ? null : Reach::is_exact_for( get_current_user_id(), $rules, $may );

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
		$may   = self::question( $request );
		if ( $may instanceof WP_Error ) {
			return $may;
		}
		$reach = $rules instanceof WP_Error ? $rules : Reach::for_user( get_current_user_id(), $rules, $may );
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
	 * Returns the question whether whoever asks may write to areas, with the sender that was sent. One module is enough: the number is the same in all of them.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Closure|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @phpstan-return (Closure(list<Scope>): bool)|WP_Error
	 */
	private static function question( WP_REST_Request $request ): Closure|WP_Error {
		$key    = is_string( $request['sender'] ) ? $request['sender'] : '';
		$sender = '' === $key ? null : Senders::from_key( $key );
		if ( '' !== $key && null === $sender ) {
			return Senders::refuse( __( 'It has to be the key of an area.', 'intrapress' ) );
		}

		return Capabilities::may_address_somehow( $sender );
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
