<?php
/**
 * Page with a list about people.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Labels;
use IntraPress\Locations\Post_Type;
use IntraPress\Permissions\Scope;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Has what the pages of the menu "Organization" with a list about people share: assignments, granted roles and roles by position.
 *
 * They are built as WordPress builds its lists of posts and of comments.
 *
 * @since 0.1.0
 */
final class People_Page {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'admin_enqueue_scripts', array( self::class, 'add_style' ) );
	}

	/**
	 * Gives the second column of our lists a line of its own if a row is opened on a narrow screen.
	 *
	 * Since WordPress 7.2 the first two cells of a row share a line there, because in its own lists they are a box and the name. These lists of
	 * ours have no boxes.
	 *
	 * @since 0.1.0
	 *
	 * @param string $page Page.
	 */
	public static function add_style( string $page ): void {
		$own = array_map( static fn ( string $name ): string => Post_Type::NAME . "_page_$name", array( Assignments_Screen::PAGE, Grants_Screen::PAGE ) );
		if ( in_array( $page, array( 'profile.php', 'user-edit.php', 'tools_page_' . Audit_Log_Screen::PAGE, ...$own ), true ) ) {
			wp_add_inline_style( 'list-tables', '@media screen and (max-width: 782px) { :is(.intrapress-assignments, .intrapress-grants, .intrapress-user-roles, .intrapress-audit-log-entries) tr td:nth-child(2) { flex: 0 1 100%; } }' );
		}
	}

	/**
	 * Returns an address of a page.
	 *
	 * @since 0.1.0
	 *
	 * @param string                    $page       Name of the page.
	 * @param array<string, int|string> $parameters Parameters.
	 * @return string
	 */
	public static function url( string $page, array $parameters ): string {
		return add_query_arg(
			array(
				'post_type' => Post_Type::NAME,
				'page'      => $page,
			) + $parameters,
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Prepares a page before its list is loaded.
	 *
	 * @since 0.1.0
	 *
	 * @param string $per_page Name of the option for the rows per page.
	 */
	public static function prepare( string $per_page ): void {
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
				'option'  => $per_page,
			)
		);
	}

	/**
	 * Begins the page: heading, buttons, what the list is limited to, and what happened.
	 *
	 * @since 0.1.0
	 *
	 * After a change the list is limited to the person it was about. So the buttons beside the heading never take a person from the list, or whoever wants to go on with the
	 * next one would change the last one again. What is added for the person of the list stands below, with their name.
	 *
	 * @param People_List_Table     $table      List.
	 * @param array<string, string> $buttons    Text of each button to its address.
	 * @param string                $message    What was done, or an empty text.
	 * @param array<string, string> $for_person Text of each link for the person the list is limited to, to its address.
	 */
	public static function begin( People_List_Table $table, array $buttons, string $message, array $for_person = array() ): void {
		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html( get_admin_page_title() ) . '</h1>';
		foreach ( $buttons as $text => $address ) {
			printf( ' <a href="%1$s" class="page-title-action">%2$s</a>', esc_url( $address ), esc_html( $text ) );
		}
		$subtitle = $table->subtitle();
		if ( '' !== $subtitle ) {
			echo '<span class="subtitle">' . esc_html( $subtitle ) . '</span>';
		}
		echo '<hr class="wp-header-end" />';
		if ( '' !== $message ) {
			wp_admin_notice(
				esc_html( $message ),
				array(
					'type'        => 'success',
					'dismissible' => true,
				)
			);
		}
		if ( '' !== $table->error() ) {
			wp_admin_notice( esc_html( $table->error() ), array( 'type' => 'error' ) );
		}
		if ( array() !== $for_person ) {
			$links = array();
			foreach ( $for_person as $text => $address ) {
				$links[] = sprintf( '<a href="%1$s">%2$s</a>', esc_url( $address ), esc_html( $text ) );
			}
			echo '<p>' . implode( ' | ', $links ) . '</p>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped above.
		}
	}

	/**
	 * Says which areas a page is about, so that nobody takes what it shows for everything.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $areas Areas, or none if nothing has to be said.
	 * @param string  $one   Text for a single area, with `%s` for its name.
	 * @param string  $many  Text for several ones, which follow as a list.
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	public static function say_areas( array $areas, string $one, string $many ): void {
		if ( array() === $areas ) {
			return;
		}
		Labels::load( array_column( $areas, 'id' ), array_column( $areas, 'location_id' ) );
		$names = array_values( array_unique( array_map( array( Labels::class, 'area' ), $areas ) ) );
		if ( 1 === count( $names ) ) {
			echo '<p>' . esc_html( sprintf( $one, $names[0] ) ) . '</p>';

			return;
		}
		// Each has a comma of its own, so a sentence would not say where one ends.
		echo '<p>' . esc_html( $many ) . '</p><ul class="ul-disc">';
		foreach ( $names as $name ) {
			echo '<li>' . esc_html( $name ) . '</li>';
		}
		echo '</ul>';
	}

	/**
	 * Shows the list with its search, and ends the page.
	 *
	 * @since 0.1.0
	 *
	 * @param People_List_Table $table List.
	 * @param string            $page  Name of the page.
	 */
	public static function show( People_List_Table $table, string $page ): void {
		$table->views();
		// Who may see no other entry of the menu gets here through `admin.php?page=`, which WordPress does not know together with a post type.
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '"><input type="hidden" name="post_type" value="' . esc_attr( Post_Type::NAME ) . '" /><input type="hidden" name="page" value="' . esc_attr( $page ) . '" />';
		$table->search_box( __( 'Search People', 'intrapress' ), $page );
		$table->display();
		echo '</form></div>';
	}

	/**
	 * Adds the sidebar of the help and the headings for screen readers.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Screen                                                                      $screen   Screen.
	 * @param string                                                                         $file     File of the documentation.
	 * @param string                                                                         $link     Text of the link to it.
	 * @param array{heading_views: string, heading_pagination: string, heading_list: string} $headings Headings.
	 */
	public static function add_help( WP_Screen $screen, string $file, string $link, array $headings ): void {
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'For more information:', 'intrapress' ) . '</strong></p>'
			. '<p><a href="' . esc_url( "https://github.com/RamonKaes/intrapress/blob/main/docs/$file" ) . '">' . esc_html( $link ) . '</a></p>'
		);
		$screen->set_screen_reader_content( $headings );
	}
}
