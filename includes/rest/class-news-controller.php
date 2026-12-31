<?php
/**
 * REST API for news.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\News\Details;
use IntraPress\News\Lists;
use IntraPress\News\Section;
use IntraPress\News\Sections;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * News items at `/intrapress/v1/news`, as posts at `/wp/v2/posts`.
 *
 * @since 0.1.0
 */
final class News_Controller extends Contents_Controller {

	/**
	 * Returns the schema with what a news item has of its own.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema() {
		$schema = parent::get_item_schema();
		if ( ! is_array( $schema['properties'] ?? null ) ) {
			return $schema;
		}
		$context               = array( 'view', 'edit', 'embed' );
		$schema['properties'] += array(
			'urgent'  => array(
				'description' => __( 'Whether the news item stands in front of all others until its end. It needs an end then.', 'intrapress' ),
				'type'        => 'boolean',
				'context'     => $context,
			),
			'pinned'  => array(
				'description' => __( 'Whether the news item stands in front of those that are not pinned.', 'intrapress' ),
				'type'        => 'boolean',
				'context'     => $context,
			),
			'end'     => array(
				'description' => __( 'The moment at which the news item leaves all lists, in the time zone of the site. Empty for none.', 'intrapress' ),
				'type'        => 'string',
				'context'     => $context,
			),
			'end_gmt' => array(
				'description' => __( 'The same moment in UTC.', 'intrapress' ),
				'type'        => 'string',
				'context'     => $context,
			),
		);

		return $schema;
	}

	/**
	 * Returns the parameters of the list, with the sections of a page with news.
	 *
	 * @since 0.1.0
	 *
	 * @return mixed[]
	 */
	public function get_collection_params() {
		return parent::get_collection_params() + array(
			Sections::PARAMETER => array(
				'description' => __( 'Limit the result to a section of the news for the current user, in the order of the pages and without those that have ended. A channel is named with the parameter channels, and an area with the parameter area.', 'intrapress' ),
				'type'        => 'string',
				'enum'        => array_column( Section::cases(), 'value' ),
			),
			'area'              => array(
				'description' => __( 'The area for the section area, as in the field sender of a news item, such as location-3. Without one, or with one that has no news for the current user, the result is empty.', 'intrapress' ),
				'type'        => 'string',
			),
		);
	}

	/**
	 * Returns the arguments of the query, limited to a section if one is named.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed>                               $prepared_args Arguments.
	 * @param WP_REST_Request<array<string, mixed>>|null $request       Request.
	 * @return array<mixed>
	 */
	protected function prepare_items_query( $prepared_args = array(), $request = null ) {
		$arguments = parent::prepare_items_query( $prepared_args, $request );
		$section   = $request[ Sections::PARAMETER ] ?? '';

		return ! is_string( $section ) || '' === $section ? $arguments : array(
			Lists::VARIABLE    => true,
			Sections::VARIABLE => $section,
			Sections::CHANNELS => Sections::channels( $request['channels'] ?? null ),
			Sections::AREA     => $request['area'] ?? '',
		) + $arguments;
	}

	/**
	 * Returns the details an item will have if a request is carried out.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the item, or 0 for a new one.
	 * @return Details|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function details( WP_REST_Request $request, int $post_id ): Details|WP_Error {
		$before = $post_id > 0 ? Details::of( $post_id ) : new Details();
		$end    = $before->end;
		$name   = isset( $request['end'] ) ? 'end' : 'end_gmt';
		$sent   = $request[ $name ];
		if ( is_string( $sent ) ) {
			$dates = '' === $sent ? null : rest_get_date_with_gmt( $sent, 'end_gmt' === $name );
			if ( '' !== $sent && ! is_array( $dates ) ) {
				return self::invalid( $name, __( 'The end is no date with a time.', 'intrapress' ) );
			}
			$end = is_array( $dates ) ? Details::moment( (int) strtotime( "$dates[1] UTC" ) ) : null;
		}
		$urgent = $request['urgent'];
		$pinned = $request['pinned'];

		return new Details( is_bool( $urgent ) ? $urgent : $before->is_urgent, is_bool( $pinned ) ? $pinned : $before->is_pinned, $end );
	}

	/**
	 * Checks the details before anything is stored, also those of a draft.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return \stdClass|WP_Error
	 */
	protected function prepare_item_for_database( $request ) {
		$details = $this->details( $request, 0 );

		return $details instanceof WP_Error ? $details : parent::prepare_item_for_database( $request );
	}

	/**
	 * Says whether the item lacks an end, or has one that is over.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request    Request.
	 * @param int             $post_id    ID of the item, or 0 for a new one.
	 * @param int|null        $start      Moment at which it goes live, as Unix time, or null if it is out already.
	 * @param bool            $is_planned Not used: an end has to be later in any case.
	 * @return WP_Error|null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function missing( WP_REST_Request $request, int $post_id, ?int $start, bool $is_planned ): ?WP_Error { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- For info pages.
		$details = $this->details( $request, $post_id );

		return $details instanceof WP_Error ? $details : $details->refusal( $start );
	}

	/**
	 * Stores the details.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the item.
	 * @return WP_Error|null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function store( WP_REST_Request $request, int $post_id ): ?WP_Error {
		$is_sent = isset( $request['urgent'] ) || isset( $request['pinned'] ) || isset( $request['end'] ) || isset( $request['end_gmt'] );
		$details = $this->details( $request, $post_id );
		if ( ! $is_sent || $details instanceof WP_Error || $post_id < 1 ) {
			return $details instanceof WP_Error ? $details : null;
		}

		return $details->store( $post_id ) ? null : new WP_Error( 'intrapress_news_unwritten', __( 'Not everything about the news item could be stored. Please look at what it has now.', 'intrapress' ), array( 'status' => 500 ) );
	}

	/**
	 * Prepares an item for the answer.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post         $item    Item.
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function prepare_item_for_response( $item, $request ) {
		$response = parent::prepare_item_for_response( $item, $request );
		$data     = $response instanceof WP_REST_Response ? $response->get_data() : null;
		if ( ! is_array( $data ) ) {
			return $response;
		}
		$details = Details::of( $item->ID );
		$end     = $details->end ?? '';
		$values  = array(
			'urgent'  => $details->is_urgent,
			'pinned'  => $details->is_pinned,
			'end'     => '' === $end ? '' : (string) mysql_to_rfc3339( get_date_from_gmt( $end ) ),
			'end_gmt' => '' === $end ? '' : (string) mysql_to_rfc3339( $end ),
		);
		$fields  = $this->get_fields_for_response( $request );
		$response->set_data( $data + array_filter( $values, static fn ( string $name ): bool => rest_is_field_included( $name, $fields ), ARRAY_FILTER_USE_KEY ) );

		return $response;
	}
}
