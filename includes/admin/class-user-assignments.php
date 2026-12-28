<?php
/**
 * Assignments on the screens of the users.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Assignments\Labels;
use IntraPress\Capabilities;
use WP_Error;
use WP_User;
use WP_Users_List_Table;

defined( 'ABSPATH' ) || exit;

/**
 * Shows people their own assignments in their profile, and adds them to the list of users and the screen of a user.
 *
 * They are changed on a screen of their own: the profile is one large form, and a form cannot be in another.
 *
 * @since 0.1.0
 */
final class User_Assignments {

	/**
	 * Name of the column.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const COLUMN = 'intrapress_assignments';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'show_user_profile', array( self::class, 'show' ) );
		add_action( 'edit_user_profile', array( self::class, 'show' ) );
		add_filter( 'manage_users_columns', array( self::class, 'add_column' ) );
		add_filter( 'manage_users_custom_column', array( self::class, 'show_column' ), 10, 3 );
		add_filter( 'user_row_actions', array( self::class, 'add_link' ), 10, 2 );
	}

	/**
	 * Shows the assignments of a person on their profile.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_User $user Person.
	 */
	public static function show( WP_User $user ): void {
		if ( ! current_user_can( Capabilities::READ_ASSIGNMENTS, $user->ID ) || is_network_admin() || is_user_admin() ) {
			return;
		}
		echo '<h2>' . esc_html__( 'Assignments', 'intrapress' ) . '</h2><p>' . esc_html__( 'Departments, locations and positions in this organization, with the newest first.', 'intrapress' );
		if ( current_user_can( Capabilities::EDIT_ASSIGNMENTS, $user->ID ) ) {
			printf( ' <a href="%1$s">%2$s</a>', esc_url( Assignments_Screen::url( array( 'user' => $user->ID ) ) ), esc_html__( 'Manage assignments', 'intrapress' ) );
		} else {
			echo ' ' . esc_html__( 'If something is wrong, tell those who manage the people in your organization.', 'intrapress' );
		}
		echo '</p>';
		$table = new Assignments_List_Table( $user );
		$table->prepare_items();
		$table->display();
	}

	/**
	 * Adds the column to the list of users.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $columns Columns.
	 * @return mixed
	 */
	public static function add_column( mixed $columns ): mixed {
		return is_array( $columns ) && current_user_can( Capabilities::READ_ASSIGNMENTS ) ? $columns + array( self::COLUMN => __( 'Assignments', 'intrapress' ) ) : $columns;
	}

	/**
	 * Shows what holds now, the main task first.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $html    Content so far.
	 * @param string $column  Name of the column.
	 * @param int    $user_id ID of the person.
	 * @return mixed
	 */
	public static function show_column( mixed $html, string $column, int $user_id ): mixed {
		if ( self::COLUMN !== $column || ! current_user_can( Capabilities::READ_ASSIGNMENTS, $user_id ) ) {
			return $html;
		}
		self::prime();
		$current = Assignments::current( $user_id );
		if ( $current instanceof WP_Error ) {
			return esc_html( $current->get_error_message() );
		}
		if ( array() === $current ) {
			return '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'No assignments', 'intrapress' ) . '</span>';
		}
		$main = Assignments::main_task( $current, time() );
		usort( $current, static fn ( Assignment $a, Assignment $b ): int => ( $b->id === $main?->id ) <=> ( $a->id === $main?->id ) );

		return implode( '<br />', array_map( static fn ( Assignment $assignment ): string => esc_html( Labels::text( $assignment ) ), $current ) );
	}

	/**
	 * Loads the assignments of everybody on the page with the first row.
	 *
	 * @since 0.1.0
	 */
	private static function prime(): void {
		global $wp_list_table;

		$people = $wp_list_table instanceof WP_Users_List_Table && is_array( $wp_list_table->items ) ? array_values( array_filter( array_keys( $wp_list_table->items ), 'is_int' ) ) : array();
		if ( null !== Assignments::prime( $people ) ) {
			return;
		}
		$all = array();
		foreach ( $people as $user_id ) {
			$own = Assignments::current( $user_id );
			array_push( $all, ...( is_array( $own ) ? $own : array() ) );
		}
		Labels::prime( $all );
	}

	/**
	 * Adds a link to the assignments of a person.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $actions Links of the row.
	 * @param WP_User $user    Person.
	 * @return mixed
	 */
	public static function add_link( mixed $actions, WP_User $user ): mixed {
		if ( is_array( $actions ) && current_user_can( Capabilities::READ_ASSIGNMENTS ) ) {
			$actions[ self::COLUMN ] = sprintf(
				'<a href="%1$s" aria-label="%2$s">%3$s</a>',
				esc_url( Assignments_Screen::url( array( 'user' => $user->ID ) ) ),
				/* translators: %s: name of a person. */
				esc_attr( sprintf( __( 'Assignments of %s', 'intrapress' ), $user->display_name ) ),
				esc_html__( 'Assignments', 'intrapress' )
			);
		}

		return $actions;
	}
}
