<?php
/**
 * REST API for the taxonomies of the plugin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Terms_Controller;

defined( 'ABSPATH' ) || exit;

/**
 * The controller of WordPress, for those only who may read the posts the terms belong to. WordPress shows
 * terms to everybody.
 *
 * @since 0.1.0
 */
class Terms_Controller extends WP_REST_Terms_Controller {

	use Hidden_Objects;

	/**
	 * Longest name of a term, in characters: the size of the column.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const NAME_LENGTH = 200;

	/**
	 * Returns the right to read posts of the type the taxonomy belongs to.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	protected function read_capability(): string {
		$types = get_taxonomy( $this->taxonomy )->object_type ?? array();
		$right = get_post_type_object( (string) reset( $types ) )?->cap->read;

		return is_string( $right ) ? $right : 'do_not_allow';
	}

	/**
	 * Returns the parameters of the list, with a limit for the number of the page. WordPress multiplies it by
	 * the number per page, and beyond the limit the result is no whole number any more.
	 *
	 * @since 0.1.0
	 *
	 * @return mixed[]
	 */
	public function get_collection_params() {
		$parameters = parent::get_collection_params();
		if ( is_array( $parameters['page'] ?? null ) ) {
			$parameters['page']['maximum'] = intdiv( PHP_INT_MAX, 100 );
		}

		return $parameters;
	}

	/**
	 * Refuses texts the database would not take.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return ?WP_Error Null if all is well.
	 */
	private static function refuse_texts( WP_REST_Request $request ): ?WP_Error {
		$name = $request['name'];
		if ( is_string( $name ) && '' === trim( $name ) ) {
			return self::invalid( 'name', __( 'A name is required.', 'intrapress' ) );
		}
		foreach ( array(
			'name'        => self::NAME_LENGTH,
			'description' => 0,
		) as $parameter => $limit ) {
			$text    = $request[ $parameter ];
			$refusal = is_string( $text ) ? self::text_refusal( $text, $limit ) : '';
			if ( '' !== $refusal ) {
				return self::invalid( $parameter, $refusal );
			}
		}

		return null;
	}

	/**
	 * Adds a term.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		return self::refuse_texts( $request ) ?? parent::create_item( $request );
	}

	/**
	 * Changes a term.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		return self::refuse_texts( $request ) ?? parent::update_item( $request );
	}
}
