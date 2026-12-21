<?php
/**
 * Tests for the plugin bootstrap.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use WP_UnitTestCase;
use const IntraPress\PLUGIN_DIR;
use const IntraPress\PLUGIN_FILE;
use const IntraPress\VERSION;

/**
 * Covers loading the plugin in WordPress.
 *
 * @covers \IntraPress\Plugin
 */
final class PluginTest extends WP_UnitTestCase {

	public function test_announces_that_it_is_loaded_once(): void {
		$this->assertSame( 1, did_action( 'intrapress_loaded' ) );
	}

	public function test_version_is_the_same_everywhere(): void {
		$header = get_file_data(
			PLUGIN_FILE,
			array(
				'version' => 'Version',
				'wp'      => 'Requires at least',
				'php'     => 'Requires PHP',
			)
		);
		$readme = get_file_data(
			PLUGIN_DIR . '/readme.txt',
			array(
				'version' => 'Stable tag',
				'wp'      => 'Requires at least',
				'php'     => 'Requires PHP',
			)
		);

		$package = wp_json_file_decode( PLUGIN_DIR . '/package.json', array( 'associative' => true ) );

		$this->assertSame( VERSION, $header['version'] );
		$this->assertSame( $header, $readme );
		$this->assertSame( VERSION, $package['version'] );
	}
}
