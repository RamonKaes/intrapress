<?php
/**
 * Role that comes with a position.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Organization;

use IntraPress\Database\Term_Map;
use IntraPress\Permissions\Role;
use IntraPress\Permissions\Roles;

defined( 'ABSPATH' ) || exit;

/**
 * Stores with a position which role somebody gets who is assigned in it.
 *
 * It gives nobody a right by itself: somebody who may grant the role has to confirm it for each person, see `Role_By_Position`.
 *
 * @since 0.1.0
 */
final class Position_Role {

	/**
	 * Key of the term meta: the key of the role, empty or missing for none.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const KEY = '_intrapress_role';

	/**
	 * Registers the field.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		register_term_meta(
			Positions::NAME,
			self::KEY,
			array(
				'type'              => 'string',
				'label'             => __( 'Role', 'intrapress' ),
				'description'       => __( 'The role that comes with the position, or an empty text for none. It holds for a person once somebody who may grant it has confirmed it.', 'intrapress' ),
				'single'            => true,
				'default'           => '',
				'sanitize_callback' => array( self::class, 'normalize' ),
				'auth_callback'     => static fn ( bool $allowed, string $key, int $term_id, int $user_id ): bool => user_can( $user_id, 'edit_term', $term_id ),
				'show_in_rest'      => array(
					'name'   => 'role',
					'schema' => array( 'enum' => array( '', ...array_keys( self::choices() ) ) ),
				),
			)
		);
	}

	/**
	 * Returns the roles that can come with a position.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, Role> By key.
	 */
	public static function choices(): array {
		return array_filter( Roles::all(), static fn ( Role $role ): bool => $role->fits_positions() );
	}

	/**
	 * Brings a value into the form in which it is stored. What is no such role is none.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	public static function normalize( mixed $value ): string {
		return is_string( $value ) && isset( self::choices()[ $value ] ) ? $value : '';
	}

	/**
	 * Returns the role of every position.
	 *
	 * @since 0.1.0
	 *
	 * @return array<int, string>|null ID of the position to the key of the role, only those with one. Null if the database did not answer.
	 */
	public static function all(): ?array {
		$roles = Term_Map::of( Positions::NAME, self::KEY, static fn ( array $positions ): array => array_filter( array_map( static fn ( array $position ): string => self::normalize( $position['value'] ), $positions ) ) );

		return null === $roles ? null : array_map( 'strval', $roles );
	}

	/**
	 * Returns the role of a position.
	 *
	 * @since 0.1.0
	 *
	 * @param int $position_id ID.
	 * @return Role|null Null if it has none, and also if the database did not answer.
	 */
	public static function of( int $position_id ): ?Role {
		return Roles::get( self::all()[ $position_id ] ?? '' );
	}
}
