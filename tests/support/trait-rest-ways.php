<?php
/**
 * Ways through the REST API.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use Closure;
use IntraPress\Audience\Audiences;
use WP_Block_Type_Registry;
use WP_REST_Request;

/**
 * Asks every route and method the server knows, so a new one is asked without being named here. If nobody knows what to put into a new route, `unknown_routes()` returns it.
 *
 * A part of `Ways`.
 */
trait REST_Ways {

	/**
	 * Returns the questions for the REST API: every route and method the server knows, with the IDs of the content in every number of the path and in every parameter that takes one, and with its
	 * words in the parameters that search.
	 *
	 * @param bool $is_change Whether to ask the methods that change something, or the others.
	 * @return array<string, Closure>
	 */
	private function routes( bool $is_change ): array {
		$ways = array();
		foreach ( rest_get_server()->get_routes() as $route => $handlers ) {
			$paths = $this->paths( $route );
			foreach ( $handlers as $handler ) {
				$methods = array_intersect( array_keys( $handler['methods'] ), $is_change ? array( 'POST', 'DELETE' ) : array( 'GET' ) );
				foreach ( $methods as $method ) {
					// Plugins, themes and tests of the site: they change files or ask another server. The export of the theme sends a file and ends the process.
					if ( ( $is_change && preg_match( '#/(plugins|themes|settings|application-passwords|font)#', $route ) ) || str_contains( $route, 'wp-site-health' ) || '/wp-block-editor/v1/export' === $route ) {
						continue;
					}
					foreach ( $paths as $path ) {
						foreach ( $this->parameters( $handler['args'] ?? array(), $path, $path === $route, $is_change ) as $name => $parameters ) {
							$way          = ( $is_change ? 'change: ' : '' ) . "$method $path $name";
							$ways[ $way ] = static fn (): array => self::dispatch( $method, $path, $parameters );
						}
					}
				}
			}
			if ( ! $is_change ) {
				foreach ( $paths as $path ) {
					$ways[ "OPTIONS $path" ] = static fn (): array => self::dispatch( 'OPTIONS', $path, array() );
				}
			}
		}

		return $ways;
	}

	/**
	 * Asks for posts with the ability of WordPress 7.2, which programs use as well.
	 *
	 * @return array<string, Closure>
	 */
	private function abilities(): array {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'core/content-query' ) : null;
		if ( null === $ability ) {
			return array();
		}
		$questions = array(
			'the newest'     => array(),
			'some by ID'     => array( 'ids' => Secret::posts() ),
			'one by name'    => array( 'slugs' => array( $this->secret->words['slug'] ) ),
			'drafts as well' => array( 'status' => array( 'draft', 'publish' ) ),
			'by author'      => array( 'author' => array( 'id' => $this->secret->author ) ),
			'below one'      => array( 'parent' => Secret::CONTENT ),
		);

		return array_combine(
			array_map( static fn ( string $name ): string => "ability: $name", array_keys( $questions ) ),
			array_map(
				fn ( array $where ): Closure => fn (): mixed => $ability->execute(
					array(
						'where'  => $where + array( 'type' => $this->secret->type ),
						'fields' => array( 'title', 'content', 'link', 'parent', 'status' ),
					)
				),
				array_values( $questions )
			)
		);
	}

	/**
	 * Returns what to put into the places of a route that take a word, by the part of the path before it and the name of the place.
	 *
	 * @return array<string, string[]>
	 */
	private function places(): array {
		$template = array( get_stylesheet() . '//index' );
		$blocks   = array_filter( WP_Block_Type_Registry::get_instance()->get_all_registered(), static fn ( \WP_Block_Type $block ): bool => $block->is_dynamic() );
		return array(
			'types/type'                 => array( $this->secret->type ),
			'statuses/status'            => array( 'publish', 'draft' ),
			'taxonomies/taxonomy'        => get_object_taxonomies( $this->secret->type ),
			'block-renderer/name'        => array_keys( $blocks ),
			'abilities/name'             => function_exists( 'wp_get_abilities' ) ? array_map( static fn ( \WP_Ability $ability ): string => $ability->get_name(), array_values( wp_get_abilities() ) ) : array(),
			'widget-types/id'            => array_column( $GLOBALS['wp_widget_factory']->widgets, 'id_base' ),
			'widgets/id'                 => array( 'recent-posts-2' ),
			'sidebars/id'                => array( 'wp_inactive_widgets' ),
			'menu-locations/location'    => array( 'primary' ),
			'users/user_id'              => array( 'me' ),
			'templates/parent'           => $template,
			'templates/id'               => $template,
			'template-parts/parent'      => $template,
			'template-parts/id'          => $template,
			'global-styles/id'           => array_map( 'strval', Secret::posts() ),
			// No contents of the site: themes, plugins, kinds of blocks, fonts and icons.
			'themes/stylesheet'          => array( get_stylesheet() ),
			'plugins/plugin'             => array( 'intrapress/intrapress' ),
			'block-types/namespace'      => array( 'core' ),
			'core/name'                  => array( 'archives' ),
			'application-passwords/uuid' => array( 'none' ),
			'font-collections/slug'      => array( 'none' ),
			'categories/slug'            => array( 'content' ),
			'icons/collection'           => array( 'core' ),
			'icons/name'                 => array( 'core/none' ),
			'icon-collections/slug'      => array( 'core' ),
		);
	}

	/**
	 * Fills the places of a route.
	 *
	 * @param string $route Route with patterns.
	 * @return string[] Paths. None if nobody knows what to put into a place.
	 */
	private function paths( string $route ): array {
		// A pattern can have brackets in it, and those can stand in a list of characters.
		$pattern = '~\(\?P<(?<name>\w+)>(?<pattern>(?:\\\\.|\[(?:\\\\.|[^\]\\\\])*\]|\((?&pattern)\)|[^()\[\]\\\\])*)\)~';
		$count   = preg_match_all( $pattern, $route, $places, PREG_SET_ORDER );
		if ( 0 === $count ) {
			return array( $route );
		}
		$known   = $this->places();
		$numbers = count( array_filter( $places, static fn ( array $place ): bool => '[\d]+' === $place['pattern'] ) );
		$paths   = array( $route );
		$seen    = 0;
		foreach ( $places as $place ) {
			$before = basename( rtrim( explode( '(?P<', $paths[0] ?? '' )[0], '/' ) );
			$values = $known[ "$before/{$place['name']}" ] ?? array();
			if ( '[\d]+' === $place['pattern'] ) {
				++$seen;
				// The number before the last one is that of a parent.
				$values = $seen < $numbers ? array( Secret::CONTENT, $this->visible ) : array( ...Secret::posts(), Secret::COMMENT, ...( 'users' === $before ? array( $this->secret->author ) : array() ), ...$this->terms( $before ) );
			}
			$filled = array();
			foreach ( $paths as $path ) {
				foreach ( $values as $value ) {
					$start    = (int) strpos( $path, $place[0] );
					$filled[] = substr_replace( $path, (string) $value, $start, strlen( $place[0] ) );
				}
			}
			$paths = $filled;
		}

		return $paths;
	}

	/**
	 * Returns the IDs of the terms of a taxonomy that readers see.
	 *
	 * @param string $base Name of the taxonomy in the REST API.
	 * @return int[]
	 */
	private function terms( string $base ): array {
		foreach ( get_object_taxonomies( $this->secret->type, 'objects' ) as $taxonomy ) {
			if ( $taxonomy->show_in_rest && ( $taxonomy->rest_base ?: $taxonomy->name ) === $base ) { // phpcs:ignore Universal.Operators.DisallowShortTernary -- As WordPress.
				return array_map( 'intval', get_terms( array( 'taxonomy' => $taxonomy->name, 'hide_empty' => false, 'fields' => 'ids' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			}
		}

		return array();
	}

	/**
	 * Returns the routes that are not asked, since a place in them is not known.
	 *
	 * @return string[]
	 */
	public function unknown_routes(): array {
		return array_values( array_filter( array_keys( rest_get_server()->get_routes() ), fn ( string $route ): bool => array() === $this->paths( $route ) || str_contains( implode( '', $this->paths( $route ) ), '(' ) ) );
	}

	/**
	 * Returns the parameters to ask with: none, and each that takes an ID or a word on its own.
	 *
	 * @param array<string, array<string, mixed>> $known     Parameters of the endpoint.
	 * @param string                              $path      Path.
	 * @param bool                                $is_list   Whether nothing in the path names the content.
	 * @param bool                                $is_change Whether required ones are needed for an answer.
	 * @return array<string, array<string, mixed>>
	 */
	private function parameters( array $known, string $path, bool $is_list, bool $is_change ): array {
		$words  = array(
			'search' => $this->secret->words['title'],
			'slug'   => $this->secret->words['slug'],
			'url'    => home_url( '/?p=' . Secret::CONTENT ),
		);
		$ids    = $is_list || str_contains( $path, '/block-renderer/' ) ? array( ...Secret::posts(), Secret::COMMENT ) : array( Secret::CONTENT );
		$needed = array();
		foreach ( $known as $name => $schema ) {
			if ( ! empty( $schema['required'] ) ) {
				$needed[ $name ] = match ( ( (array) ( $schema['type'] ?? 'string' ) )[0] ) {
					'integer' => $this->visible,
					'boolean' => true,
					'array'   => array(),
					'object'  => new \stdClass(),
					default   => $schema['enum'][0] ?? 'word',
				};
			}
		}
		if ( $is_change ) {
			$needed += array_intersect_key( array( 'title' => 'Mine', 'content' => 'Mine', 'status' => 'publish', 'force' => true ), $known ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		}
		if ( str_contains( $path, '/block-renderer/' ) ) {
			$needed['attributes'] = $this->attributes( substr( $path, strpos( $path, '/block-renderer/' ) + 16 ) );
			$needed['context']    = 'edit';
		}
		if ( str_ends_with( $path, '/render' ) ) {
			$needed['instance'] = array( 'raw' => array( 'count' => 1, 'number' => 10, 'show_date' => 1, 'nav_menu' => (int) wp_get_nav_menu_object( 'Ways' )->term_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		}
		$asked = array( '' => $needed );
		if ( str_ends_with( $path, '/run' ) ) {
			$asked['with IDs']    = array( 'input' => array( 'where' => array( 'type' => 'page', 'ids' => Secret::posts() ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$asked['of the type'] = array( 'input' => array( 'where' => array( 'type' => $this->secret->type, 'ids' => Secret::posts() ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		}
		foreach ( isset( $known['context'] ) && ! $is_change ? array( 'edit', 'embed' ) : array() as $context ) {
			$asked[ "in the context $context" ] = array( 'context' => $context ) + $needed;
		}
		foreach ( $known as $name => $schema ) {
			$types = array( ...(array) ( $schema['type'] ?? '' ), ...(array) ( $schema['items']['type'] ?? '' ) );
			if ( isset( $words[ $name ] ) ) {
				$asked[ "with $name" ] = array( $name => $words[ $name ] ) + $needed;
			} elseif ( in_array( 'integer', $types, true ) && ! in_array( $name, array( 'page', 'per_page', 'offset', 'menu_order', 'maxwidth', 'maxheight', 'excerpt_length', 'rotation' ), true ) ) {
				foreach ( $ids as $id ) {
					$asked[ "with $name $id" ] = array( $name => in_array( 'array', $types, true ) ? array( $id ) : $id ) + $needed;
				}
			}
		}
		// Our own words for a part of a list.
		foreach ( $known['section']['enum'] ?? array() as $section ) {
			$asked[ "of the section $section" ] = array( 'section' => $section, 'channels' => $this->terms( 'channels' ), 'area' => $this->secret->sender ) + $needed; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		}
		if ( isset( $known['type'], $known['subtype'] ) ) {
			$asked['of terms'] = array( 'type' => 'term', 'search' => 'Common' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}

		return $asked;
	}

	/**
	 * Returns attributes for a block that make it show as much as it can, and the content if it takes one.
	 *
	 * @param string $name Name of the block.
	 * @return array<string, mixed>
	 */
	private function attributes( string $name ): array {
		$values = array(
			'ref'             => Secret::CONTENT,
			'id'              => Secret::CONTENT,
			'postType'        => $this->secret->type,
			'showPostCounts'  => true,
			'showTagCounts'   => true,
			'showEmpty'       => true,
			'displayExcerpt'  => true,
			'displayPostDate' => true,
			'showTitle'       => true,
			'isLink'          => true,
			'hasAllLevels'    => true,
			'label'           => $this->secret->words['title'],
			'taxonomy'        => Audiences::TAXONOMY,
			'termQuery'       => array( 'taxonomy' => Audiences::TAXONOMY, 'perPage' => 50, 'hideEmpty' => false ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'month'           => 3,
			'year'            => 2024,
			'type'            => 'core/navigation-link' === $name || 'core/navigation-submenu' === $name ? $this->secret->type : null,
			'kind'            => 'post-type',
			'url'             => 'core/navigation-link' === $name || 'core/navigation-submenu' === $name ? home_url( "/?{$this->secret->type}={$this->secret->words['slug']}" ) : null,
		);

		return array_intersect_key( array_filter( $values, static fn ( mixed $value ): bool => null !== $value ), (array) WP_Block_Type_Registry::get_instance()->get_registered( $name )?->attributes );
	}

	/**
	 * Sends a request and returns everything a client gets.
	 *
	 * @param string               $method     Method.
	 * @param string               $path       Path.
	 * @param array<string, mixed> $parameters Parameters.
	 * @return array{int, array<string, string>, mixed}
	 */
	private static function dispatch( string $method, string $path, array $parameters ): array {
		$request = new WP_REST_Request( $method, $path );
		'GET' === $method ? $request->set_query_params( $parameters ) : $request->set_body_params( $parameters );
		$server   = rest_get_server();
		$response = apply_filters( 'rest_post_dispatch', rest_ensure_response( $server->dispatch( $request ) ), $server, $request );
		// Embedded objects are part of the answer. Where the answer is an object itself, nothing can be embedded, and WordPress 6.7 breaks off.
		return array( $response->get_status(), $response->get_headers(), $server->response_to_data( $response, ! is_object( $response->get_data() ) ) );
	}

	/**
	 * Returns the questions of the REST API that only read.
	 *
	 * @return array<string, Closure>
	 */
	protected function rest(): array {
		return $this->routes( false ) + $this->abilities();
	}

	/**
	 * Returns the questions of the REST API that change something, with some in one request.
	 *
	 * @return array<string, Closure>
	 */
	protected function rest_changes(): array {
		$ways = $this->routes( true );
		foreach ( array( 'normal', 'require-all-validate' ) as $validation ) {
			foreach ( Secret::posts() as $id ) {
				$base                                      = rest_get_route_for_post_type_items( Secret::ATTACHMENT === $id ? 'attachment' : $this->secret->type );
				$ways[ "change: batch, $validation, $id" ] = static fn (): array => self::dispatch(
					'POST',
					'/batch/v1',
					array(
						'validation' => $validation,
						'requests'   => array(
							array( 'method' => 'POST', 'path' => "$base/$id", 'body' => array( 'title' => 'Mine' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
							array( 'method' => 'DELETE', 'path' => "$base/$id?force=true" ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
							array( 'method' => 'POST', 'path' => "$base/$id?status=nonsense" ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
						),
					)
				);
			}
		}

		return $ways;
	}
}
