<?php
/**
 * Countries.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Locations;

use DateTimeZone;
use Locale;

defined( 'ABSPATH' ) || exit;

/**
 * Knows the countries, without a list of its own.
 *
 * WordPress has none. The codes come from the time zones of PHP, which name the countries of
 * ISO 3166-1 they hold in and are always there. Two uninhabited islands have no time zone and are
 * missing. The names come from the PHP extension intl, in every language; without it the code is shown.
 *
 * @since 0.1.0
 */
final class Countries {

	/**
	 * Kosovo has no code in ISO 3166-1. This one is reserved for users of the standard, and the
	 * extension intl has the name for it.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const KOSOVO = 'XK';

	/**
	 * Tells whether there is a country with a code.
	 *
	 * @since 0.1.0
	 *
	 * @param string $code Code.
	 * @return bool
	 */
	public static function is_valid( string $code ): bool {
		return self::KOSOVO === $code || ( 1 === preg_match( '/^[A-Z]{2}\z/', $code ) && array() !== timezone_identifiers_list( DateTimeZone::PER_COUNTRY, $code ) );
	}

	/**
	 * Returns the name of a country in the language of the current user.
	 *
	 * @since 0.1.0
	 *
	 * @param string $code Code.
	 * @return string The code if there is no name.
	 */
	public static function name( string $code ): string {
		$name = class_exists( Locale::class ) ? Locale::getDisplayRegion( "-$code", get_user_locale() ) : '';

		return is_string( $name ) && '' !== $name ? $name : $code;
	}

	/**
	 * Returns all countries, sorted by name.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string> Code to name.
	 */
	public static function all(): array {
		$codes = array( self::KOSOVO => true );
		foreach ( timezone_identifiers_list() as $zone ) {
			$place = ( new DateTimeZone( $zone ) )->getLocation();
			$code  = is_array( $place ) ? $place['country_code'] : '';
			// Time zones of no country, such as UTC, have `??`.
			if ( 1 === preg_match( '/^[A-Z]{2}\z/', $code ) ) {
				$codes[ $code ] = true;
			}
		}

		return Names::sort( array_keys( $codes ), array( self::class, 'name' ) );
	}
}
