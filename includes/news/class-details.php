<?php
/**
 * What a news item has besides its text.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\News;

use IntraPress\Audience\Publication;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says whether a news item is urgent or pinned, and when it ends.
 *
 * An urgent item needs an end, or it would stand in front of everything for years. Without one it does not count as urgent, however it got there.
 *
 * @since 0.1.0
 */
final class Details {

	/**
	 * Sets up the values.
	 *
	 * @since 0.1.0
	 *
	 * @param bool        $is_urgent Whether somebody has said that it is urgent. `is_urgent_at()` says whether it counts.
	 * @param bool        $is_pinned Whether it is pinned.
	 * @param string|null $end       End in UTC, as `Y-m-d H:i:s`, or null for none.
	 */
	public function __construct(
		public readonly bool $is_urgent = false,
		public readonly bool $is_pinned = false,
		public readonly ?string $end = null,
	) {}

	/**
	 * Returns the details of an item.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the item.
	 * @return self
	 */
	public static function of( int $post_id ): self {
		$end = metadata_exists( 'post', $post_id, Field::End->key() ) ? get_post_meta( $post_id, Field::End->key(), true ) : null;

		return new self( '1' === get_post_meta( $post_id, Field::Urgent->key(), true ), '1' === get_post_meta( $post_id, Field::Pinned->key(), true ), is_string( $end ) ? $end : null );
	}

	/**
	 * Returns an end as it is stored: a whole minute, as the forms have it. A list is the same for a minute then, and an object cache can keep it.
	 *
	 * @since 0.1.0
	 *
	 * @param int $time Unix time.
	 * @return string
	 */
	public static function moment( int $time ): string {
		return gmdate( 'Y-m-d H:i:00', $time );
	}

	/**
	 * Tells whether the end has passed. The statement of the lists compares in the same way.
	 *
	 * @since 0.1.0
	 *
	 * @param int $time Unix time.
	 * @return bool
	 */
	public function is_over_at( int $time ): bool {
		return null !== $this->end && $this->end <= gmdate( 'Y-m-d H:i:s', $time );
	}

	/**
	 * Tells whether it counts as urgent.
	 *
	 * @since 0.1.0
	 *
	 * @param int $time Unix time.
	 * @return bool
	 */
	public function is_urgent_at( int $time ): bool {
		return $this->is_urgent && null !== $this->end && ! $this->is_over_at( $time );
	}

	/**
	 * Says what is missing for the item to go live.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null $start Moment at which it goes live, as Unix time, or null if it is out already. An end that has passed ends it now.
	 * @return WP_Error|null
	 */
	public function refusal( ?int $start ): ?WP_Error {
		return match ( true ) {
			$this->is_urgent && null === $this->end => Publication::missing( Field::End->value, __( 'Choose an end for the urgent news item. Until then it stands in front of all others.', 'intrapress' ) ),
			null !== $start && $this->is_over_at( $start ) => Publication::missing( Field::End->value, __( 'Choose an end that is later than the moment of publishing. Otherwise nobody finds the news item in a list.', 'intrapress' ) ),
			default                                 => null,
		};
	}

	/**
	 * Says what is missing for a stored item to go live, for `Publication`.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $post_id ID of the item, 0 for one that is not stored yet.
	 * @param int|null $start   Moment at which it goes live, as Unix time, or null if it is out already.
	 * @return WP_Error|null
	 */
	public static function check( int $post_id, ?int $start ): ?WP_Error {
		return $post_id > 0 ? self::of( $post_id )->refusal( $start ) : null;
	}

	/**
	 * Stores the details of an item. Nothing is left of what is not set.
	 *
	 * The end comes first if the item has one now, and last if it loses it: in between it would be urgent without one.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the item.
	 * @return bool Whether everything is stored.
	 *
	 * @phpstan-param positive-int $post_id
	 */
	public function store( int $post_id ): bool {
		$values = array(
			Field::End->key()    => $this->end,
			Field::Pinned->key() => $this->is_pinned ? '1' : null,
			Field::Urgent->key() => $this->is_urgent ? '1' : null,
		);
		foreach ( null === $this->end ? array_reverse( $values ) : $values as $key => $value ) {
			if ( null === $value ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, $value );
			}
		}

		// Neither function says whether nothing had to be changed or the database refused it.
		return self::of( $post_id )->values() === $this->values();
	}

	/**
	 * Returns the values for a comparison.
	 *
	 * @since 0.1.0
	 *
	 * @return array{bool, bool, string|null}
	 */
	private function values(): array {
		return array( $this->is_urgent, $this->is_pinned, $this->end );
	}
}
