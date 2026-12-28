<?php
/**
 * Tests for the screens of locations and regions.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Location_Form;
use IntraPress\Admin\Locations_Screen;
use IntraPress\Locations\Field;
use IntraPress\Locations\Post_Type;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\User_Options;
use WP_UnitTestCase;

// phpcs:disable WordPress.Security.NonceVerification -- The tests fill in what a browser sends.

/**
 * Covers the lists and the form.
 *
 * @covers \IntraPress\Admin\Location_Form
 * @covers \IntraPress\Admin\Locations_Screen
 */
final class LocationsScreenTest extends WP_UnitTestCase {

	private const LIST = 'edit-intrapress_location';

	public function set_up(): void {
		parent::set_up();
		Locations::restore_fields();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		wp_set_current_user( Grants::administrator() );
	}

	public function tear_down(): void {
		$_GET                   = array();
		$_POST                  = array();
		$_REQUEST               = array();
		$GLOBALS['post']        = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		$GLOBALS['hook_suffix'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Shows the list of locations as `wp-admin/edit.php` does.
	 *
	 * @param array<string, mixed> $query Parameters of the address.
	 * @return string HTML.
	 */
	private function show_list( array $query = array() ): string {
		$_GET                   = $query + array( 'post_type' => Post_Type::NAME );
		$_REQUEST               = $_GET;
		$GLOBALS['hook_suffix'] = 'edit.php'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		$GLOBALS['post_type']   = Post_Type::NAME; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		set_current_screen( self::LIST );
		Locations_Screen::load();
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The query of the list is the main one.
		$list                    = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => self::LIST ) );
		$list->prepare_items();
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$list->views();
		$list->display();

		return (string) ob_get_clean();
	}

	/**
	 * Returns the names in a list.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	private function names( string $html ): array {
		preg_match_all( '#<strong>(?:<a class="row-title"[^>]*>|<span>)([^<]*)#', $html, $names );

		return $names[1];
	}

	/**
	 * Returns the form for a location.
	 *
	 * @param int $post_id ID.
	 * @return string HTML.
	 */
	private function show_form( int $post_id ): string {
		$post = get_post( $post_id );
		set_current_screen( Post_Type::NAME );
		do_action( 'add_meta_boxes_' . Post_Type::NAME, $post ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		ob_start();
		do_action( 'admin_notices' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		do_meta_boxes( Post_Type::NAME, 'side', $post );
		do_meta_boxes( Post_Type::NAME, 'normal', $post );

		return (string) ob_get_clean();
	}

	/**
	 * Saves the form as `wp-admin/post.php` does.
	 *
	 * @param int                  $post_id ID.
	 * @param string               $name    Name.
	 * @param array<string, mixed> $fields  Fields.
	 * @param array<string, mixed> $other   Other parts of the form.
	 * @return string Address of the next page.
	 */
	private function save( int $post_id, string $name, array $fields, array $other = array() ): string {
		$_POST    = wp_slash(
			$other + array(
				'post_ID'                   => $post_id,
				'post_type'                 => Post_Type::NAME,
				'post_title'                => $name,
				'post_status'               => 'publish',
				'intrapress_location'       => $fields,
				'intrapress_location_nonce' => wp_create_nonce( "intrapress_location_$post_id" ),
			)
		);
		$_REQUEST = $_POST;
		edit_post();

		return apply_filters( 'redirect_post_location', 'post.php', $post_id ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
	}

	public function test_what_is_typed_is_stored_and_shown_again(): void {
		$post_id = get_default_post_to_edit( Post_Type::NAME, true )->ID;
		$next    = $this->save(
			$post_id,
			'O\'Hare <HQ> & "1" \\',
			array(
				'address'   => "1 O'Hare \\ \"Way\"\r\nChicago",
				'country'   => 'US',
				'time_zone' => 'America/Chicago',
				'languages' => array( '', 'en', 'zh-Hans' ),
			)
		);
		$this->assertSame( 'post.php', $next );
		$this->assertSame( 'publish', get_post_status( $post_id ) );
		$this->assertSame( "1 O'Hare \\ \"Way\"\nChicago", Field::Address->of( $post_id ) );
		$this->assertSame( array( 'en', 'zh-Hans' ), Field::Languages->of( $post_id ) );

		$html = $this->show_form( $post_id );
		$this->assertStringContainsString( ">1 O&#039;Hare \\ &quot;Way&quot;\nChicago</textarea>", $html );
		$this->assertMatchesRegularExpression( '/<option value="US" selected=\'selected\'>/', $html );
		$this->assertMatchesRegularExpression( '/<option [^>]*selected="selected"[^>]* value="America\/Chicago">/', $html );
		$this->assertMatchesRegularExpression( '/<option value="zh-Hans" selected=\'selected\'>/', $html );
	}

	public function test_a_wrong_value_keeps_the_old_one_and_says_so(): void {
		$post_id = Locations::add(
			array(
				'address'   => 'Old',
				'country'   => 'DE',
				'time_zone' => 'Europe/Berlin',
				'languages' => array( 'de' ),
			),
			array( 'post_title' => 'Berlin' )
		);
		$next    = $this->save(
			$post_id,
			' ',
			array(
				'address'   => str_repeat( 'x', 501 ),
				'country'   => array( 'FR' ),
				'time_zone' => 'UTC+1',
				'languages' => 'fr',
			)
		);
		$this->assertSame( array( 'Berlin', 'Old', 'DE', 'Europe/Berlin', array( 'de' ) ), array( get_post( $post_id )->post_title, ...array_map( static fn ( Field $field ): string|array => $field->of( $post_id ), Field::cases() ) ) );

		wp_parse_str( (string) wp_parse_url( $next, PHP_URL_QUERY ), $_GET );
		$html = $this->show_form( $post_id );
		$this->assertSame( 5, substr_count( $html, 'notice-error' ) );
		$this->assertStringContainsString( 'A location needs a name. The old one was kept.', $html );
		$this->assertStringContainsString( 'The country is not known. The old value was kept.', $html );
		$this->assertContains( 'intrapress_refused', wp_removable_query_args() );

		$_GET = array( 'intrapress_refused' => '<script>,country,country' );
		$this->assertSame( 1, substr_count( $this->show_form( $post_id ), 'notice-error' ) );
		$_GET = array( 'intrapress_refused' => array( 'country' ) );
		$this->assertStringNotContainsString( 'notice-error', $this->show_form( $post_id ) );
	}

	public function test_a_new_location_without_a_name_stays_a_draft(): void {
		$post_id = get_default_post_to_edit( Post_Type::NAME, true )->ID;
		$next    = $this->save( $post_id, '', array( 'country' => 'DE' ) );

		$this->assertSame( array( 'draft', 'DE' ), array( get_post_status( $post_id ), Field::Country->of( $post_id ) ) );
		$this->assertStringContainsString( 'intrapress_refused=name', $next );
	}

	public function test_only_the_form_stores_the_fields(): void {
		$post_id = Locations::add( array( 'country' => 'DE' ) );
		$this->save( $post_id, 'Berlin', array( 'country' => 'FR' ), array( 'intrapress_location_nonce' => 'x' ) );
		$this->assertSame( 'DE', Field::Country->of( $post_id ) );

		// Another location that is saved in the same request.
		$_POST['intrapress_location_nonce'] = wp_create_nonce( "intrapress_location_$post_id" );
		$other                              = Locations::add();
		$this->assertSame( '', Field::Country->of( $other ) );

		$_POST['intrapress_location_nonce'] = wp_create_nonce( "intrapress_location_$post_id" );
		add_filter( 'map_meta_cap', static fn ( array $caps, string $cap ): array => 'edit_post' === $cap ? array( 'do_not_allow' ) : $caps, 20, 2 );
		Location_Form::save( $post_id, get_post( $post_id ) );
		$this->assertSame( 'DE', Field::Country->of( $post_id ) );
	}

	public function test_the_form_has_a_label_for_every_field_and_nothing_of_a_public_post(): void {
		$html = $this->show_form( Locations::add( array( 'languages' => array( 'de', 'en', 'fr', 'es' ) ) ) );
		preg_match_all( '/<(?:select|textarea|input type="(?!hidden|submit|checkbox)[^"]*")[^>]* id="(intrapress[^"]*|post_status)"/', $html, $fields );
		$this->assertCount( 9, $fields[1], 'Status, address, country, time zone and five languages.' );
		foreach ( $fields[1] as $id ) {
			$this->assertStringContainsString( "<label for=\"$id\">", $html );
		}
		foreach ( array( 'visibility', 'post_password', 'edit-timestamp', 'post_name', 'metakeyselect' ) as $name ) {
			$this->assertStringNotContainsString( $name, $html );
		}
	}

	public function test_the_list_shows_and_filters_locations(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$region = self::factory()->term->create(
			array(
				'taxonomy' => Post_Type::REGION,
				'name'     => 'Asia',
				'slug'     => 'asia',
			)
		);
		$tokyo  = Locations::add(
			array(
				'country'   => 'JP',
				'time_zone' => 'Asia/Tokyo',
				'languages' => array( 'ja' ),
			),
			array( 'post_title' => 'Tokyo <b>1</b>' )
		);
		wp_set_object_terms( $tokyo, array( $region ), Post_Type::REGION );
		Locations::add( array( 'country' => 'DE' ), array( 'post_title' => 'Berlin' ) );
		Locations::add( array(), array( 'post_title' => 'Aachen' ) );

		$html = $this->show_list();
		$this->assertSame( array( 'Aachen', 'Berlin', 'Tokyo &lt;b&gt;1&lt;/b&gt;' ), $this->names( $html ) );
		$this->assertStringContainsString( 'Asia/Tokyo, now ' . wp_date( 'g:i a', null, new \DateTimeZone( 'Asia/Tokyo' ) ), $html );
		$this->assertStringContainsString( '>Active <span class="count">(3)</span>', $html );
		$this->assertStringNotContainsString( 'mine', $html );
		$this->assertStringNotContainsString( 'editinline', $html );
		$this->assertStringNotContainsString( 'filter-by-date', $html );
		$this->assertStringContainsString( '<label for="intrapress-region"', $html );
		$this->assertStringContainsString( '<label for="intrapress-country"', $html );

		$this->assertSame( array( 'Berlin' ), $this->names( $this->show_list( array( 'intrapress_country' => 'DE' ) ) ) );
		$this->assertSame(
			array( 'Tokyo &lt;b&gt;1&lt;/b&gt;', 'Berlin', 'Aachen' ),
			$this->names(
				$this->show_list(
					array(
						'orderby' => 'title',
						'order'   => 'desc',
					)
				)
			)
		);
		$this->assertCount(
			1,
			$this->names(
				$this->show_list(
					array(
						'taxonomy' => Post_Type::REGION,
						'term'     => 'asia',
					)
				)
			)
		);
		// What makes no sense is left out.
		foreach ( array( 'QQ', array( 'DE' ), "\xC3\x28", str_repeat( 'x', 70000 ) ) as $value ) {
			$this->assertCount( 3, $this->names( $this->show_list( array( 'intrapress_country' => $value ) ) ) );
		}
	}

	public function test_the_trash_says_which_locations_have_to_stay(): void {
		$used   = Locations::add( array(), array( 'post_title' => 'Used' ) );
		$unused = Locations::add( array(), array( 'post_title' => 'Unused' ) );
		Locations::assign( $used );
		wp_trash_post( $used );
		wp_trash_post( $unused );

		$html = $this->show_list( array( 'post_status' => 'trash' ) );
		$this->assertSame( 1, substr_count( $html, 'In use' ) );
		$this->assertStringNotContainsString( "post=$used&amp;action=delete", $html );
		$this->assertStringContainsString( "post=$unused&amp;action=delete", $html );
	}

	public function test_emptying_the_trash_goes_on_after_a_used_location(): void {
		$used   = Locations::add();
		$unused = Locations::add();
		Locations::assign( $used );
		$this->show_list();
		foreach ( array( $used, $unused ) as $post_id ) {
			// `wp-admin/edit.php` stops with an error if the answer is false.
			$this->assertNotEmpty( wp_delete_post( $post_id, true ) );
		}
		$next = apply_filters( 'wp_redirect', 'http://example.org/edit.php?deleted=2&intrapress_kept=7', 302 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertSame( 'http://example.org/edit.php?deleted=1&intrapress_kept=1', $next );
		$this->assertSame( array( true, false ), array( null !== get_post( $used ), null !== get_post( $unused ) ) );

		$this->assertStringContainsString( '1 location was not deleted. A location cannot be deleted while people are or were assigned to it, somebody has or had a role for it, a department exists there, or a content is meant for it or written in its name. It can stay in the Trash.', $this->show_list( array( 'intrapress_kept' => '1' ) ) );
		$this->assertStringNotContainsString( 'not deleted', $this->show_list( array( 'intrapress_kept' => 'x' ) ) );
		$this->assertContains( 'intrapress_kept', wp_removable_query_args() );
	}

	public function test_a_single_deletion_that_is_refused_says_why(): void {
		$post_id = Locations::add();
		Locations::assign( $post_id );
		Locations_Screen::explain_refusals();

		$this->expectException( \WPDieException::class );
		$this->expectExceptionMessage( 'Test Location: A location cannot be deleted while people are or were assigned to it, somebody has or had a role for it, a department exists there, or a content is meant for it or written in its name. It can stay in the Trash.' );
		wp_delete_post( $post_id, true );
	}

	public function test_more_locations_need_no_more_queries(): void {
		update_user_meta( get_current_user_id(), 'edit_intrapress_location_per_page', 100 );
		$region = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
		$add    = static function ( int $count ) use ( $region ): void {
			while ( $count-- > 0 ) {
				wp_set_object_terms( Locations::add( array( 'country' => 'DE' ) ), array( $region ), Post_Type::REGION );
			}
		};

		$add( 2 );
		$few = Query_Count::of( fn (): string => $this->show_list() );
		$add( 50 );
		$this->assertSame( array(), Query_Count::grown( $few, Query_Count::of( fn (): string => $this->show_list() ) ) );
	}

	public function test_help_columns_and_the_names_of_the_options_are_there(): void {
		$this->show_list();
		$screen = get_current_screen();
		$this->assertCount( 2, $screen->get_help_tabs() );
		$this->assertNotSame( '', $screen->get_help_sidebar() );
		$this->assertSame( array( 'cb', 'title', 'taxonomy-intrapress_region', 'country', 'time_zone', 'languages' ), array_keys( get_column_headers( $screen ) ) );
		foreach ( array( "manage{$screen->id}columnshidden", 'edit_intrapress_location_per_page', 'closedpostboxes_intrapress_location', 'edit_intrapress_region_per_page' ) as $name ) {
			$this->assertContains( $name, User_Options::names(), 'The names the uninstall removes.' );
		}

		set_current_screen( 'edit-intrapress_region' );
		Locations_Screen::load();
		$this->assertCount( 1, get_current_screen()->get_help_tabs() );
		set_current_screen( 'edit-intrapress_department' );
		get_current_screen()->post_type = Post_Type::NAME;
		get_current_screen()->remove_help_tabs();
		Locations_Screen::load();
		$this->assertCount( 0, get_current_screen()->get_help_tabs(), 'Departments have their own help.' );
		set_current_screen( Post_Type::NAME );
		Location_Form::add_help();
		$this->assertCount( 2, get_current_screen()->get_help_tabs() );
	}

	public function test_other_types_and_broken_values_of_other_plugins_stay_as_they_are(): void {
		$post = self::factory()->post->create_and_get();
		foreach ( array( 'columns', 'sortable_columns', 'views', 'count_kept', 'add_removable_parameter' ) as $filter ) {
			$this->assertNull( Locations_Screen::$filter( null ) );
		}
		$this->assertNull( Locations_Screen::add_messages( null, array() ) );
		$this->assertNull( Location_Form::add_messages( null ) );
		$this->assertSame( array( 'delete' => 'x' ), Locations_Screen::row_actions( array( 'delete' => 'x' ), $post ) );
		$this->assertSame( array(), Locations_Screen::states( array(), $post ) );
		$this->assertSame( array(), Locations_Screen::states( array(), null ), 'WordPress 6.7 asks like this for an item of a menu whose post was deleted.' );
		$this->assertFalse( Locations_Screen::keep( false, $post ) );
		$this->assertFalse( Locations_Screen::explain_refusal( false, $post ) );
		$this->assertSame( array( false, true ), array( Locations_Screen::is_disabled( false, 'post' ), Locations_Screen::is_enabled( true, 'post' ) ) );
		$this->assertSame( 'Add title', Location_Form::title_placeholder( 'Add title', $post ) );
	}

	public function test_somebody_who_may_only_edit_sees_the_status_and_keeps_it(): void {
		$active = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$draft  = Locations::add( array(), array( 'post_title' => 'Kiel' ) + array( 'post_status' => 'draft' ) );
		$head   = Grants::person( 'head_of_location', Scope::location( $active ) );
		Grants::add( $head, 'head_of_location', Scope::location( $draft ) );
		$this->assertStringContainsString( '<select name="post_status"', $this->show_form( $active ) );
		wp_set_current_user( $head );
		$html = $this->show_form( $active );
		$this->assertStringNotContainsString( 'name="post_status"', $html );
		$this->assertStringContainsString( 'Status: Active', $html );
		$this->assertStringContainsString( 'Status: Draft', $this->show_form( $draft ) );
		$this->assertStringNotContainsString( 'submitdelete', $html );

		$this->save( $active, 'Hamburg 2', array( 'country' => 'DE' ), array( 'post_status' => 'draft' ) );
		$this->save( $draft, 'Kiel 2', array( 'country' => 'DE' ), array( 'post_status' => 'publish' ) );
		$this->assertSame( array( 'Hamburg 2', 'publish', 'Kiel 2', 'draft' ), array( get_the_title( $active ), get_post_status( $active ), get_post( $draft )->post_title, get_post_status( $draft ) ) );
		// As Quick Edit and code do it.
		wp_update_post(
			array(
				'ID'          => $active,
				'post_status' => 'private',
			)
		);
		$this->assertSame( 'publish', get_post_status( $active ) );

		wp_set_current_user( 0 );
		wp_update_post(
			array(
				'ID'          => $active,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( 'draft', get_post_status( $active ), 'Code of the system decides itself.' );
		$this->assertNull( Post_Type::keep_status( null, null ), 'Another plugin may break the data.' );
	}

	/**
	 * The form has no such button for them, but whoever sends it can write any status into it.
	 */
	public function test_somebody_who_may_only_edit_neither_moves_it_to_the_trash_nor_takes_it_back(): void {
		$active  = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$trashed = Locations::add( array(), array( 'post_title' => 'Kiel' ) );
		wp_trash_post( $trashed );
		$admin = get_current_user_id();
		$head  = Grants::person( 'head_of_location', Scope::location( $active ) );
		Grants::add( $head, 'head_of_location', Scope::location( $trashed ) );

		wp_set_current_user( $head );
		$this->save( $active, 'Hamburg 2', array(), array( 'post_status' => 'trash' ) );
		$this->assertSame( array( 'Hamburg 2', 'publish' ), array( get_the_title( $active ), get_post_status( $active ) ) );
		foreach ( array( 'draft', 'publish', 'private' ) as $status ) {
			$this->save( $trashed, 'Kiel', array(), array( 'post_status' => $status ) );
			$this->assertSame( 'trash', get_post_status( $trashed ), $status );
		}

		wp_set_current_user( $admin );
		wp_trash_post( $active );
		wp_untrash_post( $trashed );
		$this->assertSame( array( 'trash', 'publish' ), array( get_post_status( $active ), get_post_status( $trashed ) ) );
	}
}
