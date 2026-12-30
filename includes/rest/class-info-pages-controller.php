<?php
/**
 * REST API for info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Field;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Info_Pages\New_Page;
use IntraPress\Info_Pages\Place;
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Known_Ids;
use IntraPress\Visibility\Tree;
use IntraPress\Visibility\Tree_Changes;
use WP_Error;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Info pages at `/intrapress/v1/info-pages`, as pages at `/wp/v2/pages`.
 *
 * @since 0.1.0
 */
final class Info_Pages_Controller extends Contents_Controller {

	/**
	 * Name of the field for the place in the order. WordPress stores and answers it as soon as the schema has it.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const ORDER = 'menu_order';

	/**
	 * Returns the schema with the place in the order, only for those who edit: a gap in the numbers would tell of a hidden page.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		$schema = parent::get_item_schema();
		if ( is_array( $schema['properties'] ?? null ) ) {
			$schema['properties'][ self::ORDER ] = array(
				'description' => __( 'The place of the page among those beside it. The smallest number stands first.', 'intrapress' ),
				'type'        => 'integer',
				'context'     => array( 'edit' ),
			);
		}

		return $schema;
	}

	/**
	 * Returns the parameters of the list, which can come in the order of the pages. A list of the pages with one number is not offered, as it would tell the number.
	 *
	 * @since 0.1.0
	 *
	 * @return mixed[]
	 */
	public function get_collection_params() {
		$parameters = parent::get_collection_params();
		if ( is_array( $parameters['orderby'] ?? null ) && is_array( $parameters['orderby']['enum'] ?? null ) ) {
			$parameters['orderby']['enum'][] = self::ORDER;
		}

		return $parameters;
	}

	/**
	 * Tells whether a request can give a page its first area, or another one.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param WP_Post|null    $before  Page as it is, or null for a new one.
	 * @return bool
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function has_defaults( WP_REST_Request $request, ?WP_Post $before ): bool {
		return isset( $request[ Field::SENDER ] ) || isset( $request['parent'] );
	}

	/**
	 * Returns what a new page gets if a request does not say so: the area and the audience of the page above it, or the audience its area gives, and the last place. It is new as long as it has no area, see `New_Page`.
	 * A page that has one and gets another one is only checked: whether it can stand below the page that was chosen for that.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param WP_Post|null    $before  Page as it is, or null for a new one.
	 * @return array<string, mixed>|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function defaults( WP_REST_Request $request, ?WP_Post $before ): array|WP_Error {
		$stored = null === $before ? array() : Term_Store::stored( $before->ID, Senders::TAXONOMY );
		if ( $stored instanceof WP_Error ) {
			return $stored;
		}
		$shown = null === $before ? 0 : Tree::above( $before ) ?? 0;
		$sent  = is_numeric( $request['parent'] ) ? (int) $request['parent'] : null;
		$above = $sent ?? $shown;
		if ( Known_Ids::NONE === Known_Ids::post( $above ) ) {
			// WordPress refuses a hidden page like one that is not there.
			return array();
		}
		$key     = $request[ Field::SENDER ];
		$is_sent = is_string( $key ) && '' !== $key;
		$is_new  = array() === $stored;
		$area    = match ( true ) {
			$is_sent                                => Senders::from_key( $key ),
			$is_new && null !== $sent && $above > 0 => Senders::of( $above, true ),
			default                                 => null,
		};
		if ( ! $is_new && ( null === $area || array( $key ) === $stored ) ) {
			// It stays in its area, and `Tree_Changes` asks whether the page above fits.
			return array();
		}
		$refusal = $above > 0 ? Place::refusal( $area instanceof Scope ? array( Senders::key( $area ) ) : array(), $above ) : null;
		if ( null !== $refusal && $above !== $shown ) {
			return $refusal;
		}
		if ( ! $area instanceof Scope ) {
			// It stays new. What is sent and no area is refused by `Field`.
			return $area ?? array();
		}
		if ( null !== $before ) {
			Tree_Changes::await_area( $before->ID );
		}
		if ( ! $is_new ) {
			return array();
		}
		if ( null !== $refusal ) {
			// What was shown above it is no choice for an area, so it goes to the top.
			$above = 0;
		}
		$values = $is_sent ? array() : array( Field::SENDER => Senders::key( $area ) );
		if ( ! isset( $request[ Field::NAME ] ) && ( null === $before || array() === Audiences::keys( $before->ID ) ) ) {
			$rules = New_Page::audience( $area, $above );
			if ( $rules instanceof WP_Error ) {
				return $rules;
			}
			$values += null === $rules ? array() : array( Field::NAME => array_map( static fn ( Rule $rule ): array => Field::values( $rule ), $rules ) );
		}
		if ( ! isset( $request[ self::ORDER ] ) && 0 === ( $before->menu_order ?? 0 ) ) {
			$values[ self::ORDER ] = New_Page::order( $area, $above );
		}

		return $values;
	}

	/**
	 * Says that a page needs nothing besides title, sender and audience.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the page, or 0 for a new one.
	 * @param int|null        $start   Moment at which it goes live, as Unix time, or null if it is out already.
	 * @return null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function missing( WP_REST_Request $request, int $post_id, ?int $start ): ?WP_Error {
		return null;
	}

	/**
	 * Stores nothing: a page has no fields of its own yet.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the page.
	 * @return null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function store( WP_REST_Request $request, int $post_id ): ?WP_Error {
		return null;
	}
}
