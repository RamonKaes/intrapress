<?php
/**
 * Tests for the installer.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Database\Installer;
use IntraPress\Database\Schema;
use IntraPress\Options;
use IntraPress\Tests\Support\Table_Audit;
use WP_Upgrader;
use WP_UnitTestCase;
use const IntraPress\PLUGIN_FILE;

/**
 * Covers installation and upgrades of the current site.
 *
 * Each test works with a table prefix without tables, but with the options of the site.
 *
 * @covers \IntraPress\Database\Installer
 */
final class InstallerTest extends WP_UnitTestCase {

	/**
	 * Table prefix of the site.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Number of times dbDelta() ran.
	 *
	 * @var int
	 */
	private int $runs = 0;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$this->prefix            = $GLOBALS['wpdb']->prefix;
		$GLOBALS['wpdb']->prefix = $this->prefix . 'new_';
		Schema::drop( $GLOBALS['wpdb']->prefix );
		$this->runs = 0;
		add_filter( 'dbdelta_queries', array( $this, 'count_run' ) );
	}

	public function tear_down(): void {
		$GLOBALS['wpdb']->prefix = $this->prefix;
		parent::tear_down();
	}

	/**
	 * Counts a run of dbDelta().
	 *
	 * @param string[] $queries Queries.
	 * @return string[]
	 */
	public function count_run( array $queries ): array {
		++$this->runs;
		return $queries;
	}

	/**
	 * Makes the database refuse a new table.
	 *
	 * @param string $query SQL.
	 * @return string
	 */
	public function break_create_table( string $query ): string {
		return str_starts_with( $query, 'CREATE' ) ? 'CREATE NOTHING' : $query;
	}

	private function assert_installed(): void {
		$this->assertSame( Schema::table_names( $GLOBALS['wpdb']->prefix ), Table_Audit::tables( $GLOBALS['wpdb']->prefix ) );
		$this->assertSame( (string) Schema::VERSION, Table_Audit::options()[ Options::DB_VERSION ] ?? null );
		$this->assertArrayNotHasKey( Options::DB_UPGRADE_LOCK, Table_Audit::options() );
	}

	public function test_a_request_upgrades_a_site_without_a_new_activation(): void {
		$this->assertSame( 0, has_action( 'init', array( Installer::class, 'maybe_upgrade' ) ) );
		update_option( Options::DB_VERSION, 0 );

		Installer::maybe_upgrade();
		$this->assert_installed();

		$this->runs = 0;
		Installer::maybe_upgrade();
		$this->assertSame( 0, $this->runs, 'A current site costs nothing.' );
	}

	public function test_activation_installs_the_tables(): void {
		$this->assertSame( 10, has_action( 'activate_' . plugin_basename( PLUGIN_FILE ), array( Installer::class, 'upgrade' ) ) );
		delete_option( Options::DB_VERSION );

		do_action( 'activate_' . plugin_basename( PLUGIN_FILE ), false );
		$this->assert_installed();
	}

	public function test_only_one_of_two_requests_upgrades(): void {
		delete_option( Options::DB_VERSION );
		$lock = substr( Options::DB_UPGRADE_LOCK, 0, -5 );
		$this->assertTrue( WP_Upgrader::create_lock( $lock ) );

		Installer::maybe_upgrade();
		$this->assertSame( 0, $this->runs, 'The other request is upgrading.' );
		$this->assertArrayHasKey( Options::DB_UPGRADE_LOCK, Table_Audit::options(), 'Its lock stays.' );

		// It died, and nobody released the lock.
		update_option( Options::DB_UPGRADE_LOCK, time() - 15 * MINUTE_IN_SECONDS - 1 );
		Installer::maybe_upgrade();
		$this->assert_installed();
	}

	public function test_a_request_that_waited_sees_that_the_other_one_is_done(): void {
		global $wpdb;
		delete_option( Options::DB_VERSION );
		$this->assertFalse( get_option( Options::DB_VERSION ) );
		// The other request writes; the options in the memory of this one stay as they were.
		Schema::install();
		$this->runs = 0;
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => Options::DB_VERSION,
				'option_value' => Schema::VERSION,
			)
		);

		Installer::maybe_upgrade();
		$this->assertSame( 0, $this->runs );
		$this->assertArrayNotHasKey( Options::DB_UPGRADE_LOCK, Table_Audit::options() );
	}

	public function test_a_failed_upgrade_is_not_recorded_and_tried_again_later(): void {
		global $wpdb;
		delete_option( Options::DB_VERSION );
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', array( $this, 'break_create_table' ), 20 );
		Installer::maybe_upgrade();
		$wpdb->suppress_errors( $suppress );

		$options = Table_Audit::options();
		$this->assertGreaterThan( 0, $this->runs );
		$this->assertArrayNotHasKey( Options::DB_VERSION, $options );
		$this->assertArrayHasKey( Options::DB_UPGRADE_FAILED, $options );
		$this->assertArrayNotHasKey( Options::DB_UPGRADE_LOCK, $options );

		remove_filter( 'query', array( $this, 'break_create_table' ), 20 );
		$this->runs = 0;
		Installer::maybe_upgrade();
		$this->assertSame( 0, $this->runs, 'Not on every request.' );

		update_option( Options::DB_UPGRADE_FAILED, time() - HOUR_IN_SECONDS - 1 );
		Installer::maybe_upgrade();
		$this->assert_installed();
		$this->assertArrayNotHasKey( Options::DB_UPGRADE_FAILED, Table_Audit::options() );
	}

	public function test_activating_again_tries_a_failed_upgrade_at_once(): void {
		delete_option( Options::DB_VERSION );
		update_option( Options::DB_UPGRADE_FAILED, time() );

		Installer::upgrade();
		$this->assert_installed();
	}

	public function test_a_unique_key_that_rows_prevent_is_a_failed_upgrade(): void {
		global $wpdb;
		$table = Schema::table( 'assignments' );
		$wpdb->query( $wpdb->prepare( "CREATE TABLE %i (id bigint(20) unsigned NOT NULL auto_increment, user_id bigint(20) unsigned NOT NULL default '0', PRIMARY KEY  (id))", $table ) );
		$wpdb->insert( $table, array( 'user_id' => 1 ) );
		$wpdb->insert( $table, array( 'user_id' => 1 ) );

		$suppress = $wpdb->suppress_errors();
		$done     = Schema::install();
		$wpdb->suppress_errors( $suppress );
		$this->assertFalse( $done );
	}

	public function test_going_back_to_older_code_changes_nothing(): void {
		Schema::install();
		$this->runs = 0;
		update_option( Options::DB_VERSION, Schema::VERSION + 1 );

		Installer::maybe_upgrade();
		Installer::upgrade();
		$this->assertSame( 0, $this->runs );
		$this->assertSame( (string) ( Schema::VERSION + 1 ), Table_Audit::options()[ Options::DB_VERSION ] );
	}

	public function test_deactivation_keeps_everything(): void {
		$plugin = plugin_basename( PLUGIN_FILE );
		Schema::install();
		foreach ( Options::names() as $name ) {
			update_option( $name, '1' );
		}
		update_option( 'active_plugins', array( $plugin ) );
		$options = Table_Audit::options();

		deactivate_plugins( $plugin );
		$this->assertFalse( is_plugin_active( $plugin ) );
		$this->assertSame( Schema::table_names( $GLOBALS['wpdb']->prefix ), Table_Audit::tables( $GLOBALS['wpdb']->prefix ) );
		$this->assertSame( $options, Table_Audit::options() );
	}
}
