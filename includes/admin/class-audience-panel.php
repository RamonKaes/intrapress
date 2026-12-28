<?php
/**
 * Panel for the audience in the block editor.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Audience\Audiences;
use IntraPress\Permissions\Module;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the panel **Audience** to the settings of every content that has one, where WordPress has the categories. What is chosen is saved by the
 * REST API, see `Audience\Field`.
 *
 * @since 0.1.0
 */
final class Audience_Panel {

	/**
	 * Handle of the script.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SCRIPT = 'intrapress-audience-panel';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue' ) );
	}

	/**
	 * Loads the script on the screens of such contents.
	 *
	 * @since 0.1.0
	 */
	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( 'post' !== $screen?->base || ! in_array( $screen->post_type, Audiences::types(), true ) ) {
			return;
		}
		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'assets/js/audience-panel.js', \IntraPress\PLUGIN_FILE ),
			array( 'wp-a11y', 'wp-api-fetch', 'wp-components', 'wp-data', 'wp-editor', 'wp-element', 'wp-html-entities', 'wp-i18n', 'wp-plugins' ),
			\IntraPress\VERSION,
			array( 'in_footer' => true )
		);
		wp_set_script_translations( self::SCRIPT, 'intrapress', \IntraPress\PLUGIN_DIR . '/languages' );
		wp_add_inline_script( self::SCRIPT, 'window.intrapressAudience = ' . wp_json_encode( self::settings( Audiences::module( $screen->post_type ) ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}

	/**
	 * Returns what can be chosen.
	 *
	 * @since 0.1.0
	 *
	 * @param Module|null $module Module of the content.
	 * @return array<string, mixed>
	 */
	private static function settings( ?Module $module ): array {
		$choices = Audience_Choices::of( get_current_user_id(), $module );
		if ( $choices instanceof WP_Error ) {
			return array(
				'canChoose' => false,
				'reason'    => $choices->get_error_message(),
			);
		}

		return array(
			'canChoose'         => ! $choices->is_empty(),
			'reason'            => Audience_Choices::nothing(),
			'departments'       => $choices->departments,
			'locations'         => $choices->locations,
			'regions'           => $choices->regions,
			'positions'         => $choices->positions,
			'hasAllDepartments' => $choices->has_all_departments,
			'hasAllLocations'   => $choices->has_all_locations,
			'hasOrganization'   => $choices->has_organization,
			'separator'         => wp_get_list_item_separator(),
		);
	}
}
