<?php
/**
 * Tests for locations and regions.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Capabilities;
use IntraPress\Locations\Countries;
use IntraPress\Locations\Deletion;
use IntraPress\Locations\Field;
use IntraPress\Locations\Languages;
use IntraPress\Locations\Post_Type;
use IntraPress\Locations\Time_Zones;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Table_Audit;
use WP_UnitTestCase;

/**
 * Covers what is stored, what may happen to it, and what the audit log says about it.
 *
 * @covers \IntraPress\Locations\Post_Type
 * @covers \IntraPress\Locations\Field
 * @covers \IntraPress\Locations\Countries
 * @covers \IntraPress\Locations\Languages
 * @covers \IntraPress\Locations\Time_Zones
 * @covers \IntraPress\Locations\Names
 * @covers \IntraPress\Locations\Deletion
 * @covers \IntraPress\Locations\Revisions
 * @covers \IntraPress\Audit\Location_Changes
 */
final class LocationsTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Locations::restore_fields();
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	/**
	 * Returns values with what a field makes of them, null for a refusal.
	 *
	 * @return array<string, array{Field, mixed, mixed}>
	 */
	public function data_values(): array {
		return array(
			'address with lines'       => array( Field::Address, "Straße 1\r\n12345 Ort\r", "Straße 1\n12345 Ort" ),
			'address with tags'        => array( Field::Address, '<b>1</b> & "2" \\ 3', '1 & "2" \\ 3' ),
			'address of 500 signs'     => array( Field::Address, str_repeat( 'ß', 500 ), str_repeat( 'ß', 500 ) ),
			'address too long'         => array( Field::Address, str_repeat( 'ß', 501 ), null ),
			'address not UTF-8'        => array( Field::Address, "a\xC3\x28", null ),
			'address as a list'        => array( Field::Address, array( 'x' ), null ),
			'no country'               => array( Field::Country, '', '' ),
			'country'                  => array( Field::Country, 'JP', 'JP' ),
			'Kosovo'                   => array( Field::Country, 'XK', 'XK' ),
			'country in small letters' => array( Field::Country, 'de', null ),
			'unknown country'          => array( Field::Country, 'QQ', null ),
			'no country of a zone'     => array( Field::Country, '??', null ),
			'country with a line'      => array( Field::Country, "DE\n", null ),
			'country as a number'      => array( Field::Country, 1, null ),
			'time zone'                => array( Field::Time_Zone, 'Asia/Kolkata', 'Asia/Kolkata' ),
			'old name of a time zone'  => array( Field::Time_Zone, 'Asia/Calcutta', 'Asia/Calcutta' ),
			'offset'                   => array( Field::Time_Zone, 'UTC+2', null ),
			'offset of PHP'            => array( Field::Time_Zone, '+02:00', null ),
			'path'                     => array( Field::Time_Zone, '../../etc/passwd', null ),
			'languages'                => array( Field::Languages, array( 'pt', '', 'zh-Hans', 'pt' ), array( 'pt', 'zh-Hans' ) ),
			'no languages'             => array( Field::Languages, array( '', '' ), array() ),
			'locale'                   => array( Field::Languages, array( 'de_DE' ), null ),
			'unknown language'         => array( Field::Languages, array( 'de', 'qqq' ), null ),
			'language as text'         => array( Field::Languages, 'de', null ),
			'nested languages'         => array( Field::Languages, array( array( 'de' ) ), null ),
			'too many languages'       => array( Field::Languages, array( 'de', 'en', 'fr', 'es', 'it', 'pt', 'nl', 'da', 'sv', 'nb', 'fi', 'pl', 'cs', 'sk', 'hu', 'ro', 'bg', 'el', 'tr', 'ru', 'uk' ), null ),
		);
	}

	/**
	 * The same rule holds in the form, the REST API and the database.
	 *
	 * @dataProvider data_values
	 *
	 * @param Field $field    Field.
	 * @param mixed $value    Value.
	 * @param mixed $expected Stored value.
	 */
	public function test_a_field_takes_only_values_it_knows( Field $field, mixed $value, mixed $expected ): void {
		$this->assertSame( $expected, $field->normalize( $value ) );

		$post_id = Locations::add( array( $field->value => $value ) );
		$none    = Field::Languages === $field ? array() : '';
		$this->assertSame( $expected ?? $none, $field->of( $post_id ) );
		$this->assertSame( $expected ?? $none, get_post_meta( $post_id, $field->key(), true ) );
	}

	public function test_a_value_that_is_no_longer_valid_counts_as_none(): void {
		$post_id = Locations::add();
		foreach ( Field::cases() as $field ) {
			$GLOBALS['wpdb']->insert(
				$GLOBALS['wpdb']->postmeta,
				array(
					'post_id'    => $post_id,
					'meta_key'   => $field->key(), // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
					'meta_value' => Field::Address === $field ? str_repeat( 'x', 501 ) : 'gone', // phpcs:ignore WordPress.DB.SlowDBQuery -- Written, not searched.
				)
			);
		}
		update_option( 'timezone_string', 'Europe/Berlin' );
		clean_post_cache( $post_id );

		$this->assertSame( array( '', '', '', '' ), array_map( static fn ( Field $field ): string => $field->text( $post_id ), Field::cases() ) );
		$this->assertSame( 'Europe/Berlin', Time_Zones::of( $post_id )->getName() );
	}

	public function test_everything_offered_is_valid(): void {
		$countries = array_keys( Countries::all() );
		$this->assertGreaterThan( 240, count( $countries ) );
		$this->assertSame( array(), array_filter( $countries, static fn ( string $code ): bool => ! Countries::is_valid( $code ) ) );

		$languages = array_keys( Languages::all() );
		$this->assertContains( 'de', $languages );
		$this->assertSame( array(), array_filter( $languages, static fn ( string $tag ): bool => ! Languages::is_valid( $tag ) ) );

		preg_match_all( '/<option [^>]*value="([^"]*)"/', Time_Zones::options( '' ), $zones );
		$this->assertGreaterThan( 400, count( $zones[1] ) );
		$this->assertSame( array(), array_filter( $zones[1], static fn ( string $zone ): bool => ! Time_Zones::is_valid( $zone ) ) );
		$this->assertStringNotContainsString( 'selected', Time_Zones::options( '' ), 'The first choice is the site.' );
		$this->assertMatchesRegularExpression( '/<option [^>]*selected="selected"[^>]* value="Europe\/Berlin"/', Time_Zones::options( 'Europe/Berlin' ) );
	}

	public function test_names_come_in_the_language_of_the_user_and_sorted(): void {
		if ( ! class_exists( \Locale::class ) ) {
			$this->markTestSkipped( 'Needs the PHP extension intl.' );
		}
		$this->assertSame( 'Germany', Countries::name( 'DE' ) );
		$this->assertSame( 'Chinese (Simplified)', str_replace( 'Simplified Han', 'Simplified', Languages::name( 'zh-Hans' ) ) );
		$names = array_values( Countries::all() );
		$this->assertLessThan( array_search( 'Albania', $names, true ), array_search( 'Åland Islands', $names, true ), 'Å stands with A.' );
	}

	public function test_a_time_is_shown_as_it_is_there(): void {
		update_option( 'timezone_string', '' );
		update_option( 'gmt_offset', 5.5 );
		$winter = '2026-01-15 12:00:00';
		$summer = '2026-07-15 12:00:00';
		$berlin = Time_Zones::of( Locations::add( array( Field::Time_Zone->value => 'Europe/Berlin' ) ) );
		$site   = Time_Zones::of( Locations::add() );

		$this->assertSame( array( '13:00', '14:00' ), array( wp_date( 'H:i', strtotime( "$winter UTC" ), $berlin ), wp_date( 'H:i', strtotime( "$summer UTC" ), $berlin ) ) );
		$this->assertSame( '17:30', wp_date( 'H:i', strtotime( "$winter UTC" ), $site ) );
		$this->assertSame( 'UTC+05:30', Time_Zones::name( $site ) );
	}

	public function test_an_active_location_always_has_a_name(): void {
		$named = Locations::add( array(), array( 'post_title' => 'O\'Hare "\\"' ) );
		foreach ( array( '', '  ', '<b> </b>' ) as $name ) {
			$new = Locations::add( array(), array( 'post_title' => $name ) );
			// WordPress refuses a post without any text by itself.
			$this->assertNotSame( 'publish', get_post_status( $new ) );
			wp_update_post(
				array(
					'ID'         => $named,
					'post_title' => $name,
				)
			);
			$this->assertSame( 'O\'Hare "\\"', get_post( $named )->post_title );
		}

		$post = self::factory()->post->create( array( 'post_title' => '' ) );
		$this->assertSame( 'publish', get_post_status( $post ), 'Other types stay as they are.' );
	}

	public function test_a_location_comes_back_from_the_trash_as_it_was(): void {
		foreach ( array( 'publish', 'draft' ) as $status ) {
			$post_id = Locations::add( array( Field::Country->value => 'DE' ), array( 'post_status' => $status ) );
			wp_trash_post( $post_id );
			wp_untrash_post( $post_id );
			$this->assertSame( $status, get_post_status( $post_id ) );
			$this->assertSame( 'DE', Field::Country->of( $post_id ) );
		}
		$post = self::factory()->post->create();
		wp_trash_post( $post );
		wp_untrash_post( $post );
		$this->assertSame( 'draft', get_post_status( $post ), 'Other types stay as they are.' );
	}

	public function test_a_location_that_was_ever_used_is_never_deleted(): void {
		foreach ( array( null, '2021-01-01 00:00:00' ) as $ends_at ) {
			$post_id = Locations::add();
			Locations::assign( $post_id, $ends_at );
			$this->assertTrue( Deletion::is_used( $post_id ) );
			$this->assertFalse( wp_delete_post( $post_id, true ) );
			$this->assertNotFalse( wp_trash_post( $post_id ) );

			update_post_meta( $post_id, '_wp_trash_meta_time', 1 );
			wp_scheduled_delete();
			$this->assertSame( 'trash', get_post_status( $post_id ) );
		}

		$unused = Locations::add();
		$this->assertFalse( Deletion::is_used( $unused ) );
		$this->assertNotFalse( wp_delete_post( $unused, true ) );
		$this->assertNull( get_post( $unused ) );

		$other = self::factory()->post->create();
		Locations::assign( $other );
		$this->assertNotFalse( wp_delete_post( $other, true ), 'Other types stay as they are.' );
	}

	public function test_nothing_is_deleted_while_the_assignments_cannot_be_read(): void {
		global $wpdb;
		$post_id  = Locations::add();
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$used   = Deletion::is_used( $post_id );
		$result = wp_delete_post( $post_id, true );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$wpdb->suppress_errors( $suppress );

		$this->assertNull( $used );
		$this->assertFalse( $result );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
	}

	public function test_locations_stay_when_their_author_is_deleted(): void {
		$author  = self::factory()->user->create();
		$post_id = Locations::add( array(), array( 'post_author' => $author ) );
		$post    = self::factory()->post->create( array( 'post_author' => $author ) );
		if ( is_multisite() ) {
			wpmu_delete_user( $author );
		} else {
			wp_delete_user( $author );
		}

		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( '0', get_post( $post_id )->post_author );
		$this->assertNotSame( 'publish', get_post_status( $post ), 'Other types stay as they are.' );
	}

	public function test_a_revision_keeps_and_restores_the_fields(): void {
		$post_id = Locations::add(
			array(
				Field::Address->value   => "Alt 1\nOrt",
				Field::Country->value   => 'DE',
				Field::Languages->value => array( 'de' ),
			)
		);
		$old     = wp_save_post_revision( $post_id );
		update_post_meta( $post_id, Field::Address->key(), 'Neu 2' );
		update_post_meta( $post_id, Field::Country->key(), 'FR' );
		$new = wp_save_post_revision( $post_id );
		$this->assertIsInt( $new, 'A change of a field alone is a revision.' );

		require_once ABSPATH . 'wp-admin/includes/revision.php';
		$diffs = array_column( wp_get_revision_ui_diff( $post_id, $old, $new ), 'diff', 'name' );
		$this->assertEqualsCanonicalizing( array( 'Title', 'Address', 'Country' ), array_keys( $diffs ) );
		$this->assertStringContainsString( Countries::name( 'FR' ), $diffs['Country'] );

		wp_restore_post_revision( $old );
		$this->assertSame( "Alt 1\nOrt", Field::Address->of( $post_id ) );
		$this->assertSame( array( 'de' ), Field::Languages->of( $post_id ) );

		$post = self::factory()->post->create();
		wp_update_post(
			array(
				'ID'         => $post,
				'post_title' => 'Other',
			)
		);
		$this->assertNotContains( 'Country', array_column( wp_get_revision_ui_diff( $post, 0, array_key_first( wp_get_post_revisions( $post ) ) ), 'name' ), 'Other types stay as they are.' );
	}

	public function test_the_log_says_when_a_location_comes_changes_and_goes(): void {
		Log_Data::clear();
		$draft = get_default_post_to_edit( Post_Type::NAME, true );
		$this->assertSame( array(), Log_Data::lines(), 'An empty form is no location.' );
		wp_update_post(
			array(
				'ID'          => $draft->ID,
				'post_title'  => 'Secret Name',
				'post_status' => 'draft',
			)
		);
		wp_publish_post( $draft->ID );
		update_post_meta( $draft->ID, Field::Address->key(), 'Secret Address' );
		wp_update_post(
			array(
				'ID'         => $draft->ID,
				'post_title' => 'Other Name',
			)
		);
		wp_trash_post( $draft->ID );
		wp_delete_post( $draft->ID, true );

		$this->assertSame(
			array(
				'location_added 0 >{"status":"draft"}',
				'location_status_changed 0 {"status":"draft"}>{"status":"publish"}',
				'location_status_changed 0 {"status":"publish"}>{"status":"trash"}',
				'location_deleted 0 {"status":"trash"}>',
			),
			Log_Data::lines()
		);
		$this->assertSame( array( (string) $draft->ID ), array_values( array_unique( array_column( Log_Data::rows(), 'object_id' ) ) ) );

		Log_Data::clear();
		wp_delete_post( self::factory()->post->create(), true );
		wp_delete_post( get_default_post_to_edit( Post_Type::NAME, true )->ID, true );
		$this->assertSame( array(), Log_Data::lines() );
	}

	public function test_only_administrators_have_the_rights(): void {
		$post_id = Locations::add();
		$term_id = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
		foreach ( array( '', ...array_keys( wp_roles()->roles ) ) as $role ) {
			$user  = self::factory()->user->create( array( 'role' => $role ) );
			$is_ok = 'administrator' === $role;
			foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $cap ) {
				$this->assertSame( $is_ok, user_can( $user, $cap, $post_id ), "$role, $cap" );
			}
			foreach ( array( 'edit_term', 'delete_term', 'assign_term' ) as $cap ) {
				$this->assertSame( $is_ok, user_can( $user, $cap, $term_id ), "$role, $cap" );
			}
			$rights = ( new \ReflectionClass( Capabilities::class ) )->getConstants( \ReflectionClassConstant::IS_PUBLIC );
			$this->assertCount( 11, $rights );
			foreach ( $rights as $right ) {
				$this->assertSame( $is_ok, user_can( $user, $right ), "$role, $right" );
			}
		}
		$this->assertNull( Capabilities::map( null ), 'Another plugin may break the list.' );
	}

	public function test_broken_values_of_other_plugins_do_no_harm(): void {
		$this->assertNull( Post_Type::require_name( null, null ) );
		$this->assertNull( Post_Type::remove_author( null ) );
		$this->assertSame( array( 'post_status' => 'draft' ) + array( 'post_type' => Post_Type::NAME ), array_reverse( Post_Type::require_name( array( 'post_type' => Post_Type::NAME ), null ), true ) );
		$this->assertNull( \IntraPress\Locations\Revisions::add_fields( null, false, get_post( Locations::add() ) ) );
	}
}
