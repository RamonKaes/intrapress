<?php
/**
 * Settings screen.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Regions;
use IntraPress\Audit\Retention;
use IntraPress\Options;
use IntraPress\Permissions\Module;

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
		// Not `admin_init`: the REST API and WP-CLI know the settings as well. After the content types, which say which modules there are.
		add_action( 'init', array( self::class, 'register_settings' ), 11 );
		add_action( 'admin_init', array( self::class, 'add_fields' ) );
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		// After WordPress has added the registered settings.
		add_filter( 'allowed_options', array( self::class, 'keep_choice' ), 20 );
	}

	/**
	 * Returns the address of the screen.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function url(): string {
		return add_query_arg( 'page', self::PAGE, admin_url( 'options-general.php' ) );
	}

	/**
	 * Registers the settings.
	 *
	 * @since 0.1.0
	 */
	public static function register_settings(): void {
		foreach ( self::modules() as $option => $module ) {
			register_setting(
				self::PAGE,
				$option,
				array(
					'type'              => 'boolean',
					'label'             => self::name_of( $module ),
					'description'       => __( 'Whether this module is on.', 'intrapress' ),
					'sanitize_callback' => array( self::class, 'sanitize_choice' ),
					'default'           => true,
					'show_in_rest'      => true,
				)
			);
		}
		register_setting(
			self::PAGE,
			Options::NEWS_CHANNELS,
			array(
				'type'              => 'boolean',
				'label'             => __( 'Channels for news', 'intrapress' ),
				'description'       => __( 'Whether the news is sorted into channels.', 'intrapress' ),
				'sanitize_callback' => array( self::class, 'sanitize_choice' ),
				'default'           => false,
				'show_in_rest'      => true,
			)
		);
		register_setting(
			self::PAGE,
			Options::AUDIENCE_REGIONS,
			array(
				'type'              => 'boolean',
				'label'             => __( 'Regions as audience', 'intrapress' ),
				'description'       => __( 'Whether a content can be meant for a region.', 'intrapress' ),
				'sanitize_callback' => array( self::class, 'sanitize_choice' ),
				'default'           => false,
				'show_in_rest'      => true,
			)
		);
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
		// Not in the REST API: its route asks for `manage_options` only, see `keep_choice()`.
		register_setting(
			self::PAGE,
			Options::DELETE_DATA,
			array(
				'type'              => 'boolean',
				'label'             => __( 'Delete the data together with the plugin', 'intrapress' ),
				'sanitize_callback' => array( self::class, 'sanitize_choice' ),
				'default'           => false,
			)
		);
	}

	/**
	 * Returns the modules that can be switched off. One that is not finished or has no contents is not there yet and has no switch.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, Module> Option to the module.
	 */
	private static function modules(): array {
		$there = array_map( array( Audiences::class, 'module' ), Audiences::types() );
		$found = array();
		foreach ( Module::cases() as $module ) {
			$option = $module->option();
			if ( null !== $option && $module->is_offered() && in_array( $module, $there, true ) ) {
				$found[ $option ] = $module;
			}
		}

		return $found;
	}

	/**
	 * Returns the name of a module that can be switched off.
	 *
	 * @since 0.1.0
	 *
	 * @param Module $module Module.
	 * @return string
	 */
	private static function name_of( Module $module ): string {
		return match ( $module ) {
			Module::News       => __( 'News', 'intrapress' ),
			Module::Info_Pages => __( 'Info Pages', 'intrapress' ),
			default            => $module->value,
		};
	}

	/**
	 * Adds the sections and their fields.
	 *
	 * @since 0.1.0
	 */
	public static function add_fields(): void {
		$modules = self::modules();
		if ( array() !== $modules ) {
			add_settings_section( 'modules', __( 'Modules', 'intrapress' ), array( self::class, 'render_modules' ), self::PAGE );
		}
		foreach ( $modules as $option => $module ) {
			add_settings_field( $option, self::name_of( $module ), array( self::class, 'render_module' ), self::PAGE, 'modules', array( 'module' => $module ) );
		}
		add_settings_section( 'news', __( 'News', 'intrapress' ), '__return_null', self::PAGE );
		add_settings_field( Options::NEWS_CHANNELS, __( 'Channels', 'intrapress' ), array( self::class, 'render_channels' ), self::PAGE, 'news' );
		add_settings_section( 'audiences', __( 'Audiences', 'intrapress' ), '__return_null', self::PAGE );
		add_settings_field( Options::AUDIENCE_REGIONS, __( 'Regions', 'intrapress' ), array( self::class, 'render_regions' ), self::PAGE, 'audiences' );
		add_settings_section( 'audit-log', __( 'Audit log', 'intrapress' ), '__return_null', self::PAGE );
		add_settings_field(
			Options::AUDIT_LOG_RETENTION_DAYS,
			__( 'Delete entries after', 'intrapress' ),
			array( self::class, 'render_days' ),
			self::PAGE,
			'audit-log',
			array( 'label_for' => Options::AUDIT_LOG_RETENTION_DAYS )
		);
		add_settings_section( 'uninstall', __( 'Deleting the plugin', 'intrapress' ), '__return_null', self::PAGE );
		add_settings_field( Options::DELETE_DATA, __( 'Data of this site', 'intrapress' ), array( self::class, 'render_choice' ), self::PAGE, 'uninstall' );
	}

	/**
	 * Tells whether the user may decide what happens to the data: whoever may delete plugins. On a network
	 * these are its administrators, since the plugin is deleted for all sites at once.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	private static function can_choose(): bool {
		return current_user_can( 'delete_plugins' );
	}

	/**
	 * Keeps the choice from being saved by users who may not decide it. Otherwise WordPress would take the
	 * box they cannot tick for an empty one.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $options Names of options by group; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function keep_choice( mixed $options ): mixed {
		if ( is_array( $options ) && is_array( $options[ self::PAGE ] ?? null ) && ! self::can_choose() ) {
			$options[ self::PAGE ] = array_filter( $options[ self::PAGE ], static fn( mixed $name ): bool => Options::DELETE_DATA !== $name );
		}

		return $options;
	}

	/**
	 * Brings the choice into the form in which it is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function sanitize_choice( mixed $value ): string {
		return Options::is_chosen( $value ) ? '1' : '0';
	}

	/**
	 * Says what happens to a module that is switched off.
	 *
	 * @since 0.1.0
	 */
	public static function render_modules(): void {
		echo '<p>' . esc_html__( 'What you switch off disappears for everybody, also for authors and administrators: contents, their files and comments. Nothing is deleted. When you switch it on again, everything is as before.', 'intrapress' ) . '</p>';
	}

	/**
	 * Shows the switch of a module.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $arguments The `module`.
	 */
	public static function render_module( mixed $arguments ): void {
		$module = is_array( $arguments ) ? $arguments['module'] ?? null : null;
		$option = $module instanceof Module ? $module->option() : null;
		if ( ! $module instanceof Module || null === $option ) {
			return;
		}
		printf(
			'<label for="%1$s"><input type="checkbox" id="%1$s" name="%1$s" value="1"%2$s /> %3$s</label>',
			esc_attr( $option ),
			checked( $module->is_on(), true, false ),
			/* translators: %s: name of a module, such as News. */
			esc_html( sprintf( __( 'Use the module "%s"', 'intrapress' ), self::name_of( $module ) ) )
		);
	}

	/**
	 * Shows the choice to sort news into channels.
	 *
	 * @since 0.1.0
	 */
	public static function render_channels(): void {
		printf(
			'<label for="%1$s"><input type="checkbox" id="%1$s" name="%1$s" value="1" aria-describedby="%1$s-description"%2$s /> %3$s</label>',
			esc_attr( Options::NEWS_CHANNELS ),
			checked( Options::is_chosen( get_option( Options::NEWS_CHANNELS ) ), true, false ),
			esc_html__( 'Sort news into channels', 'intrapress' )
		);
		printf(
			'<div id="%1$s-description"><p class="description">%2$s</p><p class="description">%3$s</p></div>',
			esc_attr( Options::NEWS_CHANNELS ),
			esc_html__( 'For example Staff Magazine or IT Notices. A channel changes nothing about who sees an item. Intranet administrators add channels under News > Channels, authors choose them.', 'intrapress' ),
			esc_html__( 'Without this choice, nobody sees the channels any more. They are kept, and the news items keep theirs.', 'intrapress' )
		);
	}

	/**
	 * Shows the choice to use regions as audience, with what happens to the contents that do.
	 *
	 * @since 0.1.0
	 */
	public static function render_regions(): void {
		$count = Audiences::count_contents( 'region' );
		$texts = array( __( 'An author can then choose a region, or a department in a region. A location that you put into the region later belongs to it at once.', 'intrapress' ) );
		if ( null === $count ) {
			$texts[] = Audiences::unreadable()->get_error_message();
		} elseif ( $count > 0 && Regions::is_on() ) {
			/* translators: %s: number of contents. */
			$texts[] = sprintf( _n( '%s content is meant for a region. Without this choice, its rule for the region reaches nobody until you make the choice again.', '%s contents are meant for regions. Without this choice, their rules for regions reach nobody until you make the choice again.', $count, 'intrapress' ), number_format_i18n( $count ) );
		} elseif ( $count > 0 ) {
			/* translators: %s: number of contents. */
			$texts[] = sprintf( _n( '%s content is meant for a region. Its rule for the region reaches nobody now, and the people of the region again with this choice.', '%s contents are meant for regions. Their rules for regions reach nobody now, and the people of the regions again with this choice.', $count, 'intrapress' ), number_format_i18n( $count ) );
		}
		printf(
			'<label for="%1$s"><input type="checkbox" id="%1$s" name="%1$s" value="1" aria-describedby="%1$s-description"%2$s /> %3$s</label><div id="%1$s-description">',
			esc_attr( Options::AUDIENCE_REGIONS ),
			checked( Regions::is_on(), true, false ),
			esc_html__( 'Let authors write to regions', 'intrapress' )
		);
		foreach ( $texts as $text ) {
			echo '<p class="description">' . esc_html( $text ) . '</p>';
		}
		echo '</div>';
	}

	/**
	 * Shows the choice, with everything that would be deleted.
	 *
	 * @since 0.1.0
	 */
	public static function render_choice(): void {
		$can_choose = self::can_choose();
		printf(
			'<label for="%1$s"><input type="checkbox" id="%1$s" name="%1$s" value="1" aria-describedby="%1$s-description"%2$s%3$s /> %4$s</label><div id="%1$s-description">',
			esc_attr( Options::DELETE_DATA ),
			checked( Options::is_chosen( get_option( Options::DELETE_DATA ) ), true, false ),
			disabled( $can_choose, false, false ),
			esc_html__( 'Delete all data when the plugin is deleted', 'intrapress' )
		);
		$texts = array(
			__( 'This deletes all news items and channels, all locations, regions, departments, positions, assignments, granted roles and audiences, the audit log and these settings. It cannot be undone.', 'intrapress' ),
			__( 'Without it everything stays in the database, and installing the plugin again brings it back. Deactivating the plugin never deletes anything.', 'intrapress' ),
		);
		if ( is_multisite() ) {
			$texts[] = __( 'The choice holds for this site only. Each site of the network has its own.', 'intrapress' );
		}
		if ( ! $can_choose ) {
			$texts[] = __( 'Only users who may delete plugins can change this.', 'intrapress' );
		}
		foreach ( $texts as $text ) {
			echo '<p class="description">' . esc_html( $text ) . '</p>';
		}
		echo '</div>';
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
		echo '</form>';
		Administrator_Offer::show();
		echo '</div>';
	}
}
