<?php
/**
 * REST API of the granted roles.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Assignments\Status;
use IntraPress\Capabilities;
use IntraPress\Permissions\Editor;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Grant_Query;
use IntraPress\Permissions\Grants;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Lets those with the right give roles, change their days and take them back.
 *
 * The area is named twice, by its kind and by department and location. Otherwise a program that forgets the department would give a role for the whole
 * organization.
 *
 * @since 0.1.0
 */
final class Grants_Controller extends Roles_Controller {

	/**
	 * Kinds of areas that can be given.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private const SCOPES = array( 'organization', 'location', 'department', 'team' );

	/**
	 * Sets up the controller.
	 *
	 * @since 0.1.0
	 */
	public function __construct() {
		$this->namespace = self::ROUTES;
		$this->rest_base = 'grants';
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
		$creating          = $this->get_endpoint_args_for_item_schema( WP_REST_Server::CREATABLE );
		$creating['role']  = array( 'enum' => array_keys( array_filter( Roles::all(), static fn ( $role ): bool => array() !== $role->scopes ) ) ) + (array) $creating['role'];
		$creating['scope'] = array(
			'description' => __( 'The kind of area. It has to fit to department and location: organization has neither, team has both.', 'intrapress' ),
			'enum'        => self::SCOPES,
		) + (array) $creating['scope'];
		foreach ( array( 'user', 'role', 'scope', 'first_day' ) as $name ) {
			$creating[ $name ] = array( 'required' => true ) + (array) $creating[ $name ];
		}

		$this->add_routes(
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_item' ),
				'permission_callback' => array( $this, 'create_item_permissions_check' ),
				'args'                => $creating,
			),
			$this->get_endpoint_args_for_item_schema( WP_REST_Server::EDITABLE ),
			array(
				'force' => array(
					'type'        => 'boolean',
					'default'     => false,
					'description' => __( 'Required to be true, as roles do not support trashing.', 'intrapress' ),
				),
			)
		);
	}

	/**
	 * Returns the area a role is wanted for.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Scope|null Null if its kind does not fit to department and location.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function wanted( WP_REST_Request $request ): ?Scope {
		return Scope::from_columns( self::text( $request['scope'] ), self::int( $request['department'] ), self::int( $request['location'] ) );
	}

	/**
	 * Checks whether a role may be read.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item_permissions_check( $request ) {
		return $this->check( Capabilities::READ_GRANTS, Grants::get( self::int( $request['id'] ) ) );
	}

	/**
	 * Checks whether roles may be given in an area. Whether it may be this role, for this time and this person is asked by the editor.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item_permissions_check( $request ) {
		$scope = self::wanted( $request );
		// Whoever may give roles somewhere learns that this is no area.
		$may = null === $scope ? current_user_can( Capabilities::READ_SOME_GRANTS ) : current_user_can( Capabilities::EDIT_GRANTS, $scope );

		return $may ? true : self::forbidden();
	}

	/**
	 * Checks whether the days of a role may be changed. More of them need the right to give it as well, which is asked by the editor.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item_permissions_check( $request ) {
		return $this->check( Capabilities::DELETE_GRANTS, Grants::get( self::int( $request['id'] ) ) );
	}

	/**
	 * Checks whether a role may be taken back.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_item_permissions_check( $request ) {
		return $this->update_item_permissions_check( $request );
	}

	/**
	 * Returns a page of the granted roles.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ) {
		$filters = self::filters( $request );
		$status  = Status::tryFrom( self::text( $request['status'] ) );
		if ( null !== $status ) {
			$filters['status'] = $status;
		}
		list( $page, $per_page ) = self::page( $request );
		$found                   = Grant_Query::find( $filters, $page, $per_page, 'first_day' === $request['orderby'] ? 'first_day' : 'person', 'desc' !== $request['order'] );

		return $found instanceof WP_Error ? $found : $this->answer_with_list( $request, $found['items'], $found['total'], fn ( Grant $item ): WP_REST_Response => $this->prepare_item_for_response( $item, $request ) );
	}

	/**
	 * Returns a granted role.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) {
		$found = Grants::get( self::int( $request['id'] ) ) ?? self::missing();

		return $found instanceof WP_Error ? $found : $this->prepare_item_for_response( $found, $request );
	}

	/**
	 * Gives a role.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item( $request ) {
		$scope = self::wanted( $request );
		if ( null === $scope ) {
			return new WP_Error( 'rest_invalid_param', __( 'The kind of area does not fit to department and location.', 'intrapress' ), array( 'status' => 400 ) );
		}
		$new = Editor::add( self::int( $request['user'] ), self::text( $request['role'] ), $scope, self::text( $request['first_day'] ), self::text( $request['last_day'] ), Capabilities::may_grant() );
		if ( $new instanceof WP_Error ) {
			return $new;
		}
		$request->set_param( 'context', 'edit' );
		$response = $this->prepare_item_for_response( $new, $request );
		$response->set_status( 201 );
		$response->header( 'Location', rest_url( $this->namespace . '/' . $this->rest_base . '/' . $new->id ) );

		return $response;
	}

	/**
	 * Changes the days of a role. A value of another field is refused, unless it is the one it has.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( $request ) {
		$before = Grants::get( self::int( $request['id'] ) ) ?? self::missing();
		if ( $before instanceof WP_Error ) {
			return $before;
		}
		$values = self::values( $before );
		foreach ( array( 'user', 'role', 'scope', 'department', 'location' ) as $name ) {
			if ( isset( $request[ $name ] ) && $request[ $name ] !== $values[ $name ] ) {
				return new WP_Error( 'rest_invalid_param', __( 'Only the days of a role can be changed. Take it back and give another one.', 'intrapress' ), array( 'status' => 400 ) );
			}
		}
		// A day that is not given stays as it is. So the change is refused if somebody else has changed it since it was read.
		$first = isset( $request['first_day'] ) ? self::text( $request['first_day'] ) : $before->first_day;
		$last  = isset( $request['last_day'] ) ? self::text( $request['last_day'] ) : (string) $before->last_day;
		$after = Editor::change( $before->id, $first, $last, $before->state(), Capabilities::may_grant() );
		if ( $after instanceof WP_Error ) {
			return $after;
		}
		$request->set_param( 'context', 'edit' );

		return $this->prepare_item_for_response( $after, $request );
	}

	/**
	 * Takes a role back.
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
			return new WP_Error( 'rest_trash_not_supported', sprintf( __( "Roles do not support trashing. Set '%s' to take it back, or set the last day to end it.", 'intrapress' ), 'force=true' ), array( 'status' => 501 ) );
		}
		$deleted = Editor::delete( self::int( $request['id'] ), '', Capabilities::may_grant() );
		if ( $deleted instanceof WP_Error ) {
			return $deleted;
		}
		$request->set_param( 'context', 'edit' );

		return self::deleted( $this->prepare_item_for_response( $deleted, $request ) );
	}

	/**
	 * Prepares a granted role for the answer.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant           $item    Grant.
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function prepare_item_for_response( $item, $request ) {
		$values = self::values( $item );

		return $this->answer_with_item(
			$request,
			array( 'id' => $item->id ) + $values + array( 'status' => $item->status( time() )->value ),
			array(
				'user'       => $item->user_id,
				'department' => Scope_Type::Committee === $item->scope?->type ? 0 : (int) $item->scope?->id,
				'location'   => (int) $item->scope?->location_id,
			),
			self::allowed( $item, Capabilities::READ_GRANTS, Capabilities::DELETE_GRANTS, Capabilities::DELETE_GRANTS )
		);
	}

	/**
	 * Returns the schema of a granted role.
	 *
	 * @since 0.1.0
	 *
	 * @return array<mixed>
	 */
	public function get_item_schema() {
		if ( ! is_array( $this->schema ) || array() === $this->schema ) {
			$this->schema = self::schema_of(
				'intrapress-grant',
				self::properties() + array(
					'status' => array(
						'description' => __( 'Whether it holds now, later or no longer.', 'intrapress' ),
						'type'        => 'string',
						'enum'        => array_column( Status::cases(), 'value' ),
						'readonly'    => true,
					),
				)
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
		return parent::get_collection_params() + array(
			'status' => array(
				'description' => __( 'Limit results to roles that hold now, later or no longer.', 'intrapress' ),
				'type'        => 'string',
				'enum'        => array_column( Status::cases(), 'value' ),
			),
		);
	}
}
