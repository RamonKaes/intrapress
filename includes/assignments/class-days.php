<?php
/**
 * Days and moments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use DateTimeImmutable;
use DateTimeZone;
use IntraPress\Locations\Time_Zones;

defined( 'ABSPATH' ) || exit;

/**
 * Turns the days of an assignment into moments.
 *
 * People think in days: "from 1 July", "until 30 June", and the last day still counts. Such a day begins and ends by the
 * clock at the location; an assignment for all locations goes by the clock of the site. The table has both, as `wp_posts` has
 * `post_date` and `post_date_gmt`: the days are what was entered, the moments are what is asked for.
 *
 * @since 0.1.0
 */
final class Days {

	/**
	 * First day that can be entered.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const FIRST = '1900-01-01';

	/**
	 * Last day that can be entered.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const LAST = '2199-12-31';

	/**
	 * Tells whether a value is a day of the calendar, written as `2027-07-01`, within the limits.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return bool
	 *
	 * @phpstan-assert-if-true =string $value
	 */
	public static function is_valid( mixed $value ): bool {
		return is_string( $value )
			&& 1 === preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/D', $value, $part )
			&& checkdate( (int) $part[2], (int) $part[3], (int) $part[1] )
			&& $value >= self::FIRST && $value <= self::LAST;
	}

	/**
	 * Returns the time zone whose days count.
	 *
	 * @since 0.1.0
	 *
	 * @param int $location_id ID of the location, or 0 for all.
	 * @return DateTimeZone
	 */
	public static function zone( int $location_id ): DateTimeZone {
		return 0 === $location_id ? wp_timezone() : Time_Zones::of( $location_id );
	}

	/**
	 * Returns the first moment of a day. That is not always midnight: in some places the clock jumps over it in spring.
	 * Where midnight comes twice in autumn, it is the first one.
	 *
	 * @since 0.1.0
	 *
	 * @param string       $day  Day.
	 * @param DateTimeZone $zone Time zone.
	 * @return string Time in UTC, `Y-m-d H:i:s`.
	 */
	public static function start( string $day, DateTimeZone $zone ): string {
		return ( new DateTimeImmutable( $day . ' 00:00:00', $zone ) )->setTimezone( new DateTimeZone( 'UTC' ) )->format( 'Y-m-d H:i:s' );
	}

	/**
	 * Returns the moment from which a day is over.
	 *
	 * @since 0.1.0
	 *
	 * @param string       $day  Day.
	 * @param DateTimeZone $zone Time zone.
	 * @return string Time in UTC, `Y-m-d H:i:s`.
	 */
	public static function end( string $day, DateTimeZone $zone ): string {
		return self::start( self::shift( $day, 1 ), $zone );
	}

	/**
	 * Returns the day some days later or earlier.
	 *
	 * @since 0.1.0
	 *
	 * @param string $day  Day.
	 * @param int    $days Number of days, negative for earlier.
	 * @return string
	 */
	public static function shift( string $day, int $days ): string {
		return gmdate( 'Y-m-d', (int) strtotime( $day . ' UTC' ) + $days * DAY_IN_SECONDS );
	}

	/**
	 * Returns the current day in a time zone.
	 *
	 * @since 0.1.0
	 *
	 * @param DateTimeZone $zone Time zone.
	 * @return string
	 */
	public static function today( DateTimeZone $zone ): string {
		return ( new DateTimeImmutable( 'now', $zone ) )->format( 'Y-m-d' );
	}

	/**
	 * Returns a day as text for people, in the format of the site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $day Day.
	 * @return string
	 */
	public static function text( string $day ): string {
		$format = get_option( 'date_format' );

		return (string) wp_date( is_string( $format ) ? $format : 'Y-m-d', (int) strtotime( $day . ' UTC' ), new DateTimeZone( 'UTC' ) );
	}
}
