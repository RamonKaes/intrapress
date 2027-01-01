<?php
/**
 * The sender on pages of themes that know nothing of news.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Blocks;

use IntraPress\News\Post_Type;
use WP_Block;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Puts the sender above the text of an item wherever a theme shows items without saying who sends them: in every classic theme, and in a template of a block theme without the block for it. Beside it stands whether the item is urgent, for whom it is and until when it is current.
 *
 * Whoever writes for human resources or for a whole department does so in the name of the area, and readers have to see that. Themes show the account that wrote the item instead. Too often is better than never: if a theme shows the sender below the text and in a pattern, it stands there twice.
 *
 * @since 0.1.0
 */
final class Theme_Details {

	/**
	 * ID of the item whose sender a block has just shown, or 0.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private static int $shown = 0;

	/**
	 * Each text that is being made, the innermost last: the same as it was before it, the item that gets the details above it, or null, and the list of the page with the place in it.
	 *
	 * @since 0.1.0
	 *
	 * @var list<array{shown: int, post: WP_Post|null, query: mixed, place: int}>
	 */
	private static array $before_text = array();

	/**
	 * Whether the block for the text of an item is rendered and has not taken its text yet.
	 *
	 * @since 0.1.0
	 *
	 * @var bool
	 */
	private static bool $is_awaited = false;

	/**
	 * Query whose loop has gone on to an item last.
	 *
	 * @since 0.1.0
	 *
	 * @var WP_Query|null
	 */
	private static ?WP_Query $loop = null;

	/**
	 * Item that WordPress has set up last, in a loop or without one.
	 *
	 * @since 0.1.0
	 *
	 * @var WP_Post|null
	 */
	private static ?WP_Post $last = null;

	/**
	 * ID of the item that a theme has set up with `setup_postdata()`, without a loop, or 0.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private static int $set_up = 0;

	/**
	 * Whether that was a list that has gone on to an item. WordPress also comes back to the item of the page after a list, and the REST API sets up each item without one.
	 *
	 * @since 0.1.0
	 *
	 * @var bool
	 */
	private static bool $is_list = false;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// After blocks and shortcodes, so that a name with brackets stays a name.
		add_filter( 'the_content', array( self::class, 'begin_content' ), PHP_INT_MIN );
		add_filter( 'the_content', array( self::class, 'add_to_content' ), 20 );
		add_filter( 'the_excerpt', array( self::class, 'add' ), 20 );
		add_filter( 'the_excerpt_embed', array( self::class, 'add' ), 20 );
		// The block for excerpts asks none of these filters.
		add_filter( 'render_block_core/post-excerpt', array( self::class, 'add_to_excerpt_block' ), 20, 3 );
		add_filter( 'render_block_intrapress/sender', array( self::class, 'note_block' ), PHP_INT_MAX, 3 );
		add_action( 'the_post', array( self::class, 'go_on' ), 10, 2 );
		// Behind all others, so that it is around what they make of the block.
		add_filter( 'register_block_type_args', array( self::class, 'await_text' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Has the block for the text of an item say that the next text is its own. WordPress sends that through the same filter as any other text and does not hand over the block.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $arguments Arguments of the block type; another plugin may have made something else of them.
	 * @param mixed $name      Name of the block type.
	 * @return mixed
	 */
	public static function await_text( mixed $arguments, mixed $name = '' ): mixed {
		$render = is_array( $arguments ) ? $arguments['render_callback'] ?? null : null;
		if ( 'core/post-content' !== $name || ! is_array( $arguments ) || ! is_callable( $render ) ) {
			return $arguments;
		}
		$arguments['render_callback'] = static function ( mixed ...$given ) use ( $render ): mixed {
			$before           = self::$is_awaited;
			self::$is_awaited = true;
			try {
				return $render( ...$given );
			} finally {
				// Without a text, such as for an item in itself, nobody has taken it.
				self::$is_awaited = $before;
			}
		};

		return $arguments;
	}

	/**
	 * Notes that the page has said who sends an item.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the item, or 0 for none.
	 */
	public static function note( int $post_id ): void {
		self::$shown = $post_id;
	}

	/**
	 * Returns the item whose sender the page has just said.
	 *
	 * @since 0.1.0
	 *
	 * @return int ID, or 0 for none.
	 */
	public static function noted(): int {
		return self::$shown;
	}

	/**
	 * Notes the item of a block for the sender if readers see the block.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html     HTML of the block.
	 * @param mixed $block    Block as it is parsed.
	 * @param mixed $instance Block.
	 * @return mixed
	 */
	public static function note_block( mixed $html, mixed $block, mixed $instance ): mixed {
		$post_id = $instance instanceof WP_Block ? $instance->context['postId'] ?? 0 : 0;
		if ( is_array( $block ) && is_numeric( $post_id ) && ! Hidden_Blocks::is_hidden( $html, $block ) ) {
			self::note( (int) $post_id );
		}

		return $html;
	}

	/**
	 * Forgets it as soon as the page goes on to another item, or comes back from a list to its own: the sender in a list beside the item is not the one above its text.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post  Item.
	 * @param mixed $query Query with the loop. `setup_postdata()` hands over that of the page, which has another item.
	 */
	public static function go_on( mixed $post = null, mixed $query = null ): void {
		self::$shown  = 0;
		self::$loop   = $query instanceof WP_Query ? $query : null;
		self::$last   = $post instanceof WP_Post ? $post : null;
		self::$set_up = $post instanceof WP_Post && ( self::$loop->post->ID ?? 0 ) !== $post->ID ? $post->ID : 0;

		$around        = end( self::$before_text );
		$is_back       = false !== $around && 0 === self::$set_up && $around['query'] === self::$loop && self::$loop?->current_post === $around['place'];
		self::$is_list = ! $is_back && ( 0 === self::$set_up || ! wp_is_rest_endpoint() );
	}

	/**
	 * Keeps what the page has said before a text, and whose text it is. A block for the sender in the text does not count: whoever writes the item put it there, and could hide it or name somebody else beside it.
	 *
	 * After the text it would be too late to ask for the item: a list in it, or a request to the REST API, can leave another one behind.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $text Text.
	 * @return mixed
	 */
	public static function begin_content( mixed $text ): mixed {
		$is_block         = self::$is_awaited;
		self::$is_awaited = false;
		// This block takes the text that was set up last. After a list in a list it is that of another item than the one WordPress names, and no loop is left.
		$post = $is_block ? self::$last ?? get_post() : get_post();

		$query = $GLOBALS['wp_query'] ?? null;

		self::$before_text[] = array(
			'shown' => self::$shown,
			'post'  => $is_block || self::is_in_list() ? $post : null,
			'query' => $query,
			'place' => $query instanceof WP_Query ? $query->current_post : -1,
		);
		// Shortcodes for boxes and tabs send what is in them through the same filter. The sender stands above the whole text already.
		self::$shown = $post->ID ?? 0;

		return $text;
	}

	/**
	 * Adds the details to a text. An excerpt that WordPress makes of a text gets them later, or they would count as its first words.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $text Text.
	 * @return mixed
	 */
	public static function add_to_content( mixed $text ): mixed {
		$before      = array_pop( self::$before_text );
		self::$shown = $before['shown'] ?? 0;

		return doing_filter( 'get_the_excerpt' ) ? $text : self::add_to( $text, $before['post'] ?? null );
	}

	/**
	 * Adds the details to the block for an excerpt.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html     HTML of the block, empty if it is hidden.
	 * @param mixed $block    Block as it is parsed.
	 * @param mixed $instance Block.
	 * @return mixed
	 */
	public static function add_to_excerpt_block( mixed $html, mixed $block, mixed $instance ): mixed {
		$post_id = $instance instanceof WP_Block ? $instance->context['postId'] ?? 0 : 0;

		return '' !== $html && is_numeric( $post_id ) && (int) $post_id > 0 ? self::add_to( $html, get_post( (int) $post_id ) ) : $html;
	}

	/**
	 * Adds the details to an excerpt.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $text Text.
	 * @return mixed
	 */
	public static function add( mixed $text ): mixed {
		return self::is_in_list() ? self::add_to( $text, get_post() ) : $text;
	}

	/**
	 * Tells whether WordPress shows an item on a page of its own or in a list, whether it is that of the page or one with a query of its own. Not in other places: a program that reads the REST API has fields for the details, and a text in the footer is not that of the item above it.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	private static function is_in_list(): bool {
		// In the text of an item only a list has other items. A page builder can send its template through the same filter, and the text of the item in there is the first.
		if ( ! self::$is_list && array() !== array_filter( self::$before_text, static fn ( array $around ): bool => Post_Type::NAME === $around['post']?->post_type ) ) {
			return false;
		}

		return in_the_loop() || true === self::$loop?->in_the_loop || ( get_the_ID() === self::$set_up && ! wp_is_rest_endpoint() );
	}

	/**
	 * Adds the details to a text of an item, unless the page has just said who sends it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed        $text Text.
	 * @param WP_Post|null $post Item.
	 * @return mixed
	 */
	private static function add_to( mixed $text, ?WP_Post $post ): mixed {
		if ( ! is_string( $text ) || null === $post || Post_Type::NAME !== $post->post_type || self::is_shown( $post->ID ) ) {
			return $text;
		}
		$lines = array_filter(
			array(
				'urgent'   => Texts::urgent( $post->ID ),
				'sender'   => Texts::sender( $post->ID ),
				'audience' => Texts::audience( $post->ID ),
				'end'      => Texts::end( $post->ID ),
				'channels' => self::is_of_the_page( $post->ID ) ? Texts::channels( $post->ID ) : '',
			)
		);
		$html  = array();
		foreach ( $lines as $name => $line ) {
			$html[] = sprintf( 'urgent' === $name ? '<strong class="%1$s">%2$s</strong>' : '<span class="%1$s">%2$s</span>', esc_attr( "intrapress-news-$name" ), esc_html( $line ) );
		}

		return array() === $html ? $text : '<p class="intrapress-news-details">' . implode( '<br>', $html ) . "</p>\n$text";
	}

	/**
	 * Tells whether the page is that of an item, and not one with the item in a list.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the item.
	 * @return bool
	 */
	private static function is_of_the_page( int $post_id ): bool {
		return is_singular() && get_queried_object_id() === $post_id;
	}

	/**
	 * Tells whether the page says who sends an item, above the text or, in the template of a single item, below it.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the item.
	 * @return bool
	 */
	private static function is_shown( int $post_id ): bool {
		if ( $post_id === self::$shown ) {
			return true;
		}
		$template = self::is_of_the_page( $post_id ) ? $GLOBALS['_wp_current_template_content'] ?? '' : '';

		$is_behind = false;

		return is_string( $template ) && str_contains( $template, 'wp:intrapress/sender' ) && self::has_sender( parse_blocks( $template ), $is_behind );
	}

	/**
	 * Tells whether the block for the sender stands behind the text among some blocks, is not hidden and does not belong to a list. One before the text has been rendered already and is noted, unless a plugin has left it out.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $blocks    Blocks as they are parsed.
	 * @param bool         $is_behind Whether the text has come already.
	 * @return bool
	 */
	private static function has_sender( array $blocks, bool &$is_behind ): bool {
		foreach ( $blocks as $block ) {
			if ( ! is_array( $block ) || 'core/query' === ( $block['blockName'] ?? '' ) || Hidden_Blocks::is_set_to_hidden( $block ) ) {
				continue;
			}
			$is_behind = $is_behind || 'core/post-content' === ( $block['blockName'] ?? '' );
			if ( ( $is_behind && 'intrapress/sender' === ( $block['blockName'] ?? '' ) ) || ( is_array( $block['innerBlocks'] ?? null ) && self::has_sender( $block['innerBlocks'], $is_behind ) ) ) {
				return true;
			}
		}

		return false;
	}
}
