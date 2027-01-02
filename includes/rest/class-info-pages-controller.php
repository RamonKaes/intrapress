<?php
/**
 * REST API for info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Assignments\Days;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Field;
use IntraPress\Audience\One_Area;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Info_Pages\Details;
use IntraPress\Info_Pages\New_Page;
use IntraPress\Info_Pages\Place;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Info_Pages\Responsible;
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Known_Ids;
use IntraPress\Visibility\Tree;
use IntraPress\Visibility\Tree_Changes;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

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
			$schema['properties']               += array(
				'responsible'      => array(
					'description' => __( 'The ID of the account of whoever is responsible for the page, 0 for nobody. You can choose yourself and people whose assignments you see.', 'intrapress' ),
					'type'        => 'integer',
					'minimum'     => 0,
					'context'     => array( 'edit' ),
				),
				'responsible_name' => array(
					'description' => __( 'The name of whoever is responsible for the page, empty for nobody.', 'intrapress' ),
					'type'        => 'string',
					'context'     => array( 'view', 'edit', 'embed' ),
					'readonly'    => true,
				),
				'review_date'      => array(
					'description' => __( 'The day from which the page is due for review, as 2027-12-31. Empty for none.', 'intrapress' ),
					'type'        => 'string',
					'context'     => array( 'edit' ),
				),
			);
		}

		return $schema;
	}

	/**
	 * Returns the parameters of the list, which can be limited to an area and come in the order of the pages. A list of the pages with one number is not offered, as it would tell the number.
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

		return $parameters + array(
			'area' => array(
				'description' => __( 'Limit the result to the pages of an area, by its key as in the field sender, such as location-3. With one that has no pages for the current user the result is empty.', 'intrapress' ),
				'type'        => 'string',
			),
		);
	}

	/**
	 * Returns the arguments of the query, limited to an area if one is named.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed>                               $prepared_args Arguments.
	 * @param WP_REST_Request<array<string, mixed>>|null $request       Request.
	 * @return array<mixed>
	 */
	protected function prepare_items_query( $prepared_args = array(), $request = null ) {
		$arguments = parent::prepare_items_query( $prepared_args, $request );
		$key       = $request['area'] ?? '';
		if ( '' === $key ) {
			return $arguments;
		}
		$area = is_string( $key ) ? Senders::from_key( $key ) : null;
		if ( null === $area ) {
			return array( 'post__in' => array( 0 ) ) + $arguments;
		}
		$ours   = One_Area::arguments( $area );
		$others = $arguments['tax_query'] ?? array();
		if ( is_array( $others ) && array() !== $others ) {
			$ours['tax_query'] = array( 'relation' => 'AND', $others, ...$ours['tax_query'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB.SlowDBQuery -- One line, for the pages of one area.
		}

		return $ours + $arguments;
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
		$details = Details::of( $before->ID ?? 0 );
		$filled  = $details->filled();
		if ( ! isset( $request['responsible'] ) && $filled->responsible !== $details->responsible ) {
			$values['responsible'] = $filled->responsible;
		}
		if ( ! isset( $request['review_date'] ) && $filled->review_date !== $details->review_date ) {
			$values['review_date'] = $filled->review_date;
		}

		return $values;
	}

	/**
	 * Returns the details a page will have if a request is carried out.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the page, or 0 for a new one.
	 * @return Details|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function details( WP_REST_Request $request, int $post_id ): Details|WP_Error {
		$before = Details::of( $post_id );
		$person = is_int( $request['responsible'] ) ? $request['responsible'] : $before->responsible;
		$sent   = $request['review_date'];
		$date   = match ( true ) {
			null === $sent          => $before->review_date,
			'' === $sent            => '',
			Days::is_valid( $sent ) => $sent,
			default                 => null,
		};
		// Whoever is stored already can stay, whoever chose them. Nobody has changed anything if nothing was sent.
		$is_kept = null === $request['responsible'] || $person === $before->person()?->ID;
		if ( 0 !== $person && ! $is_kept && ! Responsible::can_be_chosen( $person ) ) {
			// The same for an account that does not exist.
			return self::invalid( 'responsible', __( 'This person cannot be chosen. Choose yourself, or somebody whose assignments you see.', 'intrapress' ) );
		}
		if ( null === $date ) {
			return self::invalid( 'review_date', __( 'The review date is no day.', 'intrapress' ) );
		}

		return new Details( $person, $date );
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
		$details = $this->details( $request, is_numeric( $request['id'] ) ? (int) $request['id'] : 0 );

		return $details instanceof WP_Error ? $details : parent::prepare_item_for_database( $request );
	}

	/**
	 * Says whether the page lacks somebody who is responsible, or a day for its review.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request    Request.
	 * @param int             $post_id    ID of the page, or 0 for a new one.
	 * @param int|null        $start      Moment at which it goes live, as Unix time, or null if it is out already.
	 * @param bool            $is_planned Whether it was scheduled for that moment before.
	 * @return WP_Error|null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function missing( WP_REST_Request $request, int $post_id, ?int $start, bool $is_planned ): ?WP_Error {
		$details = $this->details( $request, $post_id );
		if ( $details instanceof WP_Error ) {
			return $details;
		}

		$is_going = null !== $start && ! $is_planned;

		// A page that is out, or goes out at the time that was chosen before, must not lose them either.
		return $details->refusal( $is_going || Details::of( $post_id )->loses( $details ) ? $start ?? time() : null );
	}

	/**
	 * Stores the details.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the page.
	 * @return WP_Error|null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function store( WP_REST_Request $request, int $post_id ): ?WP_Error {
		$details = $this->details( $request, $post_id );
		$is_sent = isset( $request['responsible'] ) || isset( $request['review_date'] );
		if ( ! $is_sent || $details instanceof WP_Error || $post_id < 1 ) {
			return $details instanceof WP_Error ? $details : null;
		}

		return $details->store( $post_id ) ? null : new WP_Error( 'intrapress_info_page_unwritten', __( 'Not everything about the info page could be stored. Please look at what it has now.', 'intrapress' ), array( 'status' => 500 ) );
	}

	/**
	 * Returns a list, and loads the people who are responsible for its pages at once.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$load = static function ( mixed $posts ): mixed {
			if ( is_array( $posts ) ) {
				Details::load_people( array_map( static fn ( mixed $post ): int => $post instanceof WP_Post && Post_Type::NAME === $post->post_type ? $post->ID : 0, $posts ) );
			}

			return $posts;
		};
		add_filter( 'the_posts', $load, PHP_INT_MAX );
		try {
			return parent::get_items( $request );
		} finally {
			remove_filter( 'the_posts', $load, PHP_INT_MAX );
		}
	}

	/**
	 * Prepares a page for the answer. Everybody who sees it learns who is responsible, by name. The account and the day are for those who may edit it.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post         $item    Page.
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
		$person  = $details->person();
		$values  = array(
			'responsible'      => $person->ID ?? 0,
			'responsible_name' => $person->display_name ?? '',
			'review_date'      => $details->review_date,
		);
		$fields  = $this->get_fields_for_response( $request );
		$values  = array_filter( $values, static fn ( string $name ): bool => rest_is_field_included( $name, $fields ), ARRAY_FILTER_USE_KEY );
		$context = $request['context'];
		// Another plugin can ask without a context. As in WordPress that is one for readers.
		$response->set_data( $data + (array) $this->filter_response_by_context( $values, is_string( $context ) && '' !== $context ? $context : 'view' ) );

		return $response;
	}
}
