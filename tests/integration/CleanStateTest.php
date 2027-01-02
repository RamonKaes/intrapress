<?php
/**
 * Tests for what the integration tests leave to each other.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Info_Pages\Post_Type as Info_Pages;
use IntraPress\Locations\Post_Type as Locations;
use IntraPress\News\Post_Type as News;
use IntraPress\Options;
use IntraPress\Tests\Support\Clean_State;
use WP_Block_Pattern_Categories_Registry;
use WP_Block_Patterns_Registry;
use WP_Block_Templates_Registry;
use WP_Block_Type_Registry;
use WP_UnitTestCase;

/**
 * If one of them stays as a test has left it, a later one fails, and only in an order that comes once in many runs.
 *
 * @coversNothing
 */
final class CleanStateTest extends WP_UnitTestCase {

	/**
	 * Name of a pattern, a category and a template that are not there before.
	 */
	private const NAME = 'theme//of-a-test';

	/**
	 * Returns something of each list a test can change.
	 *
	 * @return array<string, mixed>
	 */
	private static function state(): array {
		return array(
			'module'           => get_post_type_object( Info_Pages::NAME )->show_in_rest,
			'changed in place' => get_post_type_object( Locations::NAME )->description,
			'supports'         => get_all_post_type_supports( News::NAME ),
			'rights'           => array_keys( $GLOBALS['post_type_meta_caps'] ),
			'taxonomies'       => get_object_taxonomies( News::NAME ),
			'block'            => WP_Block_Type_Registry::get_instance()->is_registered( 'intrapress/info-pages' ),
			'pattern'          => WP_Block_Patterns_Registry::get_instance()->is_registered( self::NAME ),
			'category'         => WP_Block_Pattern_Categories_Registry::get_instance()->is_registered( self::NAME ),
			'template'         => WP_Block_Templates_Registry::get_instance()->is_registered( self::NAME ),
		);
	}

	public function test_types_and_blocks_are_as_before_the_first_test(): void {
		$clean = new Clean_State();
		$clean->executeBeforeFirstTest();
		$before = self::state();
		// The second time it is the copy that is changed.
		for ( $i = 0; $i < 2; ++$i ) {
			update_option( Options::MODULE_INFO_PAGES, '0' );
			Info_Pages::register_type();
			get_post_type_object( Locations::NAME )->description = 'Changed';
			unregister_post_type( News::NAME );
			unregister_block_type( 'intrapress/info-pages' );
			register_block_pattern( self::NAME, array( 'title' => 'Test', 'content' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One pattern.
			register_block_pattern_category( self::NAME, array( 'label' => 'Test' ) );
			register_block_template( self::NAME, array( 'content' => '' ) );
			$left = self::state();
			$this->assertSame( array(), array_keys( array_filter( $before, static fn ( mixed $value, string $name ): bool => $value === $left[ $name ], ARRAY_FILTER_USE_BOTH ) ), 'The test has to change each of them.' );
			$clean->executeAfterTest( '', 0.0 );
			$this->assertSame( $before, self::state() );
		}
	}
}
