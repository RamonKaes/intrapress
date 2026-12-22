<?php
/**
 * Languages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Locations;

use Locale;
use ResourceBundle;

defined( 'ABSPATH' ) || exit;

/**
 * Knows the languages people can speak at a location, without a list of its own.
 *
 * WordPress knows only the languages it is translated into, and asks WordPress.org for them. So
 * they come from the PHP extension intl: every language with data of its own there is spoken today. A
 * language is a tag as in the HTML attribute `lang`, with the script where a language has several, but
 * without a country: `zh-Hans`, not `zh-CN`.
 *
 * @since 0.1.0
 */
final class Languages {

	/**
	 * Tells whether a text is the tag of a language. Without the extension intl only its form is checked.
	 *
	 * @since 0.1.0
	 *
	 * @param string $tag Text.
	 * @return bool
	 */
	public static function is_valid( string $tag ): bool {
		if ( 1 !== preg_match( '/^([a-z]{2,3})(-[A-Z][a-z]{3})?\z/', $tag, $part ) ) {
			return false;
		}

		// A language it does not know has its code as name. English names are part of every build.
		return ! class_exists( Locale::class ) || Locale::getDisplayLanguage( $part[1], 'en' ) !== $part[1];
	}

	/**
	 * Returns the name of a language in the language of the current user.
	 *
	 * @since 0.1.0
	 *
	 * @param string $tag Tag.
	 * @return string The tag if there is no name.
	 */
	public static function name( string $tag ): string {
		$name = class_exists( Locale::class ) ? Locale::getDisplayName( $tag, get_user_locale() ) : '';

		return is_string( $name ) && '' !== $name ? $name : $tag;
	}

	/**
	 * Returns all languages that are offered, sorted by name.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string> Tag to name.
	 */
	public static function all(): array {
		$locales = class_exists( ResourceBundle::class ) ? ResourceBundle::getLocales( '' ) : false;
		if ( ! is_array( $locales ) || count( $locales ) < 100 ) {
			// Some systems, such as Alpine Linux, have intl with the data of English only. That has the
			// names of all languages, also of those nobody speaks any more.
			$names   = class_exists( ResourceBundle::class ) ? ResourceBundle::create( 'en', 'ICUDATA-lang' )?->get( 'Languages' ) : null;
			$locales = $names instanceof ResourceBundle ? array_keys( iterator_to_array( $names ) ) : self::of_the_site();
		}

		$tags = array();
		foreach ( $locales as $locale ) {
			$tag = is_string( $locale ) ? str_replace( '_', '-', $locale ) : '';
			if ( self::is_valid( $tag ) ) {
				$tags[ $tag ] = $tag;
			}
		}

		return Names::sort( array_values( $tags ), array( self::class, 'name' ) );
	}

	/**
	 * Returns the languages WordPress is installed in, for servers without the extension intl.
	 *
	 * @since 0.1.0
	 *
	 * @return string[]
	 */
	private static function of_the_site(): array {
		return array_map( static fn ( string $locale ): string => (string) strtok( $locale, '_' ), array( 'en', get_locale(), ...get_available_languages() ) );
	}
}
