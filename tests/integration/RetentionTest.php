<?php
/**
 * Tests for the deletion of old entries.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audit\Retention;
use IntraPress\Database\Installer;
use IntraPress\Options;
use IntraPress\Tests\Support\Log_Data;
use WP_UnitTestCase;
use const IntraPress\PLUGIN_FILE;

/**
 * Covers the period, the event and the deletion.
 *
 * @covers \IntraPress\Audit\Retention
 */
final class RetentionTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Log_Data::clear();
	}

	public function test_the_period_is_a_year_unless_the_site_chose_another(): void {
		$this->assertSame( 365, Retention::days() );
		update_option( Options::AUDIT_LOG_RETENTION_DAYS, '30' );
		$this->assertSame( 30, Retention::days() );
	}

	/**
	 * Returns what may be stored and is no period.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function data_no_period(): array {
		return array(
			'nothing'       => array( '' ),
			'zero'          => array( 0 ),
			'negative'      => array( -5 ),
			'too short'     => array( 29 ),
			'too long'      => array( 3651 ),
			'a huge number' => array( '99999999999999999999' ),
			'a fraction'    => array( '40.5' ),
			'a word'        => array( 'never' ),
			'a list'        => array( array( 40 ) ),
			'true'          => array( true ),
		);
	}

	/**
	 * What is no period deletes nothing that the default would keep.
	 *
	 * @dataProvider data_no_period
	 *
	 * @param mixed $value Stored value.
	 */
	public function test_a_broken_value_falls_back_to_the_default( mixed $value ): void {
		add_filter( 'option_' . Options::AUDIT_LOG_RETENTION_DAYS, static fn (): mixed => $value );
		update_option( Options::AUDIT_LOG_RETENTION_DAYS, 40 );

		$this->assertSame( Retention::DEFAULT_DAYS, Retention::days() );
	}

	public function test_only_what_is_over_is_deleted(): void {
		Log_Data::add( array( 'user_id' => 1 ), 366 );
		Log_Data::add( array( 'user_id' => 2 ), 364 );
		Log_Data::add( array( 'user_id' => 3 ), 5000 );

		do_action( Retention::CRON_HOOK );
		$this->assertSame( array( '2' ), array_column( Log_Data::rows(), 'user_id' ) );
	}

	public function test_a_run_that_takes_too_long_leaves_the_rest_to_the_next(): void {
		foreach ( array( 400, 402, 401 ) as $days ) {
			Log_Data::add( array( 'user_id' => $days ), $days );
		}

		$this->assertFalse( Retention::delete_expired( 2, 0 ) );
		$this->assertSame( array( '400' ), array_column( Log_Data::rows(), 'user_id' ), 'The oldest go first.' );
		$this->assertTrue( Retention::delete_expired( 2, 0 ) );
		$this->assertSame( array(), Log_Data::rows() );
	}

	public function test_all_batches_go_in_one_run_if_there_is_time(): void {
		for ( $count = 0; $count < 5; $count++ ) {
			Log_Data::add( array(), 400 );
		}

		$this->assertTrue( Retention::delete_expired( 2, 20 ) );
		$this->assertSame( array(), Log_Data::rows() );
	}

	public function test_the_event_is_scheduled_once_and_gone_after_deactivation(): void {
		$this->assertSame( 10, has_action( 'init', array( Retention::class, 'schedule' ) ) );
		Retention::unschedule();
		wp_installing( true );
		Retention::schedule();
		wp_installing( false );
		$this->assertFalse( wp_next_scheduled( Retention::CRON_HOOK ), 'Not while a site is being installed.' );

		Retention::schedule();
		$next = wp_next_scheduled( Retention::CRON_HOOK );
		Retention::schedule();
		$this->assertSame( array( 'daily', $next ), array( wp_get_schedule( Retention::CRON_HOOK ), wp_next_scheduled( Retention::CRON_HOOK ) ) );

		do_action( 'deactivate_' . plugin_basename( PLUGIN_FILE ), false );
		$this->assertFalse( wp_next_scheduled( Retention::CRON_HOOK ) );
	}

	public function test_a_site_without_the_table_is_left_alone(): void {
		global $wpdb;
		Log_Data::add( array(), 400 );
		update_option( Options::DB_VERSION, 1 );
		Retention::run();

		$this->assertCount( 1, Log_Data::rows() );
		$this->assertSame( '', $wpdb->last_error );
	}

	/**
	 * Each site has its own period.
	 *
	 * @group ms-required
	 */
	public function test_each_site_deletes_its_own_entries(): void {
		$site_id = self::factory()->blog->create();
		Log_Data::add( array( 'user_id' => 1 ), 100 );
		switch_to_blog( $site_id );
		Installer::maybe_upgrade();
		update_option( Options::AUDIT_LOG_RETENTION_DAYS, 90 );
		Log_Data::clear();
		Log_Data::add( array( 'user_id' => 2 ), 100 );
		Retention::run();
		$other = Log_Data::rows();
		restore_current_blog();

		$this->assertSame( array(), $other );
		Retention::run();
		$this->assertCount( 1, Log_Data::rows() );
	}
}
