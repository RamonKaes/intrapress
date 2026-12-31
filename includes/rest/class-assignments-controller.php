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
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Role_Status;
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
 * The list has what somebody may see and is no longer than that, as the list of users in WordPress has only authors for those who may not list all
 * users. Whatever is outside is neither in it nor in a number, and asking for it gives the same answer as asking for something that does not exist.
 *
 * It works as the routes of WordPress for posts and users. A transfer is a new assignment that says which one it `replaces`, so
 * that both changes are made or none.
 *
 * @since 0.1.0
 */
final class Assignments_Controller extends WP_REST_Controller {

	use List_Routes;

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
	 * Checks whether the list may be read: by those who may see assignments somewhere. Everybody may ask for their own.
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

		return current_user_can( Capabilities::READ_SOME_ASSIGNMENTS ) || ( $user_id > 0 && current_user_can( Capabilities::READ_ASSIGNMENTS, $user_id ) ) ? true : self::forbidden();
	}

	/**
	 * Returns the areas whose assignments the list has: those of whoever is logged in, and all of their own if they ask for these.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return list<Scope>|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function areas( WP_REST_Request $request ): array|WP_Error {
		$reader = get_current_user_id();
		$areas  = Access::areas( $reader, Module::Assignments, Right::Read );

		return $areas instanceof WP_Error || self::int( $request['user'] ) !== $reader ? $areas : array( ...$areas, Scope::person( $reader ) );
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
		$areas = self::areas( $request );
		if ( $areas instanceof WP_Error ) {
			return $areas;
		}
		$filters = array();
		foreach ( array( 'user', 'location', 'position' ) as $name ) {
			if ( isset( $request[ $name ] ) ) {
				$filters[ $name ] = self::int( $request[ $name ] );
			}
		}
		if ( isset( $request['department'] ) ) {
			$filters['departments'] = array( self::int( $request['department'] ) );
		}
		$status = Status::tryFrom( self::text( $request['status'] ) );
		if ( null !== $status ) {
			$filters['status'] = $status;
		}
		$filters['search'] = trim( self::text( $request['search'] ) );

		list( $page, $per_page ) = self::page( $request );
		$found                   = Query::find( $areas, $filters, $page, $per_page, 'first_day' === $request['orderby'] ? 'first_day' : 'person', 'desc' !== $request['order'] );
		if ( ! $found instanceof WP_Error ) {
			// For their names, with one query.
			cache_users( array_map( static fn ( Assignment $item ): int => $item->user_id, $found['items'] ) );
		}

		return $found instanceof WP_Error ? $found : $this->answer_with_list( $request, $found['items'], $found['total'], fn ( Assignment $item ): WP_REST_Response|WP_Error => $this->prepare_item_for_response( $item, $request ) );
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
		$new = $old > 0 ? Editor::transfer( $old, self::values( $request ), '', Capabilities::may_assign( Capabilities::EDIT_ASSIGNMENTS ) ) : Editor::add( self::values( $request ), Capabilities::may_assign( Capabilities::EDIT_ASSIGNMENTS ) );
		if ( $new instanceof WP_Error ) {
			return $new;
		}
		$request->set_param( 'context', 'edit' );
		$response = $this->prepare_item_for_response( $new, $request );
		if ( $response instanceof WP_REST_Response ) {
			$response->set_status( 201 );
			$response->header( 'Location', rest_url( self::ROUTES . '/' . self::BASE . '/' . $new->id ) );
		}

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
		$after = Editor::change( $id, $values, '', Capabilities::may_assign( Capabilities::EDIT_ASSIGNMENTS ) );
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
		$deleted = Editor::delete( self::int( $request['id'] ), '', Capabilities::may_assign( Capabilities::DELETE_ASSIGNMENTS ) );
		if ( $deleted instanceof WP_Error ) {
			return $deleted;
		}
		$request->set_param( 'context', 'edit' );
		$previous = $this->prepare_item_for_response( $deleted, $request );

		return $previous instanceof WP_Error ? $previous : new WP_REST_Response(
			array(
				'deleted'  => true,
				'previous' => $previous->get_data(),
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
	 * @return WP_REST_Response|WP_Error An error if nobody knows which role comes with it.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function prepare_item_for_response( $item, $request ) {
		$role = Role_By_Position::of( $item );
		if ( $role instanceof WP_Error ) {
			return $role;
		}
		$values = $item->values();
		if ( ! current_user_can( Capabilities::READ_ASSIGNMENTS, $item->user_id ) ) {
			// It is about all tasks of the person: a mark that is missing or goes away would tell of another one.
			unset( $values['main_task'] );
		}
		$user    = get_userdata( $item->user_id );
		$objects = array(
			'user'       => $item->user_id,
			'department' => $item->department_id,
			'location'   => $item->location_id,
			'position'   => $item->position_id,
		);

		return $this->answer_with_item(
			$request,
			array( 'id' => $item->id ) + $values + array(
				'user_name'     => false === $user ? '' : $user->display_name,
				'starts_at_gmt' => mysql_to_rfc3339( $item->starts_at ),
				'ends_at_gmt'   => null === $item->ends_at ? null : mysql_to_rfc3339( $item->ends_at ),
				'status'        => $item->status( time() )->value,
				'role'          => $role->role->key ?? '',
				'role_status'   => $role?->status()->value ?? '',
			),
			$objects,
			self::allowed( $item, Capabilities::READ_ASSIGNMENTS, Capabilities::EDIT_ASSIGNMENTS, Capabilities::DELETE_ASSIGNMENTS )
		);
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
				'user_name'     => array(
					'description' => __( 'The name of the person.', 'intrapress' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'department'    => array( 'description' => __( 'The ID of the department, or 0 if this is the main location of the person.', 'intrapress' ) ) + $id,
				'location'      => array( 'description' => __( 'The ID of the location, or 0 for all locations.', 'intrapress' ) ) + $id,
				'position'      => array( 'description' => __( 'The ID of the position, or 0 for none.', 'intrapress' ) ) + $id,
				'main_task'     => array(
					'description' => __( 'Whether it is marked as the main task. If several are at the same time, the one that began last counts, and if none is, the one that began first. Only for those who may see all assignments of the person.', 'intrapress' ),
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
				'role'          => array(
					'description' => __( 'The role that comes with the position, or an empty text if there is none.', 'intrapress' ),
					'type'        => 'string',
					'readonly'    => true,
				),
				'role_status'   => array(
					'description' => __( 'What became of that role. Only days somebody has confirmed count. An empty text if there is none.', 'intrapress' ),
					'type'        => 'string',
					'enum'        => array( '', ...array_column( Role_Status::cases(), 'value' ) ),
					'readonly'    => true,
				),
			);
			$this->schema = self::schema_of( 'intrapress-assignment', $properties );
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

		return $params + self::order_params();
	}
}
