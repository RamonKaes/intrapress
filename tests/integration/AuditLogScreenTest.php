<?php
/**
 * Tests for the screens.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Assignments_Screen;
use IntraPress\Admin\Audit_Log_Screen;
use IntraPress\Admin\Grants_Screen;
use IntraPress\Admin\Position_Roles_Screen;
use IntraPress\Admin\Settings_Screen;
use IntraPress\Admin\Site_Health;
use IntraPress\Admin\Suggested_Info_Pages_Screen;
use IntraPress\Assignments\Editor;
use IntraPress\Assignments\Labels;
use IntraPress\Audience\Editor as Audience_Editor;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Rule;
use IntraPress\Audit\Retention;
use IntraPress\Capabilities;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Tests\Support\Table_Audit;
use IntraPress\User_Options;
use WP_UnitTestCase;

/**
 * Covers the audit log under Tools, the settings, and the test in Site Health.
 *
 * @covers \IntraPress\Admin\Audit_Log_Screen
 * @covers \IntraPress\Admin\Audit_Log_List_Table
 * @covers \IntraPress\Admin\Settings_Screen
 * @covers \IntraPress\Admin\Site_Health
 */
final class AuditLogScreenTest extends WP_UnitTestCase {

	private const SCREEN = 'tools_page_intrapress-audit-log';

	/**
	 * User who reads the log.
	 *
	 * @var int
	 */
	private int $reader;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->reader = Grants::administrator( array( 'display_name' => 'Rita Reader' ) );
		wp_set_current_user( $this->reader );
		Log_Data::clear();
		$GLOBALS['wp_settings_errors'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Those of other tests.
	}

	public function tear_down(): void {
		$_GET                   = array();
		$_REQUEST               = array();
		$GLOBALS['menu']        = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		$GLOBALS['submenu']     = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		$GLOBALS['title']       = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		$GLOBALS['hook_suffix'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		set_current_screen( 'front' );
		Notices::unregister();
		parent::tear_down();
	}

	/**
	 * Shows the screen of the log.
	 *
	 * @param array<string, mixed> $query Parameters of the address.
	 * @return string HTML.
	 */
	private function show( array $query = array() ): string {
		$_GET                   = $query;
		$_REQUEST               = $query;
		$GLOBALS['hook_suffix'] = self::SCREEN; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		$GLOBALS['title']       = 'Audit Log'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		set_current_screen( self::SCREEN );
		Audit_Log_Screen::load();
		ob_start();
		Audit_Log_Screen::render();

		return (string) ob_get_clean();
	}

	/**
	 * Returns the cells of a column.
	 *
	 * @param string $html   HTML of the screen.
	 * @param string $column Column.
	 * @return string[] Text.
	 */
	private function cells( string $html, string $column ): array {
		preg_match_all( "#<t[dh] class='[^']*\\b{$column}\\b[^']*column-{$column}[^']*'[^>]*>(.*?)</t[dh]>#s", $html, $cells );

		return array_map( static fn ( string $cell ): string => trim( (string) preg_replace( '/Show more details$/', '', wp_strip_all_tags( str_replace( '<br />', ' | ', $cell ) ) ) ), $cells[1] );
	}

	/**
	 * Returns the screens WordPress makes for post types and taxonomies, with the right each needs.
	 *
	 * The file of the menu can be loaded only once, so it is loaded for an administrator.
	 *
	 * @return array<string, string> Address to the right it needs.
	 */
	private function screens_of_types(): array {
		static $screens = null;
		if ( null === $screens ) {
			global $menu, $submenu, $_wp_last_object_menu, $_wp_last_utility_menu, $_wp_submenu_nopriv, $_wp_menu_nopriv, $pagenow, $plugin_page, $self, $_registered_pages, $_parent_pages, $compare_operator, $admin_page_hooks, $_wp_real_parent_file, $update_data;
			$user = get_current_user_id();
			wp_set_current_user( Grants::administrator() );
			$menu    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php does.
			$submenu = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php does.
			$pagenow = 'index.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
			require ABSPATH . 'wp-admin/menu.php';
			$screens = array_filter( array_column( array_merge( $menu, ...array_values( $submenu ) ), 1, 2 ), static fn ( string $slug ): bool => 1 === preg_match( '/[?;](post_type|taxonomy)=/', $slug ), ARRAY_FILTER_USE_KEY );
			wp_set_current_user( $user );
		}

		return $screens;
	}

	/**
	 * Returns the screens of the plugin in the menu of the current user.
	 *
	 * @return array<string, string> Address to the right it needs.
	 */
	private function screens(): array {
		$types              = array_filter( $this->screens_of_types(), 'current_user_can' );
		$GLOBALS['menu']    = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The menu of the next user.
		$GLOBALS['submenu'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The menu of the next user.
		do_action( 'admin_menu', '' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$screens = $types + array_column( array_merge( $GLOBALS['menu'], ...array_values( $GLOBALS['submenu'] ) ), 1, 2 );

		return array_filter( $screens, static fn ( string $slug ): bool => str_contains( $slug, 'intrapress' ), ARRAY_FILTER_USE_KEY );
	}

	public function test_each_role_has_only_its_screens_in_the_menu(): void {
		$settings = array( Settings_Screen::PAGE => 'manage_options' );
		$contents = array(
			'edit.php?post_type=intrapress_news'     => Capabilities::EDIT_SOME_NEWS,
			'post-new.php?post_type=intrapress_news' => Capabilities::CREATE_SOME_NEWS,
			'edit.php?post_type=intrapress_page'     => Capabilities::EDIT_SOME_INFO_PAGES,
			'post-new.php?post_type=intrapress_page' => Capabilities::CREATE_SOME_INFO_PAGES,
			Suggested_Info_Pages_Screen::PAGE        => Capabilities::PUBLISH_SOME_INFO_PAGES,
		);
		$all      = $contents + array(
			Audit_Log_Screen::PAGE                       => Capabilities::READ_AUDIT_LOG,
			Assignments_Screen::PAGE                     => Capabilities::READ_SOME_ASSIGNMENTS,
			Grants_Screen::PAGE                          => Capabilities::READ_SOME_GRANTS,
			Position_Roles_Screen::PAGE                  => Capabilities::READ_SOME_GRANTS,
			'edit.php?post_type=intrapress_location'     => Capabilities::EDIT_LOCATIONS,
			'post-new.php?post_type=intrapress_location' => Capabilities::CREATE_LOCATIONS,
			'edit-tags.php?taxonomy=intrapress_region&amp;post_type=intrapress_location' => Capabilities::MANAGE_REGIONS,
			'edit-tags.php?taxonomy=intrapress_department&amp;post_type=intrapress_location' => Capabilities::EDIT_DEPARTMENTS,
			'edit-tags.php?taxonomy=intrapress_position&amp;post_type=intrapress_location' => Capabilities::MANAGE_POSITIONS,
			'edit-tags.php?taxonomy=intrapress_channel&amp;post_type=intrapress_news' => Capabilities::MANAGE_CHANNELS,
		);
		foreach ( array( '', ...array_keys( wp_roles()->roles ) ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
			$this->assertEquals( 'administrator' === $role ? $settings : array(), $this->screens(), "Role of WordPress: $role" );
		}
		$grants   = array_fill_keys( array( Grants_Screen::PAGE, Position_Roles_Screen::PAGE ), Capabilities::READ_SOME_GRANTS );
		$assigns  = array( Assignments_Screen::PAGE => Capabilities::READ_SOME_ASSIGNMENTS );
		$expected = array(
			'administrator'      => $all,
			'editor'             => $contents,
			'human_resources'    => $contents + $assigns,
			'auditor'            => array( Audit_Log_Screen::PAGE => Capabilities::READ_AUDIT_LOG ),
			'team_lead'          => $contents + $assigns,
			'head_of_department' => $contents + $assigns + $grants,
			'head_of_location'   => $contents + $grants,
		);
		$areas    = array( Scope::organization(), Scope::location( Locations::add() ), Scope::department( Departments::add( 'Menu' ) ) );
		foreach ( Roles::all() as $key => $role ) {
			$fitting = array_filter( $areas, array( $role, 'fits' ) );
			if ( array() !== $fitting ) {
				wp_set_current_user( Grants::person( $key, reset( $fitting ) ) );
				$this->assertEquals( $expected[ $key ] ?? array(), $this->screens(), "Role: $key" );
			}
		}
	}

	public function test_the_guard_sees_a_screen_open_to_others(): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		$add = static function (): void {
			add_management_page( 'Open', 'Open', 'read', 'intrapress-open', '__return_null' );
			add_menu_page( 'Top', 'Top', 'read', 'intrapress-top', '__return_null' );
		};
		add_action( 'admin_menu', $add );

		$this->assertEquals(
			array(
				'intrapress-open' => 'read',
				'intrapress-top'  => 'read',
			),
			$this->screens()
		);
	}

	public function test_an_entry_is_shown_with_names_and_translated_values(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$anna = self::factory()->user->create();
		// WordPress takes tags out of a name, but not every plugin that creates accounts does.
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->users, array( 'display_name' => 'Anna <b>Bold</b>' ), array( 'ID' => $anna ) );
		clean_user_cache( $anna );
		Log_Data::clear();
		$entry = array(
			'actor_id'   => $this->reader,
			'user_id'    => $anna,
			'old_values' => '{"role":"author"}',
		);
		Log_Data::add( $entry );
		Log_Data::add( array( 'origin' => 'cli' ) + $entry );
		Log_Data::add(
			array(
				'origin'      => 'cron',
				'action'      => 'setting_changed',
				'object_type' => 'setting',
				'new_values'  => '',
			)
		);
		Log_Data::add( array( 'user_id' => 987654 ) );
		Log_Data::add(
			array(
				'object_type' => 'future_object',
				'object_id'   => 5,
				'new_values'  => '{"future":"<i>x</i>"}',
			)
		);

		$html = $this->show( array( 'order' => 'asc' ) );
		$this->assertSame( array( 'Role added | Role: Editor (before: Author)', 'Role added | Role: Editor (before: Author)', 'Setting changed | Not recorded, because this is a protected area.', 'Role added | Role: Editor', 'Role added | future: &lt;i&gt;x&lt;/i&gt;' ), $this->cells( $html, 'change' ) );
		$this->assertSame( array( 'Anna &lt;b&gt;Bold&lt;/b&gt;', 'Anna &lt;b&gt;Bold&lt;/b&gt;', 'Setting', 'Deleted user (ID 987654)', 'future_object (ID 5)' ), $this->cells( $html, 'about' ) );
		$this->assertSame( array( 'Rita Reader', 'Rita Reader | WP-CLI', 'Scheduled task', 'Not logged in', 'Not logged in' ), $this->cells( $html, 'by' ) );
		$this->assertStringContainsString( wp_date( 'F j, Y' ), $this->cells( $html, 'date' )[0] );
		$this->assertStringNotContainsString( '<b>', $html );
	}

	public function test_the_filters_of_the_address_limit_the_list(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$anna = self::factory()->user->create( array( 'display_name' => 'Anna Unique' ) );
		Log_Data::clear();
		$year = (int) gmdate( 'Y' );
		// Half past midnight in Berlin on the 2nd is still the 1st in UTC.
		Log_Data::add(
			array(
				'actor_id'   => $anna,
				'user_id'    => 1,
				'created_at' => "$year-01-01 23:30:00",
			)
		);
		Log_Data::add(
			array(
				'user_id'    => $anna,
				'action'     => 'user_role_removed',
				'created_at' => "$year-01-02 23:30:00",
			)
		);

		$changes = fn ( array $query ): array => array_map( static fn ( string $cell ): string => explode( ' | ', $cell )[0], $this->cells( $this->show( $query ), 'change' ) );
		$this->assertSame( array( 'Role removed', 'Role added' ), $changes( array() ) );
		$this->assertSame( array( 'Role added' ), $changes( array( 'change' => 'user_role_added' ) ) );
		$this->assertSame( array( 'Role added' ), $changes( array( 'by' => (string) $anna ) ) );
		$this->assertSame( array( 'Role removed' ), $changes( array( 'about' => (string) $anna ) ) );
		$this->assertSame( array( 'Role removed', 'Role added' ), $changes( array( 's' => 'Unique' ) ) );
		$this->assertSame( array(), $changes( array( 's' => 'nobody has this name' ) ) );
		$this->assertSame( array( 'Role removed' ), $changes( array( 'from' => "$year-01-03" ) ) );
		$this->assertSame( array( 'Role added' ), $changes( array( 'to' => "$year-01-02" ) ) );
		$this->assertSame(
			array( 'Role added' ),
			$changes(
				array(
					'from' => "$year-01-02",
					'to'   => "$year-01-02",
				)
			)
		);
	}

	public function test_a_filter_is_said_kept_and_can_be_left(): void {
		$html = $this->show(
			array(
				'about'  => (string) $this->reader,
				'by'     => '987654',
				's'      => 'x<y',
				'change' => 'setting_changed',
				'from'   => '2026-01-01',
			)
		);

		$this->assertStringContainsString( 'Changes about: Rita Reader', $html );
		$this->assertStringContainsString( is_multisite() ? 'Changes made by: User (ID 987654)' : 'Changes made by: Deleted user (ID 987654)', $html );
		$this->assertStringContainsString( '<input type="hidden" name="about" value="' . $this->reader . '" />', $html );
		$this->assertStringContainsString( "value=\"setting_changed\" selected='selected'", $html );
		$this->assertStringContainsString( 'id="intrapress-from" value="2026-01-01"', $html );
		$this->assertStringContainsString( 'Show all entries', $html );
		$this->assertStringContainsString( 'No entries found.', $html );
		$this->assertStringNotContainsString( 'Show all entries', $this->show() );
	}

	/**
	 * Returns values an address can have.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function data_malformed(): array {
		return array(
			'a list'        => array( array( 'x' ) ),
			'a nested list' => array( array( array( 'x' => 'y' ) ) ),
			'text'          => array( 'x' ),
			'negative'      => array( '-1' ),
			'huge number'   => array( '99999999999999999999' ),
			'no such day'   => array( '2026-02-30' ),
			'far day'       => array( '9999-12-31' ),
			'not UTF-8'     => array( "\xC3\x28" ),
			'null byte'     => array( "a\0b" ),
			'search signs'  => array( "%_'\"\\" ),
			'long text'     => array( str_repeat( 'x', 70000 ) ),
		);
	}

	/**
	 * What makes no sense is left out, without an error.
	 *
	 * @dataProvider data_malformed
	 *
	 * @param mixed $value Value.
	 */
	public function test_malformed_values_do_no_harm( mixed $value ): void {
		global $wpdb, $EZSQL_ERROR; // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- WordPress collects the errors of the database there.
		$errors = count( (array) $EZSQL_ERROR ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
		// WordPress itself expects text for these.
		$names = is_array( $value ) ? array( 'change', 'from', 'to', 'by', 'about' ) : array( 'change', 'from', 'to', 'by', 'about', 's', 'order', 'orderby', 'paged' );
		foreach ( $names as $name ) {
			$this->assertStringContainsString( 'No entries found.', $this->show( array( $name => wp_slash( $value ) ) ), $name );
		}
		$this->assertCount( $errors, (array) $EZSQL_ERROR ); // phpcs:ignore WordPress.NamingConventions.ValidVariableName
	}

	public function test_a_search_that_matches_too_many_says_so(): void {
		global $wpdb;
		for ( $count = 0; $count <= 100; $count++ ) {
			$wpdb->insert( $wpdb->users, array( 'display_name' => "crowd$count" ) );
			Log_Data::add( array( 'user_id' => $wpdb->insert_id ) );
		}

		$html = $this->show( array( 's' => 'crowd' ) );
		$this->assertStringContainsString( 'matches more than 100 people', $html );
		$this->assertStringNotContainsString( 'No entries found.', $html );
	}

	public function test_screen_options_and_help_are_there(): void {
		$this->show();
		$screen = get_current_screen();

		$this->assertSame( User_Options::AUDIT_LOG_PER_PAGE, $screen->get_option( 'per_page', 'option' ) );
		$this->assertCount( 3, $screen->get_help_tabs() );
		$this->assertNotSame( '', $screen->get_help_sidebar() );
		$this->assertSame( array( 'change', 'about', 'by', 'date' ), array_keys( get_column_headers( $screen ) ) );
		$this->assertSame( User_Options::AUDIT_LOG_COLUMNS, "manage{$screen->id}columnshidden", 'The name the uninstall removes.' );
	}

	public function test_the_number_per_page_is_stored_within_the_limits_of_wordpress(): void {
		$filter = static fn ( mixed $value ): mixed => apply_filters( 'set_screen_option_' . User_Options::AUDIT_LOG_PER_PAGE, false, User_Options::AUDIT_LOG_PER_PAGE, $value ); // phpcs:ignore WordPress.NamingConventions -- A hook of WordPress.
		$this->assertSame( array( 5, 999, false, false, false ), array_map( $filter, array( '5', 999, 0, 1000, 'x' ) ) );

		Log_Data::add();
		Log_Data::add();
		update_user_meta( $this->reader, User_Options::AUDIT_LOG_PER_PAGE, 1 );
		$this->assertCount( 1, $this->cells( $this->show(), 'change' ) );
	}

	public function test_a_location_is_shown_with_its_name_to_those_who_may_see_it(): void {
		$there   = Locations::add( array(), array( 'post_title' => 'Köln <b>Süd</b>' ) );
		$trashed = Locations::add( array(), array( 'post_title' => 'Trashed' ) );
		wp_trash_post( $trashed );
		Log_Data::clear();
		foreach ( array( $there, $trashed, 987654 ) as $id ) {
			Log_Data::add(
				array(
					'action'      => 'location_added',
					'object_type' => 'location',
					'object_id'   => $id,
					'new_values'  => '{"status":"publish"}',
				)
			);
		}
		$html = $this->show( array( 'order' => 'asc' ) );
		$this->assertSame( array( 'Location: Köln &lt;b&gt;Süd&lt;/b&gt;', 'Location: Trashed', 'Location (ID 987654)' ), $this->cells( $html, 'about' ) );
		$this->assertStringContainsString( "post.php?post=$there&#038;action=edit", $html );
		$this->assertStringNotContainsString( "post.php?post=$trashed", $html );

		$deny = static fn ( array $caps, string $cap ): array => 'read_post' === $cap ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $deny, 20, 2 );
		$this->assertStringNotContainsString( 'Köln', $this->show() );
	}

	public function test_an_assignment_is_shown_with_its_names_to_those_who_may_see_it(): void {
		$anna   = self::factory()->user->create( array( 'display_name' => 'Anna' ) );
		$values = array(
			'department' => Departments::add( 'Sales & Service' ),
			'location'   => Locations::add( array(), array( 'post_title' => 'Hamburg' ) ),
			'position'   => Departments::add_position( 'Driver' ),
			'last_day'   => '2020-12-31',
		);
		Log_Data::clear();
		$kept = Assignments::add( $anna, $values );
		$gone = Assignments::add( $anna, array( 'first_day' => '2021-01-01' ) + array_diff_key( $values, array( 'last_day' => 1 ) ) );
		$this->assertSame( $gone->id, Editor::delete( $gone->id )->id );

		$html  = $this->show( array( 'order' => 'asc' ) );
		$cells = $this->cells( $html, 'change' );
		$this->assertStringStartsWith( 'Assignment added | ', $cells[0] );
		$this->assertStringStartsWith( 'Assignment deleted | ', $cells[2] );
		foreach ( array( 'Sales &amp; Service', 'Hamburg', 'Driver', '2020' ) as $word ) {
			$this->assertStringContainsString( $word, $cells[0] );
		}
		$this->assertStringContainsString( 'Driver', $cells[2], 'What is left of a deleted one.' );
		$about = $this->cells( $html, 'about' );
		$this->assertStringContainsString( 'Sales &amp; Service', $about[0] );
		$this->assertStringContainsString( 'Anna', $about[0] );

		$deny = static fn ( array $caps, string $cap ): array => Capabilities::READ_ASSIGNMENTS === $cap ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $deny, 20, 2 );
		$this->assertStringNotContainsString( Labels::text( $kept ), $this->cells( $this->show(), 'about' )[2] );
	}

	public function test_an_audience_is_shown_with_its_names_to_those_who_may_see_them(): void {
		Notices::register();
		update_option( Options::AUDIENCE_REGIONS, '1' );
		Log_Data::clear();
		$sales   = Departments::add( 'Sales' );
		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg <i>' ) );
		$north   = self::factory()->term->create(
			array(
				'taxonomy' => Post_Type::REGION,
				'name'     => 'North',
			)
		);
		wp_set_object_terms( $hamburg, array( $north ), Post_Type::REGION );
		$notice = Notices::add( array( "departments-$sales-location-$hamburg", "department-$sales-region-$north" ), array( 'post_title' => 'Closing of the plant' ) );
		Audience_Editor::set( $notice, array() );

		$hide   = static fn ( array $caps, string $cap ): array => 'edit_post' === $cap ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $hide, 20, 2 );
		$html   = $this->show( array( 'order' => 'asc' ) );
		$change = $this->cells( $html, 'change' );
		$about  = $this->cells( $html, 'about' );
		$this->assertSame( 'Region added | Parent Region: None', $change[2] );
		$this->assertSame( 'Region: North', $about[2] );
		$this->assertSame( 'Region: North', substr( $change[3], -13 ) );
		$this->assertSame( 'Audience: Sales without sub-departments, North or Sales with sub-departments, Hamburg &lt;i&gt; (before: Nobody)', explode( ' | ', $change[4] )[1] );
		$this->assertStringContainsString( '(before: Sales without sub-departments, North or Sales with sub-departments, Hamburg &lt;i&gt;)', $change[5] );
		$this->assertSame( "Content (ID $notice)", $about[4], 'Whoever may not edit it does not read its title here.' );
		$this->assertStringNotContainsString( 'Closing', $html );

		remove_filter( 'map_meta_cap', $hide, 20 );
		$this->assertSame( 'Content: Closing of the plant', $this->cells( $this->show(), 'about' )[0] );

		// The names of regions need a right of their own, and a content whose type is gone has only its number.
		$deny = static fn ( array $caps, string $cap ): array => Capabilities::READ_LOCATIONS === $cap ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $deny, 20, 2 );
		$this->assertSame( "Region (ID $north)", $this->cells( $this->show( array( 'order' => 'asc' ) ), 'about' )[2] );
		remove_filter( 'map_meta_cap', $deny, 20 );
		Notices::unregister();
		$this->assertSame( "Content (ID $notice)", $this->cells( $this->show(), 'about' )[0] );
		Notices::register();

		$deny = static fn ( array $caps, string $cap ): array => Capabilities::READ_POSITIONS === $cap ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $deny, 20, 2 );
		$this->assertStringContainsString( "Audience: department-$sales-region-$north, departments-$sales-location-$hamburg (before: Nobody)", $this->cells( $this->show(), 'change' )[1] );
	}

	/**
	 * Only one side of it is about a protected area, or could be. The other one would tell of it.
	 */
	public function test_nothing_is_told_about_a_content_for_a_committee_or_by_one(): void {
		Notices::register();
		foreach ( array( 'committee-4', 'project-4' ) as $key ) {
			$for = Notices::add( array( 'organization' ) );
			Notices::force( $for, $key );
			$by = Notices::send_as( Notices::add(), $key );
			Log_Data::clear();
			Audience_Editor::send_as( $for, Scope::human_resources() );
			Audience_Editor::set( $for, array() );
			Audience_Editor::set( $by, array( Rule::organization() ) );
			Audience_Editor::send_as( $by, Scope::human_resources() );
			$this->assertSame( array( 'sender_changed 0 >', 'audience_changed 0 >', 'audience_changed 0 >', 'sender_changed 0 >' ), Log_Data::lines(), $key );
			$this->assertCount( 4, array_filter( $this->cells( $this->show(), 'change' ), static fn ( string $change ): bool => str_contains( $change, 'Not recorded, because this is a protected area.' ) ) );
		}
		// An entry of a later version can name a rule this one does not know.
		Log_Data::add(
			array(
				'action'      => 'audience_changed',
				'object_type' => 'content',
				'object_id'   => $by,
				'new_values'  => '{"audience":"project-4"}',
			)
		);
		$this->assertStringContainsString( 'Audience: project-4', implode( $this->cells( $this->show(), 'change' ) ) );
	}

	public function test_a_sender_is_shown_with_its_name_to_those_who_may_see_it(): void {
		Notices::register();
		$sales   = Departments::add( 'Sales' );
		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg <i>' ) );
		$notice  = Notices::add();
		foreach ( array( Scope::team( $sales, $hamburg ), Scope::human_resources() ) as $sender ) {
			Audience_Editor::send_as( $notice, $sender );
		}
		$this->assertSame( array( 'Sender: Human Resources (before: Sales, Hamburg &lt;i&gt;)', 'Sender: Sales, Hamburg &lt;i&gt; (before: None)' ), array_map( static fn ( string $change ): string => explode( ' | ', $change )[1], array_slice( $this->cells( $this->show(), 'change' ), 0, 2 ) ) );
		// As a request leaves it that dies while the sender changes.
		wp_set_object_terms( $notice, "department-$sales", Senders::TAXONOMY, true );
		Audience_Editor::send_as( $notice, Scope::organization() );
		$this->assertMatchesRegularExpression( '/Sender: Whole organization \(before: (Sales[^;]*; Human Resources|Human Resources; Sales[^;]*)\)/', $this->cells( $this->show(), 'change' )[0] );
		Audience_Editor::send_as( $notice, Scope::team( $sales, $hamburg ) );
		Audience_Editor::send_as( $notice, Scope::human_resources() );
		$deny = static fn ( array $caps, string $cap ): array => Capabilities::READ_LOCATIONS === $cap ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $deny, 20, 2 );
		$this->assertStringContainsString( "Sender: human_resources (before: department-$sales-location-$hamburg)", $this->cells( $this->show(), 'change' )[0] );
	}

	public function test_more_entries_need_no_more_queries(): void {
		Notices::register();
		update_option( Options::AUDIENCE_REGIONS, '1' );
		update_user_meta( $this->reader, User_Options::AUDIT_LOG_PER_PAGE, 200 );
		$add = static function ( int $count ): void {
			foreach ( self::factory()->user->create_many( $count ) as $id ) {
				Log_Data::add(
					array(
						'actor_id' => $id,
						'user_id'  => 1,
					)
				);
				Log_Data::add(
					array(
						'action'      => 'location_added',
						'object_type' => 'location',
						'object_id'   => Locations::add(),
					)
				);
				Assignments::add(
					$id,
					array(
						'department' => Departments::add( "Department $id" ),
						'location'   => Locations::add(),
						'position'   => Departments::add_position( "Position $id" ),
					)
				);
				$region = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
				Notices::send_as( Notices::add( array( 'departments-' . Departments::add( "Below $id", Departments::add( "Above $id" ) ) . '-location-' . Locations::add() . '-position-' . Departments::add_position( "Task $id" ) ) ), 'organization' );
				Notices::send_as( Notices::add( array( "region-$region" ) ), 'organization' );
			}
		};

		$add( 2 );
		$few = Query_Count::of( fn (): string => $this->show() );
		// So many that all of them still fit on the page.
		$add( 10 );
		$this->assertLessThan( 200, count( Log_Data::rows() ) );
		$this->assertSame( array(), Query_Count::grown( $few, Query_Count::of( fn (): string => $this->show() ) ) );
	}

	public function test_missing_entries_are_reported_on_the_screen_and_in_site_health(): void {
		$health = static fn (): array => call_user_func( apply_filters( 'site_status_tests', array( 'direct' => array() ) )['direct']['intrapress_audit_log']['test'] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertSame( 'good', $health()['status'] );
		$this->assertStringNotContainsString( 'notice-error', $this->show() );

		update_option( Options::AUDIT_LOG_FAILED, time() );
		$this->assertSame( 'critical', $health()['status'] );
		$this->assertStringContainsString( 'Entries are missing', $this->show() );

		delete_option( Options::AUDIT_LOG_FAILED );
		update_option( Options::DB_VERSION, 1 );
		$this->assertStringContainsString( 'table of the audit log is missing', $health()['description'] );
		$this->assertStringContainsString( 'table of the audit log is missing', $this->show() );
		$this->assertNull( Site_Health::add_test( null ), 'Another plugin may break the list.' );
	}

	public function test_a_wrong_period_is_refused_with_a_reason(): void {
		update_option( Options::AUDIT_LOG_RETENTION_DAYS, ' 90 ' );
		$this->assertSame( 90, Retention::days() );
		$this->assertSame( array(), get_settings_errors() );

		foreach ( array( '29', '3651', '', 'x', array( '90' ), null ) as $value ) {
			update_option( Options::AUDIT_LOG_RETENTION_DAYS, $value );
			$this->assertSame( 90, Retention::days(), 'The period stays.' );
		}
		$this->assertStringContainsString( '30 to 3,650 days', get_settings_errors()[0]['message'] );
	}

	public function test_the_settings_screen_has_the_current_period(): void {
		update_option( Options::AUDIT_LOG_RETENTION_DAYS, 90 );
		set_current_screen( 'settings_page_intrapress' );
		$GLOBALS['title'] = 'IntraPress Settings'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		Settings_Screen::add_fields();
		ob_start();
		Settings_Screen::render();
		$html = (string) ob_get_clean();

		$this->assertMatchesRegularExpression( '/<label for="intrapress_audit_log_retention_days">/', $html );
		$this->assertMatchesRegularExpression( '/<input type="number"[^>]*value="90" min="30" max="3650"/', $html );
	}

	public function test_the_period_is_a_setting_of_the_rest_api(): void {
		$GLOBALS['wp_rest_server'] = null;
		$request                   = new \WP_REST_Request( 'POST', '/wp/v2/settings' );
		$request->set_param( Options::AUDIT_LOG_RETENTION_DAYS, 60 );
		$this->assertSame( 60, rest_do_request( $request )->get_data()[ Options::AUDIT_LOG_RETENTION_DAYS ] );

		$request->set_param( Options::AUDIT_LOG_RETENTION_DAYS, 5 );
		$this->assertSame( 400, rest_do_request( $request )->get_status() );
		$GLOBALS['wp_rest_server'] = null;
	}

	public function test_the_last_day_there_is_leaves_nothing_out(): void {
		Log_Data::add();

		$this->assertCount( 1, $this->cells( $this->show( array( 'to' => '9999-12-31' ) ), 'change' ) );
	}

	public function test_a_log_that_cannot_be_read_does_not_look_empty(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$html = $this->show();
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$wpdb->suppress_errors( $suppress );

		$this->assertStringContainsString( 'The audit log could not be read', $html );
		$this->assertStringNotContainsString( 'No entries found.', $html );
	}

	/**
	 * Needs several sites.
	 *
	 * @group ms-required
	 */
	public function test_the_address_tells_no_name_of_another_site(): void {
		$stranger = self::factory()->user->create( array( 'display_name' => 'Sam Stranger' ) );
		remove_user_from_blog( $stranger, get_current_blog_id() );
		Log_Data::clear();

		foreach ( array( 'by', 'about' ) as $name ) {
			$html = $this->show( array( $name => (string) $stranger ) );
			$this->assertStringNotContainsString( 'Sam Stranger', $html );
			$this->assertStringContainsString( "User (ID $stranger)", $html );
			// The same for an account that does not exist.
			$this->assertStringContainsString( 'User (ID 987654)', $this->show( array( $name => '987654' ) ) );
		}

		Log_Data::add( array( 'user_id' => $stranger ) );
		$this->assertStringContainsString( 'Changes about: Sam Stranger', $this->show( array( 'about' => (string) $stranger ) ), 'The log of this site has the name anyway.' );
		Log_Data::clear();
		grant_super_admin( $this->reader );
		$this->assertStringContainsString( 'Changes about: Sam Stranger', $this->show( array( 'about' => (string) $stranger ) ) );
	}

	public function test_a_granted_role_is_shown_with_its_names(): void {
		$anna  = Grants::person( '', null, array( 'display_name' => 'Anna' ) );
		$sales = Departments::add( 'Sales & Service' );
		$there = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		wp_set_current_user( Grants::person( 'auditor' ) );
		Log_Data::clear();
		$grant = Grants::add( $anna, 'team_lead', Scope::team( $sales, $there ) );
		\IntraPress\Permissions\Editor::change( $grant->id, '2020-01-01', '2020-12-31' );
		get_role( 'editor' )->add_cap( 'edit_files' );
		( new \WP_User( $anna ) )->add_cap( 'edit_files', false );

		$html  = $this->show( array( 'order' => 'asc' ) );
		$cells = $this->cells( $html, 'change' );
		$this->assertStringStartsWith( 'Intranet role granted | ', $cells[0] );
		foreach ( array( 'Role: Team Lead', 'Area: Department at one location', 'Department: Sales &amp; Service', 'Location: Hamburg', '2020' ) as $words ) {
			$this->assertStringContainsString( $words, $cells[0] );
		}
		$this->assertStringStartsWith( 'Days of an intranet role changed | ', $cells[1] );
		$this->assertStringContainsString( 'December 31, 2020', $cells[1] );
		$this->assertStringContainsString( 'Role: Editor', $cells[2] );
		$this->assertStringContainsString( 'edit_files', $cells[2] );
		$this->assertStringContainsString( 'Denied capabilities: edit_files', $cells[3] );
		$this->assertStringContainsString( 'Anna', $this->cells( $html, 'about' )[0] );
	}
}
