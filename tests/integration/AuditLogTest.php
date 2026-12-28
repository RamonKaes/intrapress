<?php
/**
 * Tests for writing to the audit log.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audit\Action;
use IntraPress\Audit\Entry;
use IntraPress\Audit\Field;
use IntraPress\Audit\Log;
use IntraPress\Audit\Object_Type;
use IntraPress\Audit\Origin;
use IntraPress\Options;
use IntraPress\Tests\Support\Log_Data;
use WP_UnitTestCase;

/**
 * Covers what gets into the log, what cannot, and what happens if writing fails.
 *
 * @covers \IntraPress\Audit\Log
 * @covers \IntraPress\Audit\Entry
 * @covers \IntraPress\Audit\Action
 * @covers \IntraPress\Audit\Field
 * @covers \IntraPress\Audit\Object_Type
 * @covers \IntraPress\Audit\Origin
 */
final class AuditLogTest extends WP_UnitTestCase {

	/**
	 * Makes the database refuse an entry.
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public function break_insert( string $query ): string {
		return 1 === preg_match( '/^INSERT INTO `\w*intrapress_audit_log`/', $query ) ? 'INSERT NOTHING' : $query;
	}

	public function test_an_entry_has_who_what_and_the_values(): void {
		$actor = self::factory()->user->create();
		wp_set_current_user( $actor );
		Log_Data::clear();

		$this->assertTrue( Log::record( Action::User_Role_Added, 7, array(), array( 'role' => 'editor' ), 99 ) );
		$this->assertSame(
			array(
				array(
					'actor_id'    => (string) $actor,
					'origin'      => 'web',
					'action'      => 'user_role_added',
					'object_type' => 'user',
					'object_id'   => '7',
					'user_id'     => '7',
					'old_values'  => '',
					'new_values'  => '{"role":"editor"}',
				),
			),
			Log_Data::rows(),
			'For an object that is a user, nobody else can be named.'
		);
	}

	public function test_the_time_is_that_of_the_change_in_utc(): void {
		global $wpdb;
		update_option( 'timezone_string', 'Pacific/Auckland' );
		$before = gmdate( 'Y-m-d H:i:s' );
		Log::record( Action::User_Role_Added, 7, array(), array( 'role' => 'editor' ) );
		$time = $wpdb->get_var( "SELECT created_at FROM {$wpdb->prefix}intrapress_audit_log ORDER BY id DESC LIMIT 1" );

		$this->assertGreaterThanOrEqual( $before, $time );
		$this->assertLessThanOrEqual( gmdate( 'Y-m-d H:i:s' ), $time );
	}

	public function test_only_values_that_differ_are_kept(): void {
		$this->assertSame(
			array( array( 'audit_log_retention_days' => 365 ), array( 'audit_log_retention_days' => 90 ) ),
			Log::values(
				Action::Setting_Changed,
				array(
					'audit_log_retention_days' => 365,
					'delete_data_on_uninstall' => false,
				),
				array(
					'audit_log_retention_days' => 90,
					'delete_data_on_uninstall' => false,
				),
				false
			)
		);
	}

	public function test_nothing_is_recorded_if_nothing_changed(): void {
		Log_Data::clear();

		$this->assertTrue( Log::record( Action::Setting_Changed, 0, array( 'audit_log_retention_days' => 90 ), array( 'audit_log_retention_days' => 90 ) ) );
		$this->assertSame( array(), Log_Data::rows() );
	}

	public function test_a_call_without_values_is_a_mistake_and_records_nothing(): void {
		Log_Data::clear();
		$this->setExpectedIncorrectUsage( Log::class . '::values' );

		Log::record( Action::User_Role_Added, 7, array(), array() );
		$this->assertSame( array(), Log_Data::rows() );
	}

	/**
	 * Returns values the log must not take.
	 *
	 * @return array<string, array{array<string, mixed>}>
	 */
	public function data_refused(): array {
		return array(
			'a field of another action' => array( array( 'super_admin' => true ) ),
			'an invented field'         => array( array( 'title' => 'Secret' ) ),
			'a list'                    => array( array( 'role' => array( 'Secret' ) ) ),
			'an object'                 => array( array( 'role' => (object) array( 'a' => 'Secret' ) ) ),
			'a number for a text'       => array( array( 'role' => 5 ) ),
		);
	}

	/**
	 * What does not belong into the log is left out, and the entry is written with the rest.
	 *
	 * @dataProvider data_refused
	 *
	 * @param array<string, mixed> $values Values.
	 */
	public function test_the_log_takes_no_other_values( array $values ): void {
		Log_Data::clear();
		$this->setExpectedIncorrectUsage( Log::class . '::values' );

		Log::record( Action::User_Role_Removed, 7, array( 'role' => 'editor' ), $values );
		$this->assertSame( array( 'user_role_removed 7 {"role":"editor"}>' ), Log_Data::lines() );
	}

	public function test_a_protected_area_has_no_values(): void {
		$this->assertSame( array( array(), array() ), Log::values( Action::User_Role_Added, array(), array( 'role' => 'editor' ), true ) );
		$this->assertNull( Log::values( Action::Setting_Changed, array( 'delete_data_on_uninstall' => true ), array( 'delete_data_on_uninstall' => true ), true ), 'No change is none there either.' );
		$this->assertSame( array(), ( new Entry( 1, '2026-01-01 00:00:00', 1, 'web', 'user_role_added', 'user', 1, 1, array(), array() ) )->descriptions() );
	}

	public function test_a_long_or_broken_role_does_not_lose_the_entry(): void {
		Log_Data::clear();
		$this->assertTrue( Log::record( Action::User_Role_Added, 7, array(), array( 'role' => str_repeat( 'ü', 70000 ) ) ) );
		$this->assertTrue( Log::record( Action::User_Role_Added, 7, array(), array( 'role' => "ro\xC3\x28le" ) ) );
		$this->assertTrue( Log::record( Action::User_Role_Added, 7, array(), array( 'role' => 'Rédaction 🗞' ) ) );

		$rows = Log_Data::rows();
		$this->assertSame( str_repeat( 'ü', 191 ), json_decode( $rows[0]['new_values'], true )['role'] );
		$this->assertMatchesRegularExpression( '/^ro.+le$/u', json_decode( $rows[1]['new_values'], true )['role'] );
		$this->assertSame( 'Rédaction 🗞', json_decode( $rows[2]['new_values'], true )['role'] );
	}

	public function test_a_failure_is_not_silent_and_the_change_stays(): void {
		global $wpdb;
		$user = self::factory()->user->create_and_get( array( 'role' => 'author' ) );
		$this->assertNull( Log::last_failure() );

		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', array( $this, 'break_insert' ) );
		$this->assertFalse( Log::record( Action::User_Role_Added, 7, array(), array( 'role' => 'editor' ) ) );
		$user->set_role( '' );
		remove_filter( 'query', array( $this, 'break_insert' ) );
		$wpdb->suppress_errors( $suppress );

		$this->assertSame( array(), get_userdata( $user->ID )->roles, 'A right can be taken away without the log.' );
		$this->assertEqualsWithDelta( time(), Log::last_failure(), 5 );

		update_option( Options::AUDIT_LOG_FAILED, time() - 366 * DAY_IN_SECONDS );
		$this->assertNull( Log::last_failure(), 'The entry would be gone by now.' );
	}

	public function test_a_site_without_the_table_records_nothing_and_reports_no_error(): void {
		global $wpdb;
		foreach ( array( null, 1 ) as $version ) {
			delete_option( Options::DB_VERSION );
			if ( null !== $version ) {
				update_option( Options::DB_VERSION, $version );
			}
			$this->assertFalse( Log::exists() );
			$this->assertFalse( Log::record( Action::User_Role_Added, 7, array(), array( 'role' => 'editor' ) ) );
			$this->assertSame( '', $wpdb->last_error );
		}
		$this->assertNull( Log::last_failure() );
	}

	public function test_a_scheduled_task_is_named_as_such(): void {
		Log_Data::clear();
		wp_set_current_user( 0 );
		add_filter( 'wp_doing_cron', '__return_true' );
		Log::record( Action::User_Role_Removed, 7, array( 'role' => 'editor' ), array() );

		$this->assertSame( array( '0', 'cron' ), array( Log_Data::rows()[0]['actor_id'], Log_Data::rows()[0]['origin'] ) );
	}

	public function test_every_key_fits_its_column_and_has_a_label(): void {
		$cases = array(
			array( Action::cases(), 50 ),
			array( Object_Type::cases(), 50 ),
			array( Origin::cases(), 20 ),
			array( Field::cases(), 50 ),
		);
		foreach ( $cases as list( $list, $length ) ) {
			foreach ( $list as $item ) {
				$this->assertMatchesRegularExpression( '/^[a-z_]{1,' . $length . '}$/', $item->value );
				$this->assertNotSame( '', $item->label() );
			}
		}
		foreach ( Action::cases() as $action ) {
			// Of a position nothing but its coming and going is recorded.
			$this->assertSame( Object_Type::Position === $action->object_type(), array() === $action->fields(), $action->value );
			$this->assertIsBool( $action->object_type()->is_protected() );
		}
	}

	public function test_changes_are_described_for_people(): void {
		$entry = static fn ( array $before, array $after ): array => ( new Entry( 1, '2026-01-01 00:00:00', 1, 'web', 'x', 'y', 1, 1, $before, $after ) )->descriptions();

		$this->assertSame( array( 'Role: Editor' ), $entry( array(), array( 'role' => 'editor' ) ) );
		$this->assertSame( array( 'Role: gone_role' ), $entry( array( 'role' => 'gone_role' ), array() ) );
		$this->assertSame( array( 'Days to keep entries of the audit log: 90 (before: 3,650)' ), $entry( array( 'audit_log_retention_days' => 3650 ), array( 'audit_log_retention_days' => 90 ) ) );
		$this->assertSame( array( 'Delete all data with the plugin: No (before: Yes)' ), $entry( array( 'delete_data_on_uninstall' => true ), array( 'delete_data_on_uninstall' => false ) ) );
		$this->assertSame( array( 'of_newer_code: 5' ), $entry( array(), array( 'of_newer_code' => 5 ) ) );
	}

	public function test_an_entry_of_other_code_shows_its_keys(): void {
		$entry = Entry::from_row(
			array(
				'id'          => '1',
				'action'      => 'future_action',
				'object_type' => 'future_object',
				'new_values'  => 'no JSON',
				'old_values'  => '{"a":["list"],"b":"text"}',
			)
		);

		$this->assertSame( array( 'future_action', 'future_object', array( 'b' => 'text' ), array() ), array( $entry->action_label(), $entry->object_label(), $entry->before, $entry->after ) );
	}

	public function test_what_is_lost_while_the_table_cannot_be_created_is_noted(): void {
		delete_option( Options::DB_VERSION );
		update_option( Options::DB_UPGRADE_FAILED, time() );

		Log::record( Action::User_Role_Added, 7, array( 'role' => 'editor' ), array( 'role' => 'editor' ) );
		$this->assertNull( Log::last_failure(), 'Nothing changed, so nothing is lost.' );
		$this->assertFalse( Log::record( Action::User_Role_Added, 7, array(), array( 'role' => 'editor' ) ) );
		$this->assertNotNull( Log::last_failure() );
	}
}
