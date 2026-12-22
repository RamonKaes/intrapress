<?php
/**
 * Locations for tests.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Database\Schema;
use IntraPress\Locations\Field;
use IntraPress\Locations\Post_Type;

/**
 * Adds locations and what refers to them.
 */
final class Locations {

	/**
	 * Adds a location.
	 *
	 * @param array<string, mixed>  $fields Values by the names of `Field`.
	 * @param array<string, string> $post   Data of the post.
	 * @return int ID.
	 */
	public static function add( array $fields = array(), array $post = array() ): int {
		$post_id = wp_insert_post(
			wp_slash(
				$post + array(
					'post_type'   => Post_Type::NAME,
					'post_title'  => 'Test Location',
					'post_status' => 'publish',
				)
			)
		);
		foreach ( $fields as $name => $value ) {
			update_post_meta( $post_id, Field::from( $name )->key(), wp_slash( $value ) );
		}

		return $post_id;
	}

	/**
	 * Assigns a person to a location, past the code under test.
	 *
	 * @param int     $location_id ID of the location.
	 * @param ?string $ends_at     End, null for none.
	 */
	public static function assign( int $location_id, ?string $ends_at = null ): void {
		$GLOBALS['wpdb']->insert(
			Schema::table( 'assignments' ),
			array(
				'user_id'     => 1,
				'location_id' => $location_id,
				'starts_at'   => '2020-01-01 00:00:00',
				'ends_at'     => $ends_at,
			)
		);
	}
}
