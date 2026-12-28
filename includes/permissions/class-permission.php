<?php
/**
 * Permission of a person.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Assignments\Assignment;

defined( 'ABSPATH' ) || exit;

/**
 * A role that a person has in an area, with everything that explains why. `Access` answers with these and not only with yes or no.
 *
 * @since 0.1.0
 */
final class Permission {

	/**
	 * Sets up a permission.
	 *
	 * @since 0.1.0
	 *
	 * @param Role            $role       Role.
	 * @param Scope           $scope      Area.
	 * @param Source          $source     Where it comes from.
	 * @param Grant|null      $grant      Grant with its days and whoever granted or confirmed it, or null if it comes without one.
	 * @param Assignment|null $assignment Assignment whose position brought it, or null.
	 * @param int[]           $path       IDs of the departments through which it came down to what was asked for: first the one of the area, last the one
	 *                                    that was asked for. Empty if nothing was inherited.
	 *
	 * @phpstan-param list<int> $path
	 */
	public function __construct(
		public readonly Role $role,
		public readonly Scope $scope,
		public readonly Source $source,
		public readonly ?Grant $grant = null,
		public readonly ?Assignment $assignment = null,
		public readonly array $path = array(),
	) {}

	/**
	 * Returns the permission for the area that comes with the role.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $scope Area.
	 * @return self
	 */
	public function in( Scope $scope ): self {
		return new self( $this->role, $scope, $this->source, $this->grant, $this->assignment );
	}

	/**
	 * Returns the same permission with the way it came down.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $path IDs of the departments.
	 * @return self
	 *
	 * @phpstan-param list<int> $path
	 */
	public function with_path( array $path ): self {
		return new self( $this->role, $this->scope, $this->source, $this->grant, $this->assignment, $path );
	}

	/**
	 * Tells whether it lasts at least as long as a grant. The first day does not matter: whoever has the permission has it now.
	 *
	 * @since 0.1.0
	 *
	 * @param Grant $grant Grant.
	 * @return bool
	 */
	public function outlasts( Grant $grant ): bool {
		$last_day = $this->grant?->last_day;

		return null === $last_day || ( null !== $grant->last_day && $grant->last_day <= $last_day );
	}
}
