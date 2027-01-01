<?php
/**
 * REST API for the editor of info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Admin\Info_Page_Form;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Field;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Rules;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Capabilities;
use IntraPress\Info_Pages\More_Readers;
use IntraPress\Info_Pages\New_Page;
use IntraPress\Info_Pages\Places;
use IntraPress\Info_Pages\Responsible;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_Post;
use WP_REST_Controller;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

defined( 'ABSPATH' ) || exit;

/**
 * Tells the panel of the block editor what depends on the area somebody has chosen, before the page is saved: where it can stand, and whose audience it can take over.
 *
 * It changes nothing, and nothing is decided here. Whether a page can be saved like that is asked again when it is.
 *
 * @since 0.1.0
 */
final class Info_Page_Editor_Controller extends WP_REST_Controller {

	/**
	 * Namespace of the routes.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const ROUTES = 'intrapress/v1';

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
		$id   = static fn ( string $description ): array => array(
			'description' => $description,
			'type'        => 'integer',
			'minimum'     => 0,
			'default'     => 0,
		);
		$args = array(
			'area' => array(
				'description' => __( 'Area of the page, as key.', 'intrapress' ),
				'type'        => 'string',
				'required'    => true,
			),
			'page' => $id( __( 'The ID of the page, or 0 for one that is not stored yet.', 'intrapress' ) ),
		);
		register_rest_route(
			self::ROUTES,
			'/info-page-places',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_items' ),
					'permission_callback' => array( $this, 'get_items_permissions_check' ),
					'args'                => $args,
				),
				'schema' => array( $this, 'get_public_item_schema' ),
			)
		);
		register_rest_route(
			self::ROUTES,
			'/info-page-audience',
			array(
				array(
					// The rules can be too long for an address, as in `Audience_Reach_Controller`.
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_item' ),
					'permission_callback' => array( $this, 'create_item_permissions_check' ),
					'args'                => $args + array(
						'parent'      => $id( __( 'The ID of the page above, or 0 for none.', 'intrapress' ) ),
						'responsible' => $id( __( 'The ID of the account of whoever is responsible, or 0 for nobody.', 'intrapress' ) ),
						Field::NAME   => array(
							'type'    => 'array',
							'default' => array(),
						) + Field::schema(),
					),
				),
				'schema' => array( self::class, 'audience_schema' ),
			)
		);
	}

	/**
	 * Checks whether somebody may write pages in the area.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items_permissions_check( $request ) {
		$area = self::area( $request );

		return $area instanceof Scope && New_Page::may_ask( $area, self::id( $request, 'page' ) ) ? true
			// The same for an area that does not exist.
			: new WP_Error( 'intrapress_cannot_write_there', __( 'Sorry, you are not allowed to write info pages for this area.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Checks the same.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item_permissions_check( $request ) {
		return $this->get_items_permissions_check( $request );
	}

	/**
	 * Returns the pages a page can stand below.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function get_items( $request ) {
		$area = self::area( $request );

		return new WP_REST_Response( $area instanceof Scope ? Places::of( $area, self::id( $request, 'page' ) ) : array() );
	}

	/**
	 * Returns the audiences a page can take over.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function create_item( $request ) {
		$rules = Field::parse( $request[ Field::NAME ] );
		$area  = self::area( $request );
		if ( $rules instanceof WP_Error || ! $area instanceof Scope ) {
			return $rules instanceof WP_Error ? $rules : new WP_REST_Response( array() );
		}
		$above = New_Page::above( $area, self::id( $request, 'parent' ) );
		$given = array(
			'of_area'  => New_Page::audience_of_area( $area ),
			'of_above' => New_Page::audience_of_above( $area, $above ),
		);
		foreach ( $given as $name => $audience ) {
			if ( $audience instanceof WP_Error ) {
				return $audience;
			}
			$given[ $name ] = null === $audience ? null : array_map( static fn ( Rule $rule ): array => Field::values( $rule ), $audience );
		}
		$user_id  = self::id( $request, 'responsible' );
		$page_id  = self::id( $request, 'page' );
		$stored   = $page_id > 0 ? Term_Store::keys( $page_id, Senders::TAXONOMY ) : array();
		$is_known = self::is_known( $rules, $area, $page_id );
		$rules    = $is_known ? $rules : array();
		// With another area nothing stands below it any more: the pages there stay in the old one. If several are stored, they stay with each of them that is chosen.
		$is_same = is_array( $stored ) && in_array( Senders::key( $area ), $stored, true );
		$below   = $is_known && $is_same ? More_Readers::below( $page_id, $rules ) : array();
		$name    = array() !== $rules && false === Responsible::belongs_to( $user_id, $rules ) ? get_userdata( $user_id ) : false;

		return new WP_REST_Response(
			$given + array(
				'is_above_known' => 0 === $above || current_user_can( 'edit_post', $above ),
				'more_readers'   => More_Readers::sentence( More_Readers::rules( $rules, $above ) ),
				'below'          => array_map(
					static fn ( WP_Post $page ): array => array(
						'id'    => $page->ID,
						'title' => Places::title( $page ),
						'link'  => (string) get_edit_post_link( $page, 'raw' ),
					),
					$below
				),
				'outsider'       => false === $name ? '' : Info_Page_Form::outsider( $name->display_name ),
			)
		);
	}

	/**
	 * Tells whether something can be said about rules: whoever asks may write to all they reach in the name of the area, or the page has them already and they may edit it. Otherwise the names in the answer would tell which departments and locations there are.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[] $rules   Rules.
	 * @param Scope  $area    Area of the page.
	 * @param int    $page_id ID of the page, 0 for one that is not stored yet.
	 * @return bool False also for what does not exist.
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	private static function is_known( array $rules, Scope $area, int $page_id ): bool {
		$stored = $page_id > 0 && current_user_can( 'edit_post', $page_id ) ? Audiences::keys( $page_id ) : array();
		$keys   = array_map( static fn ( Rule $rule ): string => $rule->key(), $rules );

		return ! $stored instanceof WP_Error && null === Rules::check( $rules, array_values( array_intersect( $stored, $keys ) ), Capabilities::may_address( Module::Info_Pages, $area ) );
	}

	/**
	 * Returns the area a request names.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return Scope|null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function area( WP_REST_Request $request ): ?Scope {
		return is_string( $request['area'] ) ? Senders::from_key( $request['area'] ) : null;
	}

	/**
	 * Returns an ID of a request.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param string          $name    Name of the parameter.
	 * @return int
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function id( WP_REST_Request $request, string $name ): int {
		return is_numeric( $request[ $name ] ) ? (int) $request[ $name ] : 0;
	}

	/**
	 * Returns the schema of a page something can stand below.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed>
	 */
	public function get_item_schema(): array {
		return self::schema_of(
			'info-page-place',
			array(
				'id'    => array( __( 'The ID of the page.', 'intrapress' ), 'integer' ),
				'title' => array( __( 'Its title, with its state if it is not published.', 'intrapress' ), 'string' ),
				'path'  => array( __( 'The same behind the titles of those above it.', 'intrapress' ), 'string' ),
				'level' => array( __( 'How many pages stand above it.', 'intrapress' ), 'integer' ),
			)
		);
	}

	/**
	 * Returns the schema of the audiences.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed>
	 */
	public static function audience_schema(): array {
		$rules = array( 'array', 'null' );

		return self::schema_of(
			'info-page-audience',
			array(
				'of_area'        => array( __( 'The audience the area gives, or null if you may not write to it.', 'intrapress' ), $rules ),
				'of_above'       => array( __( 'The audience of the page above. Null if there is none, or if you may not edit it or write to its audience.', 'intrapress' ), $rules ),
				'is_above_known' => array( __( 'Whether you may know the audience of the page above. Also true if there is no page above.', 'intrapress' ), 'boolean' ),
				'more_readers'   => array( __( 'A sentence that says so if the page reaches people who do not see the one above it. Empty otherwise, and if you may not edit that one or write to this audience.', 'intrapress' ), 'string' ),
				'below'          => array( __( 'The pages directly below it that reach people who do not see this one, as far as you may edit them: ID, title and address of the editor. None if you may not write to this audience.', 'intrapress' ), 'array' ),
				'outsider'       => array( __( 'A sentence that says so if the responsible person does not belong to the audience. Empty otherwise, and if you may not know it.', 'intrapress' ), 'string' ),
			)
		);
	}

	/**
	 * Returns a schema.
	 *
	 * @since 0.1.0
	 *
	 * @param string                                        $title      Name.
	 * @param array<string, array{string, string|string[]}> $properties Description and type of each property.
	 * @return array<string, mixed>
	 */
	private static function schema_of( string $title, array $properties ): array {
		return array(
			'$schema'    => 'http://json-schema.org/draft-04/schema#',
			'title'      => $title,
			'type'       => 'object',
			'properties' => array_map(
				static fn ( array $property ): array => array(
					'description' => $property[0],
					'type'        => $property[1],
					'readonly'    => true,
				),
				$properties
			),
		);
	}
}
