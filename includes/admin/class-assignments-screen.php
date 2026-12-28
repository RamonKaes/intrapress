<?php
/**
 * Screen of the assignments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Capabilities;
use IntraPress\Locations\Post_Type;
use IntraPress\User_Options;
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
		add_action( 'admin_enqueue_scripts', array( self::class, 'add_style' ) );
		add_filter( 'set_screen_option_' . User_Options::ASSIGNMENTS_PER_PAGE, array( Audit_Log_Screen::class, 'check_per_page' ), 10, 3 );
	}

	/**
	 * Gives the second column of our lists a line of its own if a row is opened on a narrow screen.
	 *
	 * Since WordPress 7.2 the first two cells of a row share a line there, because in its own lists they are a box and the
	 * name. Our lists of assignments and of the audit log have no boxes.
	 *
	 * @since 0.1.0
	 *
	 * @param string $page Page.
	 */
	public static function add_style( string $page ): void {
		if ( in_array( $page, array( 'profile.php', 'user-edit.php', 'tools_page_' . Audit_Log_Screen::PAGE, Post_Type::NAME . '_page_' . self::PAGE ), true ) ) {
			wp_add_inline_style( 'list-tables', '@media screen and (max-width: 782px) { .intrapress-assignments tr td:nth-child(2), .intrapress-audit-log-entries tr td:nth-child(2) { flex: 0 1 100%; } }' );
		}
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
		return add_query_arg(
			array(
				'post_type' => Post_Type::NAME,
				'page'      => self::PAGE,
			) + $parameters,
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Adds the page to the menu.
	 *
	 * @since 0.1.0
	 */
	public static function add_page(): void {
		$hook = add_submenu_page( 'edit.php?post_type=' . Post_Type::NAME, __( 'Assignments', 'intrapress' ), __( 'Assignments', 'intrapress' ), Capabilities::READ_ASSIGNMENTS, self::PAGE, array( self::class, 'render' ) );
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

		// The form of a list sends these along; without them the address can be shared and bookmarked.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nothing is changed.
		if ( isset( $_GET['_wp_http_referer'] ) ) {
			wp_safe_redirect( remove_query_arg( array( '_wp_http_referer', '_wpnonce' ) ) );
			exit;
		}
		add_screen_option(
			'per_page',
			array(
				'default' => 20,
				'option'  => User_Options::ASSIGNMENTS_PER_PAGE,
			)
		);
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
		return match ( $_GET['message'] ?? '' ) {
			'add'      => __( 'Assignment added.', 'intrapress' ),
			'edit'     => __( 'Assignment corrected.', 'intrapress' ),
			'transfer' => __( 'Person transferred. The list has the old assignment and the new one.', 'intrapress' ),
			'end'      => __( 'Last day set.', 'intrapress' ),
			'delete'   => __( 'Assignment deleted.', 'intrapress' ),
			default    => '',
		};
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
			return;
		}

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html( get_admin_page_title() ) . '</h1>';
		$user_id = self::$table->user_id();
		if ( current_user_can( Capabilities::EDIT_ASSIGNMENTS, $user_id ) ) {
			$person = array( 'do' => 'add' ) + ( 0 === $user_id ? array() : array( 'user' => $user_id ) );
			printf(
				' <a href="%1$s" class="page-title-action">%2$s</a> <a href="%3$s" class="page-title-action">%4$s</a>',
				esc_url( self::url( $person ) ),
				esc_html__( 'Add Assignment', 'intrapress' ),
				esc_url( self::url( $person + array( 'kind' => 'main_location' ) ) ),
				esc_html__( 'Add Main Location', 'intrapress' )
			);
		}
		$subtitle = self::$table->subtitle();
		if ( '' !== $subtitle ) {
			echo '<span class="subtitle">' . esc_html( $subtitle ) . '</span>';
		}
		echo '<hr class="wp-header-end" />';

		$message = self::message();
		if ( '' !== $message ) {
			wp_admin_notice(
				esc_html( $message ),
				array(
					'type'        => 'success',
					'dismissible' => true,
				)
			);
		}
		$error = self::$table->error();
		if ( '' !== $error ) {
			wp_admin_notice( esc_html( $error ), array( 'type' => 'error' ) );
		}

		self::$table->views();
		// Who may see no other entry of the menu gets here through `admin.php?page=`, which WordPress does not know together with a post type.
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '"><input type="hidden" name="post_type" value="' . esc_attr( Post_Type::NAME ) . '" /><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '" />';
		self::$table->search_box( __( 'Search People', 'intrapress' ), 'intrapress-assignments' );
		self::$table->display();
		echo '</form></div>';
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
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'For more information:', 'intrapress' ) . '</strong></p>'
			. '<p><a href="https://github.com/RamonKaes/intrapress/blob/main/docs/assignments.md">' . esc_html__( 'Documentation on assignments', 'intrapress' ) . '</a></p>'
		);
		$screen->set_screen_reader_content(
			array(
				'heading_views'      => __( 'Filter assignments by status', 'intrapress' ),
				'heading_pagination' => __( 'Assignments list navigation', 'intrapress' ),
				'heading_list'       => __( 'Assignments list', 'intrapress' ),
			)
		);
	}
}
