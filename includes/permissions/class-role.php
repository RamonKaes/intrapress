<?php
/**
 * Role in the intranet.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * A set of rights that can be given to a person for an area.
 *
 * @since 0.1.0
 */
final class Role {

	/**
	 * Sets up a role.
	 *
	 * @since 0.1.0
	 *
	 * @param string       $key         Key, which is stored with a grant and never changes.
	 * @param Scope_Type[] $scopes      Kinds of areas it can be granted for.
	 * @param array        $rights      Rights by the key of the module, in the area for which it is granted.
	 * @param string[]     $grants      Keys of the roles that whoever has this one may grant in its area. It needs the right to edit grants as well.
	 * @param Scope|null   $name        Area that comes with the role, wherever it is granted: somebody writes in its name and has no rights for what others write.
	 * @param array        $name_rights Rights by the key of the module, in that area only.
	 *
	 * @phpstan-param list<Scope_Type>           $scopes
	 * @phpstan-param array<string, list<Right>> $rights
	 * @phpstan-param list<string>               $grants
	 * @phpstan-param array<string, list<Right>> $name_rights
	 */
	public function __construct(
		public readonly string $key,
		public readonly array $scopes,
		public readonly array $rights,
		public readonly array $grants = array(),
		public readonly ?Scope $name = null,
		public readonly array $name_rights = array(),
	) {}

	/**
	 * Returns the name for people.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function label(): string {
		return Roles::label( $this->key );
	}

	/**
	 * Tells whether the role can be granted for an area.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $scope Area.
	 * @return bool
	 */
	public function fits( Scope $scope ): bool {
		return in_array( $scope->type, $this->scopes, true );
	}

	/**
	 * Returns the area in which the role holds if it comes with a position in a department.
	 *
	 * It is the place of the assignment, or its location for a role that is only for locations.
	 *
	 * @since 0.1.0
	 *
	 * @param int $department_id ID of the department.
	 * @param int $location_id   ID of the location, or 0 for all.
	 * @return Scope|null Null if the role has no area there.
	 */
	public function area_at( int $department_id, int $location_id ): ?Scope {
		$place = Scope::of_place( $department_id, $location_id );
		if ( $department_id > 0 && $this->fits( $place ) ) {
			return $place;
		}
		$location = Scope::location( $location_id );

		return $department_id > 0 && $location_id > 0 && $this->fits( $location ) ? $location : null;
	}

	/**
	 * Tells whether the role can come with a position. Those for the whole organization or a committee cannot: no assignment says that somebody
	 * works there.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function fits_positions(): bool {
		return null !== $this->area_at( 1, 1 );
	}

	/**
	 * Tells whether the role has a right in an area where it holds.
	 *
	 * @since 0.1.0
	 *
	 * @param Module $module Module.
	 * @param Right  $right  Right.
	 * @param Scope  $area   Area for which it was granted, or the one that comes with it.
	 * @return bool
	 */
	public function allows( Module $module, Right $right, Scope $area ): bool {
		$rights = true === $this->name?->equals( $area ) ? $this->name_rights : $this->rights;

		return in_array( $right, $rights[ $module->value ] ?? array(), true );
	}
}
