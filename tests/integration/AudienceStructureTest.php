<?php
/**
 * Tests of audiences while the organization changes.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Settings_Screen;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Regions;
use IntraPress\Capabilities;
use IntraPress\Locations\Deletion;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use IntraPress\Organization\Departments as Type;
use IntraPress\Organization\Obstacle;
use IntraPress\Organization\Positions;
use IntraPress\Organization\Term_Deletion;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Tests\Support\Table_Audit;
use WP_REST_Request;
use WP_UnitTestCase;
use WPDieException;

/**
 * Holds that no content reaches more people because something its rules name is deleted, merged or changed, and that changes of regions are recorded.
 *
 * @covers \IntraPress\Audience\Audiences
 * @covers \IntraPress\Organization\Term_Deletion
 * @covers \IntraPress\Locations\Deletion
 * @covers \IntraPress\Audit\Region_Changes
 * @covers \IntraPress\Admin\Settings_Screen
 */
final class AudienceStructureTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Notices::register();
		update_option( Options::AUDIENCE_REGIONS, '1' );
	}

	public function tear_down(): void {
		Notices::unregister();
		$GLOBALS['wp_rest_server'] = null;
		parent::tear_down();
	}

	/**
	 * Adds a region.
	 *
	 * @param string $name      Name.
	 * @param int    $parent_id ID of the region above it.
	 * @return int ID.
	 */
	private function region( string $name = 'North', int $parent_id = 0 ): int {
		return self::factory()->term->create(
			array(
				'taxonomy' => Post_Type::REGION,
				'name'     => $name,
				'parent'   => $parent_id,
			)
		);
	}

	/**
	 * Tries to delete a term, also by merging it into another one.
	 *
	 * @param int                  $term_id   ID.
	 * @param string               $taxonomy  Taxonomy.
	 * @param array<string, mixed> $arguments Arguments of WordPress.
	 * @return string Reason of the refusal, or an empty text if it is gone.
	 */
	private function refusal( int $term_id, string $taxonomy, array $arguments = array() ): string {
		try {
			wp_delete_term( $term_id, $taxonomy, $arguments );
		} catch ( WPDieException $e ) {
			$this->assertNotNull( get_term( $term_id, $taxonomy ) );

			return $e->getMessage();
		}

		return '';
	}

	/**
	 * Returns what can be in a rule.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function data_terms(): array {
		return array(
			'department'           => array( Type::NAME, 'department-%d-position-7' ),
			'with sub-departments' => array( Type::NAME, 'departments-%d' ),
			'position'             => array( Positions::NAME, 'departments-999-location-8-position-%d' ),
			'region'               => array( Post_Type::REGION, 'department-999-region-%d' ),
		);
	}

	/**
	 * A content in the Trash can be restored, and one that names what is gone would have to reach somebody else or nobody.
	 *
	 * @dataProvider data_terms
	 *
	 * @param string $taxonomy Taxonomy.
	 * @param string $key      Key of a rule.
	 */
	public function test_what_a_content_is_meant_for_is_not_deleted( string $taxonomy, string $key ): void {
		Departments::restore_fields();
		wp_set_current_user( Grants::administrator() );
		list( $used, $other, $similar ) = array_map( static fn ( string $name ): int => wp_insert_term( $name, $taxonomy )['term_id'], array( 'Used', 'Other', 'Similar' ) );
		$content                        = Notices::add();
		Notices::force( $content, sprintf( $key, $used ) );
		// An ID that only begins the same is another one.
		Notices::force( $content, sprintf( $key, $similar * 10 ) );

		foreach ( array( 'publish', 'draft', 'trash' ) as $status ) {
			wp_update_post(
				array(
					'ID'          => $content,
					'post_status' => $status,
				)
			);
			$this->assertStringContainsString( 'cannot be deleted while a content is meant for it, also one in the Trash.', $this->refusal( $used, $taxonomy ), $status );
			$this->assertStringContainsString( 'Used: ', $this->refusal( $used, $taxonomy, array( 'default' => $other ) ), 'Merging is a deletion as well.' );
			$this->assertFalse( current_user_can( 'delete_term', $used ) );
			$this->assertTrue( current_user_can( 'delete_term', $similar ) );
		}
		$request = new WP_REST_Request( 'DELETE', '/intrapress/v1/' . get_taxonomy( $taxonomy )->rest_base . "/$used" );
		$request->set_param( 'force', true );
		$this->assertGreaterThanOrEqual( 400, rest_do_request( $request )->get_status() );
		$this->assertNotNull( get_term( $used, $taxonomy ) );

		$this->assertTrue( Term_Deletion::prime( $taxonomy ) );
		$this->assertSame( Obstacle::Audiences, Term_Deletion::obstacle( $used, $taxonomy ) );
		$this->assertNull( Term_Deletion::obstacle( $similar, $taxonomy ) );
		Term_Deletion::forget();

		$this->assertSame( '', $this->refusal( $similar, $taxonomy ) );
		wp_delete_post( $content, true );
		$this->assertSame( '', $this->refusal( $used, $taxonomy ), 'Without the content nothing refers to it.' );
	}

	public function test_a_location_a_content_is_meant_for_goes_only_to_the_trash(): void {
		$hamburg = Locations::add();
		$content = Notices::add( array( "location-$hamburg" ) );
		$this->assertTrue( Deletion::is_used( $hamburg ) );
		$this->assertFalse( Deletion::is_used( Locations::add() ) );
		$this->assertFalse( wp_delete_post( $hamburg, true ) );
		$this->assertNotFalse( wp_trash_post( $hamburg ) );
		$this->assertSame( array( "location-$hamburg" ), Notices::keys( $content ) );
		wp_trash_post( $content );
		$this->assertFalse( wp_delete_post( $hamburg, true ) );
		wp_delete_post( $content, true );
		$this->assertNotFalse( wp_delete_post( $hamburg, true ) );
	}

	public function test_a_term_nobody_uses_any_more_keeps_nothing(): void {
		$sales   = Departments::add();
		$content = Notices::add( array( "departments-$sales" ) );
		\IntraPress\Audience\Editor::set( $content, array() );
		$this->assertNotFalse( get_term_by( 'slug', "departments-$sales", Audiences::TAXONOMY ), 'The rule itself stays, for the next content.' );
		$this->assertFalse( Audiences::have( 'department', $sales ) );
		$this->assertSame( '', $this->refusal( $sales, Type::NAME ) );
	}

	public function test_nothing_is_deleted_while_the_audiences_cannot_be_read(): void {
		global $wpdb;
		$region   = $this->region();
		$location = Locations::add();
		$suppress = $wpdb->suppress_errors();
		$break    = Table_Audit::breaks_terms_of( Audiences::TAXONOMY );
		add_filter( 'query', $break );
		$this->assertStringContainsString( 'could not be read, so nothing was deleted.', $this->refusal( $region, Post_Type::REGION ) );
		$this->assertFalse( Term_Deletion::prime( Post_Type::REGION ) );
		$this->assertNull( Deletion::is_used( $location ) );
		$this->assertFalse( wp_delete_post( $location, true ) );
		$this->assertNull( Audiences::count_contents( 'region' ) );
		remove_filter( 'query', $break );
		$break = static fn ( string $query ): string => str_contains( $query, $wpdb->term_taxonomy ) ? 'SELECT NOTHING FROM' : $query;
		add_filter( 'query', $break );
		$this->assertStringContainsString( 'could not be read, so nothing was deleted.', $this->refusal( $region, Post_Type::REGION ), 'WordPress still knows the region.' );
		wp_cache_flush();
		$this->assertFalse( wp_delete_term( $region, Post_Type::REGION ), 'WordPress finds no region to delete.' );
		remove_filter( 'query', $break );
		$this->assertNotNull( get_term( $region, Post_Type::REGION ) );
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( '', $this->refusal( $region, Post_Type::REGION ) );
	}

	/**
	 * The list of regions asks for each row whether it can be deleted.
	 */
	public function test_the_list_of_regions_asks_once_for_all_rows(): void {
		$free = $this->region();
		$used = $this->region( 'South' );
		Notices::add( array( "region-$used" ) );
		$found   = array();
		$queries = Query_Count::of(
			static function () use ( $free, $used, &$found ): void {
				Term_Deletion::prime( Post_Type::REGION );
				$found = array( Term_Deletion::obstacle( $free, Post_Type::REGION ), Term_Deletion::obstacle( $used, Post_Type::REGION ) );
			}
		);
		Term_Deletion::forget();
		$this->assertSame( array( null, Obstacle::Audiences ), $found );
		$this->assertSame( 1, array_sum( $queries ), (string) wp_json_encode( $queries ) );
	}

	public function test_changes_of_regions_are_recorded(): void {
		$location = Locations::add();
		Log_Data::clear();
		$europe = $this->region( 'Europe' );
		$north  = $this->region();
		wp_set_object_terms( $location, array( $north ), Post_Type::REGION );
		wp_set_object_terms( $location, array( $north, $europe ), Post_Type::REGION );
		wp_set_object_terms( $location, array( $north ), Post_Type::REGION );
		wp_update_term( $north, Post_Type::REGION, array( 'name' => 'Nordics' ) );
		wp_update_term( $north, Post_Type::REGION, array( 'parent' => $europe ) );
		wp_delete_term( $north, Post_Type::REGION );
		// The regions of other things are none of ours.
		wp_set_object_terms( self::factory()->post->create(), 'Something', 'post_tag' );

		$this->assertSame(
			array(
				array( 'region_added', $europe, '', '{"parent_region":0}' ),
				array( 'region_added', $north, '', '{"parent_region":0}' ),
				array( 'location_region_added', $location, '', "{\"region\":$north}" ),
				array( 'location_region_added', $location, '', "{\"region\":$europe}" ),
				array( 'location_region_removed', $location, "{\"region\":$europe}", '' ),
				array( 'region_moved', $north, '{"parent_region":0}', "{\"parent_region\":$europe}" ),
				array( 'location_region_removed', $location, "{\"region\":$north}", '' ),
				array( 'region_deleted', $north, "{\"parent_region\":$europe}", '' ),
			),
			array_map( static fn ( array $row ): array => array( $row['action'], (int) $row['object_id'], (string) $row['old_values'], (string) $row['new_values'] ), Log_Data::rows() )
		);
		$this->assertStringNotContainsString( 'Nordics', (string) wp_json_encode( Log_Data::rows() ) );
	}

	public function test_the_setting_says_what_it_does_to_contents(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$show = static function (): string {
			ob_start();
			Settings_Screen::render_regions();

			return (string) ob_get_clean();
		};
		$this->assertStringContainsString( "checked='checked'", $show() );
		$this->assertStringNotContainsString( 'meant for a region', $show() );
		$this->assertSame( array( '1', '0', '0' ), array_map( static fn ( mixed $value ): mixed => sanitize_option( Options::AUDIENCE_REGIONS, $value ), array( true, 'yes', null ) ) );
		$region = $this->region();
		$draft  = Notices::add( array( "region-$region", 'organization' ), array( 'post_status' => 'draft' ) );
		$this->assertStringContainsString( '1 content is meant for a region. Without this choice, its rule for the region reaches nobody until you make the choice again.', $show() );
		Notices::force( $draft, 'department-1-region-2' );
		$this->assertSame( 1, Audiences::count_contents( 'region' ), 'A content with two such rules is one content.' );
		wp_trash_post( Notices::add( array( "region-$region" ) ) );

		Log_Data::clear();
		// An empty box is sent as nothing.
		update_option( Options::AUDIENCE_REGIONS, null );
		$this->assertFalse( Regions::is_on() );
		$this->assertStringContainsString( '2 contents are meant for regions. Their rules for regions reach nobody now, and the people of the regions again with this choice.', $show() );
		$this->assertStringNotContainsString( 'checked', $show() );
		$this->assertSame( array( 'setting_changed 0 {"audience_regions":true}>{"audience_regions":false}' ), Log_Data::lines() );

		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		$break    = Table_Audit::breaks_terms_of( Audiences::TAXONOMY );
		add_filter( 'query', $break );
		$html     = $show();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		$this->assertStringContainsString( 'The audience could not be read.', $html, 'Not known is not none.' );
	}

	public function test_who_changes_a_region_that_contents_use_needs_the_right_for_all_of_them(): void {
		$region = $this->region();
		Notices::add( array( "region-$region" ) );
		$head = Grants::person( 'head_of_location', \IntraPress\Permissions\Scope::location( Locations::add() ) );
		$this->assertFalse( user_can( $head, Capabilities::MANAGE_REGIONS ) );
		$this->assertFalse( user_can( $head, 'edit_term', $region ) );
		$this->assertFalse( user_can( $head, 'assign_term', $region ), 'Else they would bring their location into the audience of others.' );
	}
}
