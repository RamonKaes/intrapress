<?php
/**
 * Entries of the audit log for tests.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Database\Schema;

/**
 * Writes and reads rows of the table itself, past the code under test.
 */
final class Log_Data {

	/**
	 * Adds an entry.
	 *
	 * @param array<string, int|string> $row      Columns that matter for the test.
	 * @param int                       $days_ago Age in days.
	 * @return int ID.
	 */
	public static function add( array $row = array(), int $days_ago = 0 ): int {
		global $wpdb;
		$wpdb->insert(
			Schema::table( 'audit_log' ),
			$row + array(
				'created_at'  => gmdate( 'Y-m-d H:i:s', time() - $days_ago * DAY_IN_SECONDS ),
				'origin'      => 'web',
				'action'      => 'user_role_added',
				'object_type' => 'user',
				'object_id'   => $row['user_id'] ?? 0,
				'old_values'  => '',
				'new_values'  => '{"role":"editor"}',
			)
		);

		return $wpdb->insert_id;
	}

	/**
	 * Returns all entries, without what differs in every run.
	 *
	 * @return array<int, array<string, string>>
	 */
	public static function rows(): array {
		global $wpdb;

		return $wpdb->get_results( $wpdb->prepare( 'SELECT actor_id, origin, action, object_type, object_id, user_id, old_values, new_values FROM %i ORDER BY id', Schema::table( 'audit_log' ) ), ARRAY_A );
	}

	/**
	 * Returns what all entries say, in short.
	 *
	 * @return string[] Action, user, values before and after.
	 */
	public static function lines(): array {
		return array_map( static fn ( array $row ): string => trim( "{$row['action']} {$row['user_id']} {$row['old_values']}>{$row['new_values']}" ), self::rows() );
	}

	/**
	 * Removes all entries.
	 */
	public static function clear(): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::table( 'audit_log' ) ) );
	}
}
