<?php
/**
 * Breadcrumbs of info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Audience\Place_Of_Block;
use IntraPress\Audience\Senders;
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Single;
use WP_Block_Type_Registry;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Knows the way from all info pages to one of them: its area and the pages above it, as in the navigation. The block of WordPress gets it, and the one of the plugin for WordPress before 7.0.
 *
 * @since 0.1.0
 *
 * @phpstan-type Item array{label: string, url?: string, allow_html?: bool}
 */
final class Breadcrumbs {

	/**
	 * Name of the block of WordPress.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const CORE = 'core/breadcrumbs';

	/**
	 * Attributes of the block of WordPress that is made now, with the ID of the post it stands in as `postId`. Its hook for the items does not say them.
	 *
	 * @since 0.1.0
	 *
	 * @var array<mixed>|null
	 */
	private static ?array $block = null;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'render_block_context', array( self::class, 'remember' ), PHP_INT_MAX, 2 );
		// First, to get them as WordPress has made them.
		add_filter( 'block_core_breadcrumbs_items', array( self::class, 'complete' ), PHP_INT_MIN );
	}

	/**
	 * Returns what stands before a page, or before the list of an area.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post|null $page Page, or null for a list.
	 * @return list<Item> Labels, those of pages are HTML, with their addresses.
	 */
	private static function before( ?WP_Post $page ): array {
		$items = array(
			array(
				'label' => __( 'Info Pages', 'intrapress' ),
				'url'   => (string) get_post_type_archive_link( Post_Type::NAME ),
			),
		);
		if ( null === $page ) {
			return $items;
		}
		$sender = Senders::of( $page->ID );
		$area   = $sender instanceof Scope ? $sender : null;
		// A page that is not published can be the first one of its area, and then there is no list yet.
		if ( null !== $area && ( 'publish' === $page->post_status || array() !== Branches::of( $area )->ids() ) ) {
			$items[] = array(
				'label' => Senders::name( $area ),
				'url'   => Area_Page::link( Senders::key( $area ) ),
			);
		}
		foreach ( array_reverse( Branches::above( $page, $area ) ) as $id ) {
			$above = get_post( $id );
			if ( $above instanceof WP_Post ) {
				$items[] = array(
					'label'      => Places::title( $above ),
					'url'        => (string) get_permalink( $above ),
					'allow_html' => true,
				);
			}
		}

		return $items;
	}

	/**
	 * Keeps which block for breadcrumbs is made next.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $context What the block gets from those around it.
	 * @param mixed $block   Block as it was parsed.
	 * @return mixed
	 */
	public static function remember( mixed $context, mixed $block = array() ): mixed {
		if ( is_array( $block ) && self::CORE === ( $block['blockName'] ?? '' ) ) {
			$type        = WP_Block_Type_Registry::get_instance()->get_registered( self::CORE );
			$given       = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
			self::$block = array( 'postId' => is_array( $context ) ? $context['postId'] ?? 0 : 0 ) + ( null === $type ? $given : $type->prepare_attributes_for_render( $given ) );
			$page        = self::page( self::$block['postId'] );
			if ( null !== $page ) {
				// WordPress asks for title and address of each page above before the plugin gets its turn.
				Branches::load_above( $page );
			}
		}

		return $context;
	}

	/**
	 * Puts the area and the pages above into the breadcrumbs of WordPress. It has the archive, and the pages above as the database knows them, with drafts.
	 *
	 * What it has before that, the start page, and after it, the page itself and the number of a page, stays.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $items Items, each with a label and an address. The last one has no address.
	 * @return mixed
	 */
	public static function complete( mixed $items ): mixed {
		$block       = self::$block;
		self::$block = null;
		if ( null === $block || ! is_array( $items ) ) {
			return $items;
		}
		$start = empty( $block['showHomeItem'] ) ? 0 : 1;
		if ( null !== Area_Page::current() ) {
			array_splice( $items, $start, 0, self::before( null ) );

			return $items;
		}
		// The questions of the block, in its order. Only after them does it look at the post.
		if ( is_home() || is_front_page() || is_search() || is_404() || is_archive() ) {
			return $items;
		}
		// For a post that is not there WordPress shows nothing.
		if ( Single::is_hidden( $block['postId'] ) ) {
			return array();
		}
		$page = self::page( $block['postId'] );
		if ( null === $page ) {
			return $items;
		}
		// The items for the page itself have its address or none. To count them instead would leave one of the pages above as soon as WordPress counts in another way, and a gap would say that it is hidden.
		$items = array_values( $items );
		$own   = get_permalink( $page );
		$end   = count( $items );
		while ( $end > $start && is_array( $items[ $end - 1 ] ) && ( $items[ $end - 1 ]['url'] ?? $own ) === $own ) {
			--$end;
		}
		array_splice( $items, $start, $end - $start, self::before( $page ) );

		return $items;
	}

	/**
	 * Returns the info page with an ID. It can be a hidden one: whoever shows something of it asks before.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID.
	 * @return WP_Post|null
	 */
	private static function page( mixed $post_id ): ?WP_Post {
		$page = is_numeric( $post_id ) && (int) $post_id > 0 ? get_post( (int) $post_id ) : null;

		return $page instanceof WP_Post && Post_Type::NAME === $page->post_type ? $page : null;
	}

	/**
	 * Returns the number of the part that is shown, of a list or of a long text and its comments. WordPress asks for them by different names.
	 *
	 * @since 0.1.0
	 *
	 * @param bool $is_list Whether a list is shown.
	 * @return int
	 */
	private static function number( bool $is_list ): int {
		return max( array_map( static fn ( string $name ): int => is_numeric( get_query_var( $name ) ) ? (int) get_query_var( $name ) : 0, $is_list ? array( 'paged' ) : array( 'page', 'cpage' ) ) );
	}

	/**
	 * Returns the breadcrumbs for the block of the plugin.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID of the post in which the block stands.
	 * @return string HTML, empty everywhere but on an info page and the list of an area.
	 */
	public static function html( mixed $post_id ): string {
		$id   = Place_Of_Block::content( $post_id );
		$page = self::page( $id );
		$area = 0 === $id ? Area_Page::current() : null;
		if ( null === $page && null === $area ) {
			return '';
		}
		$items   = self::before( $page );
		$number  = self::number( null === $page );
		$last    = null === $page ? array( 'label' => Senders::name( $area ) ) : array( 'label' => Places::title( $page ) );
		$address = null === $page && null !== $area ? Area_Page::link( Senders::key( $area ) ) : (string) get_permalink( $id );
		if ( $number > 1 ) {
			$items[] = $last + array( 'url' => $address );
			/* translators: %s: number of a page of a list, or of a part of a long text. */
			$last = array( 'label' => sprintf( __( 'Page %s', 'intrapress' ), number_format_i18n( $number ) ) );
		}
		$links = array_map( static fn ( array $item ): string => sprintf( '<a href="%1$s">%2$s</a>', esc_url( $item['url'] ?? '' ), esc_html( $item['label'] ) ), $items );

		return implode( '<span aria-hidden="true">' . esc_html__( ' › ', 'intrapress' ) . '</span>', array( ...$links, '<span aria-current="page">' . esc_html( $last['label'] ) . '</span>' ) );
	}
}
