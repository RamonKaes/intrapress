<?php
/**
 * Screen of the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Audit\Retention;
use IntraPress\Capabilities;
use IntraPress\User_Options;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the audit log under Tools, next to the other tools for personal data, in the way of the lists of
 * WordPress. Nothing can be changed here.
 *
 * @since 0.1.0
 */
final class Audit_Log_Screen {

	/**
	 * Slug of the screen.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PAGE = 'intrapress-audit-log';

	/**
	 * The list, made before the screen is shown, so that Screen Options can offer its columns.
	 *
	 * @since 0.1.0
	 *
	 * @var ?Audit_Log_List_Table
	 */
	private static ?Audit_Log_List_Table $table = null;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_filter( 'set_screen_option_' . User_Options::AUDIT_LOG_PER_PAGE, array( self::class, 'check_per_page' ), 10, 3 );
	}

	/**
	 * Returns the address of the screen.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, string|int> $filters Parameters.
	 * @return string
	 */
	public static function url( array $filters = array() ): string {
		return add_query_arg( array( 'page' => self::PAGE ) + $filters, admin_url( 'tools.php' ) );
	}

	/**
	 * Returns a date or time format of the site.
	 *
	 * @since 0.1.0
	 *
	 * @param 'date_format'|'time_format' $option Option.
	 * @return string
	 */
	public static function format( string $option ): string {
		$format = 'date_format' === $option ? get_option( 'date_format' ) : get_option( 'time_format' );

		return is_string( $format ) ? $format : '';
	}

	/**
	 * Adds the screen to the menu.
	 *
	 * @since 0.1.0
	 */
	public static function add_page(): void {
		$hook = add_management_page( __( 'Audit Log', 'intrapress' ), __( 'Audit Log', 'intrapress' ), Capabilities::READ_AUDIT_LOG, self::PAGE, array( self::class, 'render' ) );
		if ( false !== $hook ) {
			add_action( "load-$hook", array( self::class, 'load' ) );
		}
	}

	/**
	 * Accepts the number of entries per page from Screen Options, within the limits of WordPress.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $keep   Value to store; false for none.
	 * @param string $option Option.
	 * @param mixed  $value  Value of the form.
	 * @return mixed
	 */
	public static function check_per_page( mixed $keep, string $option, mixed $value ): mixed {
		$number = is_numeric( $value ) ? (int) $value : 0;

		return $number >= 1 && $number <= 999 ? $number : $keep;
	}

	/**
	 * Prepares the screen before anything is sent.
	 *
	 * @since 0.1.0
	 */
	public static function load(): void {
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
				'option'  => User_Options::AUDIT_LOG_PER_PAGE,
			)
		);
		self::add_help();

		self::$table = new Audit_Log_List_Table();
		self::$table->prepare_items();
	}

	/**
	 * Adds the help.
	 *
	 * @since 0.1.0
	 */
	private static function add_help(): void {
		$screen = get_current_screen();
		if ( null === $screen ) {
			return;
		}

		$screen->add_help_tab(
			array(
				'id'      => 'overview',
				'title'   => __( 'Overview', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'The audit log shows who changed which rights and settings, and when. Nobody can change an entry.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'It does not record who reads what, and no IP addresses or browsers. In protected areas it records that something was changed, but not what.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'finding-entries',
				'title'   => __( 'Finding Entries', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Search for a name, username or email address to see the changes this person made and those about them. For a deleted account, search for its ID.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Click a name in the list to see only the changes about this person, or only those made by them.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'deletion',
				'title'   => __( 'Deletion', 'intrapress' ),
				'content' => '<p>' . esc_html( self::retention_text() ) . '</p>'
					. '<p>' . esc_html__( 'If an account is deleted, its entries stay until then and show its ID instead of a name.', 'intrapress' ) . '</p>',
			)
		);
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'For more information:', 'intrapress' ) . '</strong></p>'
			. '<p><a href="https://github.com/RamonKaes/intrapress/blob/main/docs/audit-log.md">' . esc_html__( 'Documentation on the audit log', 'intrapress' ) . '</a></p>'
		);
		$screen->set_screen_reader_content(
			array(
				'heading_pagination' => __( 'Audit log navigation', 'intrapress' ),
				'heading_list'       => __( 'Audit log entries', 'intrapress' ),
			)
		);
	}

	/**
	 * Says how long entries are kept.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private static function retention_text(): string {
		/* translators: %s: number of days. */
		return sprintf( __( 'Entries are deleted after %s days.', 'intrapress' ), number_format_i18n( Retention::days() ) );
	}

	/**
	 * Shows the screen.
	 *
	 * @since 0.1.0
	 */
	public static function render(): void {
		if ( null === self::$table ) {
			return;
		}

		echo '<div class="wrap"><h1 class="wp-heading-inline">' . esc_html( get_admin_page_title() ) . '</h1>';
		$subtitle = self::$table->subtitle();
		if ( '' !== $subtitle ) {
			echo '<span class="subtitle">' . esc_html( $subtitle ) . '</span>';
		}
		echo '<hr class="wp-header-end" />';

		$problem = Site_Health::problem();
		if ( '' !== $problem ) {
			wp_admin_notice( esc_html( $problem ), array( 'type' => 'error' ) );
		}
		$error = self::$table->search_error();
		if ( '' !== $error ) {
			wp_admin_notice( esc_html( $error ), array( 'type' => 'error' ) );
		}

		echo '<p>' . esc_html( self::retention_text() );
		if ( current_user_can( 'manage_options' ) ) {
			echo ' <a href="' . esc_url( admin_url( 'options-general.php?page=' . Settings_Screen::PAGE ) ) . '">' . esc_html__( 'Change the period', 'intrapress' ) . '</a>';
		}
		echo '</p><form method="get"><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '" />';
		self::$table->search_box( __( 'Search People', 'intrapress' ), 'intrapress-audit-log' );
		self::$table->display();
		echo '</form></div>';
	}
}
