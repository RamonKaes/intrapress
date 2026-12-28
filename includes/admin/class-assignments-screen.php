<?php
/**
 * Screen of the assignments.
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
use IntraPress\Locations\Post_Type;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Role_Status;
use IntraPress\Permissions\Scope_Type;
use IntraPress\User_Options;
use WP_Error;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Shows Organization > Assignments: the list, and in its place the form if somebody adds or changes one.
 *
 * After a change the list shows the person it was about, so that all of their assignments can be checked at a glance.
 *
 * @since 0.1.0
 */
final class Assignments_Screen {

	/**
	 * Name of the page in the address.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PAGE = 'intrapress-assignments';

	/**
	 * List to show.
	 *
	 * @since 0.1.0
	 *
	 * @var ?Assignments_List_Table
	 */
	private static ?Assignments_List_Table $table = null;

	/**
	 * Form to show instead.
	 *
	 * @since 0.1.0
	 *
	 * @var ?Assignment_Form
	 */
	private static ?Assignment_Form $form = null;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_filter( 'set_screen_option_' . User_Options::ASSIGNMENTS_PER_PAGE, array( Audit_Log_Screen::class, 'check_per_page' ), 10, 3 );
	}

	/**
	 * Returns an address of the screen.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, int|string> $parameters Parameters.
	 * @return string
	 */
	public static function url( array $parameters = array() ): string {
		return People_Page::url( self::PAGE, $parameters );
	}

	/**
	 * Adds the page to the menu.
	 *
	 * @since 0.1.0
	 */
	public static function add_page(): void {
		// Whoever assigns people in some areas only needs the forms, and gets the page without the list.
		$right = current_user_can( Capabilities::READ_ASSIGNMENTS ) ? Capabilities::READ_ASSIGNMENTS : Capabilities::EDIT_SOME_ASSIGNMENTS;
		$hook  = add_submenu_page( 'edit.php?post_type=' . Post_Type::NAME, __( 'Assignments', 'intrapress' ), __( 'Assignments', 'intrapress' ), $right, self::PAGE, array( self::class, 'render' ) );
		if ( false !== $hook ) {
			add_action( "load-$hook", array( self::class, 'load' ) );
		}
	}

	/**
	 * Saves the form or loads the list, before anything is sent.
	 *
	 * @since 0.1.0
	 */
	public static function load(): void {
		self::$table = null;
		self::$form  = Assignment_Form::from_request();
		$screen      = get_current_screen();
		if ( null !== $screen ) {
			self::add_help( $screen );
		}
		if ( null !== self::$form ) {
			$address = self::$form->save();
			if ( '' !== $address ) {
				wp_safe_redirect( $address );
				exit;
			}
			// As user-edit.php does it, so that the tab of the browser and a screen reader name the form.
			$GLOBALS['title'] = self::$form->heading(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress offers no other way.

			return;
		}

		// The list is about the whole organization.
		if ( ! current_user_can( Capabilities::READ_ASSIGNMENTS ) ) {
			return;
		}
		People_Page::prepare( User_Options::ASSIGNMENTS_PER_PAGE );
		self::$table = new Assignments_List_Table();
		self::$table->prepare_items();
	}

	/**
	 * Returns what is said after a change.
	 *
	 * @since 0.1.0
	 *
	 * @return string Empty for nothing.
	 */
	private static function message(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Only compared.
		$done = match ( $_GET['message'] ?? '' ) {
			'add'      => __( 'Assignment added.', 'intrapress' ),
			'edit'     => __( 'Assignment corrected.', 'intrapress' ),
			'transfer' => null === self::$table ? __( 'Person transferred.', 'intrapress' ) : __( 'Person transferred. The list has the old assignment and the new one.', 'intrapress' ),
			'end'      => __( 'Last day set.', 'intrapress' ),
			'delete'   => __( 'Assignment deleted.', 'intrapress' ),
			default    => '',
		};
		$changed = '' === $done ? null : self::changed();
		$role    = null === $changed ? null : Role_By_Position::of( $changed );
		if ( ! $role instanceof Role_By_Position || Status::Ended === $role->assignment->status( time() ) ) {
			return $done;
		}

		// Whoever assigns has to know that the work with the role is not done, or that it is.
		/* translators: %s: name of a role. */
		$text = __( 'The role %s that comes with the position holds once somebody who may grant it has confirmed it.', 'intrapress' );
		if ( Role_Status::Confirmed === $role->status() ) {
			/* translators: %s: name of a role. */
			$text = __( 'The role %s that comes with the position is confirmed.', 'intrapress' );
		} elseif ( null !== $role->confirmed() ) {
			/* translators: %s: name of a role. */
			$text = __( 'The role %s that comes with the position holds only on the days that were confirmed.', 'intrapress' );
		} elseif ( Role_Status::Declined === $role->status() ) {
			/* translators: %s: name of a role. */
			$text = __( 'The role %s that comes with the position was declined. The person is assigned without it.', 'intrapress' );
		}

		return $done . ' ' . sprintf( $text, $role->role->label() );
	}

	/**
	 * Returns the assignment that was changed last, if the user may see it.
	 *
	 * @since 0.1.0
	 *
	 * @return Assignment|null
	 */
	private static function changed(): ?Assignment {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Only read as a number.
		$id    = (int) filter_var( $_GET['id'] ?? 0, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$found = 0 === $id ? null : Assignments::get( $id );

		return $found instanceof Assignment && current_user_can( Capabilities::READ_ASSIGNMENTS, $found ) ? $found : null;
	}

	/**
	 * Shows the screen.
	 *
	 * @since 0.1.0
	 */
	public static function render(): void {
		if ( null !== self::$form ) {
			self::$form->render();

			return;
		}
		if ( null === self::$table ) {
			self::render_without_list();

			return;
		}

		$buttons = array();
		$user_id = self::$table->user_id();
		if ( current_user_can( Capabilities::EDIT_ASSIGNMENTS, $user_id ) ) {
			$person  = array( 'do' => 'add' ) + ( 0 === $user_id ? array() : array( 'user' => $user_id ) );
			$buttons = array(
				__( 'Add Assignment', 'intrapress' )    => self::url( $person ),
				__( 'Add Main Location', 'intrapress' ) => self::url( $person + array( 'kind' => 'main_location' ) ),
			);
		}
		People_Page::begin( self::$table, $buttons, self::message() );
		People_Page::show( self::$table, self::PAGE );
	}

	/**
	 * Shows the page for somebody who assigns people in some areas only: what they can do there, and what they have changed last.
	 *
	 * @since 0.1.0
	 */
	private static function render_without_list(): void {
		$areas = Access::areas( get_current_user_id(), Module::Assignments, Right::Edit );
		if ( $areas instanceof WP_Error || array() === $areas ) {
			return;
		}
		$buttons = array( __( 'Add Assignment', 'intrapress' ) => self::url( array( 'do' => 'add' ) ) );
		if ( in_array( Scope_Type::Location, array_column( $areas, 'type' ), true ) ) {
			$buttons[ __( 'Add Main Location', 'intrapress' ) ] = self::url(
				array(
					'do'   => 'add',
					'kind' => 'main_location',
				)
			);
		}
		People_Page::begin( null, $buttons, self::message() );
		People_Page::say_areas(
			$areas,
			/* translators: %s: area, such as "Sales, Hamburg". */
			__( 'You can assign people in your area: %s.', 'intrapress' ),
			__( 'You can assign people in your areas.', 'intrapress' )
		);
		echo '<p>' . esc_html__( 'The list of all assignments is only for those who may see the whole organization.', 'intrapress' ) . '</p>';

		$changed = self::changed();
		if ( null !== $changed ) {
			Labels::prime( array( $changed ) );
			echo '<h2>' . esc_html__( 'Last change', 'intrapress' ) . '</h2><p><strong>' . esc_html( People_List_Table::name( $changed->user_id ) ) . '</strong><br />' . esc_html( Labels::text( $changed ) . wp_get_list_item_separator() . $changed->period() ) . '</p>';
			$links = Assignments_List_Table::links( $changed );
			if ( array() !== $links ) {
				echo '<p>' . implode( ' | ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- links() escapes them.
			}
		}
		echo '</div>';
	}

	/**
	 * Adds the help.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Screen $screen Screen.
	 */
	private static function add_help( WP_Screen $screen ): void {
		$screen->add_help_tab(
			array(
				'id'      => 'overview',
				'title'   => __( 'Overview', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'An assignment says in which department, at which location and in which position somebody works, and from when to when. A person can have several at the same time, such as Team Lead in Sales in Hamburg and Deputy in Sales in Munich.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'The main location is where somebody has their place, whatever department they work in. Everybody has one at a time at most.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Everybody sees their own assignments in their profile.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'changes',
				'title'   => __( 'Transfer, End, Correct, Delete', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Transfer: somebody changes department, location or position. The old assignment ends on the day before the new one begins, if it does not end earlier, and stays in the list.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'End: somebody leaves without a new assignment. You can enter the last day in advance.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Correct: something was entered wrongly. The old values are gone from the list then, and only the audit log still has them.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Delete: the assignment never existed. If it did, end it, so that it can still be said later who worked where.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'days',
				'title'   => __( 'First and Last Day', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Both days count. They begin and end at midnight at the location, or by the time zone of the site if the assignment is for all locations.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'You can enter assignments in advance. They begin by themselves.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'main-task',
				'title'   => __( 'Main Task', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Whoever has a task has exactly one main task. If none is marked, it is the one that began first. If you mark another one, the mark moves.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'roles',
				'title'   => __( 'Roles', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'A role can come with a position. The assignment holds at once, the role as soon as somebody who may grant it has confirmed it. If you may do so yourself, saving the form confirms it.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'After a transfer the role waits again. If the assignment ends, the role ends as well.', 'intrapress' ) . '</p>',
			)
		);
		People_Page::add_help(
			$screen,
			'assignments.md',
			__( 'Documentation on assignments', 'intrapress' ),
			array(
				'heading_views'      => __( 'Filter assignments by status', 'intrapress' ),
				'heading_pagination' => __( 'Assignments list navigation', 'intrapress' ),
				'heading_list'       => __( 'Assignments list', 'intrapress' ),
			)
		);
	}
}
