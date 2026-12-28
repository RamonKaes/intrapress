<?php
/**
 * Looks for content of the intranet where outsiders can look.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use WP_Query;
use WP_REST_Request;

/**
 * Asks every public way of WordPress for words that stand only in content of the plugin.
 *
 * Not seen: other plugins and themes, `admin-ajax.php` and response times. Names of types are no
 * content: WordPress lists those of its own to visitors as well.
 */
final class Leak_Audit {

	/**
	 * Words that stand in the content and nowhere else.
	 *
	 * @var string[]
	 */
	private array $words = array();

	/**
	 * IDs of posts, with their types.
	 *
	 * @var array<int, string>
	 */
	private array $posts = array();

	/**
	 * IDs of terms, with their taxonomies.
	 *
	 * @var array<int, string>
	 */
	private array $terms = array();

	/**
	 * Adds content to all post types and taxonomies of the plugin: a word in the title or name and one in
	 * every registered field. The database is written to directly, since a field can refuse a word.
	 *
	 * @param int $author ID of the author.
	 */
	public function __construct( int $author ) {
		global $wpdb;
		Locations::restore_fields();
		Departments::restore_fields();
		foreach ( self::types( get_taxonomies() ) as $taxonomy ) {
			$term_id                 = wp_insert_term( $this->word( $taxonomy ), $taxonomy, array( 'description' => $this->word( $taxonomy ) ) )['term_id'];
			$this->terms[ $term_id ] = $taxonomy;
			foreach ( array_keys( get_registered_meta_keys( 'term', $taxonomy ) ) as $key ) {
				$wpdb->insert(
					$wpdb->termmeta,
					array(
						'term_id'    => $term_id,
						'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
						'meta_value' => $this->word( $taxonomy ), // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
					)
				);
			}
		}
		foreach ( self::types( get_post_types() ) as $type ) {
			foreach ( array( 'publish', 'draft', 'trash' ) as $status ) {
				$post_id = wp_insert_post(
					array(
						'post_type'    => $type,
						'post_status'  => $status,
						'post_title'   => $this->word( $type ),
						'post_content' => $this->word( $type ),
						'post_excerpt' => $this->word( $type ),
						'post_author'  => $author,
					)
				);
				foreach ( array_keys( get_registered_meta_keys( 'post', $type ) ) as $key ) {
					$wpdb->insert(
						$wpdb->postmeta,
						array(
							'post_id'    => $post_id,
							'meta_key'   => $key, // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
							'meta_value' => $this->word( $type ), // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
						)
					);
				}
				foreach ( $this->terms as $term_id => $taxonomy ) {
					if ( is_object_in_taxonomy( $type, $taxonomy ) ) {
						wp_set_object_terms( $post_id, array( $term_id ), $taxonomy );
					}
				}
				$this->posts[ $post_id ] = $type;
				$revision                = wp_save_post_revision( $post_id );
				if ( is_int( $revision ) ) {
					$this->posts[ $revision ] = $type;
				}
			}
		}
		wp_cache_flush();
	}

	/**
	 * Returns the types of the plugin.
	 *
	 * @param string[] $types All types.
	 * @return string[]
	 */
	private static function types( array $types ): array {
		return array_values( array_filter( $types, static fn ( string $type ): bool => str_starts_with( $type, 'intrapress_' ) ) );
	}

	/**
	 * Makes a new word.
	 *
	 * @param string $type Type it stands in.
	 * @return string
	 */
	private function word( string $type ): string {
		$this->words[] = 'leak' . substr( md5( $type . count( $this->words ) ), 0, 12 ) . 'leak';

		return end( $this->words );
	}

	/**
	 * Tells whether an answer has one of the words.
	 *
	 * @param mixed $answer Answer.
	 * @return bool
	 */
	private function has_word( mixed $answer ): bool {
		return 1 === preg_match( '/' . implode( '|', $this->words ) . '/i', (string) wp_json_encode( $answer, JSON_PARTIAL_OUTPUT_ON_ERROR ) );
	}

	/**
	 * Returns everything there is content of.
	 *
	 * @return int
	 */
	public function size(): int {
		return count( $this->words );
	}

	/**
	 * Finds the ways on which the current user gets content of the plugin.
	 *
	 * @param callable(string): void $go_to Opens an address of the front end, as `WP_UnitTestCase::go_to()`.
	 * @return string[]
	 */
	public function leaks( callable $go_to ): array {
		// Nothing asks another server.
		$offline = static fn (): array => array(
			'response' => array( 'code' => 404 ),
			'body'     => '',
		);
		add_filter( 'pre_http_request', $offline );
		$found   = array_merge( $this->front_end( $go_to ), $this->rest(), $this->sitemaps(), $this->links(), $this->blocks() );
		remove_filter( 'pre_http_request', $offline );
		sort( $found );

		return array_values( array_unique( $found ) );
	}

	/**
	 * Asks the front end, with the feeds: they show what the main query finds.
	 *
	 * @param callable(string): void $go_to Opens an address.
	 * @return string[]
	 */
	private function front_end( callable $go_to ): array {
		$found   = array();
		$queries = array();
		foreach ( $this->posts as $post_id => $type ) {
			$name                                  = get_post_field( 'post_name', $post_id );
			$queries[ "$type by ID" ][]            = "?p=$post_id";
			$queries[ "$type by ID and type" ][]   = "?p=$post_id&post_type=$type";
			$queries[ "$type by page ID" ][]       = "?page_id=$post_id";
			$queries[ "$type by attachment ID" ][] = "?attachment_id=$post_id";
			$queries[ "$type by preview" ][]       = "?p=$post_id&post_type=$type&preview=true";
			$queries[ "$type by name" ][]          = "?name=$name";
			$queries[ "$type by name and type" ][] = "?name=$name&post_type=$type";
			$queries[ "$type by variable" ][]      = "?$type=$name";
			$queries[ "$type by path" ][]          = "?pagename=$name";
			$queries[ "$type in the archive" ][]   = "?post_type=$type";
			$queries[ "$type in the feed" ][]      = "?feed=rss2&post_type=$type";
			$queries[ "$type by embed" ][]         = "?p=$post_id&post_type=$type&embed=true";
			$queries[ "$type by author" ][]        = '?author=' . get_post_field( 'post_author', $post_id );
		}
		foreach ( $this->terms as $term_id => $taxonomy ) {
			$slug                                 = get_term_field( 'slug', $term_id );
			$slug                                 = is_string( $slug ) ? $slug : 'gone';
			$queries[ "$taxonomy by taxonomy" ][] = "?taxonomy=$taxonomy&term=$slug";
			$queries[ "$taxonomy by variable" ][] = "?$taxonomy=$slug";
			$queries[ "$taxonomy by ID" ][]       = "?cat=$term_id";
			$queries[ "$taxonomy by tag" ][]      = "?tag_id=$term_id";
		}
		foreach ( $this->words as $word ) {
			$queries['search'][]             = "?s=$word";
			$queries['search in the feed'][] = "?feed=rss2&s=$word";
			foreach ( array_unique( $this->posts ) as $type ) {
				$queries[ "search in $type" ][] = "?s=$word&post_type=$type";
			}
		}
		foreach ( $queries as $way => $addresses ) {
			foreach ( array_unique( $addresses ) as $address ) {
				$go_to( home_url( "/$address" ) );
				// The test suite hands the variables to WordPress as code does, which may ask for any type. Here
				// they have to come from the address only.
				$GLOBALS['wp']->extra_query_vars = array();
				$GLOBALS['wp_the_query']         = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As for a new request.
				$GLOBALS['wp_query']             = $GLOBALS['wp_the_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As for a new request.
				$GLOBALS['wp']->main();
				$query = $GLOBALS['wp_query'];
				// The title of a search repeats what was searched.
				if ( $this->has_word( array( $query->posts, $query->get_queried_object(), $query->is_search() ? '' : wp_get_document_title() ) ) ) {
					$found[] = "front end: $way";
				}
			}
		}

		return $found;
	}

	/**
	 * Asks every route of the REST API that reads, whoever registered it, with each ID and each word. A
	 * number of hits is a leak as well.
	 *
	 * @return string[]
	 */
	private function rest(): array {
		$found  = array();
		$server = rest_get_server();
		$ids    = array( ...array_keys( $this->posts ), ...array_keys( $this->terms ) );
		foreach ( $server->get_routes() as $route => $handlers ) {
			$reads = array_filter( $handlers, static fn ( array $handler ): bool => ! empty( $handler['methods']['GET'] ) );
			if ( array() === $reads ) {
				continue;
			}
			$paths = array( $route => array() );
			if ( str_contains( $route, '(?P<' ) ) {
				$paths = array();
				foreach ( $ids as $id ) {
					// The numbers in the path are the ID, and that of its parent for a revision.
					$parent = wp_get_post_parent_id( $id );
					$path   = (string) preg_replace( '/\(\?P<parent>\[\\\\d\]\+\)/', (string) ( $parent ? $parent : $id ), $route );
					$path   = (string) preg_replace( '/\(\?P<\w+>\[\\\\d\]\+\)/', (string) $id, $path );
					if ( ! str_contains( $path, '(' ) ) {
						$paths[ $path ] = array();
					}
				}
			}
			foreach ( array_keys( $paths ) as $path ) {
				$asked = array( array() );
				if ( ! str_contains( $route, '(' ) && isset( reset( $reads )['args']['search'] ) ) {
					foreach ( $this->words as $word ) {
						$asked[] = array( 'search' => $word );
					}
				}
				if ( str_contains( $route, '/oembed/' ) ) {
					foreach ( array_keys( $this->posts ) as $id ) {
						$asked[] = array( 'url' => home_url( "/?p=$id" ) );
					}
				}
				if ( str_ends_with( $route, '/search' ) ) {
					foreach ( $this->words as $word ) {
						$asked[] = array(
							'search' => $word,
							'type'   => 'term',
						);
					}
				}
				foreach ( $asked as $parameters ) {
					$request = new WP_REST_Request( 'GET', $path );
					$request->set_query_params( $parameters );
					$response = $server->dispatch( $request );
					$total    = isset( $parameters['search'] ) ? (int) ( $response->get_headers()['X-WP-Total'] ?? 0 ) : 0;
					// The answer can repeat what was asked.
					$answer = isset( $parameters['search'] ) && $response->is_error() ? '' : $response->get_data();
					if ( $total > 0 || $this->has_word( $answer ) ) {
						$found[] = "REST API: $route";
					}
				}
			}
		}

		return $found;
	}

	/**
	 * Asks the sitemaps. Their addresses have IDs and slugs, so any of a type of the plugin counts.
	 *
	 * @return string[]
	 */
	private function sitemaps(): array {
		$found = array();
		foreach ( wp_get_sitemap_providers() as $name => $provider ) {
			foreach ( array_keys( $provider->get_object_subtypes() ) as $subtype ) {
				if ( str_starts_with( (string) $subtype, 'intrapress_' ) && array() !== $provider->get_url_list( 1, (string) $subtype ) ) {
					$found[] = "sitemap: $name, $subtype";
				}
			}
		}

		return $found;
	}

	/**
	 * Asks the search for links in the editor, and the rights WordPress has for a single object.
	 *
	 * @return string[]
	 */
	private function links(): array {
		$found = array();
		if ( ! class_exists( \_WP_Editors::class, false ) ) {
			require_once ABSPATH . WPINC . '/class-wp-editor.php';
		}
		foreach ( $this->words as $word ) {
			if ( current_user_can( 'edit_posts' ) && $this->has_word( \_WP_Editors::wp_link_query( array( 's' => $word ) ) ) ) {
				$found[] = 'links of the editor';
			}
		}

		return $found;
	}

	/**
	 * Shows every block that takes the name of a taxonomy or post type, as a post with it would. Users who may
	 * write posts can name any, and the REST API shows them such a block without a post.
	 *
	 * @return string[]
	 */
	private function blocks(): array {
		$blocks = array();
		foreach ( \WP_Block_Type_Registry::get_instance()->get_all_registered() as $name => $block ) {
			foreach ( array(
				'taxonomy' => $this->terms,
				'postType' => $this->posts,
			) as $attribute => $types ) {
				// Without a name WordPress may take that for all of them.
				foreach ( isset( $block->attributes[ $attribute ] ) ? array( ...array_unique( $types ), '', null, array() ) : array() as $type ) {
					$blocks[ $name ][] = $this->block(
						$name,
						array(
							$attribute       => $type,
							'showEmpty'      => true,
							'showPostCounts' => true,
						)
					);
				}
			}
		}
		$query = array(
			'hideEmpty' => false,
			'perPage'   => 100,
			'inherit'   => false,
			'order'     => 'asc',
			'orderBy'   => 'name',
			'include'   => array(),
		);
		$asked = array_map( static fn ( mixed $type ): array => array( 'taxonomy' => $type ) + $query, array( ...array_unique( $this->terms ), '', null, false, 0 ) );
		// No name at all, a page of a term that is none, and a list of IDs, with which WordPress takes no name for one as well.
		array_push( $asked, $query, array( 'inherit' => true ) + $query, array( 'taxonomy' => array(), 'include' => array_keys( $this->terms ) ) + $query, array( 'include' => array_keys( $this->terms ) ) + $query ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query per item.
		foreach ( $asked as $query ) {
			$blocks['core/terms-query'][] = $this->block( 'core/terms-query', array( 'termQuery' => $query ), $this->block( 'core/term-template', array(), $this->block( 'core/term-name' ) . $this->block( 'core/term-description' ) ) );
		}
		foreach ( array_unique( $this->posts ) as $type ) {
			$query = array(
				'postType' => $type,
				'inherit'  => false,
				'order'    => 'asc',
				'orderBy'  => 'title',
				'perPage'  => 100,
			);

			$blocks['core/query'][] = $this->block( 'core/query', array( 'query' => $query ), $this->block( 'core/post-template', array(), $this->block( 'core/post-title' ) . $this->block( 'core/post-content' ) ) );
		}
		$found = array();
		// WordPress 6.7 warns about a taxonomy it does not know, but shows the block.
		set_error_handler( static fn (): bool => true, E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- Restored below.
		foreach ( $blocks as $name => $texts ) {
			if ( $this->has_word( do_blocks( implode( '', $texts ) ) ) ) {
				$found[] = "block: $name";
			}
		}
		restore_error_handler();

		return $found;
	}

	/**
	 * Returns a block as it stands in a post.
	 *
	 * @param string               $name       Name.
	 * @param array<string, mixed> $attributes Attributes.
	 * @param string               $inner      Blocks in it.
	 * @return string
	 */
	private function block( string $name, array $attributes = array(), string $inner = '' ): string {
		return sprintf( '<!-- wp:%1$s %2$s -->%3$s<!-- /wp:%1$s -->', $name, (string) wp_json_encode( (object) $attributes ), $inner );
	}

	/**
	 * Asks XML-RPC, which has its own login.
	 *
	 * @param string $login    Username.
	 * @param string $password Password.
	 * @return string[]
	 */
	public function xmlrpc( string $login, string $password ): array {
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		$server = new \wp_xmlrpc_server();
		$found  = array();
		// WordPress warns about a post without an author, but answers.
		set_error_handler( static fn (): bool => true, E_WARNING ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- Restored below.
		foreach ( $this->posts as $post_id => $type ) {
			$ways = array(
				'wp.getPost'                => $server->wp_getPost( array( 1, $login, $password, $post_id ) ),
				'wp.getPosts'               => $server->wp_getPosts( array( 1, $login, $password, array( 'post_type' => $type ) ) ),
				'wp.getRevisions'           => $server->wp_getRevisions( array( 1, $login, $password, $post_id ) ),
				'wp.getPage'                => $server->wp_getPage( array( 1, $post_id, $login, $password ) ),
				'metaWeblog.getPost'        => $server->mw_getPost( array( $post_id, $login, $password ) ),
				'mt.getPostCategories'      => $server->mt_getPostCategories( array( $post_id, $login, $password ) ),
				'blogger.getPost'           => $server->blogger_getPost( array( 1, $post_id, $login, $password ) ),
				'metaWeblog.getRecentPosts' => $server->mw_getRecentPosts( array( 1, $login, $password, 100 ) ),
			);
			foreach ( $ways as $way => $answer ) {
				if ( $this->has_word( $answer ) ) {
					$found[] = "XML-RPC: $way";
				}
			}
			$server->error = null;
		}
		foreach ( $this->terms as $term_id => $taxonomy ) {
			$ways = array(
				'wp.getTerm'  => $server->wp_getTerm( array( 1, $login, $password, $taxonomy, $term_id ) ),
				'wp.getTerms' => $server->wp_getTerms( array( 1, $login, $password, $taxonomy ) ),
			);
			foreach ( $ways as $way => $answer ) {
				if ( $this->has_word( $answer ) ) {
					$found[] = "XML-RPC: $way";
				}
			}
			$server->error = null;
		}
		restore_error_handler();
		sort( $found );

		return array_values( array_unique( $found ) );
	}
}
