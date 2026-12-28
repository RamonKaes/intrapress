<?php
/**
 * Kinds of areas.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the areas for which a right can hold. The key is stored with a grant and never changes.
 *
 * Another kind needs a case here, an answer in `Scope::covers()` and roles that may have it. The table of the grants stays as it is.
 *
 * @since 0.1.0
 */
enum Scope_Type: string {

	/**
	 * The whole organization, without its protected areas.
	 *
	 * @since 0.1.0
	 */
	case Organization = 'organization';

	/**
	 * A location with everybody who works there.
	 *
	 * @since 0.1.0
	 */
	case Location = 'location';

	/**
	 * A department at all of its locations.
	 *
	 * @since 0.1.0
	 */
	case Department = 'department';

	/**
	 * A department at one location.
	 *
	 * @since 0.1.0
	 */
	case Team = 'team';

	/**
	 * A committee, which is protected.
	 *
	 * @since 0.1.0
	 */
	case Committee = 'committee';

	/**
	 * Human resources. It is no part of the organization that has people, but a name in which something is written, and it is never granted: it comes with the role.
	 *
	 * @since 0.1.0
	 */
	case Human_Resources = 'human_resources';

	/**
	 * What belongs to one person. Everybody has it for themselves, so it is never granted.
	 *
	 * @since 0.1.0
	 */
	case Person = 'person';

	/**
	 * Tells whether nobody reaches into such an area from outside. The audit log has no values about it either.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_protected(): bool {
		return match ( $this ) {
			self::Committee => true,
			self::Organization, self::Location, self::Department, self::Team, self::Human_Resources, self::Person => false,
		};
	}

	/**
	 * Tells whether whoever writes in the name of such an area may write to everybody outside of the protected ones. `Publishing` asks for it.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function writes_to_everybody(): bool {
		return match ( $this ) {
			self::Committee, self::Human_Resources => true,
			self::Organization, self::Location, self::Department, self::Team, self::Person => false,
		};
	}

	/**
	 * Returns the name for people.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::Organization    => __( 'Whole organization', 'intrapress' ),
			self::Location        => __( 'Location', 'intrapress' ),
			self::Department      => __( 'Department', 'intrapress' ),
			self::Team            => __( 'Department at one location', 'intrapress' ),
			self::Committee       => __( 'Committee', 'intrapress' ),
			self::Human_Resources => __( 'Human Resources', 'intrapress' ),
			self::Person          => __( 'Own data', 'intrapress' ),
		};
	}
}
