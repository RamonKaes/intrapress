<?php
/**
 * What the routes for roles have in common.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Capabilities;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Lets those with the right read who has which role, and everybody read their own.
 *
 * A list is about one area, one person or everything outside of the protected areas, and the right is asked for exactly that. So nobody gets a list that
 * is silently shorter than what they asked for.
 *
 * @since 0.1.0
 *
 * @phpstan-type Filters array{areas?: list<Scope>, user?: int, role?: string, departments?: list<int>, location?: int, search?: string}
 */
abstract class Roles_Controller extends WP_REST_Controller {

	use List_Routes;

	/**
	 * Namespace of the routes.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	protected const ROUTES = 'intrapress/v1';

	/**
	 * Registers the routes for a list and for a single item.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $creating Endpoint to create an item, or an empty array if there is none.
	 * @param array<mixed> $changing Parameters to change an item.
	 * @param array<mixed> $deleting Parameters to delete an item.
	 */
	protected function add_routes( array $creating, array $changing, array $deleting ): void {
		register_rest_route(
			self::ROUTES,
			'/' . $this->rest_base,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
				...( array() === $creating ? array() : array( $creating ) ),
			)
		);
		register_rest_route(
			self::ROUTES,
			'/' . $this->rest_base . '/(?P<id>[\d]+)',
			array(
				'args'   => array(
					'id' => array(
						'description' => __( 'Unique identifier for the role of a person.', 'intrapress' ),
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
					'args'                => $changing,
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_item' ),
					'permission_callback' => array( $this, 'delete_item_permissions_check' ),
					'args'                => $deleting,
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Returns the area a list is about.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Scope
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function area( WP_REST_Request $request ): Scope {
		$department_id = self::int( $request['department'] );
		$location_id   = self::int( $request['location'] );

		return 0 === $department_id && 0 === $location_id ? Scope::organization() : Scope::of_place( $department_id, $location_id );
	}

	/**
	 * Tells whether somebody asks for their own roles.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function is_own( WP_REST_Request $request ): bool {
		$user_id = self::int( $request['user'] );

		return $user_id > 0 && get_current_user_id() === $user_id;
	}

	/**
	 * Checks whether the list may be read.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items_permissions_check( $request ) {
		return current_user_can( Capabilities::READ_GRANTS, self::is_own( $request ) ? get_current_user_id() : self::area( $request ) ) ? true : self::forbidden();
	}

	/**
	 * Returns the conditions of a list.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 * @phpstan-return Filters
	 */
	protected static function filters( WP_REST_Request $request ): array {
		$filters = array( 'search' => trim( self::text( $request['search'] ) ) );
		if ( ! self::is_own( $request ) ) {
			// What is in a committee or of an unknown kind is in no area and not in the list. Somebody's own list has it.
			$filters['areas'] = array( self::area( $request ) );
		}
		foreach ( array( 'user', 'location' ) as $name ) {
			$id = self::int( $request[ $name ] );
			if ( $id > 0 ) {
				$filters[ $name ] = $id;
			}
		}
		$department_id = self::int( $request['department'] );
		if ( $department_id > 0 ) {
			$filters['departments'] = array( $department_id );
		}
		if ( '' !== self::text( $request['role'] ) ) {
			$filters['role'] = self::text( $request['role'] );
		}

		return $filters;
	}

	/**
	 * Checks a right for the role of a person.
	 *
	 * Whoever may read all learns that there is none. Others are refused in the same way then. A role somebody may not read is one that does not exist for
	 * those who may read all others.
	 *
	 * @since 0.1.0
	 *
	 * @param string              $right Right to read, to give or to take away.
	 * @param Grant|WP_Error|null $found What was found: null for nothing, an error if the database did not answer.
	 * @return true|WP_Error
	 */
	protected function check( string $right, Grant|WP_Error|null $found ): bool|WP_Error {
		if ( ! is_user_logged_in() ) {
			return self::forbidden();
		}
		if ( $found instanceof WP_Error || ( null !== $found && current_user_can( $right, $found ) ) ) {
			return $found instanceof WP_Error ? $found : true;
		}
		$is_known = null !== $found && current_user_can( Capabilities::READ_GRANTS, $found );

		return ! $is_known && current_user_can( Capabilities::READ_GRANTS ) ? self::missing() : self::forbidden();
	}

	/**
	 * Returns the error if there is no role with an ID.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	protected static function missing(): WP_Error {
		return new WP_Error( 'rest_role_invalid_id', __( 'Invalid ID of the role of a person.', 'intrapress' ), array( 'status' => 404 ) );
	}

	/**
	 * Answers with what was deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Response|WP_Error $previous Item before.
	 * @return WP_REST_Response|WP_Error
	 */
	protected static function deleted( WP_REST_Response|WP_Error $previous ): WP_REST_Response|WP_Error {
		return $previous instanceof WP_Error ? $previous : new WP_REST_Response(
			array(
				'deleted'  => true,
				'previous' => $previous->get_data(),
			)
		);
	}

	/**
	 * Returns the values every role of a person has.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant Role, area and days.
	 * @return array<string, mixed>
	 */
	protected static function values( Grant $grant ): array {
		return array(
			'user'          => $grant->user_id,
			'role'          => $grant->role,
			'scope'         => $grant->scope->type->value ?? '',
			'department'    => true === $grant->scope?->is_in_department() ? $grant->scope->id : 0,
			'location'      => $grant->scope->location_id ?? 0,
			'first_day'     => $grant->first_day,
			'last_day'      => (string) $grant->last_day,
			'starts_at_gmt' => mysql_to_rfc3339( $grant->starts_at ),
			'ends_at_gmt'   => null === $grant->ends_at ? null : mysql_to_rfc3339( $grant->ends_at ),
		);
	}

	/**
	 * Returns the fields every role of a person has.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected static function properties(): array {
		$id   = array(
			'type'    => 'integer',
			'minimum' => 0,
		);
		$time = array(
			'type'     => array( 'string', 'null' ),
			'format'   => 'date-time',
			'readonly' => true,
		);

		return array(
			'id'            => array(
				'description' => __( 'Unique identifier for the role of a person.', 'intrapress' ),
				'type'        => 'integer',
				'readonly'    => true,
			),
			'user'          => array(
				'description' => __( 'The ID of the person.', 'intrapress' ),
				'type'        => 'integer',
				'minimum'     => 1,
			),
			'role'          => array(
				'description' => __( 'The key of the role.', 'intrapress' ),
				'type'        => 'string',
			),
			'scope'         => array(
				'description' => __( 'The kind of area: organization, location, department, team for a department at one location, or committee. An empty text if this version does not know it.', 'intrapress' ),
				'type'        => 'string',
			),
			'department'    => array( 'description' => __( 'The ID of the department, or 0 if the area is none.', 'intrapress' ) ) + $id,
			'location'      => array( 'description' => __( 'The ID of the location, or 0 if the area is not at one location.', 'intrapress' ) ) + $id,
			'first_day'     => array(
				'description' => __( 'The first day, such as 2027-07-01, by the clock at the location.', 'intrapress' ),
				'type'        => 'string',
			),
			'last_day'      => array(
				'description' => __( 'The last day, which still counts. An empty text if the end is open.', 'intrapress' ),
				'type'        => 'string',
			),
			'starts_at_gmt' => array( 'description' => __( 'The moment from which it holds, as GMT.', 'intrapress' ) ) + $time,
			'ends_at_gmt'   => array( 'description' => __( 'The moment from which it no longer holds, as GMT, or null if the end is open.', 'intrapress' ) ) + $time,
		);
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
			'minimum' => 1,
		);

		$params['user']       = array( 'description' => __( 'Limit results to a person.', 'intrapress' ) ) + $id;
		$params['department'] = array( 'description' => __( 'Limit results to a department with its local teams, without its sub-departments.', 'intrapress' ) ) + $id;
		$params['location']   = array( 'description' => __( 'Limit results to a location with the departments there.', 'intrapress' ) ) + $id;
		$params['role']       = array(
			'description' => __( 'Limit results to a role, by its key.', 'intrapress' ),
			'type'        => 'string',
			'pattern'     => '^[a-z0-9_-]+$',
		);

		return $params + self::order_params();
	}
}
