<?php
/**
 * REST API for departments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Capabilities;
use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Departments under `/intrapress/v1/departments`, as categories under `/wp/v2/categories`.
 *
 * It refuses with a reason what WordPress would store as something else: a parent below the department itself, and
 * fields with wrong values.
 *
 * @since 0.1.0
 */
final class Departments_Controller extends Terms_Controller {

	/**
	 * Returns the right to read departments.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	protected function read_capability(): string {
		return Capabilities::READ_DEPARTMENTS;
	}

	/**
	 * Returns the department a request is about.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Scope
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function area( WP_REST_Request $request ): Scope {
		return Scope::department( is_numeric( $request['id'] ) ? (int) $request['id'] : 0 );
	}

	/**
	 * Adds a department.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		return self::locked( fn () => parent::create_item( $request ) );
	}

	/**
	 * Changes a department.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		return self::locked( fn () => parent::update_item( $request ) );
	}

	/**
	 * Checks parent and fields as well.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return ?WP_Error Null if all is well.
	 */
	protected function refuse_values( WP_REST_Request $request ): ?WP_Error {
		$refusal = parent::refuse_values( $request );
		if ( null !== $refusal ) {
			return $refusal;
		}
		$parent = $request['parent'];
		$id     = $request['id'];
		$values = $request['meta'];
		if ( ! current_user_can( Capabilities::MANAGE_DEPARTMENTS ) ) {
			$term = get_term( is_numeric( $id ) ? (int) $id : 0, Departments::NAME );
			if ( ( is_int( $parent ) && $term instanceof WP_Term && $term->parent !== $parent ) || ( is_array( $values ) && array_key_exists( Department_Field::Inheritance->value, $values ) ) ) {
				return new WP_Error( 'intrapress_cannot_move_department', Departments::right_refusal(), array( 'status' => rest_authorization_required_code() ) );
			}
		}
		if ( is_int( $parent ) && ! Departments::is_possible_parent( $parent, is_numeric( $id ) ? (int) $id : 0 ) ) {
			return self::invalid( 'parent', Departments::parent_refusal() );
		}
		foreach ( Department_Field::cases() as $field ) {
			// Null deletes the value, as for every meta in the REST API.
			if ( is_array( $values ) && isset( $values[ $field->value ] ) && null === $field->normalize( $values[ $field->value ] ) ) {
				return self::invalid( "meta.{$field->value}", $field->refusal() );
			}
		}

		return null;
	}
}
