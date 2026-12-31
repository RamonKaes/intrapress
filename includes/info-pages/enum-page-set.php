<?php
/**
 * Kinds of areas with their own suggestions for info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;

defined( 'ABSPATH' ) || exit;

/**
 * Says which suggestions belong to an area: a location needs other pages than a department. Each set is a category of block patterns.
 *
 * @since 0.1.0
 */
enum Page_Set: string {

	/**
	 * Pages of the whole organization and of human resources.
	 *
	 * @since 0.1.0
	 */
	case Organization = 'organization';

	/**
	 * Pages of a location.
	 *
	 * @since 0.1.0
	 */
	case Location = 'location';

	/**
	 * Pages of a department, or of its team at a location.
	 *
	 * @since 0.1.0
	 */
	case Department = 'department';

	/**
	 * Returns the set for an area.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area Area.
	 * @return self|null Null if there are no suggestions for this kind of area.
	 */
	public static function of( Scope $area ): ?self {
		return match ( $area->type ) {
			Scope_Type::Organization, Scope_Type::Human_Resources => self::Organization,
			Scope_Type::Location                                  => self::Location,
			Scope_Type::Department, Scope_Type::Team              => self::Department,
			default                                               => null,
		};
	}

	/**
	 * Returns the name of the category of block patterns.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function category(): string {
		return "intrapress-info-$this->value";
	}

	/**
	 * Returns the name of the category for people.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::Organization => __( 'Info Pages of the Organization', 'intrapress' ),
			self::Location     => __( 'Info Pages of a Location', 'intrapress' ),
			self::Department   => __( 'Info Pages of a Department', 'intrapress' ),
		};
	}
}
