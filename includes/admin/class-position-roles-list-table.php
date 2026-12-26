<?php
/**
 * List of the roles that come with positions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Labels;
use IntraPress\Capabilities;
use IntraPress\Organization\Position_Role;
use IntraPress\Permissions\Position_Role_Query;
use IntraPress\Permissions\Role;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Role_Status;
use IntraPress\User_Options;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Shows who gets which role by their position, and whether somebody has confirmed it.
 *
 * It works as the list of comments does: links in each row, and boxes to decide about several at once.
 *
 * @since 0.1.0
 */
final class Position_Roles_List_Table extends Roles_List_Table {

	/**
	 * Name of a box.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const BOX = 'intrapress-position-role';

	/**
	 * Name of the nonce for several rows at once, as `WP_List_Table` puts it together.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const BULK_NONCE = 'bulk-intrapress-position-roles';

	/**
	 * What the user may do with each row, see `decisions()`.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, string[]>
	 */
	private array $decisions = array();

	/**
	 * Sets up the list.
	 *
	 * @since 0.1.0
	 */
	public function __construct() {
		parent::__construct( self::BOX, 'intrapress-position-roles' );
	}

	/**
	 * Returns an address of the screen.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, int|string> $parameters Parameters.
	 * @return string
	 */
	protected function address( array $parameters ): string {
		return Position_Roles_Screen::url( $parameters );
	}

	/**
	 * Returns the statuses above the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	protected function statuses(): array {
		return Role_Status::labels();
	}

	/**
	 * Returns the roles that can be in the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, Role>
	 */
	protected function roles(): array {
		return Position_Role::choices();
	}

	/**
	 * Loads the rows.
	 *
	 * @since 0.1.0
	 */
	public function prepare_items(): void {
		if ( $this->areas instanceof WP_Error ) {
			$this->fail( $this->areas );

			return;
		}
		$filters = array( 'areas' => $this->areas ) + $this->limits();
		$status  = Role_Status::tryFrom( $this->asked_text( 'status' ) );
		if ( null !== $status ) {
			$filters['status'] = $status;
		}
		if ( '' !== $this->asked_text( 'role' ) ) {
			$filters['role'] = $this->asked_text( 'role' );
		}
		$per_page    = $this->get_items_per_page( User_Options::POSITION_ROLES_PER_PAGE );
		$found       = Position_Role_Query::find( $filters, $this->get_pagenum(), $per_page, ...self::sorting() );
		$items       = $this->take( $found instanceof WP_Error ? $found : $found['items'] );
		$assignments = array_map( static fn ( Role_By_Position $item ): Assignment => $item->assignment, $items );
		Labels::prime( $assignments );
		cache_users( array_values( array_unique( array_column( $assignments, 'user_id' ) ) ) );
		foreach ( $items as $item ) {
			$this->decisions[ $item->assignment->id ] = self::decisions( $item );
		}
		$this->take_numbers( $found instanceof WP_Error ? 0 : $found['total'], $per_page, Position_Role_Query::count_by_status( $filters ) );
	}

	/**
	 * Returns what the user may do with a role that makes sense now.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string[] `confirm`, `decline`, `withdraw`.
	 */
	private static function decisions( Role_By_Position $item ): array {
		$status   = $item->status();
		$possible = array(
			'confirm'  => Role_Status::Confirmed !== $status && current_user_can( Capabilities::EDIT_GRANTS, $item->wanted() ),
			'decline'  => Role_Status::Waiting === $status && current_user_can( Capabilities::DELETE_GRANTS, $item->wanted() ),
			'withdraw' => null !== $item->confirmed() && current_user_can( Capabilities::DELETE_GRANTS, $item->wanted() ),
		);

		return array_keys( array_filter( $possible ) );
	}

	/**
	 * Says why the user cannot confirm a role that is not confirmed.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string Empty if they can, or if there is nothing to confirm.
	 */
	private function reason( Role_By_Position $item ): string {
		if ( Role_Status::Confirmed === $item->status() || in_array( 'confirm', $this->decisions[ $item->assignment->id ] ?? array(), true ) ) {
			return '';
		}
		if ( get_current_user_id() === $item->assignment->user_id ) {
			return __( 'Somebody else has to confirm your own role.', 'intrapress' );
		}

		// Withdrawing asks for the same role and area, but not for the days.
		return current_user_can( Capabilities::DELETE_GRANTS, $item->wanted() ) ? __( 'It lasts longer than your own role, so you cannot confirm it.', 'intrapress' ) : __( 'You may not grant this role.', 'intrapress' );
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
			'cb'       => '<input type="checkbox" />',
			'person'   => __( 'Person', 'intrapress' ),
			'role'     => __( 'Role', 'intrapress' ),
			'area'     => __( 'Area', 'intrapress' ),
			'position' => __( 'Position', 'intrapress' ),
			'period'   => __( 'Period', 'intrapress' ),
			'status'   => __( 'Status', 'intrapress' ),
		);
	}

	/**
	 * Returns what can be done with several rows at once.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	protected function get_bulk_actions(): array {
		$possible = array_merge( array(), ...array_values( $this->decisions ) );

		return array_intersect_key( array_diff_key( self::labels(), array( 'withdraw' => true ) ), array_flip( $possible ) );
	}

	/**
	 * Returns the texts of the links.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	private static function labels(): array {
		return array(
			'confirm'  => __( 'Confirm', 'intrapress' ),
			'decline'  => __( 'Decline', 'intrapress' ),
			'withdraw' => __( 'Withdraw', 'intrapress' ),
		);
	}

	/**
	 * Returns the name of a row for screen readers.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string
	 */
	protected function get_primary_column_aria_label( $item ): string {
		return self::name( $item->assignment->user_id ) . wp_get_list_item_separator() . self::text( $item );
	}

	/**
	 * Returns role and area as one text.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string
	 */
	private static function text( Role_By_Position $item ): string {
		return $item->role->label() . wp_get_list_item_separator() . Labels::area( $item->scope );
	}

	/**
	 * Returns the box of a row. One the user may not decide about has none.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_cb( $item ): string {
		$id = $item->assignment->id;
		if ( array() === array_diff( $this->decisions[ $id ] ?? array(), array( 'withdraw' ) ) ) {
			return '';
		}

		// The state goes along, so that nobody confirms something else than they saw.
		return sprintf(
			'<input type="checkbox" name="%1$s[]" id="%1$s-%2$d" value="%2$d-%3$s" /><label for="%1$s-%2$d"><span class="screen-reader-text">%4$s</span></label>',
			esc_attr( self::BOX ),
			$id,
			esc_attr( $item->state() ),
			/* translators: 1: name of a person, 2: role and area, such as "Editor, Sales, Hamburg". */
			esc_html( sprintf( __( 'Select %1$s: %2$s', 'intrapress' ), self::name( $item->assignment->user_id ), self::text( $item ) ) )
		);
	}

	/**
	 * Returns the column with the person.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_person( Role_By_Position $item ): string {
		return $this->person( $item->assignment->user_id );
	}

	/**
	 * Returns the column with the role.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_role( Role_By_Position $item ): string {
		return esc_html( $item->role->label() );
	}

	/**
	 * Returns the column with the area.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_area( Role_By_Position $item ): string {
		return esc_html( Labels::area( $item->scope ) );
	}

	/**
	 * Returns the column with the position.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_position( Role_By_Position $item ): string {
		return esc_html( Labels::position( $item->assignment->position_id ) );
	}

	/**
	 * Returns the column with the days of the assignment.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_period( Role_By_Position $item ): string {
		return esc_html( $item->wanted()->period() );
	}

	/**
	 * Returns the column with the status, and why the user cannot confirm the role.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string
	 */
	protected function column_status( Role_By_Position $item ): string {
		$reason = $this->reason( $item );

		return self::status( $item ) . ( '' === $reason ? '' : '<br /><span class="description">' . esc_html( $reason ) . '</span>' );
	}

	/**
	 * Returns the status of a role, with the days that were confirmed if these are not all.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item Role.
	 * @return string HTML.
	 */
	public static function status( Role_By_Position $item ): string {
		$confirmed = $item->confirmed();
		$text      = esc_html( $item->status()->label() );

		/* translators: %s: period, such as "January 1, 2027 to June 30, 2027". */
		return Role_Status::Confirmed === $item->status() || null === $confirmed ? $text : $text . '<br />' . esc_html( sprintf( __( 'Confirmed: %s', 'intrapress' ), $confirmed->period() ) );
	}

	/**
	 * Returns the links of a row, as far as the user may use them.
	 *
	 * @since 0.1.0
	 *
	 * @param Role_By_Position $item        Role.
	 * @param string           $column_name Name of the column.
	 * @param string           $primary     Name of the column that has the links.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ): string {
		if ( $primary !== $column_name ) {
			return '';
		}
		$id    = $item->assignment->id;
		$links = array();
		foreach ( array_intersect_key( self::labels(), array_flip( $this->decisions[ $id ] ?? array() ) ) as $action => $label ) {
			$address          = Position_Roles_Screen::url(
				array(
					'action' => $action,
					'id'     => $id,
					'state'  => $item->state(),
				)
			);
			$links[ $action ] = self::row_link( wp_nonce_url( $address, Position_Roles_Screen::nonce( $action, $id ) ), $label, self::name( $item->assignment->user_id ), self::text( $item ) );
		}

		// Without links the button that opens the row on narrow screens is still needed.
		return array() === $links ? (string) parent::handle_row_actions( $item, $column_name, $primary ) : $this->row_actions( $links );
	}
}
