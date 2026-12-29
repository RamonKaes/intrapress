<?php
/**
 * Lists of news in the editor.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

use IntraPress\News\Channels;
use IntraPress\News\Post_Type;
use IntraPress\News\Section;
use IntraPress\News\Sections;
use IntraPress\Permissions\Module;
use WP_Block_Type;
use WP_Block_Type_Registry;

defined( 'ABSPATH' ) || exit;

/**
 * Offers the block Query Loop of WordPress with a section of the news: urgent, for the whole organization, for the own area, or a channel.
 *
 * It stays the block of WordPress, so whoever builds the page has everything it can do, from the columns to the page numbers. What stands in the list is decided by `Sections`.
 *
 * @since 0.1.0
 */
final class Variations {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'get_block_type_variations', array( self::class, 'add' ), 10, 2 );
	}

	/**
	 * Adds the variations. WordPress asks for them only where blocks are chosen.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $variations Variations; another plugin may have made something else of them.
	 * @param mixed $type       Block.
	 * @return mixed
	 */
	public static function add( mixed $variations, mixed $type ): mixed {
		if ( ! is_array( $variations ) || ! $type instanceof WP_Block_Type || 'core/query' !== $type->name || ! Module::News->is_on() ) {
			return $variations;
		}
		foreach ( Section::cases() as $section ) {
			if ( Section::Channel !== $section || Channels::is_on() ) {
				$variations[] = self::of( $section );
			}
		}

		return $variations;
	}

	/**
	 * Returns the variation for a section.
	 *
	 * @since 0.1.0
	 *
	 * @param Section $section Section.
	 * @return array<string, mixed>
	 */
	private static function of( Section $section ): array {
		list( $title, $description, $icon ) = self::words( $section );
		$name                               = self::name( $section );

		return array(
			'name'            => $name,
			'title'           => $title,
			'description'     => $description,
			'icon'            => $icon,
			'keywords'        => array( __( 'News', 'intrapress' ) ),
			'category'        => 'theme',
			'scope'           => array( 'inserter' ),
			'isActive'        => array( 'namespace' ),
			'allowedControls' => array( 'postCount', 'offset', 'pages' ),
			'attributes'      => array(
				'namespace' => $name,
				'query'     => self::query( $section ),
			),
			'innerBlocks'     => self::blocks( $section ),
		);
	}

	/**
	 * Returns title, description and icon of a list.
	 *
	 * @since 0.1.0
	 *
	 * @param Section $section Section.
	 * @return array{string, string, string}
	 */
	public static function words( Section $section ): array {
		return match ( $section ) {
			Section::Urgent       => array( __( 'Urgent News', 'intrapress' ), __( 'What is urgent now and meant for the reader. If there is nothing, the whole block with its heading is absent. Lists of news below it leave out what it shows.', 'intrapress' ), 'warning' ),
			Section::Organization => array( __( 'News for Everybody', 'intrapress' ), __( 'News that is meant for the whole organization.', 'intrapress' ), 'megaphone' ),
			Section::Own_Area     => array( __( 'News for the Area of the Reader', 'intrapress' ), __( 'News that is meant for the department, the location or the position of the reader, and not for everybody. The editor shows what is meant for you.', 'intrapress' ), 'groups' ),
			Section::Channel      => array( __( 'News of a Channel', 'intrapress' ), __( 'News of a channel that you choose, including the channels below it.', 'intrapress' ), 'category' ),
		};
	}

	/**
	 * Returns the name of the variation for a section.
	 *
	 * @since 0.1.0
	 *
	 * @param Section $section Section.
	 * @return string
	 */
	public static function name( Section $section ): string {
		return 'intrapress/news-' . str_replace( '_', '-', $section->value );
	}

	/**
	 * Returns the block for the date of an item.
	 *
	 * The editor writes the date of today into it when a list is inserted, unless it says which date it shows. That is so since the block has a date of its own, with WordPress 6.9 or the plugin Gutenberg. Older versions show the one of the item, and do not know this: if somebody chooses the date of the last change there, a later version would go on showing this one.
	 *
	 * @since 0.1.0
	 *
	 * @return array{0: string, 1?: array<string, mixed>}
	 */
	public static function date(): array {
		if ( ! isset( WP_Block_Type_Registry::get_instance()->get_registered( 'core/post-date' )->attributes['datetime'] ) ) {
			return array( 'core/post-date' );
		}
		$source = array(
			'source' => 'core/post-data',
			'args'   => array( 'field' => 'date' ),
		);

		return array( 'core/post-date', array( 'metadata' => array( 'bindings' => array( 'datetime' => $source ) ) ) );
	}

	/**
	 * Returns the attribute `query` of a list.
	 *
	 * The filter for a post format finds nothing, and `Sections` takes it away. WordPress shows posts in place of a type it does not know, so without the filter they would stand under "Urgent" on a saved page as soon as the plugin is deactivated. WordPress always has this taxonomy, and the editor asks for none of it in the preview, also if a site gives news formats or categories.
	 *
	 * @since 0.1.0
	 *
	 * @param Section|null $section Section, or null for all news.
	 * @return array<string, mixed>
	 */
	public static function query( ?Section $section ): array {
		return array(
			'perPage'  => Section::Urgent === $section ? 3 : 5,
			'pages'    => 0,
			'offset'   => 0,
			'postType' => Post_Type::NAME,
			'order'    => 'desc',
			'orderBy'  => 'date',
			'author'   => '',
			'search'   => '',
			'exclude'  => array(), // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_exclude -- Empty, as in the block of WordPress.
			'sticky'   => '',
			'inherit'  => false,
			'taxQuery' => array( Sections::NOTHING => array( 0 ) ),
		) + ( null === $section ? array() : array( Sections::PARAMETER => $section->value ) );
	}

	/**
	 * Returns the blocks in a list: a heading, the items and a sentence for the case that there are none. An urgent list is absent then, so its sentence stands only in the editor, and under the heading if the plugin is deactivated.
	 *
	 * @since 0.1.0
	 *
	 * @param Section|null $section Section, or null for all news.
	 * @param string|null  $heading Heading in place of the usual one, or empty for none. The titles stand one level below it.
	 * @param bool         $is_full Whether to show date and excerpt beside title and sender, and in the list for the own area for whom an item is.
	 * @return list<array{0: string, 1?: array<string, mixed>, 2?: list<mixed>}>
	 */
	public static function blocks( ?Section $section, ?string $heading = null, bool $is_full = true ): array {
		list( $usual, $nothing ) = match ( $section ) {
			Section::Urgent       => array( __( 'Urgent', 'intrapress' ), __( 'There is no urgent news here at the moment.', 'intrapress' ) ),
			Section::Organization => array( __( 'News for Everybody', 'intrapress' ), __( 'There is nothing new here for you at the moment.', 'intrapress' ) ),
			Section::Own_Area     => array( __( 'News for Your Area', 'intrapress' ), __( 'There is nothing new for your area at the moment.', 'intrapress' ) ),
			Section::Channel      => array( __( 'News', 'intrapress' ), __( 'There is nothing new for you in this channel at the moment.', 'intrapress' ) ),
			null                  => array( __( 'News', 'intrapress' ), __( 'There is nothing new for you at the moment.', 'intrapress' ) ),
		};
		$heading ??= $usual;
		$title     = array(
			'level'  => '' === $heading ? 2 : 3,
			'isLink' => true,
		);
		// The department and the location of the reader stand in one list, and somebody can work in several places.
		$audience = Section::Own_Area === $section ? array( array( 'intrapress/audience' ) ) : array();
		/* translators: Number of words, or of characters in a language without spaces, that a list on a page shows of each news item. It is about half of "55" (excerpt_length) of WordPress. Do not translate it into words. */
		$excerpt = array( 'core/post-excerpt', array( 'excerptLength' => (int) _x( '25', 'length of an excerpt in a list', 'intrapress' ) ) );
		$item    = array( array( 'core/post-title', $title ), array( 'intrapress/sender' ), ...( $is_full ? array( ...$audience, self::date(), $excerpt ) : array() ) );
		if ( Section::Urgent !== $section || '' === $heading ) {
			// Otherwise the heading says it. It stands after the title, since whoever goes from heading to heading with a screen reader does not hear what stands before one.
			array_splice( $item, 1, 0, array( array( 'intrapress/news-urgent' ) ) );
		}
		$blocks = array( array( 'core/post-template', array(), $item ) );
		if ( '' !== $heading ) {
			array_unshift( $blocks, array( 'core/heading', array( 'content' => $heading ) ) );
		}
		$blocks[] = array( 'core/query-no-results', array(), array( array( 'core/paragraph', array( 'content' => $nothing ) ) ) );

		return $blocks;
	}
}
