<?php
/**
 * Guards for post types and taxonomies.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Info_Pages\Field as Page_Field;
use IntraPress\Info_Pages\Suggestions;
use IntraPress\News\Field;
use IntraPress\Options;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Leak_Audit;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\News;
use IntraPress\User_Options;
use IntraPress\Visibility\Files;
use WP_Block_Type_Registry;
use WP_UnitTestCase;
use wp_xmlrpc_server;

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

	/**
	 * Registers all fields again. WordPress forgets them after each test.
	 */
	private static function restore_fields(): void {
		Locations::restore_fields();
		Departments::restore_fields();
		Field::register_all();
		Page_Field::register_all();
		Suggestions::register_mark();
	}

	/**
	 * Returns what somebody may do with the fields of the plugin although the field itself refuses it, for each field of its types, of files and of its terms.
	 *
	 * @param int $user_id ID of the person.
	 * @return array{fields: string[], open: string[]} All fields that refuse it, and the rights that are open all the same.
	 */
	private function open_fields( int $user_id ): array {
		$fields = array();
		$open   = array();
		$own    = static fn ( string $name ): bool => str_starts_with( $name, 'intrapress_' );
		$things = array( 'post' => array( ...array_filter( get_post_types(), $own ), 'attachment' ), 'term' => array_filter( get_taxonomies(), $own ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( $things as $kind => $names ) {
			foreach ( $names as $name ) {
				$id   = 'term' === $kind ? self::factory()->term->create( array( 'taxonomy' => $name ) ) : self::factory()->post->create( array( 'post_type' => $name ) );
				$keys = array_keys( get_registered_meta_keys( $kind, $name ) );
				// One nobody has registered, as the mark of a file whose content was deleted.
				foreach ( array( ...$keys, Files::MARK, strtoupper( Files::MARK ) ) as $key ) {
					// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
					if ( apply_filters( "auth_{$kind}_meta_{$key}_for_{$name}", false, $key, $id, $user_id, "edit_{$kind}_meta", array() ) ) {
						continue;
					}
					$fields[] = "$name: $key";
					foreach ( array( 'add', 'edit', 'delete' ) as $does ) {
						if ( user_can( $user_id, "{$does}_{$kind}_meta", $id, $key ) ) {
							$open[] = "$name: $does $key";
						}
					}
				}
			}
		}

		return compact( 'fields', 'open' );
	}

	/**
	 * WordPress asks for a capability nobody has if a field refuses somebody, but an administrator of a network has every capability. Ways such as XML-RPC then hand the field out and delete it, past all rules.
	 *
	 * Not seen: fields whose name does not begin as those of the plugin, and those of accounts.
	 */
	public function test_a_field_that_refuses_somebody_is_closed_to_an_administrator_of_a_network_as_well(): void {
		self::restore_fields();
		$user_id = Grants::administrator();
		$this->allow_everything( $user_id );
		$found = $this->open_fields( $user_id );
		foreach ( array( ...array_map( static fn ( Field $field ): string => "intrapress_news: {$field->key()}", Field::cases() ), ...array_map( static fn ( Page_Field $field ): string => "intrapress_page: {$field->key()}", Page_Field::cases() ), 'intrapress_page: ' . Suggestions::MARK, 'attachment: ' . Files::MARK ) as $known ) {
			$this->assertContains( $known, $found['fields'] );
		}
		$this->assertSame( array(), $found['open'] );
	}

	/**
	 * The same by XML-RPC: the fields are not in the answer, and sending one back without a value does not delete it.
	 */
	public function test_xmlrpc_neither_shows_nor_deletes_the_fields_of_a_content(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		add_filter( 'xmlrpc_enabled', '__return_true' );
		$user_id = Grants::administrator();
		$this->allow_everything( $user_id );
		wp_set_password( 'password', $user_id );
		$name   = get_userdata( $user_id )->user_login;
		$server = new wp_xmlrpc_server();
		self::restore_fields();
		foreach ( array( News::add(), Info_Pages::add() ) as $id ) {
			// WordPress has one of its own for footnotes.
			$keys = array_filter( array_keys( get_registered_meta_keys( 'post', get_post_type( $id ) ) ), static fn ( string $key ): bool => str_starts_with( $key, '_intrapress_' ) );
			$this->assertGreaterThan( 2, count( $keys ) );
			foreach ( $keys as $key ) {
				global $wpdb;
				delete_post_meta( $id, $key );
				$wpdb->insert( $wpdb->postmeta, array( 'post_id' => $id, 'meta_key' => $key, 'meta_value' => '1' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB.SlowDBQuery -- Written, not searched.
				$meta_id = $wpdb->insert_id;
				wp_cache_delete( $id, 'post_meta' );
				$server->error = null;
				$post          = $server->wp_getPost( array( 1, $name, 'password', $id ) );
				$this->assertIsArray( $post, $key );
				$this->assertNotContains( $key, array_column( $post['custom_fields'], 'key' ) );
				$this->assertTrue( $server->wp_editPost( array( 1, $name, 'password', $id, array( 'custom_fields' => array( array( 'id' => $meta_id ) ) ) ) ), $key );
				$this->assertSame( '1', get_post_meta( $id, $key, true ), $key );
			}
		}
	}

	/**
	 * For terms WordPress asks for a right without the name of the field, and takes a number without asking whose field it is. A Head of Department could give a position the role of an administrator that way.
	 */
	public function test_xmlrpc_neither_shows_nor_changes_the_fields_of_a_term(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		add_filter( 'xmlrpc_enabled', '__return_true' );
		self::restore_fields();
		$own      = static fn ( string $name ): bool => str_starts_with( $name, 'intrapress_' );
		$category = self::factory()->term->create( array( 'taxonomy' => 'category' ) );
		$sales    = Departments::add( 'Sales' );
		$server   = new wp_xmlrpc_server();
		$send     = static function ( int $user_id, string $method, mixed ...$arguments ) use ( $server ): mixed {
			$server->error = null;
			return $server->{"wp_$method"}( array( 1, get_userdata( $user_id )->user_login, 'password', ...$arguments ) );
		};
		$people   = array(
			'head'          => Grants::person( 'head_of_department', Scope::department( $sales ) ),
			'editor'        => Grants::person( 'editor', null, array( 'role' => 'editor' ) ),
			'administrator' => Grants::administrator(),
		);
		array_walk( $people, static fn ( int $user_id ) => wp_set_password( 'password', $user_id ) );
		$seen = array();
		foreach ( array_filter( get_taxonomies(), $own ) as $taxonomy ) {
			foreach ( array_filter( array_keys( get_registered_meta_keys( 'term', $taxonomy ) ), static fn ( string $key ): bool => str_starts_with( $key, '_intrapress_' ) ) as $key ) {
				$id = self::factory()->term->create( array( 'taxonomy' => $taxonomy ) );
				global $wpdb;
				delete_term_meta( $id, $key );
				$wpdb->insert( $wpdb->termmeta, array( 'term_id' => $id, 'meta_key' => $key, 'meta_value' => '1' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB.SlowDBQuery -- Written, not searched.
				$meta_id = $wpdb->insert_id;
				wp_cache_delete( $id, 'term_meta' );
				$state = static fn (): array => $wpdb->get_results( $wpdb->prepare( 'SELECT term_id, meta_key, meta_value FROM %i WHERE meta_key = %s ORDER BY meta_id', $wpdb->termmeta, $key ), ARRAY_N );
				$was   = $state();
				foreach ( array( 'head' => array( $sales, 'intrapress_department' ), 'editor' => array( $category, 'category' ), 'administrator' => array( $category, 'category' ), 'administrator, its own' => array( $id, $taxonomy ) ) as $who => list( $term_id, $of ) ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
					$user_id = $people[ strtok( $who, ',' ) ];
					$fields  = array( array( 'id' => $meta_id, 'key' => $key, 'value' => '2' ), array( 'id' => $meta_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Changed, then deleted.
					if ( $of === $taxonomy ) {
						$fields[] = array( 'key' => $key, 'value' => '3' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Added.
					}
					$result = $send( $user_id, 'editTerm', $term_id, array( 'taxonomy' => $of, 'custom_fields' => $fields ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
					$this->assertSame( $was, $state(), "$who: $taxonomy, $key" );
					$seen[ $who ][ $key ] = true === $result;
				}
				$this->assertFalse( user_can( $people['administrator'], 'edit_term_meta', $id, null ), 'Nothing is no name either.' );
				$shown                 = $send( $people['administrator'], 'getTerm', $taxonomy, $id );
				$seen['shown'][ $key ] = is_array( $shown );
				$this->assertNotContains( $key, is_array( $shown ) ? array_column( $shown['custom_fields'], 'key' ) : array(), "$taxonomy, $key" );
				// What is deleted takes its fields with it, also right after in the same request.
				if ( current_user_can( 'delete_term', $id ) ) {
					$this->assertTrue( $send( $people['administrator'], 'deleteTerm', $taxonomy, $id ) );
					$this->assertSame( array(), $state(), "$taxonomy, $key" );
					$seen['deleted'][ $key ] = true;
				}
			}
		}
		// Whoever may not edit the term at all would prove nothing.
		foreach ( array( 'head', 'editor', 'administrator' ) as $who ) {
			$this->assertGreaterThan( 3, count( array_filter( $seen[ $who ] ) ), $who );
		}
		foreach ( array( 'administrator, its own', 'shown', 'deleted' ) as $case ) {
			$this->assertContains( true, $seen[ $case ] ?? array(), $case );
		}

		// A new term with the number of a field of another one, and another plugin that deletes a term while that is written.
		list( $one, $other ) = array( Departments::add_position( 'One', 'team_lead' ), Departments::add_position( 'Other', 'team_lead' ) );
		$meta_id             = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT meta_id FROM %i WHERE term_id = %d AND meta_key = %s', $wpdb->termmeta, $one, '_intrapress_role' ) );
		$this->assertGreaterThan( 0, $meta_id );
		add_action( 'created_category', static fn () => wp_delete_term( $other, 'intrapress_position' ) );
		$fields = array( array( 'id' => $meta_id, 'key' => '_intrapress_role', 'value' => 'editor' ), array( 'id' => $meta_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Changed, then deleted.
		$this->assertIsNumeric( $send( $people['administrator'], 'newTerm', array( 'taxonomy' => 'category', 'name' => 'New', 'custom_fields' => $fields ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 'team_lead' ), get_term_meta( $one, '_intrapress_role', false ) );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE term_id = %d', $wpdb->termmeta, $other ) ), 'The fields of a term that is deleted go with it.' );
	}

	/**
	 * Makes somebody an administrator of a network. On a single site they get every capability as such a one would have it.
	 *
	 * @param int $user_id ID of the person.
	 */
	private function allow_everything( int $user_id ): void {
		if ( is_multisite() ) {
			grant_super_admin( $user_id );
			return;
		}
		add_filter( 'user_has_cap', static fn ( array $all, array $needed, array $about ): array => $user_id !== (int) $about[1] || in_array( 'do_not_allow', $needed, true ) ? $all : array_fill_keys( $needed, true ) + $all, 10, 3 );
	}

	/**
	 * Whoever changes a custom field in the classic editor without a script gets a page with the number 2 or 3, and only the messages of the type say what it means.
	 */
	public function test_every_type_with_custom_fields_says_what_happened_to_one(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		wp_set_current_user( Grants::administrator() );
		$types = array_filter( get_post_types(), static fn ( string $type ): bool => str_starts_with( $type, 'intrapress_' ) && post_type_supports( $type, 'custom-fields' ) );
		$this->assertContains( 'intrapress_news', $types );
		$go = static function ( string $address ): string {
			throw new \RuntimeException( $address ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read below.
		};
		add_filter( 'wp_redirect', $go );
		foreach ( $types as $type ) {
			$id              = self::factory()->post->create( array( 'post_type' => $type ) );
			$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
			foreach ( array( 'addmeta' => 'Custom field updated.', 'deletemeta' => 'Custom field deleted.' ) as $button => $text ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two buttons.
				$_POST = array( $button => array( '1' => 'x' ) );
				try {
					redirect_post( $id );
				} catch ( \RuntimeException $redirect ) {
					wp_parse_str( (string) wp_parse_url( $redirect->getMessage(), PHP_URL_QUERY ), $query );
				} finally {
					$_POST = array();
				}
				$messages = apply_filters( 'post_updated_messages', array( 'post' => array() ) )[ $type ]; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
				$this->assertSame( $text, $messages[ (int) ( $query['message'] ?? 0 ) ] ?? '', "$type: $button" );
			}
		}
		remove_filter( 'wp_redirect', $go );
	}
}
