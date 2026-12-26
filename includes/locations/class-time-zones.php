<?php
/**
 * Time zones.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Locations;

use DateTimeZone;

defined( 'ABSPATH' ) || exit;

/**
 * Knows the time zones, as Settings > General does.
 *
 * Offsets such as UTC+2, which WordPress offers there as well, are left out: they know no daylight saving time, so
 * the time of a location would be wrong for half of the year.
 *
 * @since 0.1.0
 */
final class Time_Zones {

	/**
	 * Tells whether there is a time zone with a name. Old names stay valid, as in `sanitize_option()`.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @return bool
	 */
	public static function is_valid( string $name ): bool {
		return in_array( $name, timezone_identifiers_list( DateTimeZone::ALL_WITH_BC ), true );
	}

	/**
	 * Returns the time zone of a location, or that of the site if it has none.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the location.
	 * @return DateTimeZone
	 */
	public static function of( int $post_id ): DateTimeZone {
		$name = Field::Time_Zone->of( $post_id );

		return '' === $name ? wp_timezone() : new DateTimeZone( $name );
	}

	/**
	 * Returns the name of a time zone for people. That of a site can be an offset such as `+02:00`.
	 *
	 * @since 0.1.0
	 *
	 * @param DateTimeZone $zone Time zone.
	 * @return string
	 */
	public static function name( DateTimeZone $zone ): string {
		return self::text( $zone->getName() );
	}

	/**
	 * Returns the stored name of a time zone for people, also of one that PHP no longer knows.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name or offset.
	 * @return string
	 */
	public static function text( string $name ): string {
		return 1 === preg_match( '/^[+-]/', $name ) ? "UTC$name" : str_replace( '_', ' ', $name );
	}

	/**
	 * Returns the choices of `wp_timezone_choice()` without the offsets, which are its last group.
	 *
	 * @since 0.1.0
	 *
	 * @param string $selected Name of the chosen time zone, or empty.
	 * @return string HTML.
	 */
	public static function options( string $selected ): string {
		// Without a choice WordPress adds "Select a city", but here that means the time zone of the site.
		$html   = wp_timezone_choice( '' === $selected ? '-' : $selected, get_user_locale() );
		$offset = strrpos( $html, '<optgroup' );

		return false === $offset ? $html : substr( $html, 0, $offset );
	}
}
