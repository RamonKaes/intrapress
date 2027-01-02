<?php
/**
 * Info pages for the measurement.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Measure;

use Closure;
use IntraPress\Audience\Senders;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Permissions\Scope;

/**
 * Turns the documents into info pages, and says in plain PHP what the navigation of an area has to show. It uses no class of the plugin for that.
 */
final class Area_Pages {

	/**
	 * How many pages are added to the areas that are asked for, by the ID of a location. In the last one each page stands below the one before it.
	 */
	public const SIZES = array(
		1000001 => 300,
		1000002 => 3000,
		1000003 => 50,
	);

	/**
	 * ID of each page to the key of its area.
	 *
	 * @var array<int, string>
	 */
	private array $areas = array();

	/**
	 * ID of each page to that of the one above it, 0 for none.
	 *
	 * @var array<int, int>
	 */
	private array $above = array();

	/**
	 * Gives the documents areas and puts them below each other: five at the top of an area, and five below each.
	 *
	 * @param int[]             $documents IDs.
	 * @param array<int, Scope> $senders   Area of each.
	 * @param Closure           $is_seen   Tells for the IDs of a person and of a content whether the one sees the other. A location is no protected area, so another one as the sender changes nothing for published contents.
	 */
	public function __construct( array $documents, array $senders, private readonly Closure $is_seen ) {
		global $wpdb;
		$open = array_values( array_filter( $documents, static fn ( int $id ): bool => ! $senders[ $id ]->type->is_protected() ) );
		foreach ( self::SIZES as $location => $size ) {
			foreach ( array_splice( $open, 0, $size ) as $id ) {
				$senders[ $id ] = Scope::location( $location );
			}
		}
		$groups = array();
		foreach ( $documents as $id ) {
			$this->areas[ $id ]              = Senders::key( $senders[ $id ] );
			$groups[ $this->areas[ $id ] ][] = $id;
		}
		foreach ( $groups as $key => $ids ) {
			foreach ( $ids as $index => $id ) {
				$is_chain           = 'location-1000003' === $key;
				$this->above[ $id ] = $is_chain ? ( $ids[ $index - 1 ] ?? 0 ) : ( $index < 5 ? 0 : $ids[ intdiv( $index, 5 ) - 1 ] );
			}
		}
		$in = implode( ',', $documents );
		$wpdb->query( "DELETE relation FROM $wpdb->term_relationships AS relation INNER JOIN $wpdb->term_taxonomy AS kind ON kind.term_taxonomy_id = relation.term_taxonomy_id WHERE kind.taxonomy = '" . Senders::TAXONOMY . "' AND relation.object_id IN ( $in )" );
		Rows::relate( Senders::TAXONOMY, array_map( static fn ( int $id, string $key ): array => array( $id, $key ), array_keys( $this->areas ), $this->areas ) );
		foreach ( array_chunk( $this->above, 1000, true ) as $part ) {
			$wpdb->query( "UPDATE $wpdb->posts SET post_type = '" . Post_Type::NAME . "', post_parent = CASE ID " . implode( ' ', array_map( static fn ( int $id, int $other ): string => "WHEN $id THEN $other", array_keys( $part ), $part ) ) . ' END WHERE ID IN ( ' . implode( ',', array_keys( $part ) ) . ' )' );
		}
		Bench::analyze();
	}

	/**
	 * Returns the keys of the areas with a page somebody sees.
	 *
	 * @param int $person ID.
	 * @return string[] Sorted.
	 */
	public function areas( int $person ): array {
		$keys = array_unique( array_filter( $this->areas, fn ( int $id ): bool => ( $this->is_seen )( $person, $id ), ARRAY_FILTER_USE_KEY ) );
		sort( $keys );

		return $keys;
	}

	/**
	 * Returns a page of an area somebody sees, far down and with something below it if there is one.
	 *
	 * @param int    $person ID.
	 * @param string $key    Key of the area.
	 * @return int ID.
	 */
	public function page( int $person, string $key ): int {
		$shown = $this->shown( $person, $key );

		return max( array( 0, ...array_filter( $shown ) ) ) ?: (int) array_key_last( $shown ); // phpcs:ignore Universal.Operators.DisallowShortTernary -- Either of them.
	}

	/**
	 * Returns what stands above each page of an area for somebody.
	 *
	 * @param int    $person ID.
	 * @param string $key    Key of the area.
	 * @return array<int, int> In the order of the titles.
	 */
	private function shown( int $person, string $key ): array {
		$ids   = array_filter( array_keys( $this->areas, $key, true ), fn ( int $id ): bool => ( $this->is_seen )( $person, $id ) );
		$shown = array();
		foreach ( $ids as $id ) {
			$above = $this->above[ $id ];
			while ( $above > 0 && ! in_array( $above, $ids, true ) ) {
				$above = $this->above[ $above ];
			}
			$shown[ $id ] = $above;
		}
		// WordPress sorts the titles as text.
		uksort( $shown, static fn ( int $one, int $other ): int => strcmp( "$one", "$other" ) );

		return $shown;
	}

	/**
	 * Returns the pages above one, the next one first.
	 *
	 * @param int    $person ID.
	 * @param string $key    Key of the area.
	 * @param int    $page   ID of the page.
	 * @return int[]
	 */
	public function way( int $person, string $key, int $page ): array {
		$shown = $this->shown( $person, $key );
		$way   = array();
		for ( $next = $shown[ $page ] ?? 0; $next > 0; $next = $shown[ $next ] ) {
			$way[] = $next;
		}

		return $way;
	}

	/**
	 * Returns the pages a navigation shows, each followed by those below it.
	 *
	 * @param int      $person ID.
	 * @param string   $key    Key of the area.
	 * @param int|null $page   ID of the page that is open, or null for all levels.
	 * @return int[]
	 */
	public function outline( int $person, string $key, ?int $page = null ): array {
		$shown = $this->shown( $person, $key );
		$open  = null === $page ? array_keys( $shown ) : array( $page, ...$this->way( $person, $key, $page ) );
		$below = array();
		foreach ( $shown as $id => $above ) {
			$below[ $above ][] = $id;
		}
		$walk = static function ( int $above ) use ( &$walk, $below, $open ): array {
			$found = array();
			foreach ( 0 === $above || in_array( $above, $open, true ) ? $below[ $above ] ?? array() : array() as $id ) {
				$found = array( ...$found, $id, ...$walk( $id ) );
			}
			return $found;
		};

		return $walk( 0 );
	}
}
