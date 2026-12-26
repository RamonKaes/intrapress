<?php
/**
 * List of the granted roles.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Labels;
use IntraPress\Assignments\Status;
use IntraPress\Capabilities;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Grant_Query;
use IntraPress\Permissions\Role;
use IntraPress\Permissions\Roles;
use IntraPress\User_Options;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Shows who was given which role, in which area and for how long.
 *
 * @since 0.1.0
 */
final class Grants_List_Table extends Roles_List_Table {

	/**
	 * Sets up the list.
	 *
	 * @since 0.1.0
	 */
	public function __construct() {
		parent::__construct( 'intrapress-grant', 'intrapress-grants' );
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
		return Grants_Screen::url( $parameters );
	}

	/**
	 * Returns the statuses above the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	protected function statuses(): array {
		return Status::labels();
	}

	/**
	 * Returns the roles that can be in the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, Role>
	 */
	protected function roles(): array {
		return self::grantable();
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
		$status  = Status::tryFrom( $this->asked_text( 'status' ) );
		if ( null !== $status ) {
			$filters['status'] = $status;
		}
		if ( '' !== $this->asked_text( 'role' ) ) {
			$filters['role'] = $this->asked_text( 'role' );
		}
		$per_page = $this->get_items_per_page( User_Options::GRANTS_PER_PAGE );
		$found    = Grant_Query::find( $filters, $this->get_pagenum(), $per_page, ...self::sorting() );
		$items    = $this->take( $found instanceof WP_Error ? $found : $found['items'] );
		$scopes   = array_filter( array_column( $items, 'scope' ) );
		Labels::load( array_column( $scopes, 'id' ), array_column( $scopes, 'location_id' ) );
		cache_users( array_values( array_unique( array_column( $items, 'user_id' ) ) ) );
		$this->take_numbers( $found instanceof WP_Error ? 0 : $found['total'], $per_page, Grant_Query::count_by_status( $filters ) );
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
			'person' => __( 'Person', 'intrapress' ),
			'role'   => __( 'Role', 'intrapress' ),
			'area'   => __( 'Area', 'intrapress' ),
			'period' => __( 'Period', 'intrapress' ),
			'status' => __( 'Status', 'intrapress' ),
		);
	}

	/**
	 * Returns the name of a row for screen readers.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function get_primary_column_aria_label( $item ): string {
		return self::name( $item->user_id ) . wp_get_list_item_separator() . self::text( $item );
	}

	/**
	 * Returns role and area as one text, such as "Editor, Sales, Hamburg".
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant Grant.
	 * @return string
	 */
	public static function text( Grant $grant ): string {
		return Roles::label( $grant->role ) . wp_get_list_item_separator() . Labels::area( $grant->scope );
	}

	/**
	 * Returns the column with the person.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_person( Grant $item ): string {
		return $this->person( $item->user_id );
	}

	/**
	 * Returns the column with the role.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_role( Grant $item ): string {
		return esc_html( Roles::label( $item->role ) );
	}

	/**
	 * Returns the column with the area.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_area( Grant $item ): string {
		return esc_html( Labels::area( $item->scope ) );
	}

	/**
	 * Returns the column with the days.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_period( Grant $item ): string {
		return esc_html( $item->period() );
	}

	/**
	 * Returns the column with the status.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $item Grant.
	 * @return string
	 */
	protected function column_status( Grant $item ): string {
		return esc_html( $item->status( time() )->label() );
	}

	/**
	 * Returns the links of a row, as far as the user may use them.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant  $item        Grant.
	 * @param string $column_name Name of the column.
	 * @param string $primary     Name of the column that has the links.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ): string {
		if ( $primary !== $column_name ) {
			return '';
		}
		$labels = ! current_user_can( Capabilities::DELETE_GRANTS, $item ) ? array() : array(
			'edit'     => __( 'Change Days', 'intrapress' ),
			'withdraw' => Status::Ended === $item->status( time() ) ? __( 'Delete', 'intrapress' ) : __( 'Withdraw', 'intrapress' ),
		);
		$links  = array();
		foreach ( $labels as $do => $label ) {
			$address      = Grants_Screen::url(
				array(
					'do' => $do,
					'id' => $item->id,
				)
			);
			$links[ $do ] = self::row_link( $address, $label, self::name( $item->user_id ), self::text( $item ) );
		}

		// Without links the button that opens the row on narrow screens is still needed.
		return array() === $links ? (string) parent::handle_row_actions( $item, $column_name, $primary ) : $this->row_actions( $links );
	}
}
