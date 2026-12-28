<?php
/**
 * Objects only some may know of.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Audience\Audiences;
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Reader;
use WP_Error;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Asks for the right to read before a controller of WordPress looks at anything.
 *
 * WordPress takes what is published for public: its controllers show it to visitors, also if the type is
 * not public, and answer 404 for an ID that does not exist but 401 for one that does. Here nobody
 * without the right to read learns either.
 *
 * @since 0.1.0
 */
trait Hidden_Objects {

	/**
	 * Returns the right to read the objects.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	abstract protected function read_capability(): string;

	/**
	 * Refuses a parameter, in the form of WordPress.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name   Name of the parameter.
	 * @param string $reason Reason.
	 * @return WP_Error
	 */
	protected static function invalid( string $name, string $reason ): WP_Error {
		return new WP_Error(
			'rest_invalid_param',
			$reason,
			array(
				'status' => 400,
				'params' => array( $name => $reason ),
			)
		);
	}

	/**
	 * Says why the database would not take a text. WordPress answers with 500 then, as if the server
	 * had failed.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text  Text.
	 * @param int    $limit Longest text the column takes, in characters; 0 for none.
	 * @return string Empty if it fits.
	 */
	protected static function text_refusal( string $text, int $limit = 0 ): string {
		if ( '' !== $text && '' === wp_check_invalid_utf8( $text ) ) {
			return __( 'The text is not valid UTF-8.', 'intrapress' );
		}

		/* translators: %s: number of characters. */
		return $limit > 0 && mb_strlen( $text ) > $limit ? sprintf( __( 'The text is longer than %s characters.', 'intrapress' ), number_format_i18n( $limit ) ) : '';
	}

	/**
	 * Returns the area a request for a single object is about. As long as a controller says nothing else, that is the whole organization.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Scope
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function area( WP_REST_Request $request ): Scope { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- For controllers with another answer.
		return Scope::organization();
	}

	/**
	 * Returns the post type of the objects, if it is one whose contents can be meant for some people only.
	 *
	 * @since 0.1.0
	 *
	 * @return string Empty for none.
	 */
	protected function content_type(): string {
		return '';
	}

	/**
	 * Refuses everybody without the right to read. If it cannot be found out what somebody sees, it says so, since an empty list would say that there is nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope|null $area Area of the object, or null for a list or a new object.
	 * @return WP_Error|null Null for those who have it.
	 */
	private function refuse( ?Scope $area = null ): ?WP_Error {
		if ( ! current_user_can( $this->read_capability(), $area ?? Scope::organization() ) ) {
			return new WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
		}

		return in_array( $this->content_type(), Audiences::types(), true ) ? Reader::unreadable( get_current_user_id() ) : null;
	}

	/**
	 * Checks who may read the list.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		return $this->refuse() ?? parent::get_items_permissions_check( $request );
	}

	/**
	 * Checks who may read an object.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->refuse( $this->area( $request ) ) ?? parent::get_item_permissions_check( $request );
	}

	/**
	 * Checks who may add an object.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function create_item_permissions_check( $request ) {
		return $this->refuse() ?? parent::create_item_permissions_check( $request );
	}

	/**
	 * Checks who may change an object.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function update_item_permissions_check( $request ) {
		return $this->refuse( $this->area( $request ) ) ?? parent::update_item_permissions_check( $request );
	}

	/**
	 * Checks who may delete an object.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return bool|WP_Error
	 */
	public function delete_item_permissions_check( $request ) {
		return $this->refuse( $this->area( $request ) ) ?? parent::delete_item_permissions_check( $request );
	}
}
