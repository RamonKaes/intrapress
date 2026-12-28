<?php
/**
 * Audience of a content in the REST API.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Capabilities;
use stdClass;
use WP_Error;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the field `audience` to every content type that has one, and reads what is sent.
 *
 * WordPress stores such a field after the content. So the rules are checked before that, and a content with a rule that is refused is not saved at all. While they are
 * written they are checked again, by `Editor`.
 *
 * Only whoever may edit the content reads it: who else gets it is no business of its readers.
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
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'add' ) );
	}

	/**
	 * Adds the field to the content types.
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
	 * Refuses a content with a rule that is not possible, before anything of it is stored.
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
		if ( $content instanceof WP_Error || ! isset( $request[ self::NAME ] ) ) {
			return $content;
		}
		$rules  = self::parse( $request[ self::NAME ] );
		$id     = isset( $content->ID ) && is_numeric( $content->ID ) ? (int) $content->ID : 0;
		$before = $id > 0 ? Audiences::keys( $id ) : array();
		$type   = isset( $content->post_type ) && is_string( $content->post_type ) ? $content->post_type : '';
		$error  = match ( true ) {
			$rules instanceof WP_Error  => $rules,
			$before instanceof WP_Error => $before,
			default                     => Rules::check( $rules, $before, $id > 0 ? Capabilities::may_change_audience( $id ) : Capabilities::may_address( Audiences::module( $type ) ) ),
		};

		return $error ?? $content;
	}

	/**
	 * Stores the rules.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $value Rules as they were sent.
	 * @param WP_Post $post  Content.
	 * @return true|WP_Error
	 */
	public static function update( mixed $value, WP_Post $post ): bool|WP_Error {
		$rules  = self::parse( $value );
		$stored = $rules instanceof WP_Error ? $rules : Editor::set( $post->ID, $rules, Capabilities::may_change_audience( $post->ID ) );

		return $stored instanceof WP_Error ? $stored : true;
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
