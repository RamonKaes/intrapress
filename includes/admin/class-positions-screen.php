<?php
/**
 * Screens of the positions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Capabilities;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Positions;
use IntraPress\Organization\Term_Deletion;

defined( 'ABSPATH' ) || exit;

/**
 * Adapts the screens of WordPress for terms to positions, which have a name, a description and possibly a role.
 *
 * @since 0.1.0
 */
final class Positions_Screen {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		$name = Positions::NAME;
		add_action( 'admin_menu', array( self::class, 'add_to_menu' ) );
		add_action( "{$name}_edit_form", array( Departments_Screen::class, 'explain_obstacle' ) );
		add_filter( "manage_edit-{$name}_columns", array( self::class, 'columns' ) );
		add_filter( "manage_edit-{$name}_sortable_columns", array( Departments_Screen::class, 'sortable_columns' ) );
		add_filter( "{$name}_row_actions", array( Departments_Screen::class, 'row_actions' ), 10, 2 );
		add_action( "after-{$name}-table", array( Term_Deletion::class, 'forget' ) );
		add_filter( 'term_updated_messages', array( self::class, 'add_messages' ) );
		add_action( 'load-edit-tags.php', array( self::class, 'load' ) );
		add_action( 'load-term.php', array( self::class, 'load' ) );
	}

	/**
	 * Adds the list to the menu "Organization".
	 *
	 * @since 0.1.0
	 */
	public static function add_to_menu(): void {
		add_submenu_page( 'edit.php?post_type=' . Post_Type::NAME, __( 'Positions', 'intrapress' ), __( 'Positions', 'intrapress' ), Capabilities::MANAGE_POSITIONS, Departments_Screen::address( Positions::NAME ) );
	}

	/**
	 * Returns the columns of the list. WordPress counts posts, and the slug stands nowhere.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $columns Columns; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function columns( mixed $columns ): mixed {
		if ( is_array( $columns ) ) {
			unset( $columns['slug'], $columns['posts'] );
		}

		return $columns;
	}

	/**
	 * Adds the messages after saving. Those of WordPress speak of items.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $messages Messages by taxonomy.
	 * @return mixed
	 */
	public static function add_messages( mixed $messages ): mixed {
		if ( is_array( $messages ) ) {
			$messages[ Positions::NAME ] = array(
				0 => '',
				1 => __( 'Position added.', 'intrapress' ),
				2 => __( 'Position deleted.', 'intrapress' ),
				3 => __( 'Position updated.', 'intrapress' ),
				4 => __( 'Position not added. It needs a name that no other position has.', 'intrapress' ),
				5 => __( 'Position not updated. It needs a name, and a slug that no other position has.', 'intrapress' ),
				6 => __( 'Positions deleted.', 'intrapress' ),
			);
		}

		return $messages;
	}

	/**
	 * Prepares the list and the form.
	 *
	 * @since 0.1.0
	 */
	public static function load(): void {
		$screen = get_current_screen();
		if ( null === $screen || Positions::NAME !== $screen->taxonomy ) {
			return;
		}

		if ( 'edit-tags' === $screen->base ) {
			Term_Deletion::prime( Positions::NAME );
		}
		$screen->add_help_tab(
			array(
				'id'      => 'overview',
				'title'   => __( 'Overview', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'A position says what somebody is in a department at a location, such as Team Lead. The same person can be Team Lead in Hamburg and Deputy in Munich. Only administrators see this list.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'A position can come with a role. It gives nobody rights by itself: somebody who may grant the role has to confirm it for each person, under Roles by Position.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'deletion',
				'title'   => __( 'Deletion', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Positions have no Trash. One that somebody has or had cannot be deleted, so that it can still be said later who was what. The same holds as long as a content is meant for it. It has no link to delete it and no box to select it. If it no longer exists, archive it in its form: then it is not offered for new assignments and contents.', 'intrapress' ) . '</p>',
			)
		);
		Departments_Screen::add_help_sidebar( $screen );
	}
}
