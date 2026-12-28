<?php
/**
 * Sorting by name.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Locations;

use Collator;

defined( 'ABSPATH' ) || exit;

/**
 * Sorts names as the language of the current user does it.
 *
 * @since 0.1.0
 */
final class Names {

	/**
	 * Gives codes their names and sorts them.
	 *
	 * @since 0.1.0
	 *
	 * @param string[]                 $codes Codes.
	 * @param callable(string): string $name  Returns the name of a code.
	 * @return array<string, string> Code to name.
	 */
	public static function sort( array $codes, callable $name ): array {
		$names = array_combine( $codes, array_map( $name, $codes ) );
		// The class is part of the PHP extension intl. Without it accented letters come last.
		$collator = class_exists( Collator::class ) ? Collator::create( get_user_locale() ) : null;
		if ( null === $collator || ! $collator->asort( $names ) ) {
			asort( $names, SORT_STRING | SORT_FLAG_CASE );
		}

		return $names;
	}
}
