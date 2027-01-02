<?php
/**
 * Navigation of the info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Audience\Place_Of_Block;
use IntraPress\Audience\Senders;
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Tree_Views;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Makes the lists with which readers find their way: the pages of an area, and the areas. The block and the shortcode show the same.
 *
 * The pages come from `walk_page_tree()`, which makes the lists of `wp_list_pages()`. That function itself takes no area, and has no place for a page whose parent is not in the list.
 *
 * @since 0.1.0
 */
final class Navigation {

	/**
	 * Choice of the areas of whoever reads. Every other text is the key of an area, and an empty one the area of the place.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const OWN = 'own';

	/**
	 * Returns a list and its name.
	 *
	 * @since 0.1.0
	 *
	 * @param string $choice    Empty for the area of the place, `OWN`, or the key of an area.
	 * @param bool   $has_all   Whether to show all levels.
	 * @param mixed  $post_id   ID of the post in which the list stands.
	 * @return array{name: string, list: string} HTML of the list, and a text that says what it has. The list is empty if there is nothing to show, and the text must not be shown then: it can name an area with hidden pages only.
	 */
	public static function of( string $choice, bool $has_all, mixed $post_id ): array {
		$current = Place_Of_Block::content( $post_id );
		$page    = $current > 0 && Post_Type::NAME === get_post_type( $current ) ? get_post( $current ) : null;
		if ( self::OWN === $choice ) {
			return self::named( __( 'Info pages of your areas', 'intrapress' ), self::areas( Page_Areas::own(), $has_all, $page ) );
		}
		if ( '' === $choice ) {
			$here   = 0 === $current ? Area_Page::current() : null;
			$choice = null === $here ? Place_Of_Block::area( $post_id ) : Senders::key( $here );
			if ( '' === $choice && 0 === $current && is_post_type_archive( Post_Type::NAME ) ) {
				return self::named( __( 'Areas with info pages', 'intrapress' ), self::areas( Page_Areas::names() ) );
			}
		}
		$area = Senders::from_key( $choice );
		if ( null === $area ) {
			return self::named( '', '' );
		}

		/* translators: %s: name of an area, such as "Sales, Hamburg". */
		return self::named( sprintf( __( 'Info pages: %s', 'intrapress' ), Senders::name( $area ) ), self::pages( $area, $has_all, $page ) );
	}

	/**
	 * Puts items into a list, and adds its name.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @param string $items Items, HTML.
	 * @return array{name: string, list: string}
	 */
	private static function named( string $name, string $items ): array {
		return array(
			'name' => $name,
			'list' => '' === $items ? '' : "<ul>$items</ul>",
		);
	}

	/**
	 * Returns the items of a list of areas.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, string> $areas   Names by the keys.
	 * @param bool|null             $has_all Whether to show all levels of their pages, or null for the areas alone.
	 * @param WP_Post|null          $page    Page on which the list stands.
	 * @return string HTML.
	 */
	private static function areas( array $areas, ?bool $has_all = null, ?WP_Post $page = null ): string {
		$here  = Area_Page::current();
		$here  = null === $here || null !== $page ? '' : Senders::key( $here );
		$items = '';
		foreach ( $areas as $key => $name ) {
			$area  = Senders::from_key( $key );
			$pages = null === $has_all || null === $area ? '' : self::pages( $area, $has_all, $page );
			// The names of the classes are those of a page with others below it.
			$items .= sprintf(
				'<li%1$s><a href="%2$s"%3$s>%4$s</a>%5$s</li>',
				'' === $pages ? '' : ' class="page_item_has_children"',
				esc_url( Area_Page::link( $key ) ),
				$here === $key ? ' aria-current="page"' : '',
				esc_html( $name ),
				'' === $pages ? '' : "<ul class=\"children\">$pages</ul>"
			);
		}

		return $items;
	}

	/**
	 * Returns the items of a list of the pages of an area.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope        $area    Area.
	 * @param bool         $has_all Whether to show all levels. Without it the page is open on which the list stands, and each one above it.
	 * @param WP_Post|null $page    That page, if it is an info page.
	 * @return string HTML.
	 */
	private static function pages( Scope $area, bool $has_all, ?WP_Post $page ): string {
		$branches = Branches::of( $area );
		$open     = null === $page ? array() : array( $page->ID, ...Branches::above( $page, $area ) );
		$pages    = $branches->pages( $has_all ? null : $open );
		if ( array() === $pages ) {
			return '';
		}

		return walk_page_tree(
			$pages,
			0,
			null === $page ? 0 : $page->ID,
			array(
				// Also of those whose pages are not in this list.
				'pages_with_children' => $branches->with_pages_below(),
				'item_spacing'        => 'discard',
				'link_before'         => '',
				'link_after'          => '',
				// Somebody can see a draft in between, which the list leaves out.
				Tree_Views::ABOVE     => $open[1] ?? 0,
			)
		);
	}
}
