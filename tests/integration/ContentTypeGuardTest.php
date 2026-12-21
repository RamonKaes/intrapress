<?php
/**
 * Guards for post types and taxonomies.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use WP_UnitTestCase;

/**
 * Holds that content of the intranet has rights of its own and is reached through the REST
 * namespace the guards of `RestGuardTest` watch.
 *
 * Not seen: whether the rights are the right ones; the tests of each type show that.
 *
 * @coversNothing
 */
final class ContentTypeGuardTest extends WP_UnitTestCase {

	/**
	 * Finds what is wrong with the registered types of the plugin.
	 *
	 * @return string[]
	 */
	private function problems(): array {
		$found = array();
		foreach ( array_merge( get_post_types( array(), 'objects' ), get_taxonomies( array(), 'objects' ) ) as $name => $type ) {
			if ( ! str_starts_with( $name, 'intrapress_' ) ) {
				continue;
			}
			if ( $type->show_in_rest && 'intrapress/v1' !== $type->rest_namespace ) {
				$found[] = "$name: outside of intrapress/v1";
			}
			// The rights of posts and categories belong to roles that know nothing of audiences.
			if ( array() !== array_intersect( (array) $type->cap, array( 'edit_posts', 'edit_others_posts', 'publish_posts', 'manage_categories' ) ) ) {
				$found[] = "$name: rights of posts";
			}
		}

		return $found;
	}

	public function test_every_type_has_its_own_rights_and_the_rest_namespace(): void {
		$this->assertSame( array(), $this->problems() );
	}

	public function test_the_guard_sees_types_with_the_defaults_of_wordpress(): void {
		register_post_type( 'intrapress_bad', array( 'show_in_rest' => true ) );
		register_taxonomy( 'intrapress_worse', 'intrapress_bad', array( 'show_in_rest' => true ) );
		register_post_type(
			'intrapress_good',
			array(
				'show_in_rest'    => true,
				'rest_namespace'  => 'intrapress/v1',
				'capability_type' => 'intrapress_good',
			)
		);
		$problems = $this->problems();
		unregister_taxonomy( 'intrapress_worse' );
		unregister_post_type( 'intrapress_bad' );
		unregister_post_type( 'intrapress_good' );

		$this->assertSame(
			array(
				'intrapress_bad: outside of intrapress/v1',
				'intrapress_bad: rights of posts',
				'intrapress_worse: outside of intrapress/v1',
				'intrapress_worse: rights of posts',
			),
			$problems
		);
	}
}
