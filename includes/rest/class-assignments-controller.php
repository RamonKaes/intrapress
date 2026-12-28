<?php
/**
 * REST API of the assignments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Assignments\Editor;
use IntraPress\Assignments\Query;
use IntraPress\Assignments\Status;
use IntraPress\Capabilities;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Lets those with the right read and change assignments, and everybody read their own.
 *
 * It works as the routes of WordPress for posts and users. A transfer is a new assignment that says which one it `replaces`, so
 * that both changes are made or none.
 *
 * @since 0.1.0
 */
final class Assignments_Controller extends WP_REST_Controller {

	/**
	 * Namespace of the routes.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const ROUTES = 'intrapress/v1';

	/**
	 * Path of the routes.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const BASE = 'assignments';

	/**
	 * Fields that can be written.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private const WRITABLE = array( 'user', 'department', 'location', 'position', 'main_task', 'first_day', 'last_day' );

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
	 * Registers the routes.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		register_rest_route(
			self::ROUTES,
			'/' . self::BASE,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE ) + array(
						'replaces' => array(
							'description' => __( 'The ID of the assignment that ends on the day before this one begins, if it does not end earlier. Fields that are not given are taken from it.', 'intrapress' ),
							'type'        => 'integer',
							'minimum'     => 1,
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
		register_rest_route(
			self::ROUTES,
			'/' . self::BASE . '/(?P<id>[\d]+)',
			array(
				'args'   => array(
					'id' => array(
						'description' => __( 'Unique identifier for the assignment.', 'intrapress' ),
						'type'        => 'integer',
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'context' => $this->get_context_param( array( 'default' => 'view' ) ),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_item' ),
					'permission_callback' => array( $this, 'update_item_permissions_check' ),
					'args'                => $this->get_endpoint_args_for_item_schema( WP_REST_Server::EDITABLE ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
					'args'                => array(
						'force' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Required to be true, as assignments do not support trashing.', 'intrapress' ),
						),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Reads a number that WordPress has checked, or 0 for none.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	private static function int( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Refuses a request. The answer is the same whether an assignment exists or not.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	private static function forbidden(): WP_Error {
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Returns the question whether the current user has a right for an assignment or a person. The editor asks it again while nobody else
	 * can change the assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param string $right Right.
	 * @return callable(Assignment|int): bool
	 */
	private static function may( string $right ): callable {
		return static fn ( Assignment|int $about ): bool => current_user_can( $right, $about );
	}

	/**
	 * Checks a right for an assignment, which is one for its place or for its person.
	 *
	 * Whoever has the right for everybody learns that an assignment does not exist. Others are refused in the same way then.
	 *
	 * @since 0.1.0
	 *
	 * @param string          $right   Right.
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function check( string $right, WP_REST_Request $request ): bool|WP_Error {
		if ( ! is_user_logged_in() ) {
			return self::forbidden();
		}
		if ( current_user_can( $right ) ) {
			return true;
		}
		$found = Assignments::get( self::int( $request['id'] ) );
		if ( $found instanceof WP_Error ) {
			return $found;
		}

		return null !== $found && current_user_can( $right, $found ) ? true : self::forbidden();
	}

	/**
	 * Checks whether the list may be read. Everybody may ask for their own.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items_permissions_check( $request ) {
		$user_id = self::int( $request['user'] );

		return current_user_can( Capabilities::READ_ASSIGNMENTS ) || ( $user_id > 0 && current_user_can( Capabilities::READ_ASSIGNMENTS, $user_id ) ) ? true : self::forbidden();
	}

	/**
	 * Checks whether an assignment may be read.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item_permissions_check( $request ) {
		return self::check( Capabilities::READ_ASSIGNMENTS, $request );
	}

	/**
	 * Checks whether somebody may be assigned: there, and with a transfer also taken from where they are.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item_permissions_check( $request ) {
		$replaced = self::int( $request['replaces'] );
		$before   = $replaced > 0 ? Assignments::get( $replaced ) : null;
		if ( $before instanceof WP_Error ) {
			return current_user_can( Capabilities::EDIT_ASSIGNMENTS ) ? $before : self::forbidden();
		}
		if ( $replaced > 0 && ! current_user_can( Capabilities::EDIT_ASSIGNMENTS, $before ) ) {
			return self::forbidden();
		}
		// Only the place counts here; whether the rest is possible is said later.
		$place = Scope::of_place( self::int( $request['department'] ?? $before?->department_id ), self::int( $request['location'] ?? $before?->location_id ) );

		return current_user_can( Capabilities::EDIT_ASSIGNMENTS, $place ) ? true : self::forbidden();
	}

	/**
	 * Checks whether an assignment may be changed.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item_permissions_check( $request ) {
		return self::check( Capabilities::EDIT_ASSIGNMENTS, $request );
	}

	/**
	 * Checks whether an assignment may be deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_item_permissions_check( $request ) {
		return self::check( Capabilities::DELETE_ASSIGNMENTS, $request );
	}

	/**
	 * Returns a page of the assignments.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ) {
		$filters = array();
		foreach ( array( 'user', 'location', 'position' ) as $name ) {
			if ( isset( $request[ $name ] ) ) {
				$filters[ $name ] = self::int( $request[ $name ] );
			}
		}
		if ( isset( $request['department'] ) ) {
			$filters['departments'] = array( self::int( $request['department'] ) );
		}
		$status = Status::tryFrom( is_string( $request['status'] ) ? $request['status'] : '' );
		if ( null !== $status ) {
			$filters['status'] = $status;
		}
		$filters['search'] = is_string( $request['search'] ) ? trim( $request['search'] ) : '';

		// WordPress checks no parameter that is null, as JSON can have it.
		$page     = max( 1, self::int( $request['page'] ) );
		$per_page = max( 1, self::int( $request['per_page'] ) );
		$found    = Query::find( $filters, $page, $per_page, 'first_day' === $request['orderby'] ? 'first_day' : 'person', 'desc' !== $request['order'] );
		if ( $found instanceof WP_Error ) {
			return $found;
		}
		$pages = (int) ceil( $found['total'] / $per_page );
		if ( $page > $pages && $found['total'] > 0 ) {
			return new WP_Error( 'rest_assignment_invalid_page_number', __( 'The page number requested is larger than the number of pages available.', 'intrapress' ), array( 'status' => 400 ) );
		}

		$items = array();
		if ( 'HEAD' !== $request->get_method() ) {
			foreach ( $found['items'] as $assignment ) {
				$items[] = $this->prepare_response_for_collection( $this->prepare_item_for_response( $assignment, $request ) );
			}
		}
		$response = new WP_REST_Response( $items );
		$response->header( 'X-WP-Total', (string) $found['total'] );
		$response->header( 'X-WP-TotalPages', (string) $pages );
		$base = add_query_arg( urlencode_deep( $request->get_query_params() ), rest_url( self::ROUTES . '/' . self::BASE ) );
		if ( $page > 1 ) {
			$response->link_header( 'prev', add_query_arg( 'page', max( 1, min( $page - 1, $pages ) ), $base ) );
		}
		if ( $pages > $page ) {
			$response->link_header( 'next', add_query_arg( 'page', $page + 1, $base ) );
		}

		return $response;
	}

	/**
	 * Returns an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) {
		$found = Assignments::get( self::int( $request['id'] ) ) ?? new WP_Error( 'rest_assignment_invalid_id', __( 'Invalid assignment ID.', 'intrapress' ), array( 'status' => 404 ) );

		return $found instanceof WP_Error ? $found : $this->prepare_item_for_response( $found, $request );
	}

	/**
	 * Returns the values of a request that can be stored.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array<string, mixed>
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function values( WP_REST_Request $request ): array {
		$values = array();
		foreach ( self::WRITABLE as $name ) {
			if ( isset( $request[ $name ] ) ) {
				$values[ $name ] = $request[ $name ];
			}
		}

		return $values;
	}

	/**
	 * Adds an assignment, or transfers the person from the one it replaces.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item( $request ) {
		$old = self::int( $request['replaces'] );
		if ( $old > 0 ) {
			// The right was checked for the person in the request.
			$before = Assignments::get( $old );
			if ( $before instanceof WP_Error ) {
				return $before;
			}
			if ( self::int( $request['user'] ) !== $before?->user_id ) {
				return new WP_Error( 'rest_invalid_param', __( 'The person has no assignment with this ID that could be replaced.', 'intrapress' ), array( 'status' => 400 ) );
			}
		}
		$new = $old > 0 ? Editor::transfer( $old, self::values( $request ), '', self::may( Capabilities::EDIT_ASSIGNMENTS ) ) : Editor::add( self::values( $request ), self::may( Capabilities::EDIT_ASSIGNMENTS ) );
		if ( $new instanceof WP_Error ) {
			return $new;
		}
		$request->set_param( 'context', 'edit' );
		$response = $this->prepare_item_for_response( $new, $request );
		$response->set_status( 201 );
		$response->header( 'Location', rest_url( self::ROUTES . '/' . self::BASE . '/' . $new->id ) );

		return $response;
	}

	/**
	 * Changes an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( $request ) {
		$id     = self::int( $request['id'] );
		$values = self::values( $request );
		if ( isset( $values['user'] ) ) {
			$before = Assignments::get( $id );
			if ( $before instanceof Assignment && $before->user_id !== $values['user'] ) {
				return new WP_Error( 'rest_invalid_param', __( 'An assignment stays with its person. Delete it and add a new one.', 'intrapress' ), array( 'status' => 400 ) );
			}
		}
		$after = Editor::change( $id, $values, '', self::may( Capabilities::EDIT_ASSIGNMENTS ) );
		if ( $after instanceof WP_Error ) {
			return $after;
		}
		$request->set_param( 'context', 'edit' );

		return $this->prepare_item_for_response( $after, $request );
	}

	/**
	 * Deletes an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_item( $request ) {
		if ( true !== $request['force'] ) {
			/* translators: %s: force=true. */
			return new WP_Error( 'rest_trash_not_supported', sprintf( __( "Assignments do not support trashing. Set '%s' to delete, or set the last day to end one.", 'intrapress' ), 'force=true' ), array( 'status' => 501 ) );
		}
		$deleted = Editor::delete( self::int( $request['id'] ), '', self::may( Capabilities::DELETE_ASSIGNMENTS ) );
		if ( $deleted instanceof WP_Error ) {
			return $deleted;
		}
		$request->set_param( 'context', 'edit' );

		return new WP_REST_Response(
			array(
				'deleted'  => true,
				'previous' => $this->prepare_item_for_response( $deleted, $request )->get_data(),
			)
		);
	}

	/**
	 * Prepares an assignment for the answer.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment      $item    Assignment.
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function prepare_item_for_response( $item, $request ) {
		$fields = $this->get_fields_for_response( $request );
		$values = array( 'id' => $item->id ) + $item->values() + array(
			'starts_at_gmt' => mysql_to_rfc3339( $item->starts_at ),
			'ends_at_gmt'   => null === $item->ends_at ? null : mysql_to_rfc3339( $item->ends_at ),
			'status'        => $item->status( time() )->value,
		);
		$data   = array_filter( $values, static fn ( string $name ): bool => rest_is_field_included( $name, $fields ), ARRAY_FILTER_USE_KEY );

		$context  = is_string( $request['context'] ) && '' !== $request['context'] ? $request['context'] : 'view';
		$data     = $this->add_additional_fields_to_object( $data, $request );
		$response = new WP_REST_Response( $this->filter_response_by_context( $data, $context ) );
		if ( rest_is_field_included( '_links', $fields ) || rest_is_field_included( '_embedded', $fields ) ) {
			$response->add_links( self::links( $item ) );
		}

		return $response;
	}

	/**
	 * Returns the links of an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @return array<non-falsy-string, array<string, mixed>>
	 */
	private static function links( Assignment $assignment ): array {
		$base  = self::ROUTES . '/' . self::BASE;
		$links = array(
			'self'       => array( 'href' => rest_url( $base . '/' . $assignment->id ) ),
			'collection' => array( 'href' => rest_url( $base ) ),
		);
		foreach ( array(
			'user'       => array( 'wp/v2/users/', $assignment->user_id ),
			'department' => array( self::ROUTES . '/departments/', $assignment->department_id ),
			'location'   => array( self::ROUTES . '/locations/', $assignment->location_id ),
			'position'   => array( self::ROUTES . '/positions/', $assignment->position_id ),
		) as $name => list( $path, $id ) ) {
			if ( 0 !== $id ) {
				$links[ "https://api.w.org/$name" ] = array(
					'href'       => rest_url( $path . $id ),
					'embeddable' => true,
				);
			}
		}

		return $links;
	}

	/**
	 * Returns the schema of an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @return array<mixed>
	 */
	public function get_item_schema() {
		if ( ! is_array( $this->schema ) || array() === $this->schema ) {
			$id   = array(
				'type'    => 'integer',
				'minimum' => 0,
			);
			$time = array(
				'type'     => array( 'string', 'null' ),
				'format'   => 'date-time',
				'readonly' => true,
			);

			$properties   = array(
				'id'            => array(
					'description' => __( 'Unique identifier for the assignment.', 'intrapress' ),
					'type'        => 'integer',
					'readonly'    => true,
				),
				'user'          => array(
					'description' => __( 'The ID of the person. It cannot be changed later.', 'intrapress' ),
					'type'        => 'integer',
					'minimum'     => 1,
					'required'    => true,
				),
				'department'    => array( 'description' => __( 'The ID of the department, or 0 if this is the main location of the person.', 'intrapress' ) ) + $id,
				'location'      => array( 'description' => __( 'The ID of the location, or 0 for all locations.', 'intrapress' ) ) + $id,
				'position'      => array( 'description' => __( 'The ID of the position, or 0 for none.', 'intrapress' ) ) + $id,
				'main_task'     => array(
					'description' => __( 'Whether it is marked as the main task. If several are at the same time, the one that began last counts, and if none is, the one that began first.', 'intrapress' ),
					'type'        => 'boolean',
				),
				'first_day'     => array(
					'description' => __( 'The first day, such as 2027-07-01, by the clock at the location.', 'intrapress' ),
					'type'        => 'string',
					'required'    => true,
				),
				'last_day'      => array(
					'description' => __( 'The last day, which still counts. An empty text if the end is open.', 'intrapress' ),
					'type'        => 'string',
				),
				'starts_at_gmt' => array( 'description' => __( 'The moment from which it holds, as GMT.', 'intrapress' ) ) + $time,
				'ends_at_gmt'   => array( 'description' => __( 'The moment from which it no longer holds, as GMT, or null if the end is open.', 'intrapress' ) ) + $time,
				'status'        => array(
					'description' => __( 'Whether it holds now, later or no longer.', 'intrapress' ),
					'type'        => 'string',
					'enum'        => array_column( Status::cases(), 'value' ),
					'readonly'    => true,
				),
			);
			$this->schema = array(
				'$schema'    => 'http://json-schema.org/draft-04/schema#',
				'title'      => 'intrapress-assignment',
				'type'       => 'object',
				'properties' => array_map( static fn ( array $property ): array => $property + array( 'context' => array( 'view', 'edit', 'embed' ) ), $properties ),
			);
		}

		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Returns the parameters of the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<mixed>
	 */
	public function get_collection_params() {
		$params            = parent::get_collection_params();
		$params['context'] = $this->get_context_param( array( 'default' => 'view' ) );
		$params['search']  = array( 'description' => __( 'Limit results to people whose name contains this. For those who may list users, also whose username or email address contains it.', 'intrapress' ) ) + (array) $params['search'];

		$id = array(
			'type'    => 'integer',
			'minimum' => 0,
		);

		$params['user']       = array( 'description' => __( 'Limit results to a person.', 'intrapress' ) ) + $id;
		$params['department'] = array( 'description' => __( 'Limit results to a department, without its sub-departments, or 0 for the main locations.', 'intrapress' ) ) + $id;
		$params['location']   = array( 'description' => __( 'Limit results to a location, or 0 for those for all locations.', 'intrapress' ) ) + $id;
		$params['position']   = array( 'description' => __( 'Limit results to a position, or 0 for those without one.', 'intrapress' ) ) + $id;
		$params['status']     = array(
			'description' => __( 'Limit results to assignments that hold now, later or no longer.', 'intrapress' ),
			'type'        => 'string',
			'enum'        => array_column( Status::cases(), 'value' ),
		);
		$params['orderby']    = array(
			'description' => __( 'Sort by the name of the person or by the first day.', 'intrapress' ),
			'type'        => 'string',
			'default'     => 'person',
			'enum'        => array( 'person', 'first_day' ),
		);
		$params['order']      = array(
			'description' => __( 'Order sort attribute ascending or descending.', 'intrapress' ),
			'type'        => 'string',
			'default'     => 'asc',
			'enum'        => array( 'asc', 'desc' ),
		);

		return $params;
	}
}
