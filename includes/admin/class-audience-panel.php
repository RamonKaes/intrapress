<?php
/**
 * Panel for the audience in the block editor.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Senders;
use IntraPress\Permissions\Scope;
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
		wp_add_inline_script( self::SCRIPT, 'window.intrapressAudience = ' . wp_json_encode( self::settings( $screen->post_type ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}

	/**
	 * Returns what can be chosen.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Name of the post type.
	 * @return array<string, mixed>
	 */
	private static function settings( string $type ): array {
		$module  = Audiences::module( $type );
		$user_id = get_current_user_id();
		$choices = Audience_Choices::of( $user_id, $module );
		$own     = $choices;
		$senders = null;
		if ( in_array( $type, Senders::types(), true ) ) {
			$senders = Sender_Choices::of( $user_id, $module );
			// Any other sender than human resources writes to the areas of whoever it is.
			$own = Audience_Choices::of( $user_id, $module, Scope::organization() );
		}
		$settings = array(
			'type'      => $type,
			'separator' => wp_get_list_item_separator(),
			'everybody' => array( Senders::key( Scope::human_resources() ) ),
			'reason'    => Audience_Choices::nothing(),
			'senders'   => null,
		);
		if ( $choices instanceof WP_Error || $own instanceof WP_Error || $senders instanceof WP_Error ) {
			return array( 'reason' => Audiences::unreadable()->get_error_message() ) + $settings;
		}

		return array(
			'all'     => self::audience( $choices ),
			'own'     => self::audience( $own ),
			'senders' => null === $senders ? null : array(
				'title'        => Senders::label( $type, 'sender_and_audience' ),
				'field'        => Senders::label( $type, 'sender_field' ),
				'is'           => Senders::label( $type, 'sender_is' ),
				'help'         => Senders::label( $type, 'sender_help' ),
				'whole'        => array_map(
					static fn ( Scope $area ): array => array(
						'value' => Senders::key( $area ),
						'label' => Senders::name( $area ),
					),
					$senders->whole
				),
				'departments'  => $senders->departments,
				'locations'    => $senders->locations,
				'places'       => $senders->places,
				'hasAllPlaces' => $senders->has_all_places,
				'only'         => $senders->only,
			),
		) + $settings;
	}

	/**
	 * Returns a choice for the audience.
	 *
	 * @since 0.1.0
	 *
	 * @param Audience_Choices $choices Choice.
	 * @return array<string, mixed>|null Null if there is nothing to choose.
	 */
	private static function audience( Audience_Choices $choices ): ?array {
		return $choices->is_empty() ? null : array(
			'departments'       => $choices->departments,
			'locations'         => $choices->locations,
			'regions'           => $choices->regions,
			'positions'         => $choices->positions,
			'hasAllDepartments' => $choices->has_all_departments,
			'hasAllLocations'   => $choices->has_all_locations,
			'hasOrganization'   => $choices->has_organization,
		);
	}
}
