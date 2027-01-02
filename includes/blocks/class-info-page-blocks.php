<?php
/**
 * Blocks with which readers find their way through the info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

use IntraPress\Info_Pages\Area_Page;
use IntraPress\Info_Pages\Breadcrumbs;
use IntraPress\Info_Pages\Navigation;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Permissions\Module;
use WP_Block;
use WP_Block_Type_Registry;
use WP_Post_Type;

defined( 'ABSPATH' ) || exit;

/**
 * Registers the navigation and the breadcrumbs, and the shortcode `[intrapress_info_pages]` with the same navigation for the classic editor and for page builders.
 *
 * Both blocks stay while the module is off and are empty then, or the editor would call them unknown.
 *
 * @since 0.1.0
 */
final class Info_Page_Blocks {

	/**
	 * Handle of the script for the editor.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SCRIPT = 'intrapress-info-page-blocks';

	/**
	 * Name of the shortcode.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SHORTCODE = 'intrapress_info_pages';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// After the blocks of WordPress, to know whether it has one for breadcrumbs.
		add_action( 'init', array( self::class, 'register_types' ), 20 );
		// After WordPress has made paragraphs of it.
		add_filter( 'get_the_post_type_description', array( self::class, 'name_areas' ), 20, 2 );
	}

	/**
	 * Registers the blocks, their script and the shortcode.
	 *
	 * @since 0.1.0
	 */
	public static function register_types(): void {
		$address = plugins_url( 'assets/js/info-page-blocks.js', \IntraPress\PLUGIN_FILE );
		wp_register_script(
			self::SCRIPT,
			'' === $address ? false : $address,
			array( 'wp-api-fetch', 'wp-block-editor', 'wp-blocks', 'wp-components', 'wp-core-data', 'wp-data', 'wp-element', 'wp-html-entities', 'wp-i18n', 'wp-server-side-render' ),
			\IntraPress\VERSION,
			array( 'in_footer' => true )
		);
		wp_set_script_translations( self::SCRIPT, 'intrapress', \IntraPress\PLUGIN_DIR . '/languages' );
		$is_on = Module::Info_Pages->is_on();
		$types = array(
			'info-pages'  => array( array( self::class, 'render_navigation' ), $is_on ),
			'breadcrumbs' => array( array( self::class, 'render_breadcrumbs' ), $is_on && ! WP_Block_Type_Registry::get_instance()->is_registered( Breadcrumbs::CORE ) ),
		);
		foreach ( $types as $name => list( $render, $is_offered ) ) {
			$type = register_block_type( \IntraPress\PLUGIN_DIR . "/blocks/$name", array( 'render_callback' => $render ) );
			if ( false !== $type && ! $is_offered ) {
				$type->supports = array( 'inserter' => false ) + (array) $type->supports;
			}
		}
		add_shortcode( self::SHORTCODE, array( self::class, 'render_shortcode' ) );
	}

	/**
	 * Returns the navigation.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $attributes Attributes.
	 * @param string       $content    Not used.
	 * @param WP_Block     $block      Block.
	 * @return string
	 */
	public static function render_navigation( array $attributes, string $content, WP_Block $block ): string {
		$area  = $attributes['area'] ?? '';
		$found = Navigation::of( is_string( $area ) ? $area : '', ! empty( $attributes['hasAllLevels'] ), $block->context['postId'] ?? 0 );

		return self::wrap( $found['list'], $found['name'] );
	}

	/**
	 * Returns the breadcrumbs.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $attributes Not used.
	 * @param string       $content    Not used.
	 * @param WP_Block     $block      Block.
	 * @return string
	 */
	public static function render_breadcrumbs( array $attributes, string $content, WP_Block $block ): string {
		return self::wrap( Breadcrumbs::html( $block->context['postId'] ?? 0 ), _x( 'Breadcrumbs', 'aria label', 'intrapress' ) );
	}

	/**
	 * Puts links into a landmark with a name.
	 *
	 * @since 0.1.0
	 *
	 * @param string $links Links, HTML.
	 * @param string $name  Name for screen readers.
	 * @return string Empty for no links, so that no gap stands there.
	 */
	private static function wrap( string $links, string $name ): string {
		return '' === $links ? '' : sprintf( '<nav %1$s>%2$s</nav>', get_block_wrapper_attributes( array( 'aria-label' => $name ) ), $links );
	}

	/**
	 * Returns the navigation for the shortcode.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $attributes Attributes: `area`, empty for that of the page, `own` for those of the reader, or a key; `levels`, `all` for all of them.
	 * @return string
	 */
	public static function render_shortcode( mixed $attributes ): string {
		$asked = shortcode_atts(
			array(
				'area'   => '',
				'levels' => '',
			),
			is_array( $attributes ) ? $attributes : array(),
			self::SHORTCODE
		);

		return render_block( self::navigation( is_string( $asked['area'] ) ? $asked['area'] : '', 'all' === $asked['levels'] ) );
	}

	/**
	 * Returns the block for the navigation as WordPress reads it from a text.
	 *
	 * @since 0.1.0
	 *
	 * @param string $area    Area, as in the attribute.
	 * @param bool   $has_all Whether to show all levels.
	 * @return array{blockName: string, attrs: array<string, mixed>, innerBlocks: array{}, innerHTML: string, innerContent: array{}}
	 */
	private static function navigation( string $area = '', bool $has_all = false ): array {
		return array(
			'blockName'    => 'intrapress/info-pages',
			'attrs'        => array(
				'area'         => $area,
				'hasAllLevels' => $has_all,
			),
			'innerBlocks'  => array(),
			'innerHTML'    => '',
			'innerContent' => array(),
		);
	}

	/**
	 * Puts the list of the areas below the description of all info pages, where themes without blocks show it above the newest ones. The list of one area has no description: that text is about all of them, and would stand in front of its pages.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $description Description of the archive of a post type, HTML.
	 * @param mixed $type        Post type, a `WP_Post_Type`.
	 * @return mixed
	 */
	public static function name_areas( mixed $description, mixed $type = null ): mixed {
		$is_archive = is_string( $description ) && $type instanceof WP_Post_Type && Post_Type::NAME === $type->name && is_post_type_archive( Post_Type::NAME );

		if ( ! $is_archive ) {
			return $description;
		}

		// Without a place. A theme can ask for the description when WordPress takes the first page of the list for the current one.
		return null === Area_Page::current() ? $description . ( new WP_Block( self::navigation() ) )->render() : '';
	}
}
