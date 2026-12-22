<?php
/**
 * Settings screen.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Audit\Retention;
use IntraPress\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Settings of the site under Settings > IntraPress, with the Settings API.
 *
 * @since 0.1.0
 */
final class Settings_Screen {

	/**
	 * Slug of the screen, and group of its settings.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PAGE = 'intrapress';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// Not `admin_init`: the REST API and WP-CLI know the settings as well.
		add_action( 'init', array( self::class, 'register_settings' ) );
		add_action( 'admin_init', array( self::class, 'add_fields' ) );
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
	}

	/**
	 * Registers the settings.
	 *
	 * @since 0.1.0
	 */
	public static function register_settings(): void {
		register_setting(
			self::PAGE,
			Options::AUDIT_LOG_RETENTION_DAYS,
			array(
				'type'              => 'integer',
				'label'             => __( 'Days to keep entries of the audit log', 'intrapress' ),
				'description'       => __( 'Days after which entries of the audit log are deleted.', 'intrapress' ),
				'sanitize_callback' => array( self::class, 'sanitize_days' ),
				'default'           => Retention::DEFAULT_DAYS,
				'show_in_rest'      => array(
					'schema' => array(
						'minimum' => Retention::MIN_DAYS,
						'maximum' => Retention::MAX_DAYS,
					),
				),
			)
		);
	}

	/**
	 * Adds the section and its field.
	 *
	 * @since 0.1.0
	 */
	public static function add_fields(): void {
		add_settings_section( 'audit-log', __( 'Audit log', 'intrapress' ), '__return_null', self::PAGE );
		add_settings_field(
			Options::AUDIT_LOG_RETENTION_DAYS,
			__( 'Delete entries after', 'intrapress' ),
			array( self::class, 'render_days' ),
			self::PAGE,
			'audit-log',
			array( 'label_for' => Options::AUDIT_LOG_RETENTION_DAYS )
		);
	}

	/**
	 * Adds the screen to the menu.
	 *
	 * @since 0.1.0
	 */
	public static function add_page(): void {
		add_options_page( __( 'IntraPress Settings', 'intrapress' ), 'IntraPress', 'manage_options', self::PAGE, array( self::class, 'render' ) );
	}

	/**
	 * Checks the number of days.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return int The current value if the new one is none.
	 */
	public static function sanitize_days( mixed $value ): int {
		$value = is_string( $value ) ? trim( $value ) : $value;
		if ( Retention::is_valid( $value ) ) {
			return (int) $value;
		}

		// Only the admin has this function.
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( Options::AUDIT_LOG_RETENTION_DAYS, 'invalid_days', self::range_text() );
		}

		return Retention::days();
	}

	/**
	 * Says which numbers of days are possible.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private static function range_text(): string {
		/* translators: 1: smallest number of days, 2: largest number of days. */
		return sprintf( __( 'Entries of the audit log can be kept for %1$s to %2$s days.', 'intrapress' ), number_format_i18n( Retention::MIN_DAYS ), number_format_i18n( Retention::MAX_DAYS ) );
	}

	/**
	 * Shows the field for the days.
	 *
	 * @since 0.1.0
	 */
	public static function render_days(): void {
		printf(
			'<input type="number" class="small-text" id="%1$s" name="%1$s" value="%2$d" min="%3$d" max="%4$d" required aria-describedby="%1$s-description" /> %5$s<p class="description" id="%1$s-description">%6$s</p>',
			esc_attr( Options::AUDIT_LOG_RETENTION_DAYS ),
			(int) Retention::days(),
			(int) Retention::MIN_DAYS,
			(int) Retention::MAX_DAYS,
			esc_html__( 'days', 'intrapress' ),
			esc_html( self::range_text() . ' ' . __( 'A shorter period deletes older entries for good. The change itself is recorded.', 'intrapress' ) )
		);
	}

	/**
	 * Shows the screen.
	 *
	 * @since 0.1.0
	 */
	public static function render(): void {
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1><form action="options.php" method="post">';
		settings_fields( self::PAGE );
		do_settings_sections( self::PAGE );
		submit_button();
		echo '</form></div>';
	}
}
