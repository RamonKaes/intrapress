<?php
/**
 * Requests to the REST API.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Has the REST API answer for a content somebody does not see as for one that does not exist, on every route of WordPress that takes the ID of a post or comment.
 *
 * It has to happen before WordPress looks for the route: some values are checked against the post before anybody asks for a right, and the answer to `OPTIONS` names what somebody may do.
 *
 * A route of another plugin that takes the ID of a content is not known here. It has to ask for `read_post`, and is closed by that.
 *
 * @since 0.1.0
 */
final class REST_Requests {

	/**
	 * Parameters of the routes for posts.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, Id_Kind>
	 */
	private const OF_POSTS = array(
		'id'             => Id_Kind::Post,
		'parent'         => Id_Kind::Post,
		'post'           => Id_Kind::Post,
		'featured_media' => Id_Kind::Post,
	);

	/**
	 * Registers the hook. It comes first, before WordPress answers `OPTIONS` there.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'rest_pre_dispatch', array( self::class, 'replace' ), PHP_INT_MIN, 3 );
	}

	/**
	 * Replaces the IDs in a request.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $result  Answer of somebody else.
	 * @param mixed $server  Not used.
	 * @param mixed $request Request.
	 * @return mixed The answer, unchanged.
	 */
	public static function replace( mixed $result, mixed $server, mixed $request ): mixed {
		if ( ! $request instanceof WP_REST_Request || array() === Audiences::types() ) {
			return $result;
		}
		$route = $request->get_route();
		if ( '/batch/v1' === strtolower( $route ) ) {
			// WordPress matches the routes of all of them before it asks for the first, so they are replaced here.
			$requests = $request->get_param( 'requests' );
			if ( is_array( $requests ) ) {
				$request->set_param( 'requests', array_map( array( self::class, 'replace_in_batch' ), $requests ) );
			}

			return $result;
		}

		$request->set_route( self::path( $route ) );
		foreach ( self::parameters( $route, (array) $request->get_params() ) as $name => $kind ) {
			if ( $request->has_param( $name ) ) {
				$value = $request->get_param( $name );
				$known = Known_Ids::in( $value, $kind );
				if ( $known !== $value ) {
					$request->set_param( $name, $known );
				}
			}
		}

		return $result;
	}

	/**
	 * Replaces the IDs in one of several requests that are sent together.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $request Request with `path` and `body`.
	 * @return mixed
	 */
	public static function replace_in_batch( mixed $request ): mixed {
		if ( ! is_array( $request ) || ! is_string( $request['path'] ?? null ) ) {
			return $request;
		}
		list( $route, $query ) = array( ...explode( '?', $request['path'], 2 ), '' );
		wp_parse_str( $query, $values );
		$body            = is_array( $request['body'] ?? null ) ? $request['body'] : array();
		$names           = self::parameters( $route, $body + $values );
		$known           = self::replace_values( $values, $names );
		$request['path'] = self::path( $route ) . ( '' === $query ? '' : '?' . ( $known === $values ? $query : http_build_query( $known ) ) );
		if ( array() !== $body ) {
			$request['body'] = self::replace_values( $body, $names );
		}

		return $request;
	}

	/**
	 * Replaces the IDs among values.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed[]                $values Values by name.
	 * @param array<string, Id_Kind> $names  Names of those that are IDs, with what they are of.
	 * @return mixed[]
	 */
	private static function replace_values( array $values, array $names ): array {
		foreach ( array_intersect_key( $names, $values ) as $name => $kind ) {
			$values[ $name ] = Known_Ids::in( $values[ $name ], $kind );
		}

		return $values;
	}

	/**
	 * Replaces the IDs in the path of a request.
	 *
	 * @since 0.1.0
	 *
	 * @param string $route Path.
	 * @return string
	 */
	private static function path( string $route ): string {
		list( $base, $kind ) = self::base( $route );
		if ( null === $kind ) {
			return $route;
		}
		$parts    = explode( '/', substr( $route, strlen( $base ) ) );
		$previous = '';
		foreach ( $parts as $index => $part ) {
			// The first part is the post. A template has the name of its theme there, which can be a number as well.
			if ( ctype_digit( $part ) && ( ( 1 === $index && ! self::is_of_templates( $base ) ) || in_array( strtolower( $previous ), array( 'revisions', 'autosaves' ), true ) ) ) {
				$known           = Known_Ids::in( $part, $kind );
				$parts[ $index ] = is_scalar( $known ) ? (string) $known : $part;
			}
			$previous = $part;
		}

		return substr( $route, 0, strlen( $base ) ) . implode( '/', $parts );
	}

	/**
	 * Returns the parameters of a route that are IDs.
	 *
	 * @since 0.1.0
	 *
	 * @param string  $route Path.
	 * @param mixed[] $given Parameters of the request.
	 * @return array<string, Id_Kind>
	 */
	private static function parameters( string $route, array $given ): array {
		list( $base, $kind ) = self::base( $route );
		if ( '' === $base ) {
			return array();
		}
		if ( self::is_of_templates( $base ) ) {
			// The editor sends the name along as `id`, and WordPress takes `2021theme` for a number. For a revision it is an ID, and counts more than the one in the path.
			return 1 === preg_match( '#/(revisions|autosaves)/\d+/?$#i', $route ) ? array( 'id' => Id_Kind::Post ) : array();
		}
		if ( Id_Kind::Comment === $kind ) {
			return array(
				'id'     => Id_Kind::Comment,
				'parent' => Id_Kind::Comment,
				'post'   => Id_Kind::Post,
			);
		}
		if ( null === $kind ) {
			return array(
				'post'    => Id_Kind::Post,
				'post_id' => Id_Kind::Post,
			);
		}
		if ( strtolower( $base ) === self::of_type( 'nav_menu_item' ) ) {
			// What a menu item leads to can also be a term.
			$id   = 1 === preg_match( '#^/(\d+)#', substr( $route, strlen( $base ) ), $match ) ? (int) $match[1] : 0;
			$type = $given['type'] ?? get_post_meta( $id, '_menu_item_type', true );

			return self::OF_POSTS + ( 'post_type' === $type ? array( 'object_id' => Id_Kind::Post ) : array() );
		}

		return self::OF_POSTS;
	}

	/**
	 * Finds out what the IDs in a path are of.
	 *
	 * @since 0.1.0
	 *
	 * @param string $route Path. WordPress does not care for upper and lower case there.
	 * @return array{string, Id_Kind|null} Start of the path up to the first ID, empty for a route without posts, and what the ID there is of, or null if it is none of a post.
	 */
	private static function base( string $route ): array {
		$bases = array_fill_keys( array_filter( array_map( array( self::class, 'of_type' ), array_values( get_post_types( array( 'show_in_rest' => true ) ) ) ) ), Id_Kind::Post );
		foreach ( get_taxonomies( array( 'show_in_rest' => true ) ) as $taxonomy ) {
			$bases[ strtolower( rest_get_route_for_taxonomy_items( $taxonomy ) ) ] = null;
		}
		$bases['/wp/v2/comments']       = Id_Kind::Comment;
		$bases['/wp/v2/block-renderer'] = null;
		unset( $bases[''] );
		foreach ( $bases as $base => $kind ) {
			if ( str_starts_with( strtolower( "$route/" ), "$base/" ) ) {
				return array( $base, $kind );
			}
		}

		return array( '', null );
	}

	/**
	 * Tells whether a path is that of templates or their parts. They have no ID there, only their revisions do.
	 *
	 * @since 0.1.0
	 *
	 * @param string $base Path of the posts of a type.
	 * @return bool
	 */
	private static function is_of_templates( string $base ): bool {
		return in_array( $base, array( self::of_type( 'wp_template' ), self::of_type( 'wp_template_part' ) ), true );
	}

	/**
	 * Returns the path of the posts of a type.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Post type.
	 * @return string In lower case, empty if there is none.
	 */
	private static function of_type( string $type ): string {
		return strtolower( rest_get_route_for_post_type_items( $type ) );
	}
}
