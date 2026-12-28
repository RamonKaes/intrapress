<?php
/**
 * State of the process between two tests.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Database\Lock;
use PHPUnit\Runner\AfterTestHook;

/**
 * Brings back what a request keeps in its memory. After each test the suite of WordPress takes back what was written to the database, but
 * neither of these two, and then the next test fails or not, depending on the random order:
 *
 * - The lock is held until the end of a request if WordPress stops before a change, such as for a name that exists.
 * - `WP_Roles` keeps roles that are no longer stored. Without the object, `WP_User_Query` fails for a capability on a network.
 */
final class Clean_State implements AfterTestHook {

	/**
	 * Runs after `tear_down()`.
	 *
	 * @param string $test Name of the test.
	 * @param float  $time Seconds it took.
	 */
	public function executeAfterTest( string $test, float $time ): void {
		Lock::release_all();
		wp_cache_flush();
		unset( $GLOBALS['wp_roles'] );
		wp_roles();
	}
}
