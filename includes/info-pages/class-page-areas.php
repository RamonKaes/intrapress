<?php
/**
 * Areas with info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Assignments\Assignments;
use IntraPress\Assignments\Labels;
use IntraPress\Audience\One_Area;
use IntraPress\Audience\Senders;
use IntraPress\Database\Term_Map;
use IntraPress\Organization\Departments;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Knows which areas have an info page that whoever is logged in sees. One with hidden pages only is not named: it would tell that there are some.
 *
 * @since 0.1.0
 */
final class Page_Areas {

	/**
	 * Returns the areas in the order in which people choose from them: what is no department and no location first, then by name.
	 *
	 * @since 0.1.0
	 *
	 * @param string $status State of the pages that count, `any` for all but those in the Trash.
	 * @return array<string, string> Names by the keys. They are not escaped.
	 */
	public static function names( string $status = 'publish' ): array {
		$pages = new WP_Query(
			array(
				'post_type'        => Post_Type::NAME,
				'post_status'      => $status,
				'posts_per_page'   => -1,
				'fields'           => 'ids',
				'orderby'          => 'none',
				'no_found_rows'    => true,
				One_Area::VARIABLE => true,
			)
		);
		$ids   = array_values( array_filter( (array) $pages->posts, 'is_int' ) );
		$keys  = array() === $ids ? array() : wp_get_object_terms( // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question.
			$ids,
			Senders::TAXONOMY,
			array(
				'fields'  => 'slugs',
				'orderby' => 'none',
			)
		);
		$areas = array_filter( array_map( static fn ( mixed $key ): ?Scope => is_string( $key ) ? Senders::from_key( $key ) : null, $keys instanceof WP_Error ? array() : array_unique( $keys ) ) );
		Labels::load( array_map( static fn ( Scope $area ): int => $area->is_in_department() ? $area->id : 0, $areas ), array_column( $areas, 'location_id' ) );
		$whole = array();
		$parts = array();
		foreach ( $areas as $area ) {
			if ( $area->is_in_department() || $area->location_id > 0 ) {
				$parts[ Senders::key( $area ) ] = Senders::name( $area );
			} else {
				$whole[ Senders::key( $area ) ] = Senders::name( $area );
			}
		}
		natcasesort( $whole );
		natcasesort( $parts );

		return $whole + $parts;
	}

	/**
	 * Returns those of whoever is logged in: for each assignment that holds now the location, the department with those above it, and each of these at that location.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string> As `names()`.
	 */
	public static function own(): array {
		$assignments = Assignments::current( get_current_user_id() );
		$parents     = Term_Map::parents( Departments::NAME );
		if ( $assignments instanceof WP_Error || array() === $assignments || null === $parents ) {
			return array();
		}
		$keys = array();
		foreach ( $assignments as $assignment ) {
			$areas = array( Scope::location( $assignment->location_id ) );
			foreach ( array( $assignment->department_id, ...Term_Map::above( $parents, $assignment->department_id ) ) as $id ) {
				array_push( $areas, Scope::department( $id ), Scope::of_place( $id, $assignment->location_id ) );
			}
			// An assignment without one of them gives a key with 0, which no area has.
			$keys += array_fill_keys( array_map( array( Senders::class, 'key' ), $areas ), true );
		}

		return array_intersect_key( self::names(), $keys );
	}
}
