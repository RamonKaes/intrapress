<?php
/**
 * What an author can choose as audience.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Labels;
use IntraPress\Audience\Regions;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Departments;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Publishing;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says which departments, locations, regions and positions the field for the audience offers to somebody: those in the areas for which they may write, see `Own_Areas`.
 *
 * It is a help and no check. Whether a rule is possible is decided by `Audience\Rules` when it is saved.
 *
 * @since 0.1.0
 *
 * @phpstan-import-type Choice from Choices
 */
final class Audience_Choices {

	/**
	 * Sets up the choice.
	 *
	 * @since 0.1.0
	 *
	 * @param array[] $departments         Departments.
	 * @param array[] $locations           Locations.
	 * @param array[] $regions             Regions, none if the site does not use them as audience.
	 * @param array[] $positions           Positions.
	 * @param bool    $has_all_departments Whether they may write to all departments of a location.
	 * @param bool    $has_all_locations   Whether they may write to a department at all locations.
	 * @param bool    $has_organization    Whether they may write to the whole organization.
	 *
	 * @phpstan-param list<Choice> $departments
	 * @phpstan-param list<Choice> $locations
	 * @phpstan-param list<Choice> $regions
	 * @phpstan-param list<Choice> $positions
	 */
	private function __construct(
		public readonly array $departments = array(),
		public readonly array $locations = array(),
		public readonly array $regions = array(),
		public readonly array $positions = array(),
		public readonly bool $has_all_departments = false,
		public readonly bool $has_all_locations = false,
		public readonly bool $has_organization = false,
	) {}

	/**
	 * Works out the choice.
	 *
	 * @since 0.1.0
	 *
	 * @param int         $user_id ID of the author.
	 * @param Module|null $module  Module of the content.
	 * @param Scope|null  $sender  Area in whose name the content is written, or null for everybody they can write to in any name.
	 * @return self|WP_Error
	 */
	public static function of( int $user_id, ?Module $module, ?Scope $sender = null ): self|WP_Error {
		$areas = null === $module ? array() : Access::areas( $user_id, $module, Right::Publish );
		if ( is_array( $areas ) && false === $sender?->type->writes_to_everybody() ) {
			$areas = array_values( array_filter( $areas, static fn ( Scope $area ): bool => ! $area->type->writes_to_everybody() ) );
		}
		$own = $areas instanceof WP_Error || array() === $areas ? $areas : Own_Areas::of( Publishing::audiences( $areas ) );
		if ( $own instanceof WP_Error ) {
			return $own;
		}
		if ( array() === $own ) {
			return new self();
		}

		// The name of a sub-department has its parent behind it, as in the text of a rule. Which role comes with a position is no business of an author.
		return new self(
			array_map( static fn ( array $choice ): array => array( 'name' => Labels::department( $choice['value'] ) ) + $choice, Choices::tree( Departments::NAME, only: $own->departments ) ),
			Choices::location_list( only: $own->locations ),
			// A region can have any location, also one that joins it later.
			$own->has_all_locations && Regions::is_on() ? Choices::tree( Post_Type::REGION ) : array(),
			array_map( static fn ( array $choice ): array => array( 'label' => $choice['name'] ) + $choice, Choices::position_list() ),
			$own->has_all_departments,
			$own->has_all_locations,
			// Everything of both kinds is only offered to somebody with the right for the whole organization.
			null === $own->departments && null === $own->locations
		);
	}

	/**
	 * Tells whether there is nothing to choose.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return array() === $this->departments && array() === $this->locations && ! $this->has_organization;
	}

	/**
	 * Returns the sentence for somebody who can choose nothing.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function nothing(): string {
		return __( 'You cannot add anybody, since you may not write to any area.', 'intrapress' );
	}
}
