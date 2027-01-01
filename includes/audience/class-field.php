<?php
/**
 * Audience and sender of a content in the REST API.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Capabilities;
use IntraPress\Permissions\Scope;
use stdClass;
use WP_Error;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the fields `audience` and `sender` to every content type that has one, and reads what is sent.
 *
 * WordPress stores such a field after the content. So the rules are checked before that, and a content with a rule that is refused is not saved at all. While they are
 * written they are checked again, by `Editor`.
 *
 * Only whoever may edit the content reads its audience: who else gets it is no business of its readers. In whose name it is written they see, as a name without the IDs behind it.
 *
 * @since 0.1.0
 */
final class Field {

	/**
	 * Name of the field.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NAME = 'audience';

	/**
	 * Name of the field for the sender.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SENDER = 'sender';

	/**
	 * Name of the field with the name of the sender.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const SENDER_NAME = 'sender_name';

	/**
	 * Name of the field with the names of several senders.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const SENDER_NAMES = 'sender_names';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'add' ) );
	}

	/**
	 * Adds the fields to the content types.
	 *
	 * @since 0.1.0
	 */
	public static function add(): void {
		foreach ( Audiences::types() as $type ) {
			register_rest_field(
				$type,
				self::NAME,
				array(
					'get_callback'    => array( self::class, 'get' ),
					'update_callback' => array( self::class, 'update' ),
					'schema'          => array( 'context' => array( 'edit' ) ) + self::schema(),
				)
			);
		}
		foreach ( Senders::types() as $type ) {
			register_rest_field(
				$type,
				self::SENDER,
				array(
					'get_callback'    => array( self::class, 'get_sender' ),
					'update_callback' => array( self::class, 'update' ),
					'schema'          => array(
						'description' => __( 'Area in whose name the content is written, such as "organization", "human_resources", "location-7", "department-12" or "department-12-location-7". Empty as long as none is chosen.', 'intrapress' ),
						'type'        => array( 'string', 'null' ),
						'context'     => array( 'edit' ),
					),
				)
			);
			register_rest_field(
				$type,
				self::SENDER_NAME,
				array(
					'get_callback' => array( self::class, 'get_sender_name' ),
					'schema'       => array(
						'description' => __( 'Name of the area in whose name the content is written.', 'intrapress' ),
						'type'        => 'string',
						'context'     => array( 'view', 'edit', 'embed' ),
						'readonly'    => true,
					),
				)
			);
		}
		foreach ( Senders::types() as $type ) {
			register_rest_field(
				$type,
				self::SENDER_NAMES,
				array(
					'get_callback' => array( self::class, 'get_sender_names' ),
					'schema'       => array(
						'description' => __( 'Names of the areas if several are stored by mistake, for whoever may edit the content. Then one of them has to be chosen. Empty otherwise.', 'intrapress' ),
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'context'     => array( 'edit' ),
						'readonly'    => true,
					),
				)
			);
		}
		foreach ( array_unique( array( ...Audiences::types(), ...Senders::types() ) ) as $type ) {
			add_filter( "rest_pre_insert_$type", array( self::class, 'check' ), 10, 2 );
		}
	}

	/**
	 * Returns the schema.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, mixed>
	 */
	public static function schema(): array {
		$id = static fn ( string $description ): array => array(
			'description' => $description,
			'type'        => 'integer',
			'minimum'     => 0,
			'default'     => 0,
		);

		return array(
			'description' => __( 'Rules that say for whom the content is meant. One of them is enough, and without any it is for nobody.', 'intrapress' ),
			'type'        => array( 'array', 'null' ),
			'maxItems'    => Audiences::LIMIT,
			'items'       => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'type'            => array(
						'description' => __( 'What the rule is about. Everything a place names has to be true in the same assignment.', 'intrapress' ),
						'type'        => 'string',
						'enum'        => array_column( Rule_Type::cases(), 'value' ),
						'required'    => true,
					),
					'department'      => $id( __( 'The ID of a department, or 0 for any.', 'intrapress' ) ),
					'sub_departments' => array(
						'description' => __( 'Whether the departments below it belong to it, also those that are added later.', 'intrapress' ),
						'type'        => 'boolean',
						'default'     => true,
					),
					'location'        => $id( __( 'The ID of a location, or 0 for any.', 'intrapress' ) ),
					'region'          => $id( __( 'The ID of a region, or 0 for any.', 'intrapress' ) ),
					'position'        => $id( __( 'The ID of a position, or 0 for any.', 'intrapress' ) ),
					'committee'       => $id( __( 'The ID of a committee, or 0.', 'intrapress' ) ),
					'label'           => array(
						'description' => __( 'The rule as text.', 'intrapress' ),
						'type'        => 'string',
						'readonly'    => true,
					),
					'text'            => array(
						'description' => __( 'The rule in the words its readers see.', 'intrapress' ),
						'type'        => 'string',
						'readonly'    => true,
					),
				),
			),
		);
	}

	/**
	 * Returns a rule in the form of the REST API.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule $rule Rule.
	 * @return array<string, string|int|bool>
	 */
	public static function values( Rule $rule ): array {
		return array(
			'type'            => $rule->type->value,
			'department'      => $rule->department_id,
			'sub_departments' => $rule->with_sub_departments,
			'location'        => $rule->location_id,
			'region'          => $rule->region_id,
			'position'        => $rule->position_id,
			'committee'       => $rule->committee_id,
			'label'           => $rule->label(),
			'text'            => $rule->text(),
		);
	}

	/**
	 * Returns the rules of a content.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $content Prepared content.
	 * @return list<array<string, string|int|bool>>|null Null if they could not be read, so that nobody takes them for none.
	 */
	public static function get( array $content ): ?array {
		$rules = Audiences::of( is_numeric( $content['id'] ?? null ) ? (int) $content['id'] : 0 );

		return $rules instanceof WP_Error ? null : array_map( array( self::class, 'values' ), $rules );
	}

	/**
	 * Returns the sender of a content.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $content Prepared content.
	 * @return string|null Key, empty if none is chosen yet, or null if it could not be read, if there are several or if this version does not know it.
	 */
	public static function get_sender( array $content ): ?string {
		$sender = Senders::of( is_numeric( $content['id'] ?? null ) ? (int) $content['id'] : 0 );

		return $sender instanceof WP_Error ? null : ( null === $sender ? '' : Senders::key( $sender ) );
	}

	/**
	 * Returns the name of the sender of a content.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $content Prepared content.
	 * @return string
	 */
	public static function get_sender_name( array $content ): string {
		$sender = Senders::of( is_numeric( $content['id'] ?? null ) ? (int) $content['id'] : 0 );

		return null === $sender ? '' : Senders::name( $sender instanceof WP_Error ? null : $sender );
	}

	/**
	 * Returns the names of the senders if a content has several.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $content Prepared content.
	 * @return list<string>
	 */
	public static function get_sender_names( array $content ): array {
		return Senders::several( is_numeric( $content['id'] ?? null ) ? (int) $content['id'] : 0 );
	}

	/**
	 * Reads sender and rules from a request.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the content, or 0 for a new one.
	 * @return array{Scope|null, list<Rule>|null}|WP_Error Null for what was not sent.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function sent( WP_REST_Request $request, int $post_id ): array|WP_Error {
		$rules  = isset( $request[ self::NAME ] ) ? self::parse( $request[ self::NAME ] ) : null;
		$key    = $request[ self::SENDER ];
		$sender = is_string( $key ) && '' !== $key ? Senders::from_key( $key ) : null;
		if ( $rules instanceof WP_Error ) {
			return $rules;
		}
		// The editor sends back that there is none. But there is no way to take one away, since the content would belong to nobody.
		if ( null !== $key && null === $sender && ( '' !== $key || ( $post_id > 0 && null !== Senders::of( $post_id, true ) ) ) ) {
			return Senders::refuse( __( 'Choose the area in whose name you write.', 'intrapress' ) );
		}

		return array( $sender, $rules );
	}

	/**
	 * Returns sender and areas a content will have if a request is carried out, for the question whether it may go live.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the content, or 0 for a new one.
	 * @return array{Scope|WP_Error|null, list<Scope>|WP_Error}
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function after( WP_REST_Request $request, int $post_id ): array {
		$sent = self::sent( $request, $post_id );
		if ( $sent instanceof WP_Error ) {
			return array( $sent, $sent );
		}
		$before = $post_id > 0 ? Audiences::keys( $post_id ) : array();

		return array(
			$sent[0] ?? ( $post_id > 0 ? Senders::of( $post_id, true ) : null ),
			$before instanceof WP_Error ? $before : Areas::of_keys( $before, $sent[1] ?? Audiences::rules( $before ) ),
		);
	}

	/**
	 * Returns the rules that a request leaves out.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the content.
	 * @return string[]|WP_Error Keys of the rules.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function gone( WP_REST_Request $request, int $post_id ): array|WP_Error {
		$sent   = self::sent( $request, $post_id );
		$before = Audiences::keys( $post_id );

		return match ( true ) {
			$sent instanceof WP_Error   => $sent,
			$before instanceof WP_Error => $before,
			null === $sent[1]           => array(),
			default                     => array_diff( $before, array_map( static fn ( Rule $rule ): string => $rule->key(), $sent[1] ) ),
		};
	}

	/**
	 * Refuses a content with a sender or a rule that is not possible, before anything of it is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param stdClass|WP_Error $content Content as it will be stored, or the refusal of somebody else.
	 * @param WP_REST_Request   $request Request.
	 * @return stdClass|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function check( stdClass|WP_Error $content, WP_REST_Request $request ): stdClass|WP_Error {
		if ( $content instanceof WP_Error || ( ! isset( $request[ self::NAME ] ) && ! isset( $request[ self::SENDER ] ) ) ) {
			return $content;
		}
		$id    = isset( $content->ID ) && is_numeric( $content->ID ) ? (int) $content->ID : 0;
		$type  = isset( $content->post_type ) && is_string( $content->post_type ) ? $content->post_type : (string) get_post_type( $id );
		$sent  = self::sent( $request, $id );
		$state = isset( $content->post_status ) && is_string( $content->post_status ) ? $content->post_status : null;
		$error = $sent instanceof WP_Error ? $sent : Editor::refusal( $id, $sent[0], $sent[1], Capabilities::may_write_as( Audiences::module( $type ) ), $state );

		return $error ?? $content;
	}

	/**
	 * Stores sender and rules. If both were sent, WordPress asks twice, and the first time does it for both.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed           $value   Value of the field.
	 * @param WP_Post         $post    Content.
	 * @param string          $name    Name of the field.
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function update( mixed $value, WP_Post $post, string $name, WP_REST_Request $request ): bool|WP_Error {
		if ( self::SENDER === $name && isset( $request[ self::NAME ] ) ) {
			return true;
		}

		return self::store( $request, $post ) ?? true;
	}

	/**
	 * Stores the sender and the rules of a request.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param WP_Post         $post    Content.
	 * @return WP_Error|null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public static function store( WP_REST_Request $request, WP_Post $post ): ?WP_Error {
		$sent = self::sent( $request, $post->ID );

		return match ( true ) {
			$sent instanceof WP_Error     => $sent,
			array( null, null ) === $sent => null,
			default                       => Editor::address( $post->ID, $sent[0], $sent[1], Capabilities::may_send_as( $post->ID ) ),
		};
	}

	/**
	 * Reads rules that were sent.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Rules in the form of the REST API.
	 * @return list<Rule>|WP_Error As they were sent, also if one is there twice: a refusal names the place of a rule in this list.
	 */
	public static function parse( mixed $value ): array|WP_Error {
		$rules = array();
		foreach ( is_array( $value ) ? array_values( $value ) : array( null ) as $index => $item ) {
			$rule = is_array( $item ) ? self::rule( $item ) : null;
			if ( null === $rule ) {
				return Rules::refuse( $index, __( 'It has to name a department, a location or region, or a position, or be the whole organization and nothing else.', 'intrapress' ) );
			}
			$rules[] = $rule;
		}

		return $rules;
	}

	/**
	 * Reads one rule.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $values Values.
	 * @return Rule|null Null if it is none, or has something that does not belong to its kind: without that, the content would reach other people than was said.
	 */
	private static function rule( array $values ): ?Rule {
		$ids = array();
		foreach ( array( 'department', 'location', 'region', 'position', 'committee' ) as $name ) {
			$id = filter_var( $values[ $name ] ?? 0, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );
			if ( false === $id ) {
				return null;
			}
			$ids[ $name ] = $id;
		}
		$with = $values['sub_departments'] ?? true;
		// WordPress has made it `true` or `false` by the schema.
		if ( ! is_bool( $with ) ) {
			return null;
		}
		$type  = is_string( $values['type'] ?? null ) ? Rule_Type::tryFrom( $values['type'] ) : null;
		$place = $ids['department'] + $ids['location'] + $ids['region'] + $ids['position'];

		return match ( $type ) {
			Rule_Type::Organization => 0 === $place + $ids['committee'] ? Rule::organization() : null,
			Rule_Type::Place        => 0 === $ids['committee'] ? Rule::place( $ids['department'], $ids['location'], $ids['region'], $ids['position'], $with ) : null,
			Rule_Type::Committee    => 0 === $place ? Rule::committee( $ids['committee'] ) : null,
			null                    => null,
		};
	}
}
