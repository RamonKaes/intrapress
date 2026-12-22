<?php
/**
 * REST API of the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Audit\Action;
use IntraPress\Audit\Entry;
use IntraPress\Audit\Object_Type;
use IntraPress\Audit\Origin;
use IntraPress\Audit\People;
use IntraPress\Audit\Query;
use IntraPress\Capabilities;
use WP_Error;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Reads the audit log, in the way of `WP_REST_Comments_Controller`. There is no route to write.
 *
 * @since 0.1.0
 *
 * @phpstan-import-type Filters from Query
 */
final class Audit_Log_Controller extends WP_REST_Controller {

	/**
	 * Namespace of the routes.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const ROUTES = 'intrapress/v1';

	/**
	 * Base of the routes.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const BASE = 'audit-log';

	/**
	 * Last moment the database and strtotime() can read: 9999-12-31 23:59:59 in UTC.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const LAST_MOMENT = 253402300799;

	/**
	 * Sets up the routes.
	 *
	 * @since 0.1.0
	 */
	public function __construct() {
		$this->namespace = self::ROUTES;
		$this->rest_base = self::BASE;
	}

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( new self(), 'register_routes' ) );
	}

	/**
	 * Registers the routes.
	 *
	 * @since 0.1.0
	 */
	public function register_routes(): void {
		register_rest_route(
			self::ROUTES,
			'/' . self::BASE,
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $this->get_collection_params(),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
		register_rest_route(
			self::ROUTES,
			'/' . self::BASE . '/(?P<id>[\d]+)',
			array(
				'args'   => array(
					'id' => array(
						'description' => __( 'Unique identifier for the entry.', 'intrapress' ),
						'type'        => 'integer',
					),
				),
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_item' ),
					'permission_callback' => array( $this, 'get_item_permissions_check' ),
					'args'                => array(
						'context' => $this->get_context_param( array( 'default' => 'view' ) ),
					),
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
	}

	/**
	 * Checks whether the user may read the log.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_items_permissions_check( $request ) {
		if ( ! current_user_can( Capabilities::READ_AUDIT_LOG ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to read the audit log.', 'intrapress' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Checks whether the user may read an entry. Whether it exists is said only to those who may.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function get_item_permissions_check( $request ) {
		return $this->get_items_permissions_check( $request );
	}

	/**
	 * Returns a page of entries.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_items( $request ) {
		$filters = self::filters( $request );
		if ( $filters instanceof WP_Error ) {
			return $filters;
		}

		// WordPress checks no parameter that is null, as JSON can have it.
		$page     = max( 1, self::int( $request['page'] ) );
		$per_page = max( 1, self::int( $request['per_page'] ) );
		$found    = Query::find( $filters, $page, $per_page, 'desc' === $request['order'] );
		if ( $found instanceof WP_Error ) {
			return $found;
		}
		$pages = (int) ceil( $found['total'] / $per_page );
		if ( $page > $pages && $found['total'] > 0 ) {
			return new WP_Error(
				'rest_audit_log_invalid_page_number',
				__( 'The page number requested is larger than the number of pages available.', 'intrapress' ),
				array( 'status' => 400 )
			);
		}

		$items = array();
		if ( 'HEAD' !== $request->get_method() ) {
			People::prime( $found['entries'] );
			foreach ( $found['entries'] as $entry ) {
				$items[] = $this->prepare_response_for_collection( $this->prepare_item_for_response( $entry, $request ) );
			}
		}

		$response = new WP_REST_Response( $items );
		$response->header( 'X-WP-Total', (string) $found['total'] );
		$response->header( 'X-WP-TotalPages', (string) $pages );

		$base = add_query_arg( urlencode_deep( $request->get_query_params() ), rest_url( self::ROUTES . '/' . self::BASE ) );
		if ( $page > 1 ) {
			$response->link_header( 'prev', add_query_arg( 'page', max( 1, min( $page - 1, $pages ) ), $base ) );
		}
		if ( $pages > $page ) {
			$response->link_header( 'next', add_query_arg( 'page', $page + 1, $base ) );
		}

		return $response;
	}

	/**
	 * Reads the conditions from a request.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return array|WP_Error Conditions for Query::find().
	 *
	 * @phpstan-return Filters|WP_Error
	 */
	private static function filters( WP_REST_Request $request ): array|WP_Error {
		$filters = array();
		if ( isset( $request['object_type'] ) !== isset( $request['object_id'] ) ) {
			return new WP_Error(
				'rest_invalid_param',
				__( 'The kind and the ID of an object belong together.', 'intrapress' ),
				array( 'status' => 400 )
			);
		}
		if ( isset( $request['object_type'], $request['object_id'] ) ) {
			$filters['object_type'] = self::text( $request['object_type'] );
			$filters['object_id']   = self::int( $request['object_id'] );
		}
		if ( isset( $request['actor'] ) ) {
			$filters['actor_id'] = self::int( $request['actor'] );
		}
		if ( isset( $request['user'] ) ) {
			$filters['user_id'] = self::int( $request['user'] );
		}
		if ( isset( $request['action'] ) ) {
			$filters['action'] = self::text( $request['action'] );
		}
		// As in WordPress, the moments themselves are left out. The log knows no fractions of a second.
		$after = self::timestamp( $request['after'] );
		if ( null !== $after ) {
			$filters['from'] = gmdate( 'Y-m-d H:i:s', min( $after + 1, self::LAST_MOMENT ) );
		}
		$before = self::timestamp( $request['before'] );
		if ( null !== $before ) {
			$filters['until'] = gmdate( 'Y-m-d H:i:s', $before );
		}

		$search = trim( self::text( $request['search'] ) );
		if ( '' !== $search ) {
			$people = People::search( $search );
			if ( null === $people ) {
				return new WP_Error(
					'rest_audit_log_search_too_wide',
					/* translators: %s: number of people. */
					sprintf( __( 'The search matches more than %s people. Please enter more of the name.', 'intrapress' ), number_format_i18n( People::SEARCH_LIMIT ) ),
					array( 'status' => 400 )
				);
			}
			$filters['people'] = $people;
		}

		return $filters;
	}

	/**
	 * Returns a parameter the schema has checked to be a whole number.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return int
	 */
	private static function int( mixed $value ): int {
		return is_numeric( $value ) ? (int) $value : 0;
	}

	/**
	 * Returns a parameter the schema has checked to be a text.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function text( mixed $value ): string {
		return is_string( $value ) ? $value : '';
	}

	/**
	 * Reads a date. Without a time zone it is in that of the site, as everywhere in the REST API.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return ?int Timestamp.
	 */
	private static function timestamp( mixed $value ): ?int {
		$dates = is_string( $value ) ? rest_get_date_with_gmt( $value ) : null;

		if ( ! is_array( $dates ) || ! is_string( $dates[1] ?? null ) ) {
			return null;
		}
		$time = strtotime( $dates[1] . ' UTC' );

		// In UTC the last evening of the year 9999 can be in the year 10000.
		return false === $time ? self::LAST_MOMENT : $time;
	}

	/**
	 * Returns an entry.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_item( $request ) {
		$entry = Query::get( self::int( $request['id'] ) );
		if ( $entry instanceof WP_Error ) {
			return $entry;
		}
		if ( null === $entry ) {
			return new WP_Error( 'rest_audit_log_invalid_id', __( 'Invalid entry ID.', 'intrapress' ), array( 'status' => 404 ) );
		}

		return $this->prepare_item_for_response( $entry, $request );
	}

	/**
	 * Prepares an entry for the response.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry           $item    Entry.
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function prepare_item_for_response( $item, $request ) {
		$fields = $this->get_fields_for_response( $request );
		$values = array(
			'id'          => $item->id,
			'date'        => mysql_to_rfc3339( get_date_from_gmt( $item->created_at ) ),
			'date_gmt'    => mysql_to_rfc3339( $item->created_at ),
			'actor'       => $item->actor_id,
			'origin'      => $item->origin,
			'action'      => $item->action,
			'object_type' => $item->object_type,
			'object_id'   => $item->object_id,
			'user'        => $item->user_id,
			'changes'     => $item->changes(),
		);
		$data   = array();
		foreach ( $values as $name => $value ) {
			if ( rest_is_field_included( $name, $fields ) ) {
				$data[ $name ] = $value;
			}
		}

		$context  = self::text( $request['context'] );
		$data     = $this->add_additional_fields_to_object( $data, $request );
		$response = new WP_REST_Response( $this->filter_response_by_context( $data, '' === $context ? 'view' : $context ) );
		if ( rest_is_field_included( '_links', $fields ) || rest_is_field_included( '_embedded', $fields ) ) {
			$response->add_links( $this->links( $item ) );
		}

		return $response;
	}

	/**
	 * Returns the links of an entry.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry $entry Entry.
	 * @return array<non-falsy-string, array<string, string|bool>>
	 */
	private function links( Entry $entry ): array {
		$base  = self::ROUTES . '/' . self::BASE;
		$links = array(
			'self'       => array( 'href' => rest_url( $base . '/' . $entry->id ) ),
			'collection' => array( 'href' => rest_url( $base ) ),
		);
		// Not to an account that is gone, nor to somebody else with the same ID.
		if ( null !== People::find( $entry->actor_id, $entry->created_at ) ) {
			$links['author'] = array(
				'href'       => rest_url( 'wp/v2/users/' . $entry->actor_id ),
				'embeddable' => true,
			);
		}

		return $links;
	}

	/**
	 * Returns the schema of an entry.
	 *
	 * @since 0.1.0
	 *
	 * @return array<mixed>
	 */
	public function get_item_schema() {
		if ( ! is_array( $this->schema ) || array() === $this->schema ) {
			$value        = array( 'string', 'integer', 'boolean', 'null' );
			$this->schema = array(
				'$schema'    => 'http://json-schema.org/draft-04/schema#',
				'title'      => 'intrapress-audit-log-entry',
				'type'       => 'object',
				'properties' => array(
					'id'          => self::property( __( 'Unique identifier for the entry.', 'intrapress' ), 'integer' ),
					'date'        => self::property( __( "The date of the change, in the site's timezone.", 'intrapress' ), 'string', array( 'format' => 'date-time' ) ),
					'date_gmt'    => self::property( __( 'The date of the change, as GMT.', 'intrapress' ), 'string', array( 'format' => 'date-time' ) ),
					'actor'       => self::property( __( 'The ID of the user who made the change, or 0 if nobody was logged in.', 'intrapress' ), 'integer' ),
					'origin'      => self::property( __( 'How the change was made.', 'intrapress' ), 'string', array( 'enum' => array_column( Origin::cases(), 'value' ) ) ),
					'action'      => self::property( __( 'What was changed.', 'intrapress' ), 'string' ),
					'object_type' => self::property( __( 'The kind of object the change is about.', 'intrapress' ), 'string' ),
					'object_id'   => self::property( __( 'The ID of the object, or 0 if it has none.', 'intrapress' ), 'integer' ),
					'user'        => self::property( __( 'The ID of the user the change is about, or 0.', 'intrapress' ), 'integer' ),
					'changes'     => self::property(
						__( 'The values before and after, by field. Empty in protected areas.', 'intrapress' ),
						'array',
						array(
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'field'  => self::property( __( 'The name of the field.', 'intrapress' ), 'string' ),
									'before' => self::property( __( 'The value before the change, or null for none.', 'intrapress' ), $value ),
									'after'  => self::property( __( 'The value after the change, or null for none.', 'intrapress' ), $value ),
								),
							),
						)
					),
				),
			);
		}

		return $this->add_additional_fields_schema( $this->schema );
	}

	/**
	 * Describes a property of the schema.
	 *
	 * @since 0.1.0
	 *
	 * @param string               $description Description.
	 * @param string|string[]      $type        Type, or several.
	 * @param array<string, mixed> $more        Further keywords.
	 * @return array<string, mixed>
	 */
	private static function property( string $description, string|array $type, array $more = array() ): array {
		return array(
			'description' => $description,
			'type'        => $type,
			'context'     => array( 'view', 'embed' ),
			'readonly'    => true,
		) + $more;
	}

	/**
	 * Returns the parameters of the collection.
	 *
	 * @since 0.1.0
	 *
	 * @return array<mixed>
	 */
	public function get_collection_params() {
		$params            = parent::get_collection_params();
		$params['context'] = $this->get_context_param( array( 'default' => 'view' ) );
		$params['search']  = array( 'description' => __( 'Limit results to changes made by or about users whose name contains this, or whose ID it is. For users you may list, also whose username or email address contains it.', 'intrapress' ) ) + (array) $params['search'];

		$user = array(
			'type'    => 'integer',
			'minimum' => 0,
		);

		$params['actor']       = array( 'description' => __( 'Limit results to changes made by a user, or 0 for those without one.', 'intrapress' ) ) + $user;
		$params['user']        = array( 'description' => __( 'Limit results to changes about a user, or 0 for those about none.', 'intrapress' ) ) + $user;
		$params['action']      = array(
			'description' => __( 'Limit results to an action.', 'intrapress' ),
			'type'        => 'string',
			'enum'        => array_column( Action::cases(), 'value' ),
		);
		$params['object_type'] = array(
			'description' => __( 'Limit results to an object, together with its ID.', 'intrapress' ),
			'type'        => 'string',
			'enum'        => array_column( Object_Type::cases(), 'value' ),
		);
		$params['object_id']   = array( 'description' => __( 'Limit results to an object, together with its kind.', 'intrapress' ) ) + $user;
		$params['after']       = array(
			'description' => __( 'Limit results to changes after a given ISO8601 compliant date.', 'intrapress' ),
			'type'        => 'string',
			'format'      => 'date-time',
		);
		$params['before']      = array(
			'description' => __( 'Limit results to changes before a given ISO8601 compliant date.', 'intrapress' ),
			'type'        => 'string',
			'format'      => 'date-time',
		);
		$params['order']       = array(
			'description' => __( 'Order sort attribute ascending or descending.', 'intrapress' ),
			'type'        => 'string',
			'default'     => 'desc',
			'enum'        => array( 'asc', 'desc' ),
		);

		return $params;
	}
}
