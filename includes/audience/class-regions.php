<?php
/**
 * Regions as audience.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Database\Term_Map;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Knows whether a content can be meant for a region, and which locations a region has.
 *
 * It is an option of the site. While it is off, a rule with a region reaches nobody: without its region it would reach more people than before.
 *
 * @since 0.1.0
 */
final class Regions {

	/**
	 * Tells whether the site uses regions as audience.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public static function is_on(): bool {
		return Options::is_chosen( get_option( Options::AUDIENCE_REGIONS ) );
	}

	/**
	 * Returns the locations of a region and of those below it. Their status does not matter: a location in the Trash keeps its people.
	 *
	 * @since 0.1.0
	 *
	 * @param int $region_id ID of the region.
	 * @return list<int>|null IDs. None while the option is off. Null if the database did not answer.
	 */
	public static function locations( int $region_id ): ?array {
		if ( ! self::is_on() ) {
			return array();
		}
		$parents = Term_Map::parents( Post_Type::REGION );
		$objects = Term_Map::objects( Post_Type::REGION );
		if ( null === $parents || null === $objects ) {
			return null;
		}
		$found = array();
		foreach ( array( $region_id, ...Term_Map::below( $parents, $region_id ) ) as $id ) {
			array_push( $found, ...array_map( 'intval', explode( ',', (string) ( $objects[ $id ] ?? '0' ) ) ) );
		}

		return array_values( array_unique( array_filter( $found ) ) );
	}

	/**
	 * Returns the name of a region.
	 *
	 * @since 0.1.0
	 *
	 * @param int $region_id ID.
	 * @return string
	 */
	public static function label( int $region_id ): string {
		$region = get_term( $region_id, Post_Type::REGION );

		/* translators: %d: ID of a region. */
		return $region instanceof WP_Term ? $region->name : sprintf( __( 'Deleted region (ID %d)', 'intrapress' ), $region_id );
	}
}
