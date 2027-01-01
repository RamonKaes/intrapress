<?php
/**
 * REST controller for the areas with info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Info_Pages\Area_Page;
use IntraPress\Info_Pages\Page_Areas;
use IntraPress\Permissions\Module;
use IntraPress\Visibility\Reader;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * The areas with a page for whoever asks, at `/intrapress/v1/info-page-areas`. An area with hidden pages only is not there, and nothing says so.
 *
 * @since 0.1.0
 */
final class Info_Page_Areas_Controller extends WP_REST_Controller {

	use List_Routes;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( new self(), 'register_routes' ) );
	}

	/**
	 * Registers the route. As those for the pages it is there only while the module is on.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		if ( ! Module::Info_Pages->is_on() ) {
			return;
		}
		register_rest_route(
			'intrapress/v1',
			'/info-page-areas',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => array( 'context' => $this->get_context_param( array( 'default' => 'view' ) ) ),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Checks whether somebody may read, as for the list of the pages. If it cannot be found out what they see, it says so, since an empty list would say that there is nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items_permissions_check( $request ): true|WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- As in WordPress.
		return current_user_can( 'read' ) ? Reader::unreadable( get_current_user_id() ) ?? true : self::forbidden();
	}

	/**
	 * Returns the areas in the order of `/info/`.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ): WP_REST_Response {
		$data = array();
		foreach ( 'HEAD' === $request->get_method() ? array() : Page_Areas::names() as $key => $name ) {
			$area   = array(
				'key'  => $key,
				'name' => $name,
				'link' => Area_Page::link( $key ),
			);
			$data[] = $this->prepare_response_for_collection( $this->prepare_item_for_response( $area, $request ) );
		}

		return new WP_REST_Response( $data );
	}

	/**
	 * Prepares an area for the answer.
	 *
	 * @since 0.1.0
	 *
	 * @param array{key: string, name: string, link: string} $item    Area.
	 * @param WP_REST_Request                                $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function prepare_item_for_response( $item, $request ): WP_REST_Response {
		$fields = $this->get_fields_for_response( $request );
		$data   = array_filter( $item, static fn ( string $name ): bool => rest_is_field_included( $name, $fields ), ARRAY_FILTER_USE_KEY );

		return new WP_REST_Response( $this->filter_response_by_context( $this->add_additional_fields_to_object( $data, $request ), self::text( $request['context'] ) ) );
	}

	/**
	 * Returns the schema of an area.
	 *
	 * @since 0.1.0
	 *
	 * @return mixed[]
	 */
	public function get_item_schema() {
		return $this->add_additional_fields_schema(
			self::schema_of(
				'info-page-area',
				array(
					'key'  => array(
						'description' => __( 'Key of the area, as in the field sender of a page, such as location-3.', 'intrapress' ),
						'type'        => 'string',
						'readonly'    => true,
					),
					'name' => array(
						'description' => __( 'Name of the area.', 'intrapress' ),
						'type'        => 'string',
						'readonly'    => true,
					),
					'link' => array(
						'description' => __( 'URL of the list of its pages.', 'intrapress' ),
						'type'        => 'string',
						'format'      => 'uri',
						'readonly'    => true,
					),
				)
			)
		);
	}
}
