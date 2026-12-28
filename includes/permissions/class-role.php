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
	 * @param string       $key    Key, which is stored with a grant and never changes.
	 * @param Scope_Type[] $scopes Kinds of areas it can be granted for.
	 * @param array        $rights Rights by the key of the module.
	 *
	 * @phpstan-param list<Scope_Type>           $scopes
	 * @phpstan-param array<string, list<Right>> $rights
	 */
	public function __construct(
		public readonly string $key,
		public readonly array $scopes,
		public readonly array $rights,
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
	 * Tells whether the role has a right.
	 *
	 * @since 0.1.0
	 *
	 * @param Module $module Module.
	 * @param Right  $right  Right.
	 * @return bool
	 */
	public function allows( Module $module, Right $right ): bool {
		return in_array( $right, $this->rights[ $module->value ] ?? array(), true );
	}
}
