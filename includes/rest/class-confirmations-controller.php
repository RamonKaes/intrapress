<?php
/**
 * REST API of the roles that come with positions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Assignments\Editor;
use IntraPress\Capabilities;
use IntraPress\Permissions\Position_Role_Query;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Role_Status;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Lets those who may give a role confirm it for somebody whose position comes with it, decline it and take it back.
 *
 * The ID is that of the assignment, since there is one role for each. An assignment without a role is not here.
 *
 * @since 0.1.0
 */
final class Confirmations_Controller extends Roles_Controller {

	/**
	 * Sets up the controller.
	 *
	 * @since 0.1.0
	 */
	public function __construct() {
		$this->namespace = self::ROUTES;
		$this->rest_base = 'confirmations';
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
		$this->add_routes(
			array(),
			array(
				'status' => array(
					'description' => __( 'The decision: confirmed for all days of the assignment, or declined for those that wait.', 'intrapress' ),
					'type'        => 'string',
					'enum'        => array( Role_Status::Confirmed->value, Role_Status::Declined->value ),
					'required'    => true,
				),
			),
			array()
		);
	}

	/**
	 * Finds the role that comes with an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Role_By_Position|WP_Error|null Null if there is none.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function find( WP_REST_Request $request ): Role_By_Position|WP_Error|null {
		$assignment = Assignments::get( self::int( $request['id'] ) );

		return $assignment instanceof Assignment ? Role_By_Position::of( $assignment ) : $assignment;
	}

	/**
	 * Checks a right for the role on all days of the assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param string          $right   Right.
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function check_role( string $right, WP_REST_Request $request ): bool|WP_Error {
		$found = self::find( $request );

		return $this->check( $right, $found instanceof Role_By_Position ? $found->wanted() : $found );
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
		return $this->check_role( Capabilities::READ_GRANTS, $request );
	}

	/**
	 * Checks whether a role may be confirmed or declined. To decline it is to take it away.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item_permissions_check( $request ) {
		return $this->check_role( Role_Status::Declined->value === $request['status'] ? Capabilities::DELETE_GRANTS : Capabilities::EDIT_GRANTS, $request );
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
		return $this->check_role( Capabilities::DELETE_GRANTS, $request );
	}

	/**
	 * Returns a page of the roles that come with positions, without those of assignments that are over.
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
		$status  = Role_Status::tryFrom( self::text( $request['status'] ) );
		if ( null !== $status ) {
			$filters['status'] = $status;
		}
		list( $page, $per_page ) = self::page( $request );
		$found                   = Position_Role_Query::find( $filters, $page, $per_page, 'first_day' === $request['orderby'] ? 'first_day' : 'person', 'desc' !== $request['order'] );

		return $found instanceof WP_Error ? $found : $this->answer_with_list( $request, $found['items'], $found['total'], fn ( Role_By_Position $item ): WP_REST_Response => $this->prepare_item_for_response( $item, $request ) );
	}

	/**
	 * Returns the role that comes with an assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_item( $request ) {
		$found = self::find( $request ) ?? self::missing();

		return $found instanceof WP_Error ? $found : $this->prepare_item_for_response( $found, $request );
	}

	/**
	 * Confirms or declines a role. If that is what somebody has decided already, nothing changes.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function update_item( $request ) {
		$before = self::find( $request ) ?? self::missing();
		if ( $before instanceof WP_Error ) {
			return $before;
		}
		$status = Role_Status::tryFrom( self::text( $request['status'] ) );
		if ( null !== $status && $before->status() !== $status ) {
			$id    = $before->assignment->id;
			$after = Role_Status::Confirmed === $status ? Editor::confirm( $id, '', Capabilities::may_grant() ) : Editor::decline( $id, '', Capabilities::may_grant() );
			if ( $after instanceof WP_Error ) {
				return $after;
			}
		}

		return $this->get_item( $request );
	}

	/**
	 * Takes a role back. The assignment stays, and somebody can confirm the role again.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function delete_item( $request ) {
		$previous = $this->get_item( $request );
		$after    = $previous instanceof WP_Error ? $previous : Editor::withdraw( self::int( $request['id'] ), '', Capabilities::may_grant() );

		return $after instanceof WP_Error ? $after : self::deleted( $previous );
	}

	/**
	 * Prepares a role for the answer.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item    Role.
	 * @param WP_REST_Request  $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function prepare_item_for_response( $item, $request ) {
		$confirmed = $item->confirmed();
		$objects   = array(
			'user'       => $item->assignment->user_id,
			'department' => $item->assignment->department_id,
			'location'   => $item->assignment->location_id,
			'position'   => $item->assignment->position_id,
			'assignment' => $item->assignment->id,
		);

		return $this->answer_with_item(
			$request,
			array( 'id' => $item->assignment->id ) + self::values( $item->wanted() ) + array(
				'position'            => $item->assignment->position_id,
				'status'              => $item->status()->value,
				'confirmed_first_day' => (string) $confirmed?->first_day,
				'confirmed_last_day'  => (string) $confirmed?->last_day,
			),
			$objects,
			self::allowed( $item->wanted(), Capabilities::READ_GRANTS, Capabilities::EDIT_GRANTS, Capabilities::DELETE_GRANTS )
		);
	}

	/**
	 * Returns the schema of a role that comes with a position.
	 *
	 * @since 0.1.0
	 *
	 * @return array<mixed>
	 */
	public function get_item_schema() {
		if ( ! is_array( $this->schema ) || array() === $this->schema ) {
			$properties       = self::properties() + array(
				'position'            => array(
					'description' => __( 'The ID of the position the role comes with.', 'intrapress' ),
					'type'        => 'integer',
				),
				'status'              => array(
					'description' => __( 'Whether the role is confirmed for every day of the assignment, waits for a decision about all or some of them, or was declined.', 'intrapress' ),
					'type'        => 'string',
					'enum'        => array_column( Role_Status::cases(), 'value' ),
				),
				'confirmed_first_day' => array(
					'description' => __( 'The first day on which the role holds, or an empty text if it holds on none.', 'intrapress' ),
					'type'        => 'string',
				),
				'confirmed_last_day'  => array(
					'description' => __( 'The last day on which the role holds. An empty text if the end is open or it holds on none.', 'intrapress' ),
					'type'        => 'string',
				),
			);
			$properties['id'] = array( 'description' => __( 'The ID of the assignment.', 'intrapress' ) ) + $properties['id'];
			$readonly         = array_map( static fn ( array $property ): array => array( 'readonly' => true ) + $property, $properties );
			unset( $readonly['status']['readonly'] );
			$this->schema = self::schema_of( 'intrapress-confirmation', $readonly );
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
				'description' => __( 'Limit results to roles that are confirmed, declined or wait for a decision.', 'intrapress' ),
				'type'        => 'string',
				'enum'        => array_column( Role_Status::cases(), 'value' ),
			),
		);
	}
}
