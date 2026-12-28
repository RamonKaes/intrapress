<?php
/**
 * List of the assignments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Assignments\Labels;
use IntraPress\Assignments\Query;
use IntraPress\Assignments\Status;
use IntraPress\Capabilities;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\User_Options;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Shows who works where, in the areas of whoever is logged in and nowhere else.
 *
 * On the profile it shows the assignments of one person, without anything around the table.
 *
 * @since 0.1.0
 */
final class Assignments_List_Table extends People_List_Table {

	/**
	 * IDs of the assignments that are the main task of their person now, or that are marked for another time.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, true>
	 */
	private array $main_tasks = array();

	/**
	 * Sets up the list.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_User|null $person Person whose profile it is on, or null for the screen with all.
	 */
	public function __construct( private ?WP_User $person = null ) {
		parent::__construct(
			array(
				'singular' => 'intrapress-assignment',
				'plural'   => 'intrapress-assignments',
				'screen'   => null === $person ? null : 'intrapress-assignments-of-user',
			)
		);
		if ( null === $person ) {
			$this->limit_to_areas( Module::Assignments );
			$this->ask(
				array(
					'department' => 0,
					'location'   => 0,
					'position'   => 0,
				)
			);
		}
	}

	/**
	 * Loads the rows.
	 *
	 * @since 0.1.0
	 */
	public function prepare_items(): void {
		if ( null !== $this->person ) {
			$this->_column_headers = array( $this->get_columns(), array(), array(), 'department' );
			$found                 = Assignments::of( $this->person->ID );
			$this->load( $found instanceof WP_Error ? $found : array_reverse( $found ) );

			return;
		}

		$areas = $this->areas;
		if ( $areas instanceof WP_Error ) {
			$this->fail( $areas );

			return;
		}
		$filters = $this->limits();
		$status  = Status::tryFrom( $this->asked_text( 'status' ) );
		if ( null !== $status ) {
			$filters['status'] = $status;
		}
		$position_id = $this->asked_id( 'position' );
		if ( null !== $position_id ) {
			$filters['position'] = $position_id;
		}
		$per_page = $this->get_items_per_page( User_Options::ASSIGNMENTS_PER_PAGE );
		$found    = Query::find( $areas, $filters, $this->get_pagenum(), $per_page, ...self::sorting() );
		$this->load( $found instanceof WP_Error ? $found : $found['items'] );
		$this->take_numbers( $found instanceof WP_Error ? 0 : $found['total'], $per_page, Query::count_by_status( $areas, $filters ) );
	}

	/**
	 * Takes the rows and loads everything they show at once.
	 *
	 * @since 0.1.0
	 *
	 * @param list<Assignment>|WP_Error $found Assignments.
	 */
	private function load( array|WP_Error $found ): void {
		$found = $this->take( $found );
		Labels::prime( $found );
		$people = array_values( array_unique( array_column( $found, 'user_id' ) ) );
		cache_users( $people );
		// Which one is the main task depends on the others, which may be on another page. Whoever may not see all of them is not told, or a task that is not
		// the main one would say that there is another.
		$people = array_filter( $people, static fn ( int $user_id ): bool => current_user_can( Capabilities::READ_ASSIGNMENTS, $user_id ) );
		Assignments::prime( array_values( $people ) );
		$main = array();
		foreach ( $people as $user_id ) {
			$all              = Assignments::of( $user_id );
			$main[ $user_id ] = $all instanceof WP_Error ? null : Assignments::main_task( $all, time() )?->id;
		}
		foreach ( $found as $item ) {
			if ( in_array( $item->user_id, $people, true ) && ( $item->holds_at( time() ) ? $item->id === $main[ $item->user_id ] : $item->is_primary ) ) {
				$this->main_tasks[ $item->id ] = true;
			}
		}
	}

	/**
	 * Returns the columns.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return ( null === $this->person ? array( 'person' => __( 'Person', 'intrapress' ) ) : array() ) + array(
			'department' => __( 'Department', 'intrapress' ),
			'location'   => __( 'Location', 'intrapress' ),
			'position'   => __( 'Position', 'intrapress' ),
			'period'     => __( 'Period', 'intrapress' ),
			'status'     => __( 'Status', 'intrapress' ),
		);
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
		return Assignments_Screen::url( $parameters );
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
	 * Says of whom the list is.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the person.
	 * @return string
	 */
	protected function of_person( string $name ): string {
		/* translators: %s: name of a person. */
		return sprintf( __( 'Assignments of: %s', 'intrapress' ), $name );
	}

	/**
	 * Returns the text of the link that ends all filters.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	protected function show_all_text(): string {
		return __( 'Show all assignments', 'intrapress' );
	}

	/**
	 * Says which areas the list has if it does not have everything.
	 *
	 * @since 0.1.0
	 */
	public function say_areas(): void {
		People_Page::say_areas(
			$this->limited_to(),
			/* translators: %s: area, such as "Sales, Hamburg". */
			__( 'You see the assignments in your area: %s. People can have other assignments elsewhere.', 'intrapress' ),
			__( 'You see the assignments in your areas. People can have other assignments elsewhere.', 'intrapress' )
		);
	}

	/**
	 * Returns the filters above the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, array{string, string}>
	 */
	protected function filters(): array {
		$own = $this->own_areas();
		// Without a whole location there is no main location in the list, and without a whole department nobody who is assigned to all locations.
		$main_locations = true === $own?->has_all_departments ? Choices::option( 0, __( 'Main locations only', 'intrapress' ), $this->asked_id( 'department' ) ?? '' ) : '';
		$all_locations  = true === $own?->has_all_locations ? Choices::option( 0, __( 'Assigned to all locations', 'intrapress' ), $this->asked_id( 'location' ) ?? '' ) : '';

		return array(
			'department' => array(
				__( 'Filter by department', 'intrapress' ),
				Choices::option( '', __( 'All departments', 'intrapress' ), null ) . $main_locations . Choices::departments( $this->asked_id( 'department' ), true, null === $own ? array() : $own->departments ),
			),
			'location'   => array(
				__( 'Filter by location', 'intrapress' ),
				Choices::option( '', __( 'Any location', 'intrapress' ), null ) . $all_locations . Choices::locations( $this->asked_id( 'location' ), true, null === $own ? array() : $own->locations ),
			),
			'position'   => array(
				__( 'Filter by position', 'intrapress' ),
				Choices::option( '', __( 'All positions', 'intrapress' ), null ) . Choices::positions( $this->asked_id( 'position' ), true ),
			),
		);
	}

	/**
	 * Shows what is above and below the table: nothing on a profile, whose form would get a second nonce.
	 *
	 * @since 0.1.0
	 *
	 * @param string $which `top` or `bottom`.
	 *
	 * @phpstan-param 'top'|'bottom' $which
	 */
	protected function display_tablenav( $which ): void {
		if ( null === $this->person ) {
			parent::display_tablenav( $which );
		}
	}

	/**
	 * Says that nothing was found.
	 *
	 * @since 0.1.0
	 */
	public function no_items(): void {
		echo esc_html( '' === $this->error() ? __( 'No assignments found.', 'intrapress' ) : $this->error() );
	}

	/**
	 * Returns the name of a row for screen readers.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $item Assignment.
	 * @return string
	 */
	protected function get_primary_column_aria_label( $item ): string {
		return ( null === $this->person ? self::name( $item->user_id ) . wp_get_list_item_separator() : '' ) . Labels::text( $item );
	}

	/**
	 * Returns the column with the person.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $item Assignment.
	 * @return string
	 */
	protected function column_person( Assignment $item ): string {
		return $this->person( $item->user_id );
	}

	/**
	 * Returns the column with the department, and whether it is the main task.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $item Assignment.
	 * @return string
	 */
	protected function column_department( Assignment $item ): string {
		$name = esc_html( Labels::department( $item->department_id ) );

		/* translators: %s: name of a department. */
		return isset( $this->main_tasks[ $item->id ] ) ? sprintf( esc_html__( '%s — Main task', 'intrapress' ), "<strong>$name</strong>" ) : $name;
	}

	/**
	 * Returns the column with the location.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $item Assignment.
	 * @return string
	 */
	protected function column_location( Assignment $item ): string {
		return esc_html( Labels::location( $item->location_id ) );
	}

	/**
	 * Returns the column with the position, and what became of the role that comes with it.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $item Assignment.
	 * @return string
	 */
	protected function column_position( Assignment $item ): string {
		if ( 0 === $item->position_id ) {
			return self::nothing( __( 'No position', 'intrapress' ) );
		}
		$role = Role_By_Position::of( $item );

		/* translators: 1: name of a role, 2: what became of it, such as "Waiting". */
		return esc_html( Labels::position( $item->position_id ) ) . ( $role instanceof Role_By_Position ? '<br />' . esc_html( sprintf( __( 'Role %1$s: %2$s', 'intrapress' ), $role->role->label(), $role->status()->label() ) ) : '' );
	}

	/**
	 * Returns the column with the days.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $item Assignment.
	 * @return string
	 */
	protected function column_period( Assignment $item ): string {
		return esc_html( $item->period() );
	}

	/**
	 * Returns the column with the status.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $item Assignment.
	 * @return string
	 */
	protected function column_status( Assignment $item ): string {
		return esc_html( $item->status( time() )->label() );
	}

	/**
	 * Returns the links to change an assignment, as far as the user may use them and they make sense now.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $item Assignment.
	 * @return array<string, string> HTML.
	 */
	public static function links( Assignment $item ): array {
		$labels = array();
		if ( current_user_can( Capabilities::EDIT_ASSIGNMENTS, $item ) ) {
			if ( $item->holds_at( time() ) ) {
				$labels['transfer'] = __( 'Transfer', 'intrapress' );
				$labels['end']      = __( 'End', 'intrapress' );
			}
			$labels['edit'] = __( 'Correct', 'intrapress' );
		}
		if ( current_user_can( Capabilities::DELETE_ASSIGNMENTS, $item ) ) {
			$labels['delete'] = __( 'Delete', 'intrapress' );
		}
		$links = array();
		foreach ( $labels as $do => $label ) {
			$address      = Assignments_Screen::url(
				array(
					'do' => $do,
					'id' => $item->id,
				)
			);
			$links[ $do ] = self::row_link( $address, $label, self::name( $item->user_id ), Labels::text( $item ) );
		}

		return $links;
	}

	/**
	 * Returns the links of a row: those that make sense for its status, and that the user may use.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $item        Assignment.
	 * @param string     $column_name Name of the column.
	 * @param string     $primary     Name of the column that has the links.
	 * @return string
	 */
	protected function handle_row_actions( $item, $column_name, $primary ): string {
		if ( $primary !== $column_name ) {
			return '';
		}
		$links = self::links( $item );

		// Without links the button that opens the row on narrow screens is still needed.
		return array() === $links ? (string) parent::handle_row_actions( $item, $column_name, $primary ) : $this->row_actions( $links );
	}
}
