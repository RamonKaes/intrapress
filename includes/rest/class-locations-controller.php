<?php
/**
 * REST API for locations.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Capabilities;
use IntraPress\Locations\Deletion;
use IntraPress\Locations\Field;
use IntraPress\Locations\Headquarters;
use IntraPress\Locations\Post_Type;
use IntraPress\Permissions\Scope;
use stdClass;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * Locations under `/intrapress/v1/locations`, as posts under `/wp/v2/posts`.
 *
 * It refuses with a reason what WordPress would store as something else: a location without a name, and
 * fields with unknown values.
 *
 * @since 0.1.0
 */
final class Locations_Controller extends Posts_Controller {

	/**
	 * Longest name that is accepted, in characters. The column takes 65,535 bytes, and a character has up to four.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const NAME_LENGTH = 16383;

	/**
	 * Returns the location a request is about.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Scope
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function area( WP_REST_Request $request ): Scope {
		return Scope::location( is_numeric( $request['id'] ) ? (int) $request['id'] : 0 );
	}

	/**
	 * Returns the schema of WordPress without what a location does not have: it is active or a draft, and
	 * has neither a password nor a template of the theme.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		$schema = parent::get_item_schema();
		if ( is_array( $schema['properties'] ?? null ) && is_array( $schema['properties']['status'] ?? null ) ) {
			unset( $schema['properties']['password'], $schema['properties']['template'] );
			$schema['properties']['status']['enum'] = array( 'publish', 'draft' );
		}

		return $schema;
	}

	/**
	 * Checks a location before it is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return stdClass|WP_Error
	 */
	protected function prepare_item_for_database( $request ) {
		$post = parent::prepare_item_for_database( $request );
		if ( $post instanceof WP_Error ) {
			return $post;
		}

		$title = $request['title'];
		$title = is_array( $title ) ? $title['raw'] ?? '' : $title;
		if ( null === $title && isset( $post->ID ) && is_numeric( $post->ID ) ) {
			$title = get_post_field( 'post_title', (int) $post->ID, 'raw' );
		}
		if ( ! is_string( $title ) || ! Post_Type::is_name( $title ) ) {
			return self::invalid( 'title', __( 'A location needs a name.', 'intrapress' ) );
		}
		$refusal = self::text_refusal( $title, self::NAME_LENGTH );
		if ( '' !== $refusal ) {
			return self::invalid( 'title', $refusal );
		}

		$values = $request['meta'];
		foreach ( Field::cases() as $field ) {
			// Null deletes the value, as for every post meta in the REST API.
			if ( is_array( $values ) && isset( $values[ $field->value ] ) && null === $field->normalize( $values[ $field->value ] ) ) {
				return self::invalid( "meta.{$field->value}", $field->refusal() );
			}
		}

		$zone = Field::Time_Zone;
		if ( is_array( $values ) && array_key_exists( $zone->value, $values ) && ! $zone->is_open_to( get_current_user_id() ) ) {
			if ( $zone->normalize( $values[ $zone->value ] ?? '' ) !== $zone->of( isset( $post->ID ) && is_numeric( $post->ID ) ? (int) $post->ID : 0 ) ) {
				return new WP_Error( 'rest_cannot_update', __( 'Sorry, you are not allowed to change the time zone of a location.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
			}
			// Whoever changes something else sends it back as it was. WordPress would refuse that if there is none.
			unset( $values[ $zone->value ] );
			$request->set_param( 'meta', $values );
		}

		// WordPress asks only for the right to publish, and not to withdraw what is published.
		$status = $request['status'];
		if ( is_string( $status ) && isset( $post->ID ) && is_numeric( $post->ID ) && get_post_status( (int) $post->ID ) !== $status && ! current_user_can( Capabilities::CREATE_LOCATIONS ) ) {
			return new WP_Error( 'rest_cannot_publish', __( 'Sorry, you are not allowed to change the status of a location.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
		}

		$is = $request[ Headquarters::NAME ];
		if ( is_bool( $is ) && Headquarters::is( isset( $post->ID ) && is_numeric( $post->ID ) ? (int) $post->ID : 0 ) !== $is && ! current_user_can( Capabilities::CHOOSE_HEADQUARTERS ) ) {
			return new WP_Error( 'intrapress_cannot_choose_headquarters', __( 'Sorry, you are not allowed to choose the headquarters.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return $post;
	}

	/**
	 * Checks whether the user may give a location its regions, which is about the whole organization.
	 *
	 * WordPress asks for each region that is sent. So it does not notice one that is taken away, and refuses a list that changes nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function check_assign_terms_permission( $request ) {
		$sent = $request['regions'];
		if ( null !== $sent ) {
			$stored = wp_get_object_terms( is_numeric( $request['id'] ) ? (int) $request['id'] : 0, Post_Type::REGION, array( 'fields' => 'ids' ) );
			if ( ! self::is_same_list( $sent, $stored ) && ! current_user_can( Capabilities::EDIT_LOCATIONS ) ) {
				return false;
			}
			$request = clone $request;
			unset( $request['regions'] );
		}

		return parent::check_assign_terms_permission( $request );
	}

	/**
	 * Tells whether two lists have the same numbers, in any order.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $one   List.
	 * @param mixed $other List.
	 * @return bool
	 */
	private static function is_same_list( mixed $one, mixed $other ): bool {
		if ( ! is_array( $one ) || ! is_array( $other ) ) {
			return false;
		}
		$one   = array_map( 'intval', array_filter( $one, 'is_numeric' ) );
		$other = array_map( 'intval', array_filter( $other, 'is_numeric' ) );
		sort( $one );
		sort( $other );

		return $one === $other;
	}

	/**
	 * Deletes a location, or says that it is in use or the headquarters.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_item( $request ) {
		$id = is_numeric( $request['id'] ) ? (int) $request['id'] : 0;
		if ( Headquarters::is( $id ) ) {
			return new WP_Error( 'intrapress_location_is_headquarters', Headquarters::refusal(), array( 'status' => 409 ) );
		}
		if ( true === $request['force'] ) {
			$is_used = Deletion::is_used( $id );
			if ( null === $is_used ) {
				return new WP_Error( 'intrapress_assignments_unreadable', __( 'It could not be found out whether the location is in use, so it was not deleted.', 'intrapress' ), array( 'status' => 500 ) );
			}
			if ( $is_used ) {
				return new WP_Error( 'intrapress_location_in_use', Deletion::refusal(), array( 'status' => 409 ) );
			}
		}

		return parent::delete_item( $request );
	}
}
