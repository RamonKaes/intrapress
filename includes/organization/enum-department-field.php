<?php
/**
 * Fields of a department.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Organization;

use IntraPress\Capabilities;
use IntraPress\Locations\Post_Type;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what is stored about a department besides name, parent and description, each as a term meta.
 *
 * The form, the REST API and the database use the same rule for what a value may be.
 *
 * @since 0.1.0
 */
enum Department_Field: string {

	/**
	 * Locations the department exists at: a list of IDs, `array( self::ALL )` for all of them, also future ones,
	 * and an empty list as long as nobody has said it.
	 *
	 * @since 0.1.0
	 */
	case Locations = 'locations';

	/**
	 * Whether the rights for the department also hold for its sub-departments. It has no effect on audiences, see docs/audiences.md.
	 *
	 * @since 0.1.0
	 */
	case Inheritance = 'inheritance';

	/**
	 * Stands for all locations, as the 0 in the column `location_id` of the assignments.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const ALL = 0;

	/**
	 * Returns the key of the term meta.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function key(): string {
		return '_intrapress_' . $this->value;
	}

	/**
	 * Registers the term meta.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		register_term_meta(
			Departments::NAME,
			$this->key(),
			array(
				'type'              => self::Locations === $this ? 'array' : 'boolean',
				'label'             => $this->label(),
				'description'       => $this->description(),
				'single'            => true,
				'default'           => $this->none(),
				'sanitize_callback' => fn ( mixed $value ): array|bool => $this->normalize( $value ) ?? $this->none(),
				'auth_callback'     => fn ( bool $allowed, string $key, int $term_id, int $user_id ): bool => user_can( $user_id, 'edit_term', $term_id ) && ( self::Inheritance !== $this || user_can( $user_id, Capabilities::MANAGE_DEPARTMENTS ) ),
				'show_in_rest'      => array(
					'name'   => $this->value,
					'schema' => self::Locations === $this ? array(
						'items' => array(
							'type'    => 'integer',
							'minimum' => 0,
						),
					) : array(),
				),
			)
		);
	}

	/**
	 * Returns the value of a department for which nothing was chosen.
	 *
	 * @since 0.1.0
	 *
	 * @return ($this is self::Locations ? array{} : true)
	 */
	private function none(): array|bool {
		return self::Locations === $this ? array() : true;
	}

	/**
	 * Brings a value into the form in which it is stored.
	 *
	 * Nothing that is no number may become a 0: that would be all locations.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value, without slashes.
	 * @return int[]|bool|null Null if the field does not accept it.
	 */
	public function normalize( mixed $value ): array|bool|null {
		if ( self::Inheritance === $this ) {
			return match ( $value ) {
				true, 1, '1'      => true,
				false, 0, '0', '' => false,
				default           => null,
			};
		}
		$ids = self::ids( $value );
		if ( null === $ids || array( self::ALL ) === $ids ) {
			return $ids;
		}
		_prime_post_caches( $ids, false, false );
		foreach ( $ids as $id ) {
			if ( Post_Type::NAME !== get_post_type( $id ) || 'auto-draft' === get_post_status( $id ) ) {
				return null;
			}
		}

		return $ids;
	}

	/**
	 * Reads a list of IDs, each once. All locations and one more are all locations.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return int[]|null Null if it is none.
	 */
	private static function ids( mixed $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$ids = array();
		foreach ( $value as $id ) {
			$id = is_int( $id ) || is_string( $id ) ? filter_var( $id, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) ) : false;
			if ( false === $id ) {
				return null;
			}
			$ids[ $id ] = $id;
		}

		return isset( $ids[ self::ALL ] ) ? array( self::ALL ) : array_values( $ids );
	}

	/**
	 * Returns the value of a department. What is stored but not valid counts as not chosen.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the department.
	 * @return ($this is self::Locations ? int[] : bool)
	 */
	public function of( int $term_id ): array|bool {
		$value = get_metadata_raw( 'term', $term_id, $this->key(), true );
		if ( self::Locations === $this ) {
			return self::ids( $value ) ?? array();
		}

		return null === $value ? true : self::Inheritance->normalize( $value ) ?? true;
	}

	/**
	 * Returns the label.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::Locations   => __( 'Locations', 'intrapress' ),
			self::Inheritance => __( 'Inheritance', 'intrapress' ),
		};
	}

	/**
	 * Describes the value for those who use the REST API.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private function description(): string {
		return match ( $this ) {
			self::Locations   => __( 'IDs of the locations the department exists at. Only 0 for all locations, also future ones; an empty list as long as it is not known.', 'intrapress' ),
			self::Inheritance => __( 'Whether the rights for the department also hold for its sub-departments. If not, those for the departments above it do not reach them either. Who gets a content does not depend on it.', 'intrapress' ),
		};
	}

	/**
	 * Says why a value was refused.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function refusal(): string {
		return match ( $this ) {
			self::Locations   => __( 'One of the locations does not exist.', 'intrapress' ),
			self::Inheritance => __( 'Inheritance is either on or off.', 'intrapress' ),
		};
	}
}
