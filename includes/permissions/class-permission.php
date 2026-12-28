<?php
/**
 * Permission of a person.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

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
	 * @param Role       $role   Role.
	 * @param Scope      $scope  Area.
	 * @param Source     $source Where it comes from.
	 * @param Grant|null $grant  Grant with its days and whoever granted it, or null if it comes without one.
	 */
	public function __construct(
		public readonly Role $role,
		public readonly Scope $scope,
		public readonly Source $source,
		public readonly ?Grant $grant = null,
	) {}
}
