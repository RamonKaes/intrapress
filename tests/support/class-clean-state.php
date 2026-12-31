<?php
/**
 * State of the process between two tests.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Database\Lock;
use PHPUnit\Runner\AfterTestHook;
use PHPUnit\Runner\BeforeFirstTestHook;
use WP_Dependencies;
use WP_Rewrite;

/**
 * Brings back what a request keeps in its memory. After each test the suite of WordPress takes back what was written to the database, but
 * none of these, and then the next test fails or not, depending on the random order:
 *
 * - The lock is held until the end of a request if WordPress stops before a change, such as for a name that exists.
 * - `WP_Roles` keeps roles that are no longer stored. Without the object, `WP_User_Query` fails for a capability on a network.
 * - The abilities of WordPress know the content types there were when somebody first asked for one of them.
 * - `WP_Rewrite` collects the rules for addresses. Those of a content type that stood below none before come first, and an address with two parts leads nowhere then.
 * - The lists of scripts and styles are filled once, when WordPress starts. A test that begins with an empty one leaves none of ours for the next.
 * - The address in `$_SERVER` stays, and the list of a screen looks for a page with that name if there are permalinks.
 * - The server of the REST API stays, and what the plugin registers when one is made goes with the hooks of the test. The next test would get answers no filter of the plugin has seen.
 * - WordPress notes which sidebar it renders and never takes the note back. A group of widgets reads it, and where there was no sidebar yet, PHP 8.5 reports a fault of WordPress.
 *   So each test begins as in a sidebar, which is where these groups stand.
 */
final class Clean_State implements AfterTestHook, BeforeFirstTestHook {

	/**
	 * ID of the sidebar that each test begins in, as most themes call their first one.
	 */
	private const SIDEBAR = 'sidebar-1';

	/**
	 * Rules for addresses as they are before the first test.
	 *
	 * @var WP_Rewrite
	 */
	private WP_Rewrite $rewrite;

	/**
	 * Scripts and styles as they are before the first test, by the name of their global variable.
	 *
	 * @var array<string, WP_Dependencies>
	 */
	private array $files = array();

	/**
	 * Runs once.
	 */
	public function executeBeforeFirstTest(): void {
		$this->rewrite = clone $GLOBALS['wp_rewrite'];
		$this->files   = array(
			'wp_scripts' => self::copy( wp_scripts() ),
			'wp_styles'  => self::copy( wp_styles() ),
		);
		note_sidebar_being_rendered( self::SIDEBAR );
	}

	/**
	 * Copies a list of scripts or styles with everything in it.
	 *
	 * @param WP_Dependencies $files List.
	 * @return WP_Dependencies
	 */
	private static function copy( WP_Dependencies $files ): WP_Dependencies {
		$copy             = clone $files;
		$copy->registered = array_map( static fn ( \_WP_Dependency $file ): \_WP_Dependency => clone $file, $files->registered );

		return $copy;
	}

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
		if ( class_exists( \WP_Abilities_Registry::class, false ) ) {
			( new \ReflectionProperty( \WP_Abilities_Registry::class, 'instance' ) )->setValue( null, null );
		}
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress makes a new one.
		$GLOBALS['wp_rewrite']     = clone $this->rewrite; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
		foreach ( $this->files as $name => $files ) {
			$GLOBALS[ $name ] = self::copy( $files );
		}
		tests_reset__SERVER();
		note_sidebar_being_rendered( self::SIDEBAR );
	}
}
