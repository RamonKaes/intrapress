<?php
/**
 * Terms of senders.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Organization\Inheritance;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the senders within the areas of a right, and those nobody gets past with a right for the whole organization, as `Rule_Terms` does for the audience. There are as many as areas that write something, so
 * all of them are read.
 *
 * @since 0.1.0
 */
final class Sender_Terms {

	/**
	 * Returns the senders that are closed: committees, and those this version does not know, since they could be one.
	 *
	 * @since 0.1.0
	 *
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 */
	public static function closed(): array|WP_Error {
		return Term_Store::closed( Senders::TAXONOMY, Senders::OPEN_KEYS, array( Senders::class, 'is_closed' ) );
	}

	/**
	 * Returns the senders within some areas.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $areas Areas. That of the whole organization is not looked at, since it has every sender but the closed ones.
	 * @return list<int>|WP_Error IDs of the terms in their taxonomy.
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	public static function within( array $areas ): array|WP_Error {
		$areas = array_values( array_filter( $areas, static fn ( Scope $area ): bool => Scope_Type::Organization !== $area->type ) );
		if ( array() === $areas ) {
			return array();
		}

		return Term_Store::within(
			Senders::TAXONOMY,
			md5( (string) wp_json_encode( $areas ) ),
			static fn (): ?string => Rule_Terms::could_be_within( $areas ),
			static function ( array $keys ) use ( $areas ): array|WP_Error {
				$found = array();
				$known = array();
				foreach ( $keys as $tt_id => $key ) {
					$sender = Senders::from_key( $key );
					if ( null === $sender ) {
						continue;
					}
					// Whoever has all of a department has each of its teams, so they need one question.
					$is_within = $sender->is_in_department() ? $known[ $sender->id ] ??= Access::reach( $areas, Scope::department( $sender->id ) ) : false;
					if ( false === $is_within ) {
						$is_within = Access::reach( $areas, $sender );
					}
					if ( null === $is_within ) {
						return Inheritance::unreadable();
					}
					if ( $is_within ) {
						$found[] = $tt_id;
					}
				}

				return $found;
			}
		);
	}
}
