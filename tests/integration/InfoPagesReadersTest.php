<?php
/**
 * Tests for the hint that an info page has more readers than the one above it.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Rule;
use IntraPress\Info_Pages\More_Readers;
use IntraPress\Locations\Post_Type as Location;
use IntraPress\Options;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Query_Count;
use WP_Post;
use WP_UnitTestCase;

/**
 * Holds that rules are compared by what they name now, and that nobody is told of a page they do not see or may not edit.
 *
 * @covers \IntraPress\Info_Pages\More_Readers
 */
final class InfoPagesReadersTest extends WP_UnitTestCase {

	/**
	 * IDs by the name of a department, a location, a region or a position.
	 *
	 * @var array<string, int>
	 */
	private array $ids;

	public function set_up(): void {
		parent::set_up();
		$sales     = Departments::add( 'Sales' );
		$region    = static fn ( string $name ): int => self::factory()->term->create( array( 'taxonomy' => Location::REGION, 'name' => $name ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->ids = array(
			'sales'   => $sales,
			'field'   => Departments::add( 'Field', $sales ),
			'support' => Departments::add( 'Support' ),
			'hamburg' => Locations::add( array(), array( 'post_title' => 'Hamburg' ) ),
			'munich'  => Locations::add( array(), array( 'post_title' => 'Munich' ) ),
			'north'   => $region( 'North' ),
			'empty'   => $region( 'Empty' ),
			'lead'    => Departments::add_position( 'Lead' ),
		);
		wp_set_object_terms( $this->ids['hamburg'], $this->ids['north'], Location::REGION );
		update_option( Options::AUDIENCE_REGIONS, '1' );
	}

	/**
	 * Logs in the head of Sales who works there.
	 */
	private function log_in_head(): void {
		$user_id = Grants::person( 'head_of_department', Scope::department( $this->ids['sales'] ) );
		Assignments::add( $user_id, array( 'department' => $this->ids['sales'] ) );
		wp_set_current_user( $user_id );
	}

	/**
	 * Returns rules.
	 *
	 * @param string $keys Keys with names in the place of the IDs, with spaces between them.
	 * @return list<Rule>
	 */
	private function rules( string $keys ): array {
		return Audiences::rules( explode( ' ', strtr( $keys, $this->ids ) ) );
	}

	/**
	 * Adds a page of Sales.
	 *
	 * @param string $keys  Rules, as for `rules()`.
	 * @param int    $above ID of the page above.
	 * @param string $title Title.
	 * @return int ID.
	 */
	private function page( string $keys, int $above = 0, string $title = 'Page' ): int {
		return Info_Pages::add( "department-{$this->ids['sales']}", array_map( static fn ( Rule $rule ): string => $rule->key(), $this->rules( $keys ) ), array( 'post_parent' => $above, 'post_title' => $title ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
	}

	/**
	 * Returns rules as text.
	 *
	 * @param Rule[]|null $rules Rules.
	 * @return string|null
	 */
	private static function text( ?array $rules ): ?string {
		return null === $rules ? null : implode( '; ', array_map( static fn ( Rule $rule ): string => $rule->label(), $rules ) );
	}

	/**
	 * Returns the titles of the pages below that have more readers.
	 *
	 * @param int         $post_id ID of the page.
	 * @param string|null $keys    Rules it is to have, or null for those it has.
	 * @return list<string>
	 */
	private function below( int $post_id, ?string $keys = null ): array {
		return array_map( static fn ( WP_Post $page ): string => $page->post_title, More_Readers::below( $post_id, null === $keys ? null : $this->rules( $keys ) ) );
	}

	public function test_each_rule_has_to_be_part_of_one_above(): void {
		wp_set_current_user( Grants::administrator() );
		$cases = array(
			array( 'departments-sales', 'departments-sales', '' ),
			array( 'departments-sales', 'departments-field', '' ),
			array( 'departments-sales', 'department-field-location-munich-position-lead', '' ),
			array( 'department-sales', 'departments-sales', 'Sales with sub-departments' ),
			array( 'departments-field', 'departments-sales', 'Sales with sub-departments' ),
			array( 'departments-sales', 'departments-support departments-field', 'Support with sub-departments' ),
			array( 'departments-sales departments-support', 'departments-support', '' ),
			array( 'departments-sales', 'organization', 'The whole organization' ),
			array( 'organization', 'departments-sales location-munich position-lead', '' ),
			array( 'location-hamburg', 'departments-sales-location-hamburg', '' ),
			array( 'departments-sales-location-hamburg', 'location-hamburg', 'Hamburg' ),
			array( 'departments-sales-location-hamburg', 'departments-sales', 'Sales with sub-departments' ),
			array( 'region-north', 'location-hamburg location-munich', 'Munich' ),
			array( 'location-hamburg', 'region-north', '' ),
			array( 'location-munich', 'region-north', 'North' ),
			array( 'location-munich', 'region-empty', '' ),
			array( 'position-lead', 'departments-sales-position-lead', '' ),
			array( 'departments-sales-position-lead', 'departments-sales', 'Sales with sub-departments' ),
			// Together they reach the same people, but no single one has all of them.
			array( 'department-sales department-field', 'departments-sales', 'Sales with sub-departments' ),
		);
		foreach ( $cases as list( $above, $rules, $expected ) ) {
			$this->assertSame( $expected, self::text( More_Readers::rules( $this->rules( $rules ), $this->page( $above ) ) ), "$rules below $above" );
		}
		$this->assertSame( array(), More_Readers::rules( $this->rules( 'organization' ), 0 ), 'It stands at the top.' );
		$nobody = Info_Pages::add( "department-{$this->ids['sales']}", array(), array( 'post_status' => 'draft' ) );
		$this->assertSame( 'Sales with sub-departments', self::text( More_Readers::rules( $this->rules( 'departments-sales' ), $nobody ) ) );
		$this->assertSame( array(), More_Readers::rules( array(), $nobody ) );
	}

	/**
	 * Who is in a committee is not known here, and it is nobody so far.
	 */
	public function test_a_committee_is_part_of_itself_and_of_everybody(): void {
		wp_set_current_user( Grants::administrator() );
		// So far nobody may edit what is meant for a committee.
		add_filter( 'map_meta_cap', static fn ( array $caps, string $cap ): array => 'edit_post' === $cap ? array( 'exist' ) : $caps, PHP_INT_MAX, 2 );
		$committee = array( Rule::committee( 9 ) );
		$page      = $this->page( 'departments-sales' );
		$this->assertSame( 'Committee (ID 9)', self::text( More_Readers::rules( $committee, $page ) ) );
		$this->assertSame( '', self::text( More_Readers::rules( $committee, $this->page( 'organization' ) ) ) );
		foreach ( array( 9 => '', 8 => 'Committee (ID 9)' ) as $id => $expected ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two cases.
			wp_set_object_terms( $page, array( "committee-$id" ), Audiences::TAXONOMY );
			clean_object_term_cache( $page, get_post_type( $page ) );
			$this->assertSame( $expected, self::text( More_Readers::rules( $committee, $page ) ) );
		}
		$this->assertSame( 'Sales with sub-departments', self::text( More_Readers::rules( $this->rules( 'departments-sales' ), $page ) ) );
	}

	/**
	 * The rules stay the same, and what they name does not.
	 */
	public function test_it_goes_by_the_departments_there_are_now(): void {
		wp_set_current_user( Grants::administrator() );
		$above = $this->page( 'departments-sales' );
		$page  = get_post( $this->page( 'departments-support', $above ) );
		$this->assertSame( 'Support with sub-departments', self::text( More_Readers::of_page( $page ) ) );
		wp_update_term( $this->ids['support'], \IntraPress\Organization\Departments::NAME, array( 'parent' => $this->ids['sales'] ) );
		$this->assertSame( array(), More_Readers::of_page( $page ) );
	}

	public function test_a_page_is_compared_with_the_one_somebody_sees_above_it(): void {
		$above  = $this->page( 'departments-sales' );
		$hidden = $this->page( 'departments-support', $above, 'Hidden' );
		$page   = get_post( $this->page( 'departments-sales', $hidden, 'Shoes' ) );
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( 'Sales with sub-departments', self::text( More_Readers::of_page( $page ) ) );
		$this->assertSame( array( 'Hidden' ), $this->below( $above ) );
		$this->assertSame( array( 'Shoes' ), $this->below( $hidden ) );

		$this->log_in_head();
		$this->assertSame( array(), More_Readers::of_page( $page ) );
		$this->assertSame( array(), $this->below( $above ) );
		$this->assertSame( array( 'Shoes' ), $this->below( $above, 'department-sales' ) );
		$this->assertSame( array(), $this->below( $hidden ) );
	}

	/**
	 * Whoever may not edit a page does not learn from the hint who else reads it, or that nobody else does.
	 */
	public function test_nothing_is_said_about_a_page_somebody_may_not_edit(): void {
		$above = $this->page( 'departments-sales departments-support' );
		$this->page( 'departments-sales', $above, 'Own' );
		$narrow = $this->page( 'department-sales' );
		$others = $this->page( 'departments-sales departments-support', $narrow, 'Of others as well' );
		$this->page( 'departments-sales', $narrow, 'Own too' );
		$this->log_in_head();
		$this->assertTrue( current_user_can( 'read_post', $above ) );
		foreach ( array( 'departments-sales', 'organization' ) as $rules ) {
			$this->assertNull( More_Readers::rules( $this->rules( $rules ), $above ) );
			$this->assertSame( '', More_Readers::sentence( More_Readers::rules( $this->rules( $rules ), $above ) ) );
		}
		$this->assertSame( array(), $this->below( $above, 'department-field' ) );
		$this->assertSame( array( 'Own too' ), $this->below( $narrow ) );
		$this->assertNull( More_Readers::of_page( get_post( $others ) ) );
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( array( 'Of others as well', 'Own too' ), $this->below( $narrow ) );
	}

	public function test_a_database_that_does_not_answer_is_no_yes(): void {
		wp_set_current_user( Grants::administrator() );
		$above = $this->page( 'departments-sales' );
		$page  = get_post( $this->page( 'departments-support', $above ) );
		$rules = $this->rules( 'departments-support' );
		$ask   = static fn (): array => array( More_Readers::rules( $rules, $above ), More_Readers::of_page( $page ), More_Readers::below( $above ) );
		// The tables of the terms, and only the tree of the departments.
		foreach ( array( 'term_taxonomy', 'parent AS value' ) as $part ) {
			$answers = $ask();
			$this->assertSame( array( 'Support with sub-departments', 'Support with sub-departments', 1 ), array( self::text( $answers[0] ), self::text( $answers[1] ), count( $answers[2] ) ) );
			$suppress = $GLOBALS['wpdb']->suppress_errors();
			$break    = static fn ( string $query ): string => str_contains( $query, $part ) ? 'SELECT NOTHING FROM' : $query;
			wp_cache_flush();
			add_filter( 'query', $break );
			$answers = $ask();
			remove_filter( 'query', $break );
			wp_cache_flush();
			$GLOBALS['wpdb']->suppress_errors( $suppress );
			$this->assertSame( array( null, null, array() ), $answers, $part );
		}
	}

	public function test_the_number_of_queries_does_not_grow_with_the_pages_below(): void {
		wp_set_current_user( Grants::administrator() );
		$above = $this->page( 'departments-sales' );
		$add   = fn (): int => $this->page( 'departments-support-location-hamburg', $above );
		$ask   = fn (): array => $this->below( $above );
		$add();
		$ask();
		$few = Query_Count::of( $ask );
		array_map( $add, range( 1, 9 ) );
		$many = Query_Count::of( $ask );
		$this->assertCount( 10, $ask() );
		$this->assertSame( array(), Query_Count::grown( $few, $many ) );
	}
}
