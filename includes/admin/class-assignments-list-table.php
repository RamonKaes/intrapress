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
use IntraPress\Assignments\Rules;
use IntraPress\Assignments\Status;
use IntraPress\Capabilities;
use IntraPress\Organization\Departments;
use IntraPress\User_Options;
use WP_Error;
use WP_List_Table;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Shows who works where, as WordPress shows posts: views by status, filters, search and links in each row.
 *
 * On the profile it shows the assignments of one person, without anything around the table.
 *
 * @since 0.1.0
 */
final class Assignments_List_Table extends WP_List_Table {

	/**
	 * What the address asks for. Null or an empty text for all.
	 *
	 * @since 0.1.0
	 *
	 * @var array{s: string, user: ?int, department: ?int, location: ?int, position: ?int, status: ?Status}
	 */
	private array $asked = array(
		's'          => '',
		'user'       => null,
		'department' => null,
		'location'   => null,
		'position'   => null,
		'status'     => null,
	);

	/**
	 * Reason why there is no list, or an empty text.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private string $error = '';

	/**
	 * Number of assignments by status.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, int>
	 */
	private array $counts = array();

	/**
	 * IDs of the assignments that are the main task of their person now.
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
			$this->asked = array(
				's'          => trim( self::parameter( 's' ) ),
				'user'       => self::id( 'user', 1 ),
				'department' => self::id( 'department' ),
				'location'   => self::id( 'location' ),
				'position'   => self::id( 'position' ),
				'status'     => Status::tryFrom( self::parameter( 'status' ) ),
			);
		}
	}

	/**
	 * Reads a parameter of the address.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @return string Empty if it is missing or no text.
	 */
	private static function parameter( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; sanitized below.
		$value = wp_unslash( $_GET[ $name ] ?? '' );

		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}

	/**
	 * Reads an ID of the address.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @param int    $min  Smallest ID.
	 * @return int|null
	 */
	private static function id( string $name, int $min = 0 ): ?int {
		$id = filter_var( self::parameter( $name ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => $min ) ) );

		return false === $id ? null : $id;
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
			$this->take( $found instanceof WP_Error ? $found : array_reverse( $found ) );

			return;
		}

		$filters = array( 'search' => $this->asked['s'] );
		if ( null !== $this->asked['status'] ) {
			$filters['status'] = $this->asked['status'];
		}
		if ( null !== $this->asked['user'] ) {
			$filters['user'] = $this->asked['user'];
		}
		if ( null !== $this->asked['location'] ) {
			$filters['location'] = $this->asked['location'];
		}
		if ( null !== $this->asked['position'] ) {
			$filters['position'] = $this->asked['position'];
		}
		if ( null !== $this->asked['department'] ) {
			// As the list of posts does for a category.
			$below                  = 0 === $this->asked['department'] ? array() : get_term_children( $this->asked['department'], Departments::NAME );
			$filters['departments'] = array( $this->asked['department'], ...array_values( array_filter( is_array( $below ) ? $below : array(), 'is_int' ) ) );
		}
		$per_page = $this->get_items_per_page( User_Options::ASSIGNMENTS_PER_PAGE );
		$by       = self::parameter( 'orderby' );
		$order    = self::parameter( 'order' );
		$found    = Query::find( $filters, $this->get_pagenum(), $per_page, 'first_day' === $by ? 'first_day' : 'person', 'desc' !== $order );
		$counts   = Query::count_by_status( $filters );
		$this->take( $found instanceof WP_Error ? $found : $found['items'] );
		$this->counts = $counts instanceof WP_Error ? array() : $counts;
		$this->set_pagination_args(
			array(
				'total_items' => $found instanceof WP_Error ? 0 : $found['total'],
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Takes the rows and loads everything they show at once.
	 *
	 * @since 0.1.0
	 *
	 * @param list<Assignment>|WP_Error $found Assignments.
	 */
	private function take( array|WP_Error $found ): void {
		if ( $found instanceof WP_Error ) {
			$this->error = $found->get_error_message();
			$found       = array();
		}
		$this->items = $found;
		Labels::prime( $found );
		$people = array_values( array_unique( array_column( $found, 'user_id' ) ) );
		cache_users( $people );
		// Which one is the main task depends on the others, which may be on another page.
		Assignments::prime( $people );
		foreach ( $people as $user_id ) {
			$all  = Assignments::of( $user_id );
			$main = $all instanceof WP_Error ? null : Assignments::main_task( $all, time() );
			if ( null !== $main ) {
				$this->main_tasks[ $main->id ] = true;
			}
		}
	}

	/**
	 * Returns the reason why there is no list.
	 *
	 * @since 0.1.0
	 *
	 * @return string Empty if there is one.
	 */
	public function error(): string {
		return $this->error;
	}

	/**
	 * Returns the ID of the person the list is limited to.
	 *
	 * @since 0.1.0
	 *
	 * @return int 0 for everybody.
	 */
	public function user_id(): int {
		return $this->asked['user'] ?? 0;
	}

	/**
	 * Says what the list is limited to.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function subtitle(): string {
		$parts = array();
		if ( '' !== $this->asked['s'] ) {
			/* translators: %s: search terms. */
			$parts[] = sprintf( __( 'Search results for: %s', 'intrapress' ), $this->asked['s'] );
		}
		if ( null !== $this->asked['user'] ) {
			/* translators: %s: name of a person. */
			$parts[] = sprintf( __( 'Assignments of: %s', 'intrapress' ), self::name( $this->asked['user'], array() !== $this->items ) );
		}

		return implode( wp_get_list_item_separator(), $parts );
	}

	/**
	 * Returns the name of a person.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $user_id     ID.
	 * @param bool $is_assigned Whether they have an assignment on this site. The name of others is told only if they are its members.
	 * @return string
	 */
	public static function name( int $user_id, bool $is_assigned = true ): string {
		$user = get_userdata( $user_id );
		if ( $user instanceof WP_User && ( $is_assigned || is_user_member_of_blog( $user_id ) ) ) {
			return $user->display_name;
		}

		/* translators: %d: user ID. */
		return sprintf( __( 'Unknown person (ID %d)', 'intrapress' ), $user_id );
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
	 * Returns the columns the list can be sorted by.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, array{string, bool, string, string, string}|array{string, bool, string, string}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'person' => array( 'person', false, __( 'Person', 'intrapress' ), __( 'Table ordered by Person.', 'intrapress' ), 'asc' ),
			'period' => array( 'first_day', false, __( 'First day', 'intrapress' ), __( 'Table ordered by first day.', 'intrapress' ) ),
		);
	}

	/**
	 * Returns the links to the statuses above the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$links  = array();
		$chosen = $this->asked['status'];
		$others = array();
		foreach ( array( 's', 'user', 'department', 'location', 'position' ) as $name ) {
			$value = (string) ( $this->asked[ $name ] ?? '' );
			if ( '' !== $value ) {
				$others[ $name ] = rawurlencode( $value );
			}
		}
		$choices = array( 'all' => array( _x( 'All', 'assignments', 'intrapress' ), array_sum( $this->counts ), array() ) );
		foreach ( Status::cases() as $status ) {
			$choices[ $status->value ] = array( $status->label(), $this->counts[ $status->value ] ?? 0, array( 'status' => $status->value ) );
		}
		foreach ( $choices as $key => list( $label, $count, $filter ) ) {
			$links[ $key ] = array(
				'url'     => esc_url( Assignments_Screen::url( $filter + $others ) ),
				/* translators: 1: status, such as "Current", 2: number of assignments. */
				'label'   => sprintf( __( '%1$s <span class="count">(%2$s)</span>', 'intrapress' ), esc_html( $label ), number_format_i18n( $count ) ),
				'current' => ( $chosen->value ?? 'all' ) === $key,
			);
		}

		return array() === $this->counts ? array() : $this->get_views_links( $links );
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
	 * Shows the filters.
	 *
	 * @since 0.1.0
	 *
	 * @param string $which `top` or `bottom`.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		// Without the class `actions`, with which WordPress hides the filters on narrow screens.
		echo '<div class="alignleft">';
		foreach ( array(
			'user'   => $this->asked['user'],
			'status' => $this->asked['status']?->value,
		) as $name => $value ) {
			if ( null !== $value ) {
				printf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( $name ), esc_attr( (string) $value ) );
			}
		}
		$filters = array(
			'department' => array(
				__( 'Filter by department', 'intrapress' ),
				Assignment_Choices::option( '', __( 'All departments', 'intrapress' ), '' ) . Assignment_Choices::option( 0, __( 'Main locations only', 'intrapress' ), $this->asked['department'] ?? '' ) . Assignment_Choices::departments( $this->asked['department'], true ),
			),
			'location'   => array(
				__( 'Filter by location', 'intrapress' ),
				Assignment_Choices::option( '', __( 'Any location', 'intrapress' ), '' ) . Assignment_Choices::option( 0, __( 'Assigned to all locations', 'intrapress' ), $this->asked['location'] ?? '' ) . Assignment_Choices::locations( $this->asked['location'], true ),
			),
			'position'   => array(
				__( 'Filter by position', 'intrapress' ),
				Assignment_Choices::option( '', __( 'All positions', 'intrapress' ), '' ) . Assignment_Choices::positions( $this->asked['position'], true ),
			),
		);
		foreach ( $filters as $name => list( $label, $options ) ) {
			printf( '<label for="intrapress-%1$s" class="screen-reader-text">%2$s</label><select name="%1$s" id="intrapress-%1$s">', esc_attr( $name ), esc_html( $label ) );
			echo $options . '</select>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Assignment_Choices escapes every option.
		}
		submit_button( __( 'Filter', 'intrapress' ), '', 'filter_action', false );
		if ( array() !== array_filter( $this->asked, static fn ( mixed $value ): bool => null !== $value && '' !== $value ) ) {
			printf( ' <a href="%1$s">%2$s</a>', esc_url( Assignments_Screen::url() ), esc_html__( 'Show all assignments', 'intrapress' ) );
		}
		echo '</div>';
	}

	/**
	 * Says that nothing was found.
	 *
	 * @since 0.1.0
	 */
	public function no_items(): void {
		echo esc_html( '' === $this->error ? __( 'No assignments found.', 'intrapress' ) : $this->error );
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
		return sprintf( '<strong><a href="%1$s">%2$s</a></strong>', esc_url( Assignments_Screen::url( array( 'user' => $item->user_id ) ) ), esc_html( self::name( $item->user_id ) ) );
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
		$is_main = $item->holds_at( time() ) ? isset( $this->main_tasks[ $item->id ] ) : $item->is_primary;
		$name    = esc_html( Labels::department( $item->department_id ) );

		/* translators: %s: name of a department. */
		return $is_main ? sprintf( esc_html__( '%s — Main task', 'intrapress' ), "<strong>$name</strong>" ) : $name;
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
	 * Returns the column with the position.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $item Assignment.
	 * @return string
	 */
	protected function column_position( Assignment $item ): string {
		return 0 === $item->position_id ? '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'No position', 'intrapress' ) . '</span>' : esc_html( Labels::position( $item->position_id ) );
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
		return esc_html( Rules::period( $item ) );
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
		$labels = array();
		if ( current_user_can( Capabilities::EDIT_ASSIGNMENTS, $item->user_id ) ) {
			if ( $item->holds_at( time() ) ) {
				$labels['transfer'] = __( 'Transfer', 'intrapress' );
				$labels['end']      = __( 'End', 'intrapress' );
			}
			$labels['edit'] = __( 'Correct', 'intrapress' );
		}
		if ( current_user_can( Capabilities::DELETE_ASSIGNMENTS, $item->user_id ) ) {
			$labels['delete'] = __( 'Delete', 'intrapress' );
		}
		$links = array();
		foreach ( $labels as $do => $label ) {
			$links[ $do ] = sprintf(
				'<a href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url(
					Assignments_Screen::url(
						array(
							'do' => $do,
							'id' => $item->id,
						)
					)
				),
				/* translators: 1: what the link does, such as "Transfer", 2: name of the person, 3: assignment. */
				esc_attr( sprintf( __( '%1$s: %2$s, %3$s', 'intrapress' ), $label, self::name( $item->user_id ), Labels::text( $item ) ) ),
				esc_html( $label )
			);
		}

		// Without links the button that opens the row on narrow screens is still needed.
		return array() === $links ? (string) parent::handle_row_actions( $item, $column_name, $primary ) : $this->row_actions( $links );
	}
}
