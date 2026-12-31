<?php
/**
 * Where an info page can stand.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Audience\Senders;
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Tree;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the pages that can be chosen as the one above, for both editors, and those that stand below.
 *
 * It has only what whoever is logged in sees, and shows the tree as they see it. Drafts are in it with their state, other than in WordPress: a set of pages is put in order before it goes out.
 *
 * @since 0.1.0
 */
final class Places {

	/**
	 * Pages whose titles are named in a sentence. The others are counted.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const NAMED = 5;

	/**
	 * Returns the pages of an area that whoever is logged in sees, also drafts, but none in the Trash.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area Area.
	 * @return list<WP_Post>
	 */
	public static function pages( Scope $area ): array {
		return self::find(
			array(
				'tax_query' => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- The pages of one area, for a form.
					array(
						'taxonomy' => Senders::TAXONOMY,
						'field'    => 'slug',
						'terms'    => Senders::key( $area ),
					),
				),
			)
		);
	}

	/**
	 * Returns the pages of an area in the order of the tree, without a page and what stands below it. What stands above that page is there also if it has no area yet.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area    Area.
	 * @param int   $post_id ID of the page that needs a place, or 0 for a new one.
	 * @return list<array{id: int, title: string, path: string, level: int}> The title has the state, if the page is not published, and the path the titles of those above it before that. They are HTML, as WordPress has titles.
	 */
	public static function of( Scope $area, int $post_id = 0 ): array {
		$pages = self::pages( $area );
		$page  = $post_id > 0 && Post_Type::NAME === get_post_type( $post_id ) && current_user_can( 'edit_post', $post_id ) ? get_post( $post_id ) : null;
		$above = null === $page ? 0 : New_Page::above( $area, (int) self::above( $page ) );
		$ids   = array_column( $pages, 'ID' );
		if ( null !== $page && ! in_array( $post_id, $ids, true ) ) {
			// It has no area yet, and what stands below it can have one.
			$all_above = Tree::all_above_each( $ids );
			$pages     = array_filter( $pages, static fn ( WP_Post $page ): bool => ! in_array( $post_id, $all_above[ $page->ID ], true ) );
			$ids       = array_column( $pages, 'ID' );
		}
		if ( $above > 0 && ! in_array( $above, $ids, true ) ) {
			// It has no area yet. Without it a form would say that the page stands at the top. A query puts it in order, and gives it the parent that is shown. Its state does not matter.
			$pages = self::find(
				array(
					'post__in'    => array( ...$ids, $above ),
					'post_status' => get_post_stati(),
				)
			);
		}
		$ids      = array_fill_keys( array_map( static fn ( WP_Post $page ): int => $page->ID, $pages ), true );
		$children = array();
		foreach ( $pages as $page ) {
			// The parent is the one that is shown. One whose parent is not in the list, such as one in the Trash, stands at the top.
			$children[ isset( $ids[ $page->post_parent ] ) ? $page->post_parent : 0 ][] = $page;
		}

		return self::branch( $children, 0, array(), $post_id );
	}

	/**
	 * Returns the pages below one, and theirs behind each.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, list<WP_Post>> $children Pages by the ID of the one above.
	 * @param int                       $above    ID of the one above.
	 * @param string[]                  $titles   Titles from the top on.
	 * @param int                       $without  ID of the page that is left out with those below it.
	 * @return list<array{id: int, title: string, path: string, level: int}>
	 */
	private static function branch( array $children, int $above, array $titles, int $without ): array {
		$places = array();
		foreach ( $children[ $above ] ?? array() as $page ) {
			if ( $page->ID === $without ) {
				continue;
			}
			$title      = self::title( $page );
			$with_state = self::title_with_state( $page );
			$places[]   = array(
				'id'    => $page->ID,
				'title' => $with_state,
				/* translators: Separator between the titles of a page and the one below it. */
				'path'  => implode( __( ' › ', 'intrapress' ), array( ...$titles, $with_state ) ),
				'level' => count( $titles ),
			);
			array_push( $places, ...self::branch( $children, $page->ID, array( ...$titles, $title ), $without ) );
		}

		return $places;
	}

	/**
	 * Returns the page above one, as whoever is logged in sees it. One in the Trash is none: nobody reads it, and nobody can choose it.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $page Page.
	 * @return int|null ID, 0 if the page stands at the top for them, or null if the database does not answer.
	 */
	public static function above( WP_Post $page ): ?int {
		$above = Tree::above( $page );

		return null !== $above && $above > 0 && 'trash' === get_post_status( $above ) ? 0 : $above;
	}

	/**
	 * Returns the pages directly below one, as whoever is logged in sees them.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the page.
	 * @return list<WP_Post>
	 */
	public static function below( int $post_id ): array {
		return $post_id > 0 ? self::find( array( 'post_parent' => $post_id ) ) : array();
	}

	/**
	 * Counts the pages directly below some others, as whoever is logged in sees them. The database is asked once.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs of the pages.
	 * @return array<int, int> Number for each ID.
	 */
	public static function count_below( array $ids ): array {
		$counts = array_fill_keys( $ids, 0 );
		if ( array() === $ids ) {
			return $counts;
		}
		$query = new WP_Query(
			array(
				'post_type'       => Post_Type::NAME,
				'post_status'     => 'any',
				'post_parent__in' => $ids,
				'posts_per_page'  => -1,
				// It has the parent that is shown.
				'fields'          => 'id=>parent',
				'orderby'         => 'none',
				'no_found_rows'   => true,
			)
		);
		foreach ( (array) $query->posts as $page ) {
			$above = is_object( $page ) ? get_object_vars( $page )['post_parent'] ?? 0 : 0;
			$above = is_numeric( $above ) ? (int) $above : 0;
			if ( isset( $counts[ $above ] ) ) {
				++$counts[ $above ];
			}
		}

		return $counts;
	}

	/**
	 * Says which pages stand directly below a page. They stay in the old area if it gets another one, and move up.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the page.
	 * @return string Sentence, or an empty text if whoever is logged in sees none. It is no HTML.
	 */
	public static function staying( int $post_id ): string {
		$pages = self::below( $post_id );
		if ( array() === $pages ) {
			return '';
		}
		$titles = array_map( static fn ( WP_Post $page ): string => html_entity_decode( self::title( $page ), ENT_QUOTES, 'UTF-8' ), array_slice( $pages, 0, self::NAMED ) );
		$others = count( $pages ) - count( $titles );
		if ( $others > 0 ) {
			/* translators: %s: number of pages. */
			$titles[] = sprintf( _n( '%s more', '%s more', $others, 'intrapress' ), number_format_i18n( $others ) );
		}

		/* translators: %s: titles of pages. */
		return sprintf( __( 'The pages below it stay in the old area and move up one level: %s.', 'intrapress' ), implode( wp_get_list_item_separator(), $titles ) );
	}

	/**
	 * Says below which page a page without an area stands, and what another area does to that. The choice of the page above has only pages of one area, so it would not show there.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $page Page.
	 * @return string Sentences, or an empty text if it has an area, or if whoever is logged in sees no page above it. It is no HTML.
	 */
	public static function standing( WP_Post $page ): string {
		$above_id = New_Page::is_new( $page->ID ) ? (int) self::above( $page ) : 0;
		$above    = $above_id > 0 ? get_post( $above_id ) : null;
		if ( ! $above instanceof WP_Post ) {
			return '';
		}
		$title = html_entity_decode( self::title( $above ), ENT_QUOTES, 'UTF-8' );
		$area  = Senders::of( $above->ID );
		if ( ! $area instanceof Scope ) {
			/* translators: %s: title of a page. */
			return sprintf( __( 'It stands below “%s”.', 'intrapress' ), $title );
		}

		/* translators: 1: title of a page, 2: name of its area, such as "Sales, Hamburg". */
		return sprintf( __( 'It stands below “%1$s” (area: %2$s).', 'intrapress' ), $title, Senders::name( $area ) ) . ' ' . __( 'With another area it goes to the top there.', 'intrapress' );
	}

	/**
	 * Finds pages that whoever is logged in sees, in the order of the tree.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, mixed> $arguments Arguments of the query.
	 * @return list<WP_Post>
	 */
	private static function find( array $arguments ): array {
		$query = new WP_Query(
			$arguments + array(
				'post_type'              => Post_Type::NAME,
				'post_status'            => 'any',
				'posts_per_page'         => -1,
				'orderby'                => array(
					'menu_order' => 'ASC',
					'title'      => 'ASC',
				),
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		return array_values( array_filter( (array) $query->posts, static fn ( mixed $post ): bool => $post instanceof WP_Post ) );
	}

	/**
	 * Returns the title of a page. Outside of the admin `get_the_title()` puts "Private:" in front of it, and the state is said elsewhere.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $page Page.
	 * @return string HTML.
	 */
	public static function title( WP_Post $page ): string {
		/** This filter is documented in wp-includes/post-template.php */
		$title = apply_filters( 'the_title', $page->post_title, $page->ID ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$title = is_string( $title ) ? trim( wp_strip_all_tags( $title ) ) : '';

		return '' === $title ? esc_html__( '(no title)', 'intrapress' ) : $title;
	}

	/**
	 * Returns the title of a page with its state, if it is not published.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $page Page.
	 * @return string HTML.
	 */
	public static function title_with_state( WP_Post $page ): string {
		$state = 'publish' === $page->post_status ? null : get_post_status_object( $page->post_status )?->label;

		/* translators: 1: title of a page, 2: its state, such as "Draft". */
		return is_string( $state ) ? sprintf( __( '%1$s (%2$s)', 'intrapress' ), self::title( $page ), esc_html( $state ) ) : self::title( $page );
	}
}
