<?php
/**
 * What an author can choose as sender of a content.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Labels;
use IntraPress\Audience\Senders;
use IntraPress\Organization\Departments;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says in the name of which areas somebody can write: a list with the areas, and a second one with the locations of a department, since all departments at all locations would be too many for one list.
 *
 * It is a help and no check, like `Audience_Choices`. Whether a sender is possible is decided by `Audience\Senders` when it is saved.
 *
 * @since 0.1.0
 *
 * @phpstan-import-type Choice from Choices
 */
final class Sender_Choices {

	/**
	 * Sets up the choice.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $whole          Areas without a department or location, such as the organization.
	 * @param array[] $departments    Departments.
	 * @param array[] $locations      Locations in whose name they write, with all departments there.
	 * @param array[] $places         Locations of a department.
	 * @param bool    $has_all_places Whether they may write in the name of a department at all locations.
	 * @param string  $only           Key of the area that is chosen for a new content, or empty for none.
	 *
	 * @phpstan-param list<Scope> $whole
	 * @phpstan-param list<Choice> $departments
	 * @phpstan-param list<Choice> $locations
	 * @phpstan-param list<Choice> $places
	 */
	private function __construct(
		public readonly array $whole = array(),
		public readonly array $departments = array(),
		public readonly array $locations = array(),
		public readonly array $places = array(),
		public readonly bool $has_all_places = false,
		public readonly string $only = '',
	) {}

	/**
	 * Works out the choice.
	 *
	 * @since 0.1.0
	 *
	 * @param int         $user_id ID of the author.
	 * @param Module|null $module  Module of the content.
	 * @return self|WP_Error
	 */
	public static function of( int $user_id, ?Module $module ): self|WP_Error {
		$areas = null === $module ? array() : Access::areas( $user_id, $module, Right::Publish );
		$own   = $areas instanceof WP_Error || array() === $areas ? $areas : Own_Areas::of( $areas );
		if ( $own instanceof WP_Error ) {
			return $own;
		}
		if ( $areas instanceof WP_Error || array() === $own ) {
			return new self();
		}

		$types         = array_column( $areas, 'type' );
		$is_everywhere = in_array( Scope_Type::Organization, $types, true );
		$at            = array_values( array_filter( $areas, static fn ( Scope $area ): bool => Scope_Type::Location === $area->type ) );

		return new self(
			array_values(
				array_filter(
					array(
						$is_everywhere ? Scope::organization() : null,
						$is_everywhere || in_array( Scope_Type::Human_Resources, $types, true ) ? Scope::human_resources() : null,
					)
				)
			),
			array_map( static fn ( array $choice ): array => array( 'name' => Labels::department( $choice['value'] ) ) + $choice, Choices::tree( Departments::NAME, only: $own->departments ) ),
			Choices::location_list( only: $is_everywhere ? null : array_column( $at, 'location_id' ) ),
			Choices::location_list( only: $own->locations ),
			$own->has_all_locations,
			// Whoever has one area writes in its name, as a rule. The whole organization is said by choosing it.
			( 1 === count( $areas ) && ! $is_everywhere ) ? Senders::key( $areas[0] ) : ''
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
		return array() === $this->whole && array() === $this->departments && array() === $this->locations;
	}

	/**
	 * Returns the options of the first list, without one for nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param string $chosen Chosen value.
	 * @return string
	 */
	public function areas( string $chosen ): string {
		$areas = implode( '', array_map( static fn ( Scope $area ): string => Choices::option( Senders::key( $area ), Senders::name( $area ), $chosen ), $this->whole ) );

		return $areas . Choices::group( __( 'Departments', 'intrapress' ), Choices::options( $this->departments, $chosen, 'department-' ) )
			. Choices::group( __( 'All departments at a location', 'intrapress' ), Choices::options( $this->locations, $chosen, 'location-' ) );
	}

	/**
	 * Returns the options of the second list.
	 *
	 * @since 0.1.0
	 *
	 * @param string $chosen Chosen value.
	 * @param bool   $is_all Whether a department at all locations is chosen, also by somebody else.
	 * @return string
	 */
	public function places( string $chosen, bool $is_all = false ): string {
		return Choices::option( '', $this->has_all_places || $is_all ? __( 'All locations', 'intrapress' ) : __( '— Select —', 'intrapress' ), $chosen ) . Choices::options( $this->places, $chosen );
	}

	/**
	 * Splits a sender into the values of the two lists. A department at all locations is in them for whoever has it at one, since somebody else may have chosen it.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $sender Sender.
	 * @return array{string, string}|null Null if the lists do not have it, since somebody else has chosen it.
	 */
	public function values( Scope $sender ): ?array {
		$has   = static fn ( array $choices, int $id ): bool => in_array( $id, array_column( $choices, 'value' ), true );
		$is_in = match ( $sender->type ) {
			Scope_Type::Department => $has( $this->departments, $sender->id ),
			Scope_Type::Team       => $has( $this->departments, $sender->id ) && $has( $this->places, $sender->location_id ),
			Scope_Type::Location   => $has( $this->locations, $sender->location_id ),
			default                => array() !== array_filter( $this->whole, static fn ( Scope $area ): bool => $area->equals( $sender ) ),
		};
		if ( ! $is_in ) {
			return null;
		}

		return Scope_Type::Team === $sender->type ? array( "department-$sender->id", (string) $sender->location_id ) : array( Senders::key( $sender ), '' );
	}

	/**
	 * Puts the values of the two lists together. The second one counts for a department only.
	 *
	 * @since 0.1.0
	 *
	 * @param string $area  Value of the first list, or the key of a sender.
	 * @param string $place ID of a location, or empty for all.
	 * @return Scope|null Null if it is none.
	 */
	public static function chosen( string $area, string $place ): ?Scope {
		return Senders::from_key( 1 === preg_match( '/^department-\d+$/D', $area ) && '' !== $place ? "$area-location-$place" : $area );
	}
}
