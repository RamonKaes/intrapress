<?php
/**
 * Tests for the switches of the modules.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Settings_Screen;
use IntraPress\Audience\Audiences;
use IntraPress\Capabilities;
use IntraPress\News\Post_Type;
use IntraPress\Options;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Notices;
use IntraPress\Visibility\Files;
use WP_Query;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Holds that a module that is switched off is closed to everybody, and that it comes back as it was. That no way of WordPress tells of it is held by `LeakTest`.
 *
 * @covers \IntraPress\Permissions\Module
 * @covers \IntraPress\Permissions\Access
 * @covers \IntraPress\Visibility\Reader
 * @covers \IntraPress\Admin\Settings_Screen
 */
final class ModulesTest extends WP_UnitTestCase {

	/**
	 * Content type of the module that is tested.
	 */
	private const TYPE = 'test_part';

	public function tear_down(): void {
		if ( post_type_exists( self::TYPE ) ) {
			unregister_post_type( self::TYPE );
		}
		Notices::unregister();
		$this->forget_settings();
		parent::tear_down();
	}

	/**
	 * Returns the modules with a switch, as the plugin lists them.
	 *
	 * @return array<string, Module> Option to the module.
	 */
	private static function modules(): array {
		$found = array();
		foreach ( Module::cases() as $module ) {
			if ( null !== $module->option() ) {
				$found[ $module->option() ] = $module;
			}
		}

		return $found;
	}

	/**
	 * Registers a content type of a module, open wherever WordPress can show one.
	 *
	 * @param Module $module Module.
	 */
	private static function register( Module $module ): void {
		register_post_type(
			self::TYPE,
			array(
				'public'            => true,
				'intrapress_module' => $module->value,
				'supports'          => array( 'title', 'editor', 'author', 'comments' ),
				'taxonomies'        => array( Audiences::TAXONOMY ),
			)
		);
	}

	/**
	 * Returns what somebody finds: contents, files, revisions and comments.
	 *
	 * @param int   $user_id ID of the person.
	 * @param int[] $posts   Posts to ask for one by one.
	 * @return array{int[], int[], int[], int}
	 */
	private function seen( int $user_id, array $posts ): array {
		wp_set_current_user( $user_id );
		$query = new WP_Query(
			array(
				'post_type'      => array( self::TYPE, 'attachment', 'revision' ),
				'post_status'    => array_values( get_post_stati() ),
				'posts_per_page' => -1,
				'fields'         => 'ids',
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);

		return array( $query->posts, array_values( array_filter( $posts, static fn ( int $id ): bool => current_user_can( 'read_post', $id ) ) ), array_map( 'intval', get_comments( array( 'fields' => 'ids', 'orderby' => 'comment_ID', 'order' => 'ASC' ) ) ), get_comments( array( 'count' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question.
	}

	/**
	 * Takes the modules from the plugin. WordPress shows files and comments of a content whose type it does not know to everybody, so a switch must not take the type away.
	 */
	public function test_a_module_that_is_off_is_closed_to_everybody_and_comes_back_as_it_was(): void {
		$this->assertNotSame( array(), self::modules() );
		// In the tests every module is on.
		array_map( static fn ( string $option ): bool => remove_all_filters( "default_option_$option" ), array_keys( self::modules() ) );
		foreach ( self::modules() as $option => $module ) {
			self::register( $module );
			$sales  = Departments::add( "Sales $option" );
			$member = Grants::person();
			Assignments::add( $member, array( 'department' => $sales ) );
			update_option( $option, '1' );
			$people = array(
				'member'                     => $member,
				'author'                     => Grants::person( '', null, array( 'role' => 'editor' ) ),
				'head'                       => Grants::person( 'head_of_department', Scope::department( $sales ) ),
				'administrator'              => Grants::administrator(),
				'administrator of WordPress' => Grants::person( '', null, array( 'role' => 'administrator' ) ),
				'nobody'                     => 0,
			);
			if ( is_multisite() ) {
				$people['super admin'] = Grants::person( '', null, array( 'role' => 'administrator' ) );
				grant_super_admin( $people['super admin'] );
			}
			$add   = static fn ( string $type, int $parent_id, string $status = 'inherit' ): int => wp_insert_post(
				array(
					'post_type'   => $type,
					'post_parent' => $parent_id,
					'post_status' => $status,
					'post_title'  => 'Part',
					'post_author' => $people['author'],
				)
			);
			$one   = $add( self::TYPE, 0, 'publish' );
			$draft = $add( self::TYPE, 0, 'draft' );
			Notices::force( $one, "departments-$sales" );
			Notices::force( $draft, "departments-$sales" );
			$left = $add( 'attachment', 0 );
			update_post_meta( $left, Files::MARK, '1:' . self::TYPE );
			$posts    = array( $one, $draft, $left, $add( 'attachment', $one ), $add( 'revision', $one ) );
			$comments = array_map( static fn ( int $id ): int => self::factory()->comment->create( array( 'comment_post_ID' => $id ) ), $posts );
			$all      = fn (): array => array_map( fn ( int $user_id ): array => $this->seen( $user_id, $posts ), $people );

			$before = $all();
			sort( $posts );
			$this->assertSame( $posts, $before['author'][0], 'All of them can be seen.' );
			$this->assertSame( array( count( $posts ), 0 ), array( $before['author'][3], $before['nobody'][3] ) );
			$this->assertNotSame( array(), Access::rights( $people['head'], $module ) );

			foreach ( array( '0', '', 'no', array( '1' ) ) as $value ) {
				update_option( $option, $value );
				$this->assertFalse( $module->is_on() );
				$this->assertContains( self::TYPE, Audiences::types(), 'Without the type its files and comments would belong to nothing.' );
				$this->assertSame( array_fill_keys( array_keys( $people ), array( array(), array(), array(), 0 ) ), $all() );
				foreach ( $people as $who => $person ) {
					$this->assertSame( array(), Access::rights( $person, $module ), $who );
					foreach ( Right::cases() as $right ) {
						$this->assertFalse( Access::may( $person, $module, $right, array( Scope::department( $sales ) ) ), $who );
						$this->assertSame( array(), Access::areas( $person, $module, $right ), $who );
					}
					foreach ( array( 'edit_post', 'delete_post', 'publish_post' ) as $cap ) {
						$this->assertFalse( user_can( $person, $cap, $one ), "$who, $cap" );
					}
				}
			}
			$this->assertNotSame( array(), Access::rights( $people['head'], Module::Assignments ), 'The others are on.' );

			update_option( $option, '1' );
			$this->assertSame( $before, $all() );
			delete_option( $option );
			$this->assertSame( $module->is_offered(), $module->is_on(), 'As long as nobody has chosen.' );
			$this->assertSame( $module->is_offered(), $before === $all() );
			array_map( static fn ( int $id ): mixed => wp_delete_comment( $id, true ), $comments );
			unregister_post_type( self::TYPE );
		}
	}

	public function test_the_organization_has_no_switch(): void {
		$this->assertSame(
			array(
				Options::MODULE_NEWS       => Module::News,
				Options::MODULE_INFO_PAGES => Module::Info_Pages,
			),
			self::modules()
		);
		foreach ( array( Module::Locations, Module::Departments, Module::Positions, Module::Assignments, Module::Grants, Module::Audit_Log ) as $module ) {
			$this->assertTrue( $module->is_on() );
		}
	}

	/**
	 * Another plugin can hand over anything. To take it for a yes would open what somebody has closed.
	 */
	public function test_what_is_no_choice_counts_as_a_no(): void {
		foreach ( self::modules() as $option => $module ) {
			foreach ( array( '1', 1, true ) as $value ) {
				add_filter( "pre_option_$option", static fn (): mixed => $value, 99 );
				$this->assertTrue( $module->is_on() );
			}
			foreach ( array( null, '', '0', 0, 'yes', 2, array( '1' ) ) as $value ) {
				add_filter( "pre_option_$option", static fn (): mixed => $value, 99 );
				$this->assertFalse( $module->is_on(), $option . ' ' . wp_json_encode( $value ) );
			}
		}
	}

	/**
	 * Forgets the setting. WordPress keeps it for the next test, and as often as it was registered.
	 */
	private function forget_settings(): void {
		array_map( static fn ( string $option ): mixed => unregister_setting( Settings_Screen::PAGE, $option ), array_keys( self::modules() ) );
		unset( $GLOBALS['new_allowed_options'][ Settings_Screen::PAGE ] );
	}

	/**
	 * Registers the settings again, as at the beginning of a request.
	 */
	private function register_settings(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->forget_settings();
		$GLOBALS['wp_settings_sections'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A new request.
		$GLOBALS['wp_settings_fields']   = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A new request.
		Settings_Screen::register_settings();
		Settings_Screen::add_fields();
	}

	/**
	 * Returns the screen.
	 *
	 * @return string HTML.
	 */
	private function screen(): string {
		ob_start();
		do_settings_sections( Settings_Screen::PAGE );

		return (string) ob_get_clean();
	}

	/**
	 * The form sends nothing for a box that is not there, and WordPress would store that as a no.
	 */
	public function test_a_module_that_is_not_there_yet_has_no_switch(): void {
		wp_set_current_user( Grants::administrator() );
		unregister_post_type( Post_Type::NAME );
		$this->register_settings();
		$this->assertStringNotContainsString( Options::MODULE_NEWS, $this->screen() );
		$this->assertStringNotContainsString( 'Modules', $this->screen() );
		$this->assertNotContains( Options::MODULE_NEWS, apply_filters( 'allowed_options', array() )[ Settings_Screen::PAGE ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.

		Post_Type::register_type();
		$this->register_settings();
		$this->assertStringContainsString( '>Modules</h2>', $this->screen() );
		$this->assertContains( Options::MODULE_NEWS, apply_filters( 'allowed_options', array() )[ Settings_Screen::PAGE ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
	}

	/**
	 * Its contents would be there for whoever is meant, without the pages, menus and checks that belong to them.
	 */
	public function test_a_module_that_is_not_finished_is_off_and_nobody_is_offered_it(): void {
		$open = array_filter( self::modules(), static fn ( Module $module ): bool => ! $module->is_offered() );
		$this->assertSame( array( Options::MODULE_INFO_PAGES => Module::Info_Pages ), $open );
		wp_set_current_user( Grants::administrator() );
		foreach ( $open as $option => $module ) {
			$this->assertTrue( $module->is_on(), 'The tests switch it on.' );
			remove_all_filters( "default_option_$option" );
			$this->assertFalse( $module->is_on() );
			self::register( $module );
			$this->register_settings();
			foreach ( array( '0', '1' ) as $value ) {
				update_option( $option, $value );
				$this->assertSame( '1' === $value, $module->is_on() );
				$this->assertStringNotContainsString( $option, $this->screen() );
				$this->assertNotContains( $option, apply_filters( 'allowed_options', array() )[ Settings_Screen::PAGE ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
				$this->assertArrayNotHasKey( $option, get_registered_settings() );
			}
			unregister_post_type( self::TYPE );
		}
		$lines = array_values( array_filter( Log_Data::lines(), static fn ( string $line ): bool => str_contains( $line, 'module_info_pages' ) ) );
		$this->assertSame( array( 'setting_changed 0 {"module_info_pages":false}>{"module_info_pages":true}' ), $lines, 'A no changes nothing here.' );
	}

	public function test_an_administrator_of_wordpress_switches_a_module_on_the_screen_and_by_the_rest_api(): void {
		Notices::register();
		$this->register_settings();
		$box = '<input type="checkbox" id="' . Options::MODULE_NEWS . '" name="' . Options::MODULE_NEWS . '" value="1"';
		$this->assertStringContainsString( "$box checked='checked' /> Use the module &quot;News&quot;</label>", $this->screen() );
		Log_Data::clear();

		// As `wp-admin/options.php` stores a box: nothing if it is empty.
		update_option( Options::MODULE_NEWS, null );
		$this->assertFalse( Module::News->is_on() );
		$this->assertStringContainsString( "$box />", $this->screen() );

		$GLOBALS['wp_rest_server'] = null;
		$send                      = static function ( mixed $value ): array {
			$request = new WP_REST_Request( 'POST', '/wp/v2/settings' );
			$request->set_body_params( array( Options::MODULE_NEWS => $value ) );
			$response = rest_do_request( $request );
			return array( $response->get_status(), $response->get_data()[ Options::MODULE_NEWS ] ?? null, Module::News->is_on() );
		};
		wp_set_current_user( Grants::person( 'administrator' ) );
		$this->assertSame( array( 403, null, false ), $send( true ), 'It is a setting of the site.' );
		wp_set_current_user( Grants::person( '', null, array( 'role' => 'administrator' ) ) );
		$this->assertSame( array( 200, true, true ), $send( true ) );
		$this->assertSame( array( 200, false, false ), $send( false ) );
		$this->assertSame( array( 200, true, true ), $send( null ), 'Back to the default.' );
		$GLOBALS['wp_rest_server'] = null;
		$lines                     = array_values( array_filter( Log_Data::lines(), static fn ( string $line ): bool => str_starts_with( $line, 'setting_changed' ) ) );
		$off                       = 'setting_changed 0 {"module_news":true}>{"module_news":false}';
		$on                        = 'setting_changed 0 {"module_news":false}>{"module_news":true}';
		$this->assertSame( array( $off, $on, $off, $on ), $lines );
	}

	/**
	 * What opens the choice of an audience asks for a right somewhere.
	 */
	public function test_no_right_somewhere_is_left(): void {
		$editor = Grants::person( 'editor' );
		$this->assertTrue( user_can( $editor, Capabilities::PUBLISH_SOME_NEWS ) );
		$this->assertTrue( user_can( $editor, Capabilities::PUBLISH_NEWS, Scope::organization(), array( Scope::organization() ) ) );
		update_option( Options::MODULE_NEWS, '0' );
		$this->assertFalse( user_can( $editor, Capabilities::PUBLISH_SOME_NEWS ) );
		$this->assertFalse( user_can( $editor, Capabilities::PUBLISH_NEWS, Scope::organization(), array( Scope::organization() ) ) );
		$this->assertTrue( user_can( $editor, Capabilities::PUBLISH_SOME_INFO_PAGES ), 'Each module for itself.' );
	}

	/**
	 * How many people an audience has is the same in every module, and whoever writes in one of them may know it.
	 */
	public function test_the_reach_of_an_audience_is_told_as_long_as_somebody_can_write_anything(): void {
		$ask = static function (): int {
			$request = new WP_REST_Request( 'POST', '/intrapress/v1/audience-reach' );
			$request->set_body_params( array( 'audience' => array( array( 'type' => 'organization' ) ) ) );

			return rest_do_request( $request )->get_status();
		};
		wp_set_current_user( Grants::person( 'editor' ) );
		foreach ( Module::with_contents() as $module ) {
			array_map( static fn ( Module $other ): bool => update_option( (string) $other->option(), $other === $module ? '1' : '0' ), Module::with_contents() );
			$this->assertSame( 200, $ask(), $module->value );
			update_option( (string) $module->option(), '0' );
			$this->assertSame( 403, $ask(), 'Nothing can be written now.' );
		}
	}

	/**
	 * Places that know one module by its name forget the next one. So every role, right and switch is asked for each of them.
	 */
	public function test_every_module_with_contents_has_what_the_others_have(): void {
		$modules = Module::with_contents();
		$this->assertContains( Module::News, $modules );
		$this->assertSame( array_values( self::modules() ), $modules, 'What has a switch has contents.' );
		$here  = array( Scope::organization() );
		$names = array();
		foreach ( $modules as $module ) {
			foreach ( Roles::all() as $role ) {
				$this->assertSame( array( $role->rights['news'] ?? null, $role->name_rights['news'] ?? null ), array( $role->rights[ $module->value ] ?? null, $role->name_rights[ $module->value ] ?? null ), "$role->key, $module->value" );
			}
			$caps = Capabilities::of_contents( $module );
			$this->assertSame( 11, count( array_filter( $caps ) ), $module->value );
			$names  = array( ...$names, ...array_unique( array_values( $caps ) ) );
			$editor = Grants::person( 'editor' );
			wp_set_current_user( $editor );
			$this->assertTrue( Capabilities::may_address( $module )( $here ), $module->value );
			foreach ( array( Right::Publish, Right::Approve ) as $right ) {
				$cap = 'intrapress_' . $right->value . '_' . $module->value;
				$this->assertFalse( user_can( Grants::administrator(), $cap ), "$cap needs a sender and audiences." );
				$this->assertTrue( user_can( Grants::administrator(), $cap, $here[0], $here ), $cap );
			}
		}
		$this->assertSame( array_unique( $names ), $names, 'Each has rights of its own.' );
	}
}
