<?php
/**
 * Tests for time zones in the audit log.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audit\Field as Log_Field;
use IntraPress\Locations\Field;
use IntraPress\Locations\Post_Type;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use WP_UnitTestCase;

/**
 * Covers that the log says who moved the moments at which roles begin and end: a time zone decides about them.
 *
 * @covers \IntraPress\Audit\Time_Zone_Changes
 * @covers \IntraPress\Audit\Field
 */
final class TimeZoneLogTest extends WP_UnitTestCase {

	/**
	 * Returns what the log says since the last time.
	 *
	 * @return string[]
	 */
	private static function news(): array {
		$lines = Log_Data::lines();
		Log_Data::clear();

		return $lines;
	}

	/**
	 * Returns an entry about a location.
	 *
	 * @param string $before Time zone before.
	 * @param string $after  Time zone after.
	 * @return string
	 */
	private static function moved( string $before, string $after ): string {
		return sprintf( 'location_time_zone_changed 0 {"time_zone":"%s"}>{"time_zone":"%s"}', $before, $after );
	}

	/**
	 * Returns an entry about the site.
	 *
	 * @param string $before Time zone before.
	 * @param string $after  Time zone after.
	 * @return string
	 */
	private static function site( string $before, string $after ): string {
		return sprintf( 'setting_changed 0 {"time_zone":"%s"}>{"time_zone":"%s"}', $before, $after );
	}

	public function test_another_time_zone_of_a_location_is_recorded(): void {
		$key   = Field::Time_Zone->key();
		$place = Locations::add();
		Log_Data::clear();

		update_post_meta( $place, $key, 'Europe/Berlin' );
		$this->assertSame( array( (string) $place ), array_column( Log_Data::rows(), 'object_id' ) );
		$this->assertSame( array( self::moved( '', 'Europe\/Berlin' ) ), self::news() );
		update_post_meta( $place, $key, 'Europe/Berlin' );
		update_post_meta( $place, Field::Country->key(), 'DE' );
		$this->assertSame( array(), self::news() );
		update_post_meta( $place, $key, 'Asia/Tokyo' );
		$this->assertSame( array( self::moved( 'Europe\/Berlin', 'Asia\/Tokyo' ) ), self::news() );
		update_post_meta( $place, $key, 'Nonsense' );
		$this->assertSame( array( self::moved( 'Asia\/Tokyo', '' ) ), self::news(), 'What is none counts as that of the site.' );
		delete_post_meta( $place, $key );
		$this->assertSame( array(), self::news() );

		$post = self::factory()->post->create();
		update_post_meta( $post, $key, 'Asia/Tokyo' );
		update_post_meta( $post, $key, 'Europe/Berlin' );
		$this->assertSame( array(), self::news(), 'Another kind of post has none.' );
	}

	public function test_an_earlier_revision_is_one_change_at_most(): void {
		$key   = Field::Time_Zone->key();
		$place = Locations::add( array( Field::Time_Zone->value => 'Asia/Tokyo' ) );
		array_map( 'wp_delete_post_revision', wp_get_post_revisions( $place ) );
		$revision = wp_save_post_revision( $place );
		$this->assertSame( 'Asia/Tokyo', get_metadata_raw( 'post', $revision, $key, true ) );
		update_post_meta( $place, $key, 'Europe/Berlin' );
		Log_Data::clear();

		wp_restore_post_revision( $revision );
		$this->assertSame( array( self::moved( 'Europe\/Berlin', 'Asia\/Tokyo' ) ), self::news() );
		wp_restore_post_revision( $revision );
		$this->assertSame( array(), self::news() );
		update_post_meta( $place, $key, 'Europe/Berlin' );
		$this->assertSame( array( self::moved( 'Asia\/Tokyo', 'Europe\/Berlin' ) ), self::news(), 'Afterwards the log goes on.' );

		wp_delete_post( $place, true );
		$this->assertSame( array( 'location_deleted 0 {"status":"publish"}>' ), self::news(), 'That it goes with the location is no change of its own.' );
		$this->assertNull( get_post( $revision ) );
	}

	public function test_another_time_zone_of_the_site_is_recorded(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		update_option( 'gmt_offset', '' );
		Log_Data::clear();

		update_option( 'timezone_string', 'Asia/Tokyo' );
		$this->assertSame( array( self::site( 'Europe\/Berlin', 'Asia\/Tokyo' ) ), self::news() );
		// The way of Settings > General from a city to an offset.
		update_option( 'gmt_offset', '5.5' );
		$this->assertSame( array(), self::news(), 'The city still holds.' );
		update_option( 'timezone_string', '' );
		$this->assertSame( array( self::site( 'Asia\/Tokyo', '+05:30' ) ), self::news() );
		delete_option( 'gmt_offset' );
		add_option( 'gmt_offset', '-3' );
		$this->assertSame( array( self::site( '+05:30', '+00:00' ), self::site( '+00:00', '-03:00' ) ), self::news() );
		delete_option( 'timezone_string' );
		$this->assertSame( array(), self::news(), 'Nothing holds that did not before.' );
	}

	public function test_the_log_takes_and_shows_nothing_but_a_time_zone(): void {
		$field = Log_Field::Time_Zone;
		foreach ( array(
			''                 => 'Same as the site',
			'America/New_York' => 'America/New York',
			'Asia/Calcutta'    => 'Asia/Calcutta',
			'+05:30'           => 'UTC+05:30',
			'-03:00'           => 'UTC-03:00',
		) as $value => $text ) {
			$this->assertSame( $value, $field->normalize( $value ) );
			$this->assertSame( $text, $field->format( $value ) );
		}
		foreach ( array( 'Nonsense', '+5', "+05:30\n", 5, null, array( 'Europe/Berlin' ) ) as $value ) {
			$this->assertNull( $field->normalize( $value ) );
		}
	}

	public function test_a_refused_change_is_not_recorded(): void {
		$place = Locations::add( array( Field::Time_Zone->value => 'Europe/Berlin' ) );
		wp_set_current_user( self::factory()->user->create() );
		Log_Data::clear();
		update_post_meta( $place, Field::Time_Zone->key(), 'Asia/Tokyo' );
		wp_update_post(
			array(
				'ID'         => $place,
				'post_type'  => Post_Type::NAME,
				'meta_input' => array( Field::Time_Zone->key() => 'Asia/Tokyo' ),
			)
		);
		$this->assertSame( array(), self::news() );
	}
}
