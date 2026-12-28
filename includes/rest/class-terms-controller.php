<?php
/**
 * REST API for the taxonomies of the plugin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Database\Lock;
use IntraPress\Organization\Obstacle;
use IntraPress\Organization\Term_Deletion;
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
	 * Refuses values that WordPress or the database would not take, or would change.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return ?WP_Error Null if all is well.
	 */
	protected function refuse_values( WP_REST_Request $request ): ?WP_Error {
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
	 * Returns the terms. For each of them WordPress asks whether the user may delete it, so that is looked up at once.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request<array<string, mixed>> $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		if ( ! Term_Deletion::prime( $this->taxonomy ) ) {
			return new WP_Error( 'intrapress_assignments_unreadable', __( 'The assignments, roles or audiences could not be read.', 'intrapress' ), array( 'status' => 500 ) );
		}
		$response = parent::get_items( $request );
		Term_Deletion::forget();

		return $response;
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
		return $this->refuse_values( $request ) ?? parent::create_item( $request );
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
		return $this->refuse_values( $request ) ?? parent::update_item( $request );
	}

	/**
	 * Deletes a term, unless it was put to use since the right was checked.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		return self::locked(
			function () use ( $request ) {
				Term_Deletion::forget();

				return $this->refuse_deletion( $request ) ?? parent::delete_item( $request );
			}
		);
	}

	/**
	 * Does something while nobody else can change the organization. Without that, WordPress would keep the old parent of a
	 * department and call it a success, or end the request with a page.
	 *
	 * @since 0.1.0
	 *
	 * @param callable(): (WP_REST_Response|WP_Error) $work What to do.
	 * @return WP_REST_Response|WP_Error
	 */
	protected static function locked( callable $work ) {
		if ( ! Lock::take() ) {
			return Lock::refusal();
		}
		try {
			return $work();
		} finally {
			Lock::release();
		}
	}

	/**
	 * Says why a term has to stay.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return ?WP_Error Null if it can be deleted.
	 */
	private function refuse_deletion( WP_REST_Request $request ): ?WP_Error {
		$obstacle = Term_Deletion::obstacle( is_numeric( $request['id'] ) ? (int) $request['id'] : 0, $this->taxonomy );

		return null === $obstacle ? null : new WP_Error( 'intrapress_term_in_use', $obstacle->refusal( $this->taxonomy ), array( 'status' => Obstacle::Unknown === $obstacle ? 500 : 409 ) );
	}

	/**
	 * Checks who may delete a term, and says why one has to stay. WordPress would only say that it is not allowed.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		$taxonomy = get_taxonomy( $this->taxonomy );
		$right    = false === $taxonomy ? null : $taxonomy->cap->delete_terms;
		$area     = $this->area( $request );
		if ( is_string( $right ) && current_user_can( $this->read_capability(), $area ) && current_user_can( $right, $area ) ) {
			$refusal = $this->refuse_deletion( $request );
			if ( null !== $refusal ) {
				return $refusal;
			}
		}

		return $this->refuse( $area ) ?? parent::delete_item_permissions_check( $request );
	}
}
