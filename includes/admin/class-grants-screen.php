<?php
/**
 * Screen of the granted roles.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Capabilities;
use IntraPress\Locations\Post_Type;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\User_Options;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Shows Organization > Granted Roles: the list, and in its place the form if somebody grants, changes or withdraws one.
 *
 * It is open to everybody who may see the roles of at least one area, whatever they are in WordPress.
 *
 * @since 0.1.0
 */
final class Grants_Screen {

	/**
	 * Name of the page in the address.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PAGE = 'intrapress-grants';

	/**
	 * List to show.
	 *
	 * @since 0.1.0
	 *
	 * @var ?Grants_List_Table
	 */
	private static ?Grants_List_Table $table = null;

	/**
	 * Form to show instead.
	 *
	 * @since 0.1.0
	 *
	 * @var ?Grant_Form
	 */
	private static ?Grant_Form $form = null;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_filter( 'set_screen_option_' . User_Options::GRANTS_PER_PAGE, array( Audit_Log_Screen::class, 'check_per_page' ), 10, 3 );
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
		$hook = add_submenu_page( 'edit.php?post_type=' . Post_Type::NAME, __( 'Granted Roles', 'intrapress' ), __( 'Granted Roles', 'intrapress' ), Capabilities::READ_SOME_GRANTS, self::PAGE, array( self::class, 'render' ) );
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
		self::$form  = Grant_Form::from_request();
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

		People_Page::prepare( User_Options::GRANTS_PER_PAGE );
		self::$table = new Grants_List_Table();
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
			'add'      => __( 'Role granted.', 'intrapress' ),
			'edit'     => __( 'Days changed.', 'intrapress' ),
			'withdraw' => __( 'Role withdrawn.', 'intrapress' ),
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

		$buttons    = array();
		$for_person = array();
		$areas      = Access::areas( get_current_user_id(), Module::Grants, Right::Edit );
		if ( is_array( $areas ) && array() !== $areas ) {
			$buttons[ __( 'Grant Role', 'intrapress' ) ] = self::url( array( 'do' => 'add' ) );
			$user_id                                     = self::$table->user_id();
			// The form takes a person from the address only for those who may see all of their roles.
			if ( 0 !== $user_id && current_user_can( Capabilities::READ_GRANTS, $user_id ) && is_user_member_of_blog( $user_id ) ) {
				/* translators: %s: name of a person. */
				$for_person[ sprintf( __( 'Grant role to %s', 'intrapress' ), People_List_Table::name( $user_id ) ) ] = self::url(
					array(
						'do'   => 'add',
						'user' => $user_id,
					)
				);
			}
		}
		People_Page::begin( self::$table, $buttons, self::message(), $for_person );
		self::$table->say_areas();
		People_Page::show( self::$table, self::PAGE );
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
				'content' => '<p>' . esc_html__( 'A role says what somebody may do in the intranet, in which area, and from when to when. It has nothing to do with the role of their account in WordPress.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'This list has the roles that were given to a person. Those that come with a position are under Roles by Position.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Everybody sees their own roles in their profile.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'areas',
				'title'   => __( 'Areas', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'A role for a department also holds for its teams at all locations and for its sub-departments, unless the inheritance of a department is switched off. A role for a location holds for all departments there.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'granting',
				'title'   => __( 'Who May Grant What', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'A Head of Department grants the roles Editor and Team Lead in their department, a Head of Location the role Editor at their location, and an Intranet Administrator all roles.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Nobody can grant a role for longer than they have their own, and nobody can grant one to themselves. Somebody who may grant a role in an area may also withdraw it there, whoever granted it.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'days',
				'title'   => __( 'First and Last Day', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Both days count. They begin and end at midnight at the location, or by the time zone of the site if the area is not at one location. A role begins and ends by itself.', 'intrapress' ) . '</p>',
			)
		);
		People_Page::add_help(
			$screen,
			'permissions.md',
			__( 'Documentation on permissions', 'intrapress' ),
			array(
				'heading_views'      => __( 'Filter roles by status', 'intrapress' ),
				'heading_pagination' => __( 'Roles list navigation', 'intrapress' ),
				'heading_list'       => __( 'Roles list', 'intrapress' ),
			)
		);
	}
}
