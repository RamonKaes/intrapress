<?php
/**
 * Guards for post types and taxonomies.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\News\Field;
use IntraPress\Options;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Leak_Audit;
use IntraPress\Tests\Support\Locations;
use IntraPress\User_Options;
use WP_Block_Type_Registry;
use WP_UnitTestCase;

/**
 * Holds that content of the intranet has rights of its own, is reached through the REST
 * namespace the guards of `RestGuardTest` watch, and is found by nobody else, not even while the plugin is off.
 *
 * Not seen: whether the rights are the right ones; the tests of each type show that. What the leak audit
 * does not see stands at `Leak_Audit`.
 *
 * @coversNothing
 */
final class ContentTypeGuardTest extends WP_UnitTestCase {

	/**
	 * Ways on which code gets terms that belong to nobody's taxonomy.
	 *
	 * @var string[]
	 */
	private const ALL_TERMS = array( 'terms without a taxonomy: all', 'terms without a taxonomy: by ID', 'terms without a taxonomy: by ID, exact', 'terms without a taxonomy: number', 'terms without a taxonomy: of posts', 'terms without a taxonomy: only names', 'terms without a taxonomy: with children' );

	/**
	 * Blocks WordPress itself has for the text of any published post.
	 *
	 * @var string[]
	 */
	private const MENUS = array( 'block: core/navigation', 'block: core/navigation in core/group', 'block: core/navigation in core/navigation-link', 'block: core/navigation in core/navigation-submenu', 'block: core/navigation in core/widget-group' );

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

	/**
	 * Finds what the plugin does not know about its own types: names and fields docs/data-model.md does not have, and
	 * options and user metas WordPress makes from the names, which the uninstall has to remove.
	 *
	 * @return string[]
	 */
	private function unknown(): array {
		Locations::restore_fields();
		Departments::restore_fields();
		Field::register_all();
		$document = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/data-model.md' );
		$found    = array();
		foreach ( array(
			'post' => get_post_types(),
			'term' => get_taxonomies(),
		) as $kind => $types ) {
			foreach ( $types as $name ) {
				if ( ! str_starts_with( $name, 'intrapress_' ) ) {
					continue;
				}
				// WordPress adds a field of its own to every type whose text can have footnotes.
				foreach ( array_diff( array( $name, ...array_keys( get_registered_meta_keys( $kind, $name ) ) ), array( 'footnotes' ) ) as $word ) {
					if ( ! str_contains( $document, "\n| `$word` |" ) ) {
						$found[] = "$word is not documented";
					}
				}
				if ( 'term' === $kind && is_taxonomy_hierarchical( $name ) && ! in_array( "{$name}_children", Options::names(), true ) ) {
					$found[] = "{$name}_children is left by the uninstall";
				}
				// WordPress shows no list of what has no screen, so nobody can set one up.
				if ( 'term' === $kind && ! get_taxonomy( $name )->show_ui ) {
					continue;
				}
				foreach ( array_diff( array( "edit_{$name}_per_page", "manageedit-{$name}columnshidden" ), User_Options::names() ) as $option ) {
					$found[] = "$option is left by the uninstall";
				}
			}
		}

		return $found;
	}

	public function test_every_type_is_documented_and_its_traces_are_known(): void {
		$this->assertSame( array(), $this->unknown() );
	}

	public function test_the_guard_sees_a_type_the_plugin_forgot(): void {
		register_taxonomy( 'intrapress_new', array(), array( 'hierarchical' => true ) );
		register_term_meta( 'intrapress_new', '_intrapress_new_field', array( 'single' => true ) );
		$unknown = $this->unknown();
		unregister_term_meta( 'intrapress_new', '_intrapress_new_field' );
		unregister_taxonomy( 'intrapress_new' );

		$this->assertSame(
			array(
				'intrapress_new is not documented',
				'_intrapress_new_field is not documented',
				'intrapress_new_children is left by the uninstall',
				'edit_intrapress_new_per_page is left by the uninstall',
				'manageedit-intrapress_newcolumnshidden is left by the uninstall',
			),
			$unknown
		);
	}

	/**
	 * Returns the leaks for a visitor and for users of roles that may not read anything of the plugin.
	 *
	 * @param Leak_Audit $audit Audit.
	 * @return array<string, string[]> Role to ways, only those with a leak.
	 */
	private function leaks( Leak_Audit $audit ): array {
		$leaks = array();
		foreach ( array( 'visitor', 'subscriber', 'editor', 'administrator' ) as $role ) {
			$user = 'visitor' === $role ? null : self::factory()->user->create_and_get(
				array(
					'role'      => $role,
					'user_pass' => 'intrapress-test',
				)
			);
			wp_set_current_user( $user->ID ?? 0 );
			$found = $audit->leaks( fn ( string $address ) => $this->go_to( $address ) );
			if ( null !== $user ) {
				$found = array_merge( $found, $audit->xmlrpc( $user->user_login, 'intrapress-test' ) );
			}
			$leaks[ $role ] = $found;
		}
		wp_set_current_user( 0 );

		return array_filter( $leaks );
	}

	/**
	 * Adds content as an administrator.
	 *
	 * @return Leak_Audit
	 */
	private function content(): Leak_Audit {
		$author = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $author );
		$GLOBALS['wp_rest_server'] = null;

		return new Leak_Audit( $author );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	public function test_nobody_else_finds_the_content(): void {
		$audit = $this->content();
		$this->assertGreaterThan( 0, $audit->size(), 'A guard without content sees nothing.' );

		// The channels of the news are for everybody with an account, not for visitors.
		$channels = array( 'REST API: /intrapress/v1/channels', 'REST API: /intrapress/v1/channels/(?P<id>[\d]+)' );
		$this->assertSame( array_fill_keys( array( 'subscriber', 'editor', 'administrator' ), $channels ), $this->leaks( $audit ) );
	}

	/**
	 * WordPress takes the rights of posts for a type it does not know. So an editor who knows the ID of a
	 * location can read its name with XML-RPC while the plugin is off, or in a menu that leads there, and whoever may
	 * edit menus finds the names in the Customizer. The block for a menu shows the text of any published post whose ID it has. Code that asks for the terms of all taxonomies gets ours, but no block
	 * of WordPress shows them. No code of the plugin runs then that could prevent it. The test names these ways, so that a new one is red.
	 */
	public function test_nobody_else_finds_the_content_while_the_plugin_is_off(): void {
		$audit = $this->content();
		// What WordPress knows without the plugin.
		$types = array( $GLOBALS['wp_post_types'], $GLOBALS['wp_taxonomies'], $GLOBALS['wp_meta_keys'] );
		foreach ( array_keys( get_taxonomies() ) as $taxonomy ) {
			if ( str_starts_with( $taxonomy, 'intrapress_' ) ) {
				unset( $GLOBALS['wp_taxonomies'][ $taxonomy ] );
			}
		}
		foreach ( array_keys( get_post_types() ) as $type ) {
			if ( str_starts_with( $type, 'intrapress_' ) ) {
				unset( $GLOBALS['wp_post_types'][ $type ] );
			}
		}
		foreach ( $GLOBALS['wp_filter'] as $name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( array_column( $callbacks, 'function' ) as $callback ) {
					if ( is_array( $callback ) && is_string( $callback[0] ) && str_starts_with( $callback[0], 'IntraPress\\' ) ) {
						remove_filter( $name, $callback, $priority );
					}
				}
			}
		}
		// The block for a menu as WordPress has it.
		$block = WP_Block_Type_Registry::get_instance()->get_registered( 'core/navigation' );
		unregister_block_type( 'core/navigation' );
		register_block_core_navigation();
		$this->setExpectedIncorrectUsage( 'map_meta_cap' );
		try {
			$leaks = $this->leaks( $audit );
		} finally {
			unregister_block_type( 'core/navigation' );
			register_block_type( $block );
			list( $GLOBALS['wp_post_types'], $GLOBALS['wp_taxonomies'], $GLOBALS['wp_meta_keys'] ) = $types; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
		}

		$xmlrpc = array( 'XML-RPC: blogger.getPost', 'XML-RPC: metaWeblog.getPost', 'XML-RPC: wp.getPost' );
		$this->assertSame(
			array(
				'visitor'       => array( ...self::MENUS, ...self::ALL_TERMS ),
				'subscriber'    => array( ...self::MENUS, ...self::ALL_TERMS ),
				'editor'        => array( 'REST API: /wp/v2/menu-items', ...self::MENUS, ...self::ALL_TERMS, ...$xmlrpc ),
				'administrator' => array( 'Customizer: new menu item', 'Customizer: new menu item in the preview', 'Customizer: search of the menus', 'REST API: /wp/v2/menu-items', ...self::MENUS, ...self::ALL_TERMS, ...$xmlrpc ),
			),
			$leaks
		);
	}

	public function test_the_guard_sees_content_that_is_found(): void {
		register_post_type(
			'intrapress_open',
			array(
				'public'       => true,
				'has_archive'  => true,
				'show_in_rest' => true,
			)
		);
		register_taxonomy(
			'intrapress_tag',
			'intrapress_open',
			array(
				'public'       => true,
				'show_in_rest' => true,
			)
		);
		$leaks = $this->leaks( $this->content() );
		unregister_taxonomy( 'intrapress_tag' );
		unregister_post_type( 'intrapress_open' );

		$this->assertSame( array( 'visitor', 'subscriber', 'editor', 'administrator' ), array_keys( $leaks ) );
		// Which blocks take a name depends on the version of WordPress; these do in all of them.
		$blocks = preg_grep( '/^block: /', $leaks['visitor'] );
		$this->assertSame( array(), array_diff( array( 'block: core/query', 'block: core/tag-cloud', 'block: core/tag-cloud in core/navigation' ), $blocks ) );
		$leaks['visitor'] = array_values( array_diff( $leaks['visitor'], $blocks ) );
		$this->assertSame(
			array(
				'REST API: /oembed/1.0/embed',
				'REST API: /wp/v2/intrapress_open',
				'REST API: /wp/v2/intrapress_open/(?P<id>[\d]+)',
				'REST API: /wp/v2/intrapress_tag',
				'REST API: /wp/v2/intrapress_tag/(?P<id>[\d]+)',
				'REST API: /wp/v2/search',
				'front end: intrapress_open by ID and type',
				'front end: intrapress_open by embed',
				'front end: intrapress_open by name and type',
				'front end: intrapress_open by preview',
				'front end: intrapress_open by variable',
				'front end: intrapress_open in the archive',
				'front end: intrapress_open in the feed',
				'front end: intrapress_tag by taxonomy',
				'front end: intrapress_tag by variable',
				'front end: search',
				// WordPress drops a type that may not be asked for, and searches everywhere.
				'front end: search in intrapress_location',
				'front end: search in intrapress_open',
				'front end: search in the feed',
				'sitemap: posts, intrapress_open',
				'sitemap: taxonomies, intrapress_tag',
				...self::ALL_TERMS,
				'widget: WP_Nav_Menu_Widget',
				'widget: WP_Widget_Tag_Cloud',
			),
			$leaks['visitor']
		);
		$this->assertSame( array(), array_diff( array( 'links of the editor', 'XML-RPC: wp.getPost', 'XML-RPC: wp.getPosts', 'XML-RPC: wp.getTerm', 'XML-RPC: wp.getTerms' ), $leaks['editor'] ) );
	}
}
