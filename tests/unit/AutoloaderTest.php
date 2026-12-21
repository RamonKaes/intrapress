<?php
/**
 * Tests for the autoloader.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Unit;

use IntraPress\Autoloader;
use IntraPress\Plugin;
use PHPUnit\Framework\TestCase;

/**
 * Covers the mapping of class names to files.
 *
 * @covers \IntraPress\Autoloader
 */
final class AutoloaderTest extends TestCase {

	public function test_maps_namespaces_to_folders_and_names_to_prefixed_files(): void {
		$autoloader = new Autoloader( 'IntraPress', '/base/' );

		$this->assertSame(
			array(
				'/base/audience/class-rule-set.php',
				'/base/audience/interface-rule-set.php',
				'/base/audience/trait-rule-set.php',
				'/base/audience/enum-rule-set.php',
			),
			$autoloader->candidate_files( 'IntraPress\Audience\Rule_Set' )
		);
	}

	public function test_ignores_classes_of_other_namespaces(): void {
		$autoloader = new Autoloader( 'IntraPress', '/base' );

		$this->assertSame( array(), $autoloader->candidate_files( 'WP_Query' ) );
		$this->assertSame( array(), $autoloader->candidate_files( 'IntraPressExtra\Plugin' ) );
	}

	public function test_loads_a_class_of_the_plugin(): void {
		$this->assertTrue( class_exists( Plugin::class ) );
	}
}
