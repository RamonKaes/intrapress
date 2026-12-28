<?php
/**
 * Guards for the tables.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Database\Schema;
use IntraPress\Tests\Support\Table_Audit;
use WP_UnitTestCase;

/**
 * Holds that the database has exactly the tables of the schema, and that a site of any older
 * version gets the same tables as a new one and keeps its rows.
 *
 * Not seen: whether an upgrade gives a new column the right value; each upgrade that changes rows
 * needs a test of its own.
 *
 * @covers \IntraPress\Database\Schema
 */
final class SchemaGuardTest extends WP_UnitTestCase {

	/**
	 * Table prefix of the site.
	 *
	 * @var string
	 */
	private string $prefix;

	public function set_up(): void {
		parent::set_up();
		$this->prefix = $GLOBALS['wpdb']->prefix;
	}

	public function tear_down(): void {
		$GLOBALS['wpdb']->prefix = $this->prefix;
		parent::tear_down();
	}

	public function test_the_plugin_has_the_tables_of_the_schema_and_no_others(): void {
		global $wpdb;
		// Without the temporary tables of the tests, which some servers list and others do not.
		$tables = $wpdb->get_col( $wpdb->prepare( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE %s", '%intrapress%' ) );

		$this->assertNotEmpty( $tables );
		// The server lists them in any order.
		$this->assertEqualsCanonicalizing( Schema::table_names( $wpdb->prefix ), $tables );
	}

	/**
	 * Compares tables that were upgraded from older ones with new ones.
	 *
	 * @param array<string, string> $older Name of each older table to its columns and keys.
	 * @return array{array<string, string[]>, array<string, string[]>} Structure of the upgraded tables and of the new ones.
	 */
	private function upgraded_and_new( array $older ): array {
		global $wpdb;
		$names  = array_map( static fn ( string $table ): string => substr( $table, strlen( 'intrapress_' ) ), Schema::table_names( '' ) );
		$result = array();
		foreach ( array( $older, array() ) as $index => $tables ) {
			$wpdb->prefix = "{$this->prefix}guard{$index}_";
			foreach ( Schema::table_names( $wpdb->prefix ) as $table ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			}
			foreach ( $tables as $name => $columns ) {
				// phpcs:ignore WordPress.DB.PreparedSQL -- A definition from the fixture.
				$wpdb->query( "CREATE TABLE {$wpdb->prefix}intrapress_$name (\n$columns\n) {$wpdb->get_charset_collate()}" );
			}
			Schema::install();
			$result[] = Table_Audit::structure( $wpdb->prefix, $names );
		}

		return $result;
	}

	public function test_every_older_version_becomes_the_newest(): void {
		foreach ( require dirname( __DIR__ ) . '/fixtures/schema.php' as $version => $tables ) {
			list( $upgraded, $new ) = $this->upgraded_and_new( $tables );
			$this->assertSame( $new, $upgraded, "From version $version." );
		}
	}

	public function test_an_upgrade_keeps_every_row(): void {
		global $wpdb;
		$wpdb->prefix = "{$this->prefix}guard2_";
		foreach ( require dirname( __DIR__ ) . '/fixtures/schema.php' as $version => $tables ) {
			foreach ( Schema::table_names( $wpdb->prefix ) as $table ) {
				$wpdb->query( $wpdb->prepare( 'DROP TABLE IF EXISTS %i', $table ) );
			}
			$rows   = static fn ( string $name, string $columns = '*' ): array => $wpdb->get_results( "SELECT $columns FROM {$wpdb->prefix}intrapress_$name ORDER BY id", ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL -- Names from the fixture.
			$before = array();
			foreach ( $tables as $name => $columns ) {
				// phpcs:ignore WordPress.DB.PreparedSQL -- A definition from the fixture.
				$wpdb->query( "CREATE TABLE {$wpdb->prefix}intrapress_$name (\n$columns\n) {$wpdb->get_charset_collate()}" );
				foreach ( array( 7, 8 ) as $user_id ) {
					$this->assertSame( 1, $wpdb->insert( "{$wpdb->prefix}intrapress_$name", array( 'user_id' => $user_id ) + ( str_contains( $columns, 'starts_at' ) ? array( 'starts_at' => '2026-01-01 00:00:00' ) : array() ) ) );
				}
				$before[ $name ] = $rows( $name );
			}
			$this->assertTrue( Schema::install() );
			foreach ( $before as $name => $all ) {
				$this->assertCount( 2, $all );
				$this->assertSame( $all, $rows( $name, implode( ', ', array_keys( $all[0] ) ) ), "$name from version $version." );
			}
		}
	}

	public function test_the_guard_sees_what_an_upgrade_leaves_different(): void {
		// dbDelta() adds columns and keys, but removes none.
		$columns                = "id bigint(20) unsigned NOT NULL auto_increment,\nuser_id bigint(20) unsigned NOT NULL default '0',\n";
		list( $upgraded, $new ) = $this->upgraded_and_new( array( 'assignments' => $columns . 'PRIMARY KEY  (id)' ) );
		$this->assertSame( $new, $upgraded );

		list( $upgraded, $new ) = $this->upgraded_and_new( array( 'assignments' => $columns . "job varchar(20) NOT NULL default '',\nPRIMARY KEY  (id),\nKEY job (job)" ) );
		$left                   = array_values( array_diff( $upgraded['assignments'], $new['assignments'] ) );
		$this->assertCount( 2, $left );
		$this->assertStringStartsWith( 'column job: varchar(20)', $left[0] );
		$this->assertStringStartsWith( 'key job 1: job', $left[1] );
	}

	public function test_the_same_assignment_cannot_be_stored_twice(): void {
		global $wpdb;
		$assignment = array(
			'user_id'       => 1,
			'department_id' => 2,
			'first_day'     => '2026-01-01',
			'starts_at'     => '2026-01-01 00:00:00',
		);

		$this->assertSame( 1, $wpdb->insert( Schema::table( 'assignments' ), $assignment ) );
		$suppress = $wpdb->suppress_errors();
		// Without a location and a position: with NULL instead of 0 the key would let it through.
		$again = $wpdb->insert( Schema::table( 'assignments' ), $assignment );
		$wpdb->suppress_errors( $suppress );
		$this->assertFalse( $again );
	}
}
