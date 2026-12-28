<?php
/**
 * Screen of the roles that come with positions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Editor;
use IntraPress\Capabilities;
use IntraPress\Locations\Post_Type;
use IntraPress\Permissions\Position_Role_Query;
use IntraPress\User_Options;
use WP_Error;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Shows Organization > Roles by Position, where somebody who may grant a role confirms or declines it, as comments are approved in WordPress.
 *
 * The menu says how many wait for whoever is logged in.
 *
 * @since 0.1.0
 */
final class Position_Roles_Screen {

	/**
	 * Name of the page in the address.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PAGE = 'intrapress-position-roles';

	/**
	 * What the address says after a decision: how many roles were confirmed, declined, withdrawn or left as they were, and whether one had changed.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private const RESULTS = array( 'confirmed', 'declined', 'withdrawn', 'skipped', 'changed' );

	/**
	 * List to show.
	 *
	 * @since 0.1.0
	 *
	 * @var ?Position_Roles_List_Table
	 */
	private static ?Position_Roles_List_Table $table = null;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_filter( 'removable_query_args', array( self::class, 'add_removable' ) );
		add_filter( 'set_screen_option_' . User_Options::POSITION_ROLES_PER_PAGE, array( Audit_Log_Screen::class, 'check_per_page' ), 10, 3 );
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
	 * Returns the name of the nonce for a decision about one role.
	 *
	 * @since 0.1.0
	 *
	 * @param string $action Decision: `confirm`, `decline` or `withdraw`.
	 * @param int    $id     ID of the assignment.
	 * @return string
	 */
	public static function nonce( string $action, int $id ): string {
		return "intrapress_position_role_{$action}_$id";
	}

	/**
	 * Lets WordPress take the result out of the address, so that it is not said again when the page is loaded once more.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $names Names of parameters; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function add_removable( mixed $names ): mixed {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Only compared.
		return is_array( $names ) && self::PAGE === ( $_GET['page'] ?? '' ) ? array( ...$names, ...self::RESULTS ) : $names;
	}

	/**
	 * Adds the page to the menu.
	 *
	 * @since 0.1.0
	 */
	public static function add_page(): void {
		$title = __( 'Roles by Position', 'intrapress' );
		$hook  = add_submenu_page( 'edit.php?post_type=' . Post_Type::NAME, $title, $title . self::number(), Capabilities::READ_SOME_GRANTS, self::PAGE, array( self::class, 'render' ) );
		if ( false !== $hook ) {
			add_action( "load-$hook", array( self::class, 'load' ) );
		}
	}

	/**
	 * Returns how many roles wait for the user, as WordPress shows it for comments.
	 *
	 * @since 0.1.0
	 *
	 * @return string HTML, empty if there are none or the database did not answer. The list itself says why.
	 */
	private static function number(): string {
		$number = current_user_can( Capabilities::READ_SOME_GRANTS ) ? Position_Role_Query::count_for( get_current_user_id() ) : 0;
		if ( $number instanceof WP_Error || 0 === $number ) {
			return '';
		}
		/* translators: %s: number of roles. */
		$text = sprintf( _n( '%s role waiting for your decision', '%s roles waiting for your decision', $number, 'intrapress' ), number_format_i18n( $number ) );

		return sprintf(
			' <span class="awaiting-mod count-%1$d"><span class="pending-count" aria-hidden="true">%2$s</span><span class="screen-reader-text">%3$s</span></span>',
			$number,
			esc_html( number_format_i18n( $number ) ),
			esc_html( $text )
		);
	}

	/**
	 * Decides or loads the list, before anything is sent.
	 *
	 * @since 0.1.0
	 */
	public static function load(): void {
		$table       = new Position_Roles_List_Table();
		self::$table = $table;
		$screen      = get_current_screen();
		if ( null !== $screen ) {
			self::add_help( $screen );
		}
		$address = self::decide( (string) $table->current_action() );
		if ( '' !== $address ) {
			wp_safe_redirect( $address );
			exit;
		}
		People_Page::prepare( User_Options::POSITION_ROLES_PER_PAGE );
		$table->prepare_items();
	}

	/**
	 * Confirms, declines or withdraws if the address asks for it.
	 *
	 * @since 0.1.0
	 *
	 * @param string $action What it asks for.
	 * @return string Address to go to, or an empty text if nothing was asked for.
	 */
	private static function decide( string $action ): string {
		if ( ! in_array( $action, array( 'confirm', 'decline', 'withdraw' ), true ) ) {
			return '';
		}
		$may    = Capabilities::may_grant();
		$write  = static fn ( int $id, string $state ): mixed => match ( $action ) {
			'confirm' => Editor::confirm( $id, $state, $may ),
			'decline' => Editor::decline( $id, $state, $may ),
			default   => Editor::withdraw( $id, $state, $may ),
		};
		$result = array(
			'confirm'  => 'confirmed',
			'decline'  => 'declined',
			'withdraw' => 'withdrawn',
		)[ $action ];

		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Numbers and a value that is only compared; the nonce is checked first.
		if ( isset( $_GET['id'] ) ) {
			$id = (int) filter_var( $_GET['id'], FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
			check_admin_referer( self::nonce( $action, $id ) );
			$state = $_GET['state'] ?? '';
			$done  = $write( $id, is_string( $state ) && '' !== $state ? $state : 'x' );
			if ( ! $done instanceof WP_Error ) {
				return self::back( array( $result => 1 ) );
			}
			$data   = $done->get_error_data();
			$status = is_array( $data ) && is_int( $data['status'] ?? null ) ? $data['status'] : 500;
			if ( 409 === $status || 404 === $status ) {
				return self::back( array( 'changed' => 1 ) );
			}
			wp_die(
				esc_html( $done->get_error_message() ),
				'',
				array(
					'response'  => (int) $status,
					'back_link' => true,
				)
			);
		}

		check_admin_referer( Position_Roles_List_Table::BULK_NONCE );
		$chosen = $_GET[ Position_Roles_List_Table::BOX ] ?? array();
		// phpcs:enable
		$count   = 0;
		$skipped = 0;
		foreach ( is_array( $chosen ) ? $chosen : array() as $value ) {
			$parts = explode( '-', is_string( $value ) ? $value : '', 2 );
			// Without a state it would be a decision about something nobody has seen.
			if ( isset( $parts[1] ) && '' !== $parts[1] && ! $write( (int) $parts[0], $parts[1] ) instanceof WP_Error ) {
				++$count;
			} else {
				++$skipped;
			}
		}

		return self::back(
			array_filter(
				array(
					$result   => $count,
					'skipped' => $skipped,
				)
			)
		);
	}

	/**
	 * Returns the address of the list as it was, with what became of the decision.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, int> $result Numbers by `RESULTS`.
	 * @return string
	 */
	private static function back( array $result ): string {
		$list = wp_get_referer();

		return add_query_arg(
			$result,
			false === $list || ! str_contains( $list, 'page=' . self::PAGE )
				? self::url()
				: remove_query_arg( array( ...self::RESULTS, 'action', 'action2', 'id', 'state', Position_Roles_List_Table::BOX, '_wpnonce', '_wp_http_referer' ), $list )
		);
	}

	/**
	 * Returns what is said after a decision.
	 *
	 * @since 0.1.0
	 *
	 * @return array{string, string} What was done, and what was not. Empty for nothing.
	 */
	private static function messages(): array {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Only read as numbers.
		$number = static fn ( string $name ): int => (int) filter_var( $_GET[ $name ] ?? 0, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		// phpcs:enable
		$confirmed = $number( 'confirmed' );
		$declined  = $number( 'declined' );
		$skipped   = $number( 'skipped' );

		return array(
			match ( true ) {
				/* translators: %s: number of roles. */
				$confirmed > 0             => sprintf( _n( '%s role confirmed.', '%s roles confirmed.', $confirmed, 'intrapress' ), number_format_i18n( $confirmed ) ),
				/* translators: %s: number of roles. */
				$declined > 0              => sprintf( _n( '%s role declined.', '%s roles declined.', $declined, 'intrapress' ), number_format_i18n( $declined ) ),
				$number( 'withdrawn' ) > 0 => __( 'Role withdrawn. The assignment stays as it is.', 'intrapress' ),
				default                    => '',
			},
			match ( true ) {
				$number( 'changed' ) > 0 => __( 'Somebody has changed this assignment or the role of the position in the meantime, so nothing was changed. The list shows how it is now.', 'intrapress' ),
				/* translators: %s: number of roles. */
				$skipped > 0             => sprintf( _n( '%s role was left as it was: it has changed in the meantime, or you are not allowed to decide about it.', '%s roles were left as they were: they have changed in the meantime, or you are not allowed to decide about them.', $skipped, 'intrapress' ), number_format_i18n( $skipped ) ),
				default                  => '',
			},
		);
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
		list( $done, $left ) = self::messages();
		People_Page::begin( self::$table, array(), $done );
		if ( '' !== $left ) {
			wp_admin_notice(
				esc_html( $left ),
				array(
					'type'        => 'warning',
					'dismissible' => true,
				)
			);
		}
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
				'content' => '<p>' . esc_html__( 'A position can come with a role, such as Team Lead. Whoever is assigned in this position gets the role for the place of the assignment as soon as somebody who may grant it has confirmed it.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'So whoever assigns people, such as Human Resources, cannot give rights that way. If the person who assigns may grant the role as well, it is confirmed at once.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'The number in the menu says how many roles wait for you.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'decisions',
				'title'   => __( 'Confirm, Decline, Withdraw', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Confirm: the person has the role on the days of the assignment. It ends with the assignment.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Decline: the person stays assigned, but does not get the role. You can still confirm it later.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Withdraw: a role that was confirmed ends at once. The person stays assigned.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Nobody can confirm a role for themselves.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'again',
				'title'   => __( 'When a Role Waits Again', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'A confirmation is for this person, this place and this position. After a transfer the role waits again, and also if the position gets another role. If the position gets the old role back, what was confirmed for it counts again.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'If an assignment is extended, the days that were confirmed stay confirmed, and the new ones wait.', 'intrapress' ) . '</p>',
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
