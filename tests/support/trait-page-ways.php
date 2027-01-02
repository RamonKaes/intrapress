<?php
/**
 * Ways through the front end.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use Closure;
use IntraPress\Audience\Audiences;
use IntraPress\Info_Pages\Post_Type as Info_Pages;
use IntraPress\News\Channels;
use IntraPress\News\Post_Type;
use IntraPress\News\Section;
use IntraPress\News\Sections;
use WP;
use WP_Query;

/**
 * Opens pages, feeds, blocks and template tags.
 *
 * A part of `Ways`.
 */
trait Page_Ways {

	/**
	 * Opens an address of the front end, without emptying the object cache: what is kept for somebody else must not come out.
	 *
	 * @param string $address Address with everything after the host.
	 */
	private static function open( string $address ): void {
		$url                       = wp_parse_url( home_url( $address ) );
		$_POST                     = array();
		$_GET                      = array();
		$_SERVER['REQUEST_URI']    = ( $url['path'] ?? '/' ) . ( isset( $url['query'] ) ? "?{$url['query']}" : '' );
		$_SERVER['REQUEST_METHOD'] = 'GET';
		parse_str( $url['query'] ?? '', $_GET ); // phpcs:ignore WordPress.Security -- As in a request.
		$_REQUEST = $_GET; // phpcs:ignore WordPress.Security -- As in a request.
		foreach ( array( 'query_string', 'id', 'postdata', 'authordata', 'day', 'currentmonth', 'page', 'pages', 'multipage', 'more', 'numpages', 'pagenow', 'current_screen', 'post', 'comment', 'monthnum', 'year' ) as $name ) {
			unset( $GLOBALS[ $name ] );
		}
		$known                            = $GLOBALS['wp']->public_query_vars;
		$GLOBALS['wp_the_query']          = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As for a new request.
		$GLOBALS['wp_query']              = $GLOBALS['wp_the_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As for a new request.
		$GLOBALS['wp']                    = new WP(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As for a new request.
		$GLOBALS['wp']->public_query_vars = $known;
		_cleanup_query_vars();
		$GLOBALS['wp']->main();
	}

	/**
	 * Returns a block as it stands in a post.
	 *
	 * @param string               $name       Name.
	 * @param array<string, mixed> $attributes Attributes.
	 * @param string               $inner      Blocks in it.
	 * @return string
	 */
	public static function block( string $name, array $attributes = array(), string $inner = '' ): string {
		return sprintf( '<!-- wp:%1$s %2$s -->%3$s<!-- /wp:%1$s -->', $name, (string) wp_json_encode( (object) $attributes ), $inner );
	}

	/**
	 * Shows a page as a theme with all blocks and classic template tags would.
	 *
	 * @param string $address Address.
	 * @return string
	 */
	private function page( string $address ): string {
		$headers = array();
		$note    = static function ( array $sent ) use ( &$headers ): array {
			$headers = $sent;
			return $sent;
		};
		add_filter( 'wp_headers', $note, PHP_INT_MAX );
		try {
			self::open( $address );
		} finally {
			remove_filter( 'wp_headers', $note, PHP_INT_MAX );
		}
		$query = $GLOBALS['wp_query'];
		$parts = array(
			$headers,
			array( is_404(), $query->post_count, $query->found_posts, $query->max_num_pages, wp_list_pluck( $query->posts, 'post_title' ), $query->get_queried_object_id() ),
		);
		if ( is_feed() ) {
			// `do_feed()` loads each file only once.
			$name = get_query_var( 'feed' );
			$name = in_array( $name, array( '', 'feed', 'comments-rss2' ), true ) ? 'rss2' : str_replace( 'comments-', '', $name );
			ob_start();
			load_template( ABSPATH . WPINC . "/feed-$name" . ( is_comment_feed() ? '-comments' : '' ) . '.php', false );
			return wp_json_encode( $parts ) . ob_get_clean();
		}
		remove_action( 'template_redirect', array( $GLOBALS['wp_sitemaps'] ?? null, 'render_sitemaps' ) );
		do_action( 'template_redirect' );
		ob_start();
		if ( is_embed() ) {
			load_template( (string) get_embed_template(), false );
			return wp_json_encode( $parts ) . ob_get_clean();
		}
		wp_head();
		$head = (string) ob_get_clean();
		// Scripts and styles are the same for everybody.
		$head    = (string) preg_replace( '#<(style|script)\b.*?</\1>#s', '', $head );
		$parts[] = array( $head, wp_get_document_title(), get_body_class(), wp_get_shortlink(), get_the_archive_title(), get_the_archive_description() );
		ob_start();
		if ( have_posts() ) {
			while ( have_posts() ) {
				the_post();
				the_title();
				the_permalink();
				the_content();
				the_taxonomies();
				the_author_posts();
				echo esc_html( implode( ' ', get_post_class() ) );
				comments_number();
				if ( is_singular() ) {
					// phpcs:ignore WordPress.Security.EscapeOutput -- Read by the test.
					echo get_the_post_navigation(), get_previous_post_link(), get_next_post_link(), null === get_post_parent() ? '' : get_the_title( get_post_parent() );
					previous_image_link();
					next_image_link();
				}
			}
		}
		the_posts_pagination();
		$parts[] = ob_get_clean();
		rewind_posts();
		$template = self::block( 'core/breadcrumbs' )
			. self::block( 'core/query', array( 'query' => array( 'inherit' => true ) ), self::block( 'core/post-template', array(), self::block( 'core/post-title' ) . self::block( 'core/post-excerpt' ) ) . self::block( 'core/query-pagination', array(), self::block( 'core/query-pagination-numbers' ) ) . self::block( 'core/query-total' ) )
			. self::block( 'core/post-navigation-link', array( 'type' => 'previous', 'showTitle' => true ) ) . self::block( 'core/post-navigation-link', array( 'showTitle' => true ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			. self::block( 'core/comments', array(), self::block( 'core/comments-title' ) . self::block( 'core/comment-template', array(), self::block( 'core/comment-content' ) ) );
		if ( Info_Pages::NAME === $this->secret->type ) {
			$template .= self::block( 'intrapress/info-pages' ) . self::block( 'intrapress/info-pages', array( 'area' => 'own' ) ) . self::block( 'intrapress/breadcrumbs' );
		}
		$parts[] = do_blocks( $template );

		return (string) wp_json_encode( $parts, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
	}

	/**
	 * Returns the start of the addresses of the type, also if its module is switched off.
	 *
	 * @return string
	 */
	private function base(): string {
		return match ( $this->secret->type ) {
			Post_Type::NAME  => Post_Type::SLUG,
			Info_Pages::NAME => Info_Pages::SLUG,
			default          => $this->secret->type,
		};
	}

	/**
	 * Returns the addresses of the front end.
	 *
	 * @return array<string, Closure>
	 */
	protected function pages(): array {
		$type      = $this->secret->type;
		$words     = $this->secret->words;
		$base      = $this->base();
		$addresses = array(
			'home'                 => '/',
			'archive'              => "/?post_type=$type",
			'archive, page 2'      => "/?post_type=$type&paged=2",
			'any type'             => '/?post_type=any&s=leak',
			'search'               => "/?s={$words['title']}",
			'search for the text'  => "/?s={$words['text']}&post_type=$type",
			'search for the start' => '/?s=leak',
			'search for the file'  => "/?s={$words['file_title']}&post_type=attachment",
			'search in the feed'   => "/?feed=rss2&s={$words['title']}",
			'year'                 => "/?year=2024&post_type=$type",
			'month'                => "/?m=202403&post_type=$type",
			'day'                  => "/?year=2024&monthnum=3&day=15&post_type=$type",
			'author'               => "/?author={$this->secret->author}",
			'author with type'     => "/?author={$this->secret->author}&post_type=$type",
			'feed'                 => "/?feed=rss2&post_type=$type",
			'feed as Atom'         => "/?feed=atom&post_type=$type",
			'feed of the site'     => '/?feed=rss2',
			'comment feed'         => '/?feed=comments-rss2',
			'comment feed, Atom'   => '/?feed=comments-atom',
			'by slug'              => "/?name={$words['slug']}&post_type=$type",
			'by variable'          => "/?$type={$words['slug']}",
			'by slug alone'        => "/?name={$words['slug']}",
			'by the start of it'   => '/?name=' . substr( $words['slug'], 0, 8 ),
			'by path'              => "/?pagename={$words['slug']}",
			'by old slug'          => "/?name={$words['old_slug']}&post_type=$type",
			'by old slug alone'    => "/?name={$words['old_slug']}",
			'pretty'               => "/$base/{$words['slug']}/",
			'pretty, start'        => "/$base/" . substr( $words['slug'], 0, 8 ) . '/',
			'pretty, no type'      => "/{$words['slug']}/",
			'pretty, embed'        => "/$base/{$words['slug']}/embed/",
			'pretty, feed'         => "/$base/{$words['slug']}/feed/",
			'pretty, attachment'   => "/{$words['file_slug']}/",
			'pretty, with a day'   => "/2024/03/15/{$words['slug']}/",
			'pretty, wrong day'    => "/2024/03/15/$base/{$words['slug']}/",
			'pretty, old slug'     => "/$base/{$words['old_slug']}/",
			'pretty, trackback'    => "/$base/{$words['slug']}/trackback/",
			'pretty, page 2'       => "/$base/{$words['slug']}/2/",
			'pretty, file of it'   => "/$base/{$words['slug']}/{$words['file_slug']}/",
			'pretty, archive'      => "/$base/",
			'pretty, month'        => '/2024/03/',
			'pretty, author'       => '/author/author/',
			'pretty, sitemap'      => "/wp-sitemap-posts-$type-1.xml",
			'a visible one'        => "/?p={$this->visible}&post_type=$type",
			'the page with blocks' => "/?page_id={$this->page}",
		);
		foreach ( get_object_taxonomies( $type, 'objects' ) as $taxonomy ) {
			if ( $taxonomy->public ) {
				$addresses[ "term of $taxonomy->name" ] = "/?$taxonomy->query_var=common";
			}
		}
		foreach ( Secret::posts() as $id ) {
			$addresses += array(
				"$id by ID"             => "/?p=$id",
				"$id by ID and type"    => "/?p=$id&post_type=$type",
				"$id by page ID"        => "/?page_id=$id",
				"$id by attachment ID"  => "/?attachment_id=$id",
				"$id by preview"        => "/?p=$id&post_type=$type&preview=true",
				"$id by embed"          => "/?p=$id&post_type=$type&embed=true",
				"$id by comment feed"   => "/?feed=rss2&p=$id&post_type=$type",
				"$id by other comments" => "/?feed=comments-rss2&p=$id",
			);
		}

		return array_map( fn ( string $address ): Closure => fn (): string => $this->page( $address ), $addresses );
	}

	/**
	 * Returns the same addresses for a site with pretty permalinks. The test switches them on.
	 *
	 * @return array<string, Closure>
	 */
	protected function pretty_pages(): array {
		return $this->pages();
	}

	/**
	 * Returns what themes and blocks show on any page.
	 *
	 * @return array<string, Closure>
	 */
	protected function parts(): array {
		$type    = $this->secret->type;
		$content = Secret::CONTENT;
		$area    = $this->secret->sender;
		$visible = $this->visible;
		// WordPress 7.2 numbers the colors of a block only if it stands in another one here.
		$styles = array(
			'layout' => array( 'type' => 'flex' ),
			'style'  => array( 'elements' => array( 'link' => array( 'color' => array( 'text' => '#fedcba' ) ) ) ),
		);
		$group  = self::block( 'core/group', $styles, '<div class="wp-block-group">' . self::block( 'core/group', $styles, '<div class="wp-block-group"></div>' ) . '</div>' );
		$blocks = array(
			'latest comments' => self::block( 'core/latest-comments', array( 'displayExcerpt' => true ) ),
			'gallery'         => '[gallery id="' . Secret::CONTENT . '"][gallery ids="' . Secret::ATTACHMENT . '"][playlist id="' . Secret::CONTENT . '"]',
			'archives'        => self::block( 'core/archives', array( 'showPostCounts' => true ) ),
			'calendar'        => self::block( 'core/calendar', array( 'month' => 3, 'year' => 2024 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'latest posts'    => self::block( 'core/latest-posts' ),
			'query'           => self::block( 'core/query', array( 'query' => array( 'postType' => $type, 'perPage' => 3, 'inherit' => false ) ), self::block( 'core/post-template', array(), self::block( 'core/post-title', array( 'isLink' => true ) ) . self::block( 'core/post-content' ) ) . self::block( 'core/query-pagination', array(), self::block( 'core/query-pagination-numbers' ) . self::block( 'core/query-pagination-next' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
			'navigation link' => self::block( 'core/navigation', array(), self::block( 'core/navigation-link', array( 'id' => Secret::CONTENT, 'type' => $type, 'kind' => 'post-type', 'url' => home_url( '/?p=' . Secret::CONTENT ) ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
			'link by name'    => self::block( 'core/navigation', array(), implode( '', array_map( fn ( string $name ): string => self::block( $name, array( 'id' => Secret::CONTENT, 'type' => $type, 'kind' => 'post-type', 'label' => $this->secret->words['title'], 'url' => home_url( "/?$type={$this->secret->words['slug']}" ) ) ), array( 'core/navigation-link', 'core/navigation-submenu' ) ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
			// An older block has no kind, and whoever writes one by hand can say anything.
			'links by ID'     => self::block( 'core/navigation', array(), implode( '', array_map( static fn ( array $link ): string => self::block( 'core/navigation-link', $link + array( 'id' => Secret::CONTENT, 'label' => 'Link', 'url' => '#' ) ), array( array(), array( 'type' => $type ), array( 'kind' => 'custom', 'type' => $type ), array( 'kind' => 'custom' ), array( 'kind' => 'post-type', 'type' => 'category' ), array( 'kind' => 'taxonomy', 'type' => 'page' ), array( 'kind' => 'taxonomy' ), array( 'type' => 'tag' ) ) ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
			// What stands in a link counts the fields and the styles of the page, also if the link is left out.
			'blocks in links' => implode( '', array_map( static fn ( array $link ): string => self::block( 'core/navigation-link', $link + array( 'id' => Secret::CONTENT, 'label' => 'Link', 'url' => '#' ), self::block( 'core/search' ) . $group ), array( array(), array( 'kind' => 'post-type', 'type' => $type ), array( 'kind' => 'custom' ) ) ) ) . self::block( 'core/search' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
			'navigation'      => self::block( 'core/navigation', array( 'ref' => Secret::CONTENT ) ),
			// WordPress reads the values of a block in another one earlier, and asks fewer hooks about some.
			'nested menu'     => self::block( 'core/group', array(), self::block( 'core/navigation', array( 'ref' => Secret::CONTENT ), self::block( 'core/navigation-link', array( 'label' => 'Link', 'url' => '#' ) ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
			'nested blocks'   => self::block( 'core/widget-group', array(), implode( '', array_map( static fn ( array $block ): string => self::block( $block[0], array( $block[1] => $block[2] ), $block[3] ?? '' ), array( array( 'core/navigation', 'ref', Secret::CONTENT ), array( 'core/navigation', 'navigationMenuId', Secret::CONTENT ), array( 'core/block', 'ref', Secret::CONTENT ), array( 'core/image', 'id', Secret::ATTACHMENT, '<figure class="wp-block-image"><img class="wp-image-' . Secret::ATTACHMENT . '"/></figure>' ), array( 'core/video', 'id', Secret::ATTACHMENT, '<figure><video src="x.mp4"></video></figure>' ) ) ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
			'reusable block'  => self::block( 'core/block', array( 'ref' => Secret::CONTENT ) ),
			'image'           => self::block( 'core/image', array( 'id' => Secret::ATTACHMENT ), '<figure class="wp-block-image"><img class="wp-image-' . Secret::ATTACHMENT . '"/></figure>' ),
			'video'           => self::block( 'core/video', array( 'id' => Secret::ATTACHMENT ), '<figure><video src="x.mp4"></video></figure>' ),
			'cover'           => self::block( 'core/cover', array( 'id' => Secret::ATTACHMENT, 'url' => '#' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		);
		foreach ( get_object_taxonomies( $type, 'objects' ) as $taxonomy ) {
			// Whoever writes a block by hand can name any taxonomy.
			$blocks[ "lists of $taxonomy->name" ] = self::block( 'core/tag-cloud', array( 'taxonomy' => $taxonomy->name, 'showTagCounts' => true ) ) . self::block( 'core/categories', array( 'taxonomy' => $taxonomy->name, 'showPostCounts' => true, 'showEmpty' => true ) ) . self::block( 'core/categories', array( 'taxonomy' => $taxonomy->name, 'displayAsDropdown' => true ) ) . self::block( 'core/terms-query', array( 'termQuery' => array( 'taxonomy' => $taxonomy->name, 'perPage' => 50, 'hideEmpty' => false ) ), self::block( 'core/term-template', array(), self::block( 'core/term-name' ) . self::block( 'core/term-count' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
		}
		$parts = array_map( static fn ( string $block ): Closure => static fn (): string => apply_filters( 'the_content', $block ), $blocks );
		// Somebody shows the news of an area on a page they do not see. It would tell which area that page has.
		$parts['change: news of the area'] = static function () use ( $area ): string {
			$user = get_current_user_id();
			wp_set_current_user( 0 );
			$item = wp_insert_post( array( 'post_type' => Post_Type::NAME, 'post_status' => 'publish', 'post_title' => 'Of that area', 'post_date' => '2024-05-03 12:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
			Notices::force( Notices::send_as( $item, $area ), 'organization' );
			wp_set_current_user( $user );
			$GLOBALS['post'] = get_post( Secret::CONTENT ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
			return do_blocks( self::block( 'core/query', array( 'query' => array( 'postType' => Post_Type::NAME, 'perPage' => 3, 'inherit' => false, 'section' => Section::Area->value ) ), self::block( 'core/post-template', array(), self::block( 'core/post-title' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One list.
		};
		foreach ( Post_Type::NAME === $type ? Section::cases() : array() as $section ) {
			$query = array( 'postType' => $type, 'perPage' => 3, 'inherit' => false, 'section' => $section->value, 'channels' => array( 'terms' => get_terms( array( 'taxonomy' => Channels::NAME, 'hide_empty' => false, 'fields' => 'ids' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
			$inner = array( 'intrapress/news-urgent', 'core/post-title', 'core/post-content', 'intrapress/sender', 'intrapress/audience', 'intrapress/news-end', 'intrapress/news-channels' );
			$block = self::block( 'core/query', array( 'query' => $query ), self::block( 'core/post-template', array(), implode( '', array_map( array( self::class, 'block' ), $inner ) ) ) . self::block( 'core/query-pagination', array(), self::block( 'core/query-pagination-numbers' ) ) );

			// An area is that of the page around the list.
			$change = Section::Area === $section ? 'change: ' : '';
			$stand  = static function () use ( $section, $visible, $area ): void {
				Sections::forget();
				if ( Section::Area === $section ) {
					Notices::send_as( $visible, $area );
					$GLOBALS['post'] = get_post( $visible ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
				}
			};

			$parts[ "{$change}section $section->value" ]   = static function () use ( $block, $stand ): string {
				$stand();
				return apply_filters( 'the_content', $block );
			};
			$parts[ "{$change}shortcode $section->value" ] = static function () use ( $section, $stand ): string {
				$stand();
				return apply_filters( 'the_content', "[intrapress_news section='$section->value' channel='" . implode( get_terms( array( 'taxonomy' => Channels::NAME, 'hide_empty' => false, 'fields' => 'ids' ) ) ) . "']" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			};
		}

		return $parts + array(
			'calendar of the type'  => static function () use ( $type ): string {
				$GLOBALS['m'] = '202403'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As an archive sets it.
				$html         = (string) get_calendar( array( 'post_type' => $type, 'display' => false ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
				unset( $GLOBALS['m'] );
				return $html;
			},
			'archives of the type'  => static fn (): string => implode( '', array_map( static fn ( string $by ): string => (string) wp_get_archives( array( 'post_type' => $type, 'type' => $by, 'echo' => false, 'show_post_count' => true ) ), array( 'monthly', 'yearly', 'daily', 'weekly', 'postbypost', 'alpha' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'menu'                  => static fn (): string => (string) wp_nav_menu( array( 'menu' => 'Ways', 'echo' => false, 'fallback_cb' => false ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'title and link'        => static fn (): array => array_map( static fn ( int $id ): array => array( get_the_title( $id ), str_replace( home_url( "/?p=$id" ), '', (string) get_permalink( $id ) ), get_the_excerpt( $id ), comments_open( $id ), pings_open( $id ), is_post_publicly_viewable( $id ), get_edit_post_link( $id ), str_replace( home_url( "/?p=$id" ), '', wp_get_attachment_link( $id ) ) ), Secret::posts() ),
			'rights'                => static fn (): array => array_map( static fn ( int $id ): array => array_map( static fn ( string $cap ): bool => current_user_can( $cap, $id ), array( 'read_post', 'edit_post', 'delete_post', 'publish_post', 'edit_post_meta' ) ), Secret::posts() ),
			// WordPress reads the post of the loop where there is none with the ID.
			'bound links'           => function (): string {
				$GLOBALS['post'] = get_post( $this->page ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
				return do_blocks( implode( '', array_map( static fn ( string $field ): string => self::block( 'core/navigation-link', array( 'id' => Secret::CONTENT, 'kind' => 'custom', 'label' => 'Link', 'url' => '#own', 'metadata' => array( 'bindings' => array( 'url' => array( 'source' => 'core/post-data', 'args' => array( 'field' => $field ) ) ) ) ) ), array( 'date', 'modified', 'link' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
			},
			'image that opens'      => static function (): mixed {
				do_blocks( self::block( 'core/image', array( 'id' => Secret::ATTACHMENT, 'lightbox' => array( 'enabled' => true ) ), '<figure><img src="x.jpg"/></figure>' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
				// The state is kept for the rest of the process.
				$states = wp_interactivity_state( 'core/image' )['metadata'] ?? array();
				return end( $states );
			},
			'widgets with a file'   => static fn (): string => implode( '', array_map( static fn ( string $name ): string => get_echo( 'the_widget', array( "WP_Widget_Media_$name", array( 'attachment_id' => Secret::ATTACHMENT, 'ids' => array( Secret::ATTACHMENT ), 'link_type' => 'post', 'title' => $name ) ) ), array( 'Image', 'Audio', 'Video', 'Gallery' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'comments'              => static fn (): array => array( wp_list_pluck( get_comments(), 'comment_content' ), get_comments( array( 'count' => true ) ), get_comments( array( 'post_id' => Secret::CONTENT, 'count' => true ) ), (array) wp_count_comments(), (array) wp_count_comments( Secret::CONTENT ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'counts'                => static fn (): array => array( (array) wp_count_posts( $type ), (array) wp_count_posts( $type, 'readable' ), (array) wp_count_attachments(), count_user_posts( (int) get_post_field( 'post_author', Secret::CONTENT ), $type ) ),
			'number of an author'   => fn (): array => array( count_user_posts( $this->secret->author, $type ), count_user_posts( $this->secret->author, $type, true ), get_users( array( 'has_published_posts' => array( $type ), 'fields' => 'ID' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			// WordPress 6.7 asks no plugin about this number. It shows only that of posts.
			'number of authors'     => fn (): array => is_wp_version_compatible( '6.8' ) ? count_many_users_posts( array( $this->secret->author ), $type ) : array(),
			'last changes'          => static fn (): array => array( get_lastpostdate( 'gmt' ), get_lastpostmodified( 'gmt' ), get_lastpostmodified( 'server', $type ), get_lastcommentmodified( 'gmt' ) ),
			'terms'                 => static fn (): array => array_map( static fn ( mixed $term ): mixed => is_object( $term ) ? array( $term->name, $term->count ) : $term, (array) get_terms( array( 'hide_empty' => false, 'pad_counts' => true ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			"from address $content" => fn (): array => array_map( 'url_to_postid', array( home_url( '/?p=' . Secret::CONTENT ), home_url( "/?$type={$this->secret->words['slug']}" ), home_url( "/{$this->base()}/{$this->secret->words['slug']}/" ) ) ),
			'sitemaps'              => static function (): string {
				$xml = '';
				foreach ( wp_get_sitemap_providers() as $provider ) {
					foreach ( array( '', ...array_keys( $provider->get_object_subtypes() ) ) as $subtype ) {
						$xml .= wp_json_encode( array( $subtype, $provider->get_max_num_pages( (string) $subtype ), '' === $subtype && array() !== $provider->get_object_subtypes() ? '' : $provider->get_url_list( 1, (string) $subtype ) ) );
					}
					$xml .= wp_json_encode( $provider->get_sitemap_entries() );
				}
				return $xml;
			},
			'queries'               => static function () use ( $type ): array {
				$found = array();
				foreach ( array( $type, 'any', array( $type, 'post' ), 'attachment', 'revision', '' ) as $types ) {
					foreach ( array( array(), array( 'suppress_filters' => true ), array( 'post_status' => 'any' ), array( 'post_status' => array( 'draft', 'publish', 'inherit' ) ), array( 'fields' => 'ids' ), array( 'fields' => 'id=>parent' ), array( 'p' => Secret::CONTENT ), array( 'post__in' => Secret::posts(), 'post_status' => array( 'any', 'inherit' ) ), array( 'post_parent' => Secret::CONTENT, 'post_status' => 'any' ), array( 'no_found_rows' => true, 'posts_per_page' => 50 ), array( 'perm' => 'readable', 'post_status' => array( 'private', 'draft', 'publish' ) ) ) as $arguments ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question each.
						$query   = new WP_Query( array( 'post_type' => $types ) + $arguments );
						$found[] = array( wp_json_encode( $query->posts ?? array() ), $query->found_posts, $query->max_num_pages );
					}
				}
				return array( $found, wp_json_encode( get_posts( array( 'post_type' => $type, 'numberposts' => -1 ) ) ), wp_json_encode( get_children( Secret::CONTENT ) ), wp_json_encode( get_attached_media( 'image', Secret::CONTENT ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			},
			'change: comments'      => static fn (): array => array_map(
				static function ( int $id ): array {
					$GLOBALS['pagenow'] = 'wp-comments-post.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in a request.
					$_POST              = array( 'comment_post_ID' => $id, 'comment' => 'Hello', 'author' => 'Me', 'email' => 'me@example.org' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
					do_action( 'wp_loaded' );
					$answer = wp_handle_comment_submission( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security -- As WordPress does.
					return is_wp_error( $answer ) ? array( $answer->get_error_codes(), $answer->get_error_messages() ) : array( 'stored' );
				},
				Secret::posts()
			),
		);
	}
}
