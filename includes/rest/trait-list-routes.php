<?php
/**
 * What the routes for tables of the plugin have in common.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Answers with items and lists in the form of WordPress, for controllers whose items are no posts, terms or users.
 *
 * @since 0.1.0
 */
trait List_Routes {

	/**
	 * Reads a number that WordPress has checked, or 0 for none.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	protected static function int( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Reads a text that WordPress has checked, or an empty one for none.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	protected static function text( mixed $value ): string {
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Refuses a request. The answer is the same whether something exists or not.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	protected static function forbidden(): WP_Error {
		return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Returns which page of a list is asked for.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array{int, int} Number of the page, from 1, and items per page.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected static function page( WP_REST_Request $request ): array {
		// WordPress checks no parameter that is null, as JSON can have it.
		return array( max( 1, self::int( $request['page'] ) ), max( 1, self::int( $request['per_page'] ) ) );
	}

	/**
	 * Answers with a page of a list.
	 *
	 * @since 0.1.0
	 *
	 * @template T
	 *
	 * @param WP_REST_Request                          $request Request.
	 * @param array                                    $items   Items of the page.
	 * @param int                                      $total   Number of all items.
	 * @param callable(T): (WP_REST_Response|WP_Error) $prepare Prepares an item.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param list<T> $items
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function answer_with_list( WP_REST_Request $request, array $items, int $total, callable $prepare ): WP_REST_Response|WP_Error {
		list( $page, $per_page ) = self::page( $request );
		$pages                   = (int) ceil( $total / $per_page );
		if ( $page > $pages && $total > 0 ) {
			return new WP_Error( 'rest_invalid_page_number', __( 'The page number requested is larger than the number of pages available.', 'intrapress' ), array( 'status' => 400 ) );
		}
		$data = array();
		foreach ( 'HEAD' === $request->get_method() ? array() : $items as $item ) {
			$answer = $prepare( $item );
			if ( $answer instanceof WP_Error ) {
				return $answer;
			}
			$data[] = $this->prepare_response_for_collection( $answer );
		}
		$response = new WP_REST_Response( $data );
		$response->header( 'X-WP-Total', (string) $total );
		$response->header( 'X-WP-TotalPages', (string) $pages );
		$base = add_query_arg( urlencode_deep( $request->get_query_params() ), rest_url( $this->namespace . '/' . $this->rest_base ) );
		if ( $page > 1 ) {
			$response->link_header( 'prev', add_query_arg( 'page', max( 1, min( $page - 1, $pages ) ), $base ) );
		}
		if ( $pages > $page ) {
			$response->link_header( 'next', add_query_arg( 'page', $page + 1, $base ) );
		}

		return $response;
	}

	/**
	 * Answers with an item, as far as its fields and links are asked for.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request      $request Request.
	 * @param array<string, mixed> $values  Values by field, with the `id`.
	 * @param array<string, int>   $objects IDs of the objects it refers to by the name of their field, 0 for none.
	 * @param string[]             $allowed Methods the user may use for the item. Without them WordPress asks for each one, which reads the item again.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function answer_with_item( WP_REST_Request $request, array $values, array $objects, array $allowed = array() ): WP_REST_Response {
		$fields   = $this->get_fields_for_response( $request );
		$data     = array_filter( $values, static fn ( string $name ): bool => rest_is_field_included( $name, $fields ), ARRAY_FILTER_USE_KEY );
		$context  = self::text( $request['context'] );
		$data     = $this->add_additional_fields_to_object( $data, $request );
		$response = new WP_REST_Response( $this->filter_response_by_context( $data, '' === $context ? 'view' : $context ) );
		if ( rest_is_field_included( '_links', $fields ) || rest_is_field_included( '_embedded', $fields ) ) {
			$base  = rest_url( $this->namespace . '/' . $this->rest_base );
			$links = array(
				'self'       => array( 'href' => $base . '/' . self::int( $values['id'] ?? 0 ) ) + ( array() === $allowed ? array() : array( 'targetHints' => array( 'allow' => $allowed ) ) ),
				'collection' => array( 'href' => $base ),
			);
			foreach ( array_filter( $objects ) as $name => $id ) {
				$links[ "https://api.w.org/$name" ] = array(
					'href'       => rest_url( ( 'user' === $name ? 'wp/v2' : $this->namespace ) . "/{$name}s/$id" ),
					'embeddable' => true,
				);
			}
			$response->add_links( $links );
		}

		return $response;
	}

	/**
	 * Returns the methods that whoever is logged in may use for an item, by the rights its routes ask for.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $item   Item, as the rights want it.
	 * @param string $read   Right to read it.
	 * @param string $edit   Right to change it.
	 * @param string $delete Right to delete it.
	 * @return string[]
	 */
	protected static function allowed( mixed $item, string $read, string $edit, string $delete ): array {
		return array_merge(
			current_user_can( $read, $item ) ? array( 'GET' ) : array(),
			current_user_can( $edit, $item ) ? array( 'POST', 'PUT', 'PATCH' ) : array(),
			current_user_can( $delete, $item ) ? array( 'DELETE' ) : array()
		);
	}

	/**
	 * Adds a context to the fields of a schema: each is there for reading, editing and embedding.
	 *
	 * @since 0.1.0
	 *
	 * @param string                              $title      Name of the schema.
	 * @param array<string, array<string, mixed>> $properties Fields.
	 * @return array<string, mixed>
	 */
	protected static function schema_of( string $title, array $properties ): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => $title,
			'type'       => 'object',
			'properties' => array_map( static fn ( array $property ): array => $property + array( 'context' => array( 'view', 'edit', 'embed' ) ), $properties ),
		);
	}

	/**
	 * Returns the parameters for the order of a list of people with days.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, array<string, mixed>>
	 */
	protected static function order_params(): array {
		return array(
			'orderby' => array(
				'description' => __( 'Sort by the name of the person or by the first day.', 'intrapress' ),
				'type'        => 'string',
				'default'     => 'person',
				'enum'        => array( 'person', 'first_day' ),
			),
			'order'   => array(
				'description' => __( 'Order sort attribute ascending or descending.', 'intrapress' ),
				'type'        => 'string',
				'default'     => 'asc',
				'enum'        => array( 'asc', 'desc' ),
			),
		);
	}
}
