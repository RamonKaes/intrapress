<?php
/**
 * Guard against functions and classes that are for WordPress alone.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use FilesystemIterator;
use IntraPress\Tests\Support\Source_Audit;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use WP_UnitTestCase;

/**
 * What WordPress marks with `@access private` may change or go with any version, without notice. The guard reads the marks from the source of the WordPress the tests run with, so it knows those of each version in the matrix.
 *
 * @coversNothing
 */
final class PrivateNamesTest extends WP_UnitTestCase {

	/**
	 * Names that stand in the plugin without being used, each with the reason.
	 */
	private const ALLOWED = array(
		'includes/visibility/class-term-counts.php' => array( '_update_post_term_count' ), // Compared with what a taxonomy names as its own way to count. Nothing calls it.
	);

	/**
	 * Returns what WordPress marks as private.
	 *
	 * @return array<string, true> Names in lower case, as keys.
	 */
	private static function of_wordpress(): array {
		$names = array();
		foreach ( array( WPINC, 'wp-admin' ) as $folder ) {
			foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( ABSPATH . $folder, FilesystemIterator::SKIP_DOTS ) ) as $file ) {
				if ( 'php' === $file->getExtension() ) {
					$names += array_fill_keys( Source_Audit::private_names( (string) file_get_contents( $file->getPathname() ) ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of WordPress.
				}
			}
		}

		return $names;
	}

	public function test_the_plugin_uses_nothing_that_is_for_wordpress_alone(): void {
		$names = self::of_wordpress();
		// A function, one within a condition, and a class with an attribute between the mark and its name.
		foreach ( array( '_update_post_term_count', '_wp_get_presets_class_name', 'wp_block_supports' ) as $name ) {
			$this->assertArrayHasKey( $name, $names, 'The guard no longer finds what WordPress marks.' );
		}

		$found   = array();
		$allowed = array();
		foreach ( Source_Audit::sources() as $path => $source ) {
			foreach ( Source_Audit::uses_of( $source, $names ) as $use ) {
				$name = (string) strtok( $use, ',' );
				if ( in_array( $name, self::ALLOWED[ $path ] ?? array(), true ) ) {
					$allowed[ $path ][] = $name;
				} else {
					$found[] = "$path: $use";
				}
			}
		}

		$this->assertSame( array(), $found );
		$this->assertSame( self::ALLOWED, $allowed, 'An exception that is no longer needed.' );
	}

	public function test_the_guard_sees_private_names_and_their_uses(): void {
		$source = '<?php
			/** @access private */
			#[Attribute( array( 1 ) )]
			final class Hidden { /** @access private */ public function method() { return "{$this->a}"; } }
			/** @access private */
			function &_hidden() {}
			if ( ! function_exists( "_within" ) ) { /** @access private */ function _within() {} }
			/** @access private */
			$value = 1;
			function open() {}
			/** @access public */
			class Open {}';
		$this->assertSame( array( 'hidden', '_hidden', '_within' ), Source_Audit::private_names( $source ) );

		$names = array(
			'hidden'  => true,
			'_hidden' => true,
		);
		foreach ( array( 'use Hidden;', '\Hidden::$value;', 'new hidden();', '_hidden();', 'add_filter( "the_content", "_hidden" );', "array( 'Hidden', 'run' );", "'Hidden::run';", 'function a( Hidden $b ) {}' ) as $use ) {
			$this->assertCount( 1, Source_Audit::uses_of( "<?php $use", $names ), $use );
		}
		foreach ( array( '$a->_hidden();', 'A::_hidden();', '// _hidden()', 'class B { function _hidden() {} }', '"_hidden thing";' ) as $use ) {
			$this->assertSame( array(), Source_Audit::uses_of( "<?php $use", $names ), $use );
		}
	}
}
