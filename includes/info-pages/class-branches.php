<?php
/**
 * Pages of an area for its readers.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Audience\One_Area;
use IntraPress\Audience\Senders;
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Tree;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Puts the published pages of an area into the order in which readers go through them. This is the only place that decides it.
 *
 * Each page stands below the next one above it that is published and that whoever is logged in sees. What is in between is not mentioned, neither a hidden page nor a draft, also for those who see the draft: they get the navigation the others get.
 *
 * Only IDs and parents are read, since most pages of a large area are not shown.
 *
 * @since 0.1.0
 */
final class Branches {

	/**
	 * Sets up the pages of an area.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, int> $above For the ID of each page that of the one above it, 0 for none, in the order of the pages.
	 */
	private function __construct( private readonly array $above ) {}

	/**
	 * Finds the pages of an area.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area Area.
	 * @return self
	 */
	public static function of( Scope $area ): self {
		$query = new WP_Query(
			One_Area::arguments( $area ) + array(
				'post_type'      => Post_Type::NAME,
				'post_status'    => 'publish',
				'posts_per_page' => -1,
				// It has the parent that is shown.
				'fields'         => 'id=>parent',
				'orderby'        => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
				'no_found_rows'  => true,
			)
		);
		$above = array();
		foreach ( (array) $query->posts as $page ) {
			$row = is_object( $page ) ? get_object_vars( $page ) : array();
			if ( is_numeric( $row['ID'] ?? null ) && is_numeric( $row['post_parent'] ?? null ) ) {
				$above[ (int) $row['ID'] ] = (int) $row['post_parent'];
			}
		}
		// The one above can be a draft somebody sees, or a page that has no area yet.
		$elsewhere = array_keys( array_filter( $above, static fn ( int $id ): bool => $id > 0 && ! isset( $above[ $id ] ) ) );
		foreach ( Tree::all_above_each( $elsewhere ) as $id => $all_above ) {
			$above[ $id ] = array_values( array_filter( $all_above, static fn ( int $id ): bool => isset( $above[ $id ] ) ) )[0] ?? 0;
		}

		return new self( self::without_circles( $above ) );
	}

	/**
	 * Puts one page of each circle at the top, or nobody would find any of them. An import can bring a circle, or a program that writes the pages above by itself.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, int> $above For the ID of each page that of the one above it.
	 * @return array<int, int>
	 */
	private static function without_circles( array $above ): array {
		$passed = array();
		foreach ( array_keys( $above ) as $start ) {
			$id = $start;
			while ( $id > 0 && ! isset( $passed[ $id ] ) ) {
				$passed[ $id ] = $start;
				$id            = $above[ $id ] ?? 0;
			}
			// It has come back to where it was on this way, and not to a page of an earlier one.
			if ( $id > 0 && $passed[ $id ] === $start ) {
				$above[ $id ] = 0;
			}
		}

		return $above;
	}

	/**
	 * Returns the pages above one, as `of()` has them, without reading all pages of its area.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post    $page Page, published or not.
	 * @param Scope|null $area Its area. Without one the published pages above count, whatever area they have.
	 * @return list<int> IDs, the next one first.
	 */
	public static function above( WP_Post $page, ?Scope $area ): array {
		self::load_above( $page );

		return array_values(
			array_filter(
				Tree::all_above( $page ),
				static function ( int $id ) use ( $area ): bool {
					$sender = null === $area ? null : Senders::of( $id );

					return 'publish' === get_post_status( $id ) && ( null === $area || ( $sender instanceof Scope && Senders::key( $sender ) === Senders::key( $area ) ) );
				}
			)
		);
	}

	/**
	 * Loads all pages the database has above one, with their audiences, and asks once for all of them whether somebody sees them, not for one level after the other. WordPress reads each of them on its own, by its ID.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $page Page.
	 */
	public static function load_above( WP_Post $page ): void {
		$stored = array( $page->ID, ...get_post_ancestors( $page->ID ) );
		_prime_post_caches( $stored, true, false );
		Tree::shown( array_combine( $stored, $stored ) );
	}

	/**
	 * Returns all pages, each followed by those below it.
	 *
	 * @since 0.1.0
	 *
	 * @return list<int> IDs.
	 */
	public function ids(): array {
		$below = array();
		foreach ( array_reverse( $this->above, true ) as $id => $above ) {
			$below[ $above ][] = $id;
		}
		$ids  = array();
		$next = $below[0] ?? array();
		while ( array() !== $next ) {
			$id    = array_pop( $next );
			$ids[] = $id;
			array_push( $next, ...( $below[ $id ] ?? array() ) );
		}

		return $ids;
	}

	/**
	 * Returns the pages with something below them.
	 *
	 * @since 0.1.0
	 *
	 * @return array<int, true> By the ID.
	 */
	public function with_pages_below(): array {
		return array_fill_keys( array_filter( $this->above ), true );
	}

	/**
	 * Returns the pages that are shown if some of them are open: the first level, and what stands directly below an open one.
	 *
	 * @since 0.1.0
	 *
	 * @param int[]|null $open IDs of those that are open, or null for all.
	 * @return list<WP_Post> Copies with the page above as it is shown.
	 */
	public function pages( ?array $open = null ): array {
		$shown = null === $open ? $this->above : array_filter( $this->above, static fn ( int $above ): bool => 0 === $above || in_array( $above, $open, true ) );
		self::load( array_keys( $shown ) );
		$pages = array();
		foreach ( $shown as $id => $above ) {
			$page = get_post( $id );
			if ( $page instanceof WP_Post ) {
				$pages[] = new WP_Post( (object) ( array( 'post_parent' => $above ) + get_object_vars( $page ) ) );
			}
		}

		return $pages;
	}

	/**
	 * Loads pages with their audience, and all the database has above them. For an address WordPress asks for each of these one after the other, and `Visibility` whether somebody sees it.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs.
	 */
	private static function load( array $ids ): void {
		$loaded = array();
		while ( array() !== $ids ) {
			_prime_post_caches( $ids, true, false );
			$loaded += array_fill_keys( $ids, true );
			$parents = array_map( static fn ( int $id ): int => (int) get_post( $id )?->post_parent, $ids );
			$ids     = array_values( array_unique( array_filter( $parents, static fn ( int $id ): bool => $id > 0 && ! isset( $loaded[ $id ] ) ) ) );
		}
	}
}
