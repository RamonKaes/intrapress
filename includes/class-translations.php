<?php
/**
 * Translations that come with the plugin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

defined( 'ABSPATH' ) || exit;

/**
 * Lets WordPress find the translations in `languages`, in the language of the user in the admin and
 * in that of the site elsewhere.
 *
 * WordPress loads them just in time. Since version 6.8 it finds the folder by the header `Domain Path`,
 * before that it needs the filter below. Language packs of translate.wordpress.org come first.
 *
 * @since 0.1.0
 */
final class Translations {

	/**
	 * Text domain.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const DOMAIN = 'intrapress';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'lang_dir_for_domain', array( self::class, 'add_folder' ), 10, 3 );
		add_filter( 'load_textdomain_mofile', array( self::class, 'choose_german' ), 10, 2 );
		add_filter( 'load_script_translation_file', array( self::class, 'choose_german_script' ), 10, 3 );
	}

	/**
	 * Names the folder of the plugin if WordPress found none for German.
	 *
	 * @since 0.1.0
	 *
	 * @param string|false $path   Folder WordPress found.
	 * @param string       $domain Text domain.
	 * @param string       $locale Locale.
	 * @return string|false
	 */
	public static function add_folder( $path, string $domain, string $locale ): string|false {
		if ( self::DOMAIN === $domain && ! $path && str_starts_with( $locale, 'de_' ) ) {
			return PLUGIN_DIR . '/languages/';
		}

		return $path;
	}

	/**
	 * Takes the German translation for the other forms of German as well, such as Austrian or formal
	 * German, as long as they have none of their own. WordPress would show English for them.
	 *
	 * @since 0.1.0
	 *
	 * @param string $file   Path of the MO file. WordPress looks for a PHP file of the same name first.
	 * @param string $domain Text domain.
	 * @return string
	 */
	public static function choose_german( string $file, string $domain ): string {
		if ( self::DOMAIN !== $domain || ! str_starts_with( basename( $file ), self::DOMAIN . '-de_' )
			|| is_readable( $file ) || is_readable( substr( $file, 0, -strlen( '.mo' ) ) . '.l10n.php' ) ) {
			return $file;
		}

		return PLUGIN_DIR . '/languages/' . self::DOMAIN . '-de_DE.mo';
	}

	/**
	 * Does the same for the texts of a script, which stand in a file for each script.
	 *
	 * @since 0.1.0
	 *
	 * @param string|false $file   Path of the JSON file.
	 * @param string       $handle Handle of the script.
	 * @param string       $domain Text domain.
	 * @return string|false
	 */
	public static function choose_german_script( $file, string $handle, string $domain ): string|false {
		$name = is_string( $file ) ? basename( $file ) : '';
		if ( self::DOMAIN !== $domain || ! str_starts_with( $name, self::DOMAIN . '-de_' ) || is_readable( (string) $file ) || is_readable( WP_LANG_DIR . "/plugins/$name" ) ) {
			return $file;
		}

		return PLUGIN_DIR . '/languages/' . preg_replace( '/^' . self::DOMAIN . '-de_[A-Z]+(_[a-z]+)?-/', self::DOMAIN . '-de_DE-', $name );
	}
}
