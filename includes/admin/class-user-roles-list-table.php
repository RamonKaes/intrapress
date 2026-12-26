<?php
/**
 * List of the roles of one person.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Assignments\Labels;
use IntraPress\Assignments\Status;
use IntraPress\Capabilities;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Grants;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_List_Table;

defined( 'ABSPATH' ) || exit;

/**
 * Shows in a profile which roles somebody has, whether they were granted or come with a position.
 *
 * Those that are over are left out, as with the assignments that no longer give a role: the profile says what holds and what is to come.
 *
 * @since 0.1.0
 */
final class User_Roles_List_Table extends WP_List_Table {

	/**
	 * Reason why there is no list, or an empty text.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private string $error = '';

	/**
	 * Sets up the list.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 */
	public function __construct( private int $user_id ) {
		parent::__construct(
			array(
				'singular' => 'intrapress-user-role',
				'plural'   => 'intrapress-user-roles',
				'screen'   => 'intrapress-user-roles',
			)
		);
	}

	/**
	 * Loads the rows.
	 *
	 * @since 0.1.0
	 */
	public function prepare_items(): void {
		$this->items = array();
		$granted     = Grants::of( $this->user_id );
		$assignments = Assignments::of( $this->user_id );
		if ( $granted instanceof WP_Error || $assignments instanceof WP_Error ) {
			$this->error = ( $granted instanceof WP_Error ? $granted : $assignments )->get_error_message();

			return;
		}
		$now   = time();
		$items = array_values( array_filter( $granted, static fn ( Grant $grant ): bool => Status::Ended !== $grant->status( $now ) && current_user_can( Capabilities::READ_GRANTS, $grant ) ) );
		foreach ( array_filter( $assignments, static fn ( Assignment $assignment ): bool => Status::Ended !== $assignment->status( $now ) ) as $assignment ) {
			$role = Role_By_Position::of( $assignment );
			if ( $role instanceof WP_Error ) {
				$this->error = $role->get_error_message();

				return;
			}
			if ( null !== $role && current_user_can( Capabilities::READ_GRANTS, $role->wanted() ) ) {
				$items[] = $role;
			}
		}
		$scopes = array_filter( array_map( static fn ( Grant|Role_By_Position $item ): ?Scope => $item->scope, $items ) );
		Labels::load( array_column( $scopes, 'id' ), array_column( $scopes, 'location_id' ), array_column( $assignments, 'position_id' ) );
		$this->items = $items;
	}

	/**
	 * Returns the columns.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'role'   => __( 'Role', 'intrapress' ),
			'area'   => __( 'Area', 'intrapress' ),
			'period' => __( 'Period', 'intrapress' ),
			'origin' => __( 'Origin', 'intrapress' ),
			'status' => __( 'Status', 'intrapress' ),
		);
	}

	/**
	 * Returns the columns, without a choice for the user: the profile has no options for a list.
	 *
	 * @since 0.1.0
	 *
	 * @return array{array<string, string>, string[], array<string, mixed>, string}
	 */
	protected function get_column_info(): array {
		return array( $this->get_columns(), array(), array(), 'role' );
	}

	/**
	 * Shows nothing above and below the list, which has neither pages nor actions. A nonce of its own would take the place of the one of the profile.
	 *
	 * @since 0.1.0
	 *
	 * @param string $which `top` or `bottom`.
	 */
	protected function display_tablenav( $which ): void {}

	/**
	 * Says that there is nothing.
	 *
	 * @since 0.1.0
	 */
	public function no_items(): void {
		echo esc_html( '' === $this->error ? __( 'No roles.', 'intrapress' ) : $this->error );
	}

	/**
	 * Returns the column with the role.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant|Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_role( Grant|Role_By_Position $item ): string {
		return '<strong>' . esc_html( $item instanceof Grant ? Roles::label( $item->role ) : $item->role->label() ) . '</strong>';
	}

	/**
	 * Returns the column with the area.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant|Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_area( Grant|Role_By_Position $item ): string {
		return esc_html( Labels::area( $item->scope ) );
	}

	/**
	 * Returns the column with the days.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant|Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_period( Grant|Role_By_Position $item ): string {
		return esc_html( $item instanceof Grant ? $item->period() : $item->wanted()->period() );
	}

	/**
	 * Returns the column that says where the role comes from.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant|Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_origin( Grant|Role_By_Position $item ): string {
		if ( $item instanceof Grant ) {
			return esc_html__( 'Granted', 'intrapress' );
		}

		/* translators: %s: name of a position. */
		return esc_html( sprintf( __( 'Position: %s', 'intrapress' ), Labels::position( $item->assignment->position_id ) ) );
	}

	/**
	 * Returns the column with the status: whether it holds now, or what became of a role by position.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant|Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_status( Grant|Role_By_Position $item ): string {
		return $item instanceof Grant ? esc_html( $item->status( time() )->label() ) : Position_Roles_List_Table::status( $item );
	}
}
