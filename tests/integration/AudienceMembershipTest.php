<?php
/**
 * Tests for the membership in an audience.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignments as Reader;
use IntraPress\Assignments\Editor as Assignments_Editor;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Contents;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Membership;
use IntraPress\Audience\Reach;
use IntraPress\Audience\Rule;
use IntraPress\Capabilities;
use IntraPress\Database\Term_Map;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments as Type;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Tests\Support\Table_Audit;
use IntraPress\Visibility\Reader as Looking;
use WP_Error;
use WP_Query;
use WP_UnitTestCase;

/**
 * Covers who belongs to an audience, and that the answer for one person, the condition for the database and the number of people say the same.
 *
 * @covers \IntraPress\Audience\Membership
 * @covers \IntraPress\Audience\Contents
 * @covers \IntraPress\Audience\Reach
 * @covers \IntraPress\Audience\Regions
 * @covers \IntraPress\Audience\Rule
 * @covers \IntraPress\Database\Term_Map
 */
final class AudienceMembershipTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Notices::register();
	}

	public function tear_down(): void {
		Notices::unregister();
		parent::tear_down();
	}

	/**
	 * Adds a person with tasks.
	 *
	 * @param array<string, mixed> ...$tasks Values of the assignments.
	 * @return int ID.
	 */
	private function person( array ...$tasks ): int {
		$user_id = self::factory()->user->create( array( 'role' => 'subscriber' ) );
		foreach ( $tasks as $task ) {
			Assignments::add( $user_id, $task );
		}

		return $user_id;
	}

	/**
	 * Adds a region.
	 *
	 * @param int[] $locations IDs of its locations.
	 * @param int   $parent_id ID of the region it is in.
	 * @return int ID.
	 */
	private function region( array $locations = array(), int $parent_id = 0 ): int {
		$id = self::factory()->term->create(
			array(
				'taxonomy' => Post_Type::REGION,
				'parent'   => $parent_id,
			)
		);
		foreach ( $locations as $location ) {
			wp_set_object_terms( $location, $id, Post_Type::REGION, true );
		}

		return $id;
	}

	/**
	 * Returns the contents somebody sees: by the condition for the database, and the same by the answer for each one. At present also by a query of WordPress.
	 *
	 * @param int      $user_id ID of the person.
	 * @param int|null $time    Another time than now.
	 * @return int[] IDs.
	 */
	private function found( int $user_id, ?int $time = null ): array {
		global $wpdb;
		$reader = Looking::of( $user_id, $time );
		$where  = $reader->where( $wpdb->posts, array( Notices::TYPE ) );
		$found  = array_map( 'intval', $wpdb->get_col( "SELECT ID FROM $wpdb->posts WHERE $where ORDER BY ID" ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Prepared by the reader.
		$all    = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type = %s ORDER BY ID", Notices::TYPE ) ) );
		$this->assertSame( $found, array_values( array_filter( $all, static fn ( int $id ): bool => $reader->may_read( get_post( $id ) ) ) ), 'The answer for one content is another one than that for a list.' );
		if ( null === $time ) {
			$before = get_current_user_id();
			wp_set_current_user( $user_id );
			$query = new WP_Query(
				array(
					'post_type'      => Notices::TYPE,
					'post_status'    => 'any',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'orderby'        => 'ID',
					'order'          => 'ASC',
				)
			);
			wp_set_current_user( $before );
			$this->assertSame( $found, $query->posts, 'WordPress finds something else.' );
			$this->assertSame( count( $found ), $query->found_posts );
		}

		return $found;
	}

	/**
	 * Without its locations a region has nobody, but that is not known here and must not be kept.
	 */
	public function test_a_region_that_cannot_be_read_is_an_error_and_not_empty(): void {
		global $wpdb;
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$hamburg = Locations::add();
		$rules   = array( Rule::place( 0, 0, $this->region( array( $hamburg ) ) ) );
		$person  = $this->person( array( 'location' => $hamburg ) );
		$id      = Notices::add( $rules );
		Term_Map::forget();
		$suppress = $wpdb->suppress_errors();
		$break    = static fn ( string $query ): string => str_contains( $query, 'object_id AS value' ) ? 'SELECT NOTHING FROM' : $query;
		add_filter( 'query', $break );
		$this->assertInstanceOf( WP_Error::class, Membership::reasons( $person, $rules ) );
		$this->assertInstanceOf( WP_Error::class, Reach::count( $rules ) );
		$this->assertInstanceOf( WP_Error::class, Contents::terms( $person ) );
		$this->assertSame( array(), $this->found( $person ) );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( array( $id ), $this->found( $person ) );
	}

	/**
	 * What is kept for a person has to notice everything it depends on by itself, without a new rule that drops it anyway.
	 */
	public function test_what_is_kept_ends_with_the_option_and_at_another_time(): void {
		$hamburg = Locations::add();
		$person  = $this->person( array( 'location' => $hamburg ) );
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$id = Notices::add( array( Rule::place( 0, 0, $this->region( array( $hamburg ) ) ) ) );
		$this->assertSame( array( $id ), $this->found( $person ) );
		$this->assertSame( array(), $this->found( $person, (int) strtotime( '2019-12-01' ) ), 'Before the first day.' );
		$this->assertSame( array( $id ), $this->found( $person ) );
		update_option( Options::AUDIENCE_REGIONS, '0' );
		$this->assertSame( array(), $this->found( $person ) );
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$this->assertSame( array( $id ), $this->found( $person ) );
	}

	/**
	 * Another request can ask while an assignment is being written.
	 */
	public function test_an_answer_from_the_middle_of_a_change_is_not_kept(): void {
		$hamburg = Locations::add();
		$id      = Notices::add( array( Rule::place( 0, $hamburg ) ) );
		$person  = $this->person();
		$between = null;
		$ask     = static function ( string $query ) use ( &$between, $person ): string {
			if ( null === $between && 1 === preg_match( '/^\s*(INSERT INTO|UPDATE)\b.*intrapress_assignments\b/s', $query ) ) {
				$between = array();
				$between = Contents::terms( $person );
			}
			return $query;
		};
		add_filter( 'query', $ask );
		$assignment = Assignments::add( $person, array( 'location' => $hamburg ) );
		$this->assertSame( array(), $between );
		$this->assertSame( array( $id ), $this->found( $person ) );
		$between = null;
		Assignments_Editor::change( $assignment->id, array( 'last_day' => Assignments::day( -1 ) ) );
		$this->assertCount( 1, $between );
		$this->assertSame( array(), $this->found( $person ) );
		remove_filter( 'query', $ask );
	}

	/**
	 * Tells whether somebody belongs to one rule, and checks that the condition says the same.
	 *
	 * @param int    $user_id ID of the person.
	 * @param Rule   $rule    Rule.
	 * @param string $message Message.
	 * @return bool
	 */
	private function belongs( int $user_id, Rule $rule, string $message = '' ): bool {
		$id  = Notices::add();
		$has = Membership::has( $user_id, array( $rule ) );
		// Past the editor: also rules that could not be chosen.
		Notices::force( $id, $rule->key() );
		$this->assertSame( $has, in_array( $id, $this->found( $user_id ), true ), "The condition says something else. $message" );
		wp_delete_post( $id, true );

		return $has;
	}

	public function test_no_rule_means_nobody(): void {
		$hamburg = Locations::add();
		$user_id = $this->person( array( 'location' => $hamburg ) );
		$id      = Notices::add();
		$this->assertFalse( Membership::has( $user_id, Audiences::of( $id ) ) );
		$this->assertSame( array(), $this->found( $user_id ) );
		$this->assertSame( 0, Reach::count( array() ) );

		Editor::set( $id, array( Rule::organization() ) );
		$this->assertTrue( Membership::has( $user_id, Audiences::of( $id ) ) );
		$this->assertSame( array( $id ), $this->found( $user_id ), 'WordPress does not answer with the result from before.' );
		$other = Notices::add();
		$this->assertSame( array( $id ), $this->found( $user_id ) );
		Editor::set( $other, array( Rule::organization() ) );
		$this->assertSame( array( $id, $other ), $this->found( $user_id ), 'Nor for the same query with one more content.' );
		wp_delete_post( $other, true );
		$this->assertSame( array( $id ), $this->found( $user_id ), 'This result is kept now.' );
		Editor::set( $id, array() );
		$this->assertSame( array(), $this->found( $user_id ) );
	}

	public function test_everything_in_a_rule_has_to_be_true_in_the_same_assignment(): void {
		$sales   = Departments::add( 'Sales' );
		$it      = Departments::add( 'IT' );
		$lead    = Departments::add_position();
		$hamburg = Locations::add();
		$munich  = Locations::add();
		$cross   = $this->person(
			array(
				'department' => $sales,
				'location'   => $munich,
				'position'   => $lead,
			),
			array(
				'department' => $it,
				'location'   => $hamburg,
			)
		);
		$this->assertFalse( $this->belongs( $cross, Rule::place( $sales, $hamburg ) ) );
		$this->assertFalse( $this->belongs( $cross, Rule::place( $it, 0, 0, $lead ) ) );
		$this->assertFalse( $this->belongs( $cross, Rule::place( 0, $hamburg, 0, $lead ) ) );
		$this->assertTrue( $this->belongs( $cross, Rule::place( $sales, $munich, 0, $lead ) ) );
		$this->assertTrue( $this->belongs( $cross, Rule::place( 0, $hamburg ) ) );
		$this->assertTrue( $this->belongs( $cross, Rule::place( 0, 0, 0, $lead ) ) );
		$this->assertTrue( Membership::has( $cross, array( Rule::place( $sales, $hamburg ), Rule::place( $it ) ) ), 'Several rules are alternatives.' );

		$reasons = Membership::reasons( $cross, array( Rule::place( $sales, $hamburg ), Rule::place( $it ), Rule::organization() ) );
		$this->assertSame( array( "departments-$it", 'organization', 'organization' ), array_map( static fn ( array $reason ): string => $reason['rule']->key(), $reasons ) );
		$this->assertSame( array( $it, $sales, $it ), array_map( static fn ( array $reason ): int => $reason['assignment']->department_id, $reasons ) );
	}

	public function test_an_assignment_for_all_locations_is_at_each_of_them_but_nobody_is_met_there(): void {
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$sales    = Departments::add( 'Sales' );
		$hamburg  = Locations::add();
		$north    = $this->region( array( $hamburg ) );
		$empty    = $this->region();
		$anywhere = $this->person( array( 'department' => $sales ) );
		$this->assertTrue( $this->belongs( $anywhere, Rule::place( $sales, $hamburg ) ) );
		$this->assertTrue( $this->belongs( $anywhere, Rule::place( $sales, 0, $north ) ) );
		$this->assertFalse( $this->belongs( $anywhere, Rule::place( $sales, 0, $empty ) ), 'A region without locations is nowhere.' );
		$this->assertFalse( $this->belongs( $anywhere, Rule::place( 0, $hamburg ) ) );
		$this->assertFalse( $this->belongs( $anywhere, Rule::place( 0, 0, $north ) ) );
	}

	public function test_sub_departments_belong_to_it_if_the_rule_says_so_whatever_their_inheritance(): void {
		$company = Departments::add( 'Company' );
		$sales   = Departments::add( 'Sales', $company );
		$field   = Departments::add( 'Field', $sales );
		$person  = $this->person( array( 'department' => $field ) );
		foreach ( array( true, false ) as $is_on ) {
			update_term_meta( $company, Department_Field::Inheritance->key(), $is_on );
			update_term_meta( $sales, Department_Field::Inheritance->key(), $is_on );
			$this->assertTrue( $this->belongs( $person, Rule::place( $company ) ) );
			$this->assertFalse( $this->belongs( $person, Rule::place( $company, 0, 0, 0, false ) ) );
			$this->assertTrue( $this->belongs( $person, Rule::place( $field, 0, 0, 0, false ) ) );
		}
		$later = Departments::add( 'Later', $field );
		$this->assertTrue( $this->belongs( $this->person( array( 'department' => $later ) ), Rule::place( $company ) ), 'The choice holds for departments that are added later.' );
		$this->assertFalse( $this->belongs( $this->person( array( 'department' => $company ) ), Rule::place( $sales ) ), 'Nothing goes up.' );
	}

	public function test_a_moved_department_takes_its_contents_along(): void {
		$sales  = Departments::add( 'Sales' );
		$it     = Departments::add( 'IT' );
		$field  = Departments::add( 'Field', $sales );
		$person = $this->person( array( 'department' => $field ) );
		$this->assertTrue( $this->belongs( $person, Rule::place( $sales ) ) );
		wp_set_current_user( Grants::administrator() );
		wp_update_term( $field, Type::NAME, array( 'parent' => $it ) );
		$this->assertSame( array( false, true, true ), array( $this->belongs( $person, Rule::place( $sales ) ), $this->belongs( $person, Rule::place( $it ) ), $this->belongs( $person, Rule::place( $field ) ) ) );
	}

	public function test_a_region_is_its_locations_of_today(): void {
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$hamburg = Locations::add();
		$kiel    = Locations::add();
		$munich  = Locations::add();
		$country = $this->region( array( $munich ) );
		$north   = $this->region( array( $hamburg ), $country );
		$at      = array_map( fn ( int $location ): int => $this->person( array( 'location' => $location ) ), compact( 'hamburg', 'kiel', 'munich' ) );
		$inside  = fn ( int $region ): array => array_keys( array_filter( $at, fn ( int $user_id ): bool => $this->belongs( $user_id, Rule::place( 0, 0, $region ) ) ) );
		$this->assertSame( array( 'hamburg' ), $inside( $north ) );
		$this->assertSame( array( 'hamburg', 'munich' ), $inside( $country ), 'Regions below it belong to it.' );
		$this->assertSame( 2, Reach::count( array( Rule::place( 0, 0, $country ) ) ) );

		wp_set_object_terms( $kiel, $north, Post_Type::REGION, true );
		$this->assertSame( array( 'hamburg', 'kiel' ), $inside( $north ) );
		wp_remove_object_terms( $hamburg, $north, Post_Type::REGION );
		$this->assertSame( array( 'kiel' ), $inside( $north ) );
		wp_trash_post( $kiel );
		$this->assertSame( array( 'kiel' ), $inside( $north ), 'The people of a location in the Trash are still there.' );
		wp_update_term( $north, Post_Type::REGION, array( 'parent' => 0 ) );
		$this->assertSame( array( 'munich' ), $inside( $country ) );
	}

	public function test_without_the_option_a_region_reaches_nobody_and_nobody_else(): void {
		$hamburg = Locations::add();
		$sales   = Departments::add( 'Sales' );
		$north   = $this->region( array( $hamburg ) );
		$person  = $this->person(
			array(
				'department' => $sales,
				'location'   => $hamburg,
			),
			array( 'department' => $sales )
		);
		$rules   = array( Rule::place( 0, 0, $north ), Rule::place( $sales, 0, $north ) );
		$answers = fn (): array => array( $this->belongs( $person, $rules[0] ), $this->belongs( $person, $rules[1] ), Reach::count( $rules ) );
		$this->assertSame( array( false, false, 0 ), $answers() );
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$this->assertSame( array( true, true, 1 ), $answers() );
		foreach ( array( '0', 'yes', '' ) as $value ) {
			update_option( Options::AUDIENCE_REGIONS, $value );
			$this->assertSame( array( false, false, 0 ), $answers(), 'Without its region the second rule would reach all of Sales.' );
		}
		$this->assertTrue( Membership::has( $person, array( $rules[0], Rule::place( $sales ) ) ), 'The other rules of the content hold.' );
	}

	public function test_visitors_and_accounts_without_a_role_belong_to_nothing(): void {
		$hamburg = Locations::add();
		$person  = $this->person( array( 'location' => $hamburg ) );
		$this->assertTrue( $this->belongs( $person, Rule::organization() ) );
		get_userdata( $person )->set_role( '' );
		$this->assertFalse( $this->belongs( $person, Rule::organization() ) );
		$this->assertFalse( $this->belongs( 0, Rule::organization() ) );
		$this->assertFalse( $this->belongs( 999999, Rule::organization() ) );
		$this->assertFalse( $this->belongs( $this->person(), Rule::organization() ), 'Without an assignment nobody belongs to the organization.' );
		$this->assertFalse( Membership::has( Grants::administrator(), array( Rule::organization() ) ), 'A role is no assignment: rights and audiences are two things.' );
	}

	public function test_a_day_begins_and_ends_by_the_time_zone_of_the_location(): void {
		$auckland = Locations::add( array( 'time_zone' => 'Pacific/Auckland' ) );
		$honolulu = Locations::add( array( 'time_zone' => 'Pacific/Honolulu' ) );
		$sales    = Departments::add( 'Sales' );
		$people   = array_map(
			fn ( int $location ): int => $this->person(
				array(
					'department' => $sales,
					'location'   => $location,
					'first_day'  => '2030-06-10',
					'last_day'   => '2030-06-11',
				)
			),
			array( $auckland, $honolulu )
		);
		$id       = Notices::add( array( Rule::place( $sales ) ) );
		$rules    = Audiences::of( $id );
		// Midnight is at 12:00 UTC the day before in Auckland, and at 10:00 UTC in Honolulu.
		foreach ( array(
			'2030-06-09 11:59:59' => array( false, false ),
			'2030-06-09 12:00:00' => array( true, false ),
			'2030-06-10 09:59:59' => array( true, false ),
			'2030-06-10 10:00:00' => array( true, true ),
			'2030-06-11 11:59:59' => array( true, true ),
			'2030-06-11 12:00:00' => array( false, true ),
			'2030-06-12 09:59:59' => array( false, true ),
			'2030-06-12 10:00:00' => array( false, false ),
		) as $moment => $expected ) {
			$time = strtotime( "$moment UTC" );
			$this->assertSame( $expected, array_map( static fn ( int $user_id ): bool => Membership::has( $user_id, $rules, $time ), $people ), $moment );
			$this->assertSame( $expected, array_map( fn ( int $user_id ): bool => array( $id ) === $this->found( $user_id, $time ), $people ), "$moment, from the cache of the question before" );
			$this->assertSame( count( array_filter( $expected ) ), Reach::count( $rules, $time ), $moment );
		}
	}

	public function test_a_change_counts_at_once(): void {
		$sales  = Departments::add( 'Sales' );
		$id     = Notices::add( array( Rule::place( $sales ) ) );
		$person = $this->person();
		$this->assertSame( array(), $this->found( $person ) );
		$assignment = Assignments::add( $person, array( 'department' => $sales ) );
		$this->assertSame( array( $id ), $this->found( $person ) );
		$second = Notices::add( array( Rule::place( $sales, 0, 0, 0, false ) ) );
		$this->assertSame( array( $id, $second ), $this->found( $person ), 'A rule that no content had before.' );
		Assignments_Editor::change( $assignment->id, array( 'last_day' => Assignments::day( -1 ) ) );
		$this->assertSame( array(), $this->found( $person ) );
		$this->assertFalse( Membership::has( $person, Audiences::of( $id ) ) );
	}

	public function test_the_condition_is_answered_from_the_cache(): void {
		$sales  = Departments::add( 'Sales' );
		$person = $this->person( array( 'department' => $sales ) );
		Notices::add( array( Rule::place( $sales ) ) );
		$first  = Contents::terms( $person );
		$before = get_num_queries();
		$this->assertCount( 1, $first );
		$this->assertSame( $first, Contents::terms( $person ) );
		$this->assertSame( $before, get_num_queries() );
	}

	public function test_nothing_is_found_if_the_database_does_not_answer(): void {
		global $wpdb;
		$sales  = Departments::add( 'Sales' );
		$field  = Departments::add( 'Field', $sales );
		$person = $this->person( array( 'department' => $field ) );
		$rules  = array( Rule::place( $sales ) );
		Notices::add( $rules );
		$suppress = $wpdb->suppress_errors();
		foreach ( array(
			'assignments' => '/^\s*SELECT\b.*intrapress_assignments\b/s',
			'tree'        => '/parent AS value/',
			'rules'       => '/kind\.taxonomy/',
		) as $name => $pattern ) {
			Reader::forget();
			Term_Map::forget();
			$break = static fn ( string $query ): string => 1 === preg_match( $pattern, $query ) ? 'SELECT NOTHING FROM' : $query;
			add_filter( 'query', $break );
			$this->assertSame( array(), $this->found( $person ), $name );
			$this->assertInstanceOf( WP_Error::class, Contents::terms( $person ), $name );
			if ( 'rules' !== $name ) {
				$this->assertFalse( Membership::has( $person, $rules ), $name );
				$this->assertInstanceOf( WP_Error::class, Membership::reasons( $person, $rules ), $name );
				$this->assertInstanceOf( WP_Error::class, Reach::count( $rules ), $name );
			}
			remove_filter( 'query', $break );
			$this->assertTrue( Membership::has( $person, $rules ), "$name: an error is not kept." );
			$this->assertCount( 1, $this->found( $person ), "$name: an error is not kept." );
		}
		$wpdb->suppress_errors( $suppress );
	}

	public function test_a_broken_tree_takes_only_the_rules_that_need_it(): void {
		global $wpdb;
		$sales    = Departments::add( 'Sales' );
		$hamburg  = Locations::add();
		$person   = $this->person(
			array(
				'department' => $sales,
				'location'   => $hamburg,
			)
		);
		$suppress = $wpdb->suppress_errors();
		$break    = static fn ( string $query ): string => str_contains( $query, 'parent AS value' ) ? 'SELECT NOTHING FROM' : $query;
		add_filter( 'query', $break );
		$this->assertTrue( Membership::has( $person, array( Rule::place( $sales ), Rule::place( 0, $hamburg ) ) ) );
		$this->assertInstanceOf( WP_Error::class, Membership::reasons( $person, array( Rule::place( $sales ) ) ) );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Membership, condition and reach are asked for random people and all kinds of rules. If one of them is changed alone, this fails.
	 */
	public function test_membership_condition_and_reach_say_the_same(): void {
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$departments = array( Departments::add( 'A' ) );
		foreach ( array( 'B', 'C', 'D', 'E' ) as $index => $name ) {
			$departments[] = Departments::add( $name, 3 === $index ? 0 : $departments[ intdiv( $index, 2 ) ] );
		}
		update_term_meta( $departments[0], Department_Field::Inheritance->key(), false );
		$positions = array( Departments::add_position( 'P' ), Departments::add_position( 'Q' ) );
		$locations = array( Locations::add(), Locations::add(), Locations::add(), Locations::add() );
		$country   = $this->region( array( $locations[2] ) );
		$regions   = array( $country, $this->region( array( $locations[0], $locations[1] ), $country ), $this->region() );
		$people    = array();
		for ( $i = 0; $i < 30; $i++ ) {
			$person = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			for ( $j = 0; $j < $i % 4; $j++ ) {
				$department = array( 0, ...$departments )[ wp_rand( 0, 5 ) ];
				Assignments_Editor::add(
					array(
						'user'       => $person,
						'department' => $department,
						'location'   => array( ...$locations, 0 )[ wp_rand( 0, 0 === $department ? 3 : 4 ) ],
						'position'   => 0 === $department ? 0 : array( 0, ...$positions )[ wp_rand( 0, 2 ) ],
						'first_day'  => Assignments::day( wp_rand( 0, 22 ) - 20 ),
						'last_day'   => 0 === wp_rand( 0, 1 ) ? '' : Assignments::day( wp_rand( 3, 9 ) - 5 * ( $j % 2 ) ),
					)
				);

			}
			$people[] = $person;
		}
		$rules = array( Rule::organization(), Rule::committee( 4 ) );
		foreach ( array( 0, ...$departments ) as $department ) {
			foreach ( array( array( 0, 0 ), ...array_map( static fn ( int $id ): array => array( $id, 0 ), $locations ), ...array_map( static fn ( int $id ): array => array( 0, $id ), $regions ) ) as list( $location, $region ) ) {
				foreach ( array( 0, ...$positions ) as $position ) {
					foreach ( array( true, false ) as $with_sub_departments ) {
						$rule = Rule::place( $department, $location, $region, $position, $with_sub_departments );
						if ( null !== $rule ) {
							$rules[ $rule->key() ] = $rule;
						}
					}
				}
			}
		}
		$this->assertCount( 265, $rules );
		$contents = array();
		foreach ( $rules as $rule ) {
			$id = Notices::add();
			Notices::force( $id, $rule->key() );
			$contents[ $id ] = $rule;
		}
		$reached = array_fill_keys( array_keys( $contents ), 0 );
		$total   = 0;
		foreach ( $people as $person ) {
			$belongs = array_keys( array_filter( $contents, static fn ( Rule $rule ): bool => Membership::has( $person, array( $rule ) ) ) );
			$this->assertSame( $belongs, $this->found( $person ) );
			foreach ( $belongs as $id ) {
				++$reached[ $id ];
			}
			$total += count( $belongs );
		}
		foreach ( $contents as $id => $rule ) {
			$this->assertSame( $reached[ $id ], Reach::count( array( $rule ) ), $rule->key() );
		}
		$this->assertGreaterThan( 100, $total, 'Nothing would be compared.' );
		$some = array_slice( array_values( $rules ), 40, 30 );
		$this->assertSame( count( array_filter( $people, static fn ( int $person ): bool => Membership::has( $person, $some ) ) ), Reach::count( $some ), 'Each person counts once.' );
	}

	public function test_the_number_of_queries_does_not_grow_with_the_rules_and_contents(): void {
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$departments = Departments::add_many();
		$person      = $this->person( array( 'department' => $departments[3] ), array( 'department' => $departments[40] ) );
		$run         = static function () use ( $person ): array {
			wp_set_current_user( $person );
			wp_cache_flush();
			return Query_Count::of( static fn (): array => get_posts( array( 'post_type' => Notices::TYPE ) ) );
		};
		// One of their own, since most is asked for people who wrote something.
		wp_set_current_user( $person );
		Notices::add( array( Rule::place( $departments[0] ) ) );
		$few = $run();
		foreach ( array_slice( $departments, 0, 60 ) as $id ) {
			Notices::add( array( Rule::place( $id ), Rule::place( $id, 0, 0, 0, false ) ) );
		}
		$this->assertSame( array(), Query_Count::grown( $few, $run() ) );
	}

	public function test_who_may_know_how_many_people_an_audience_has(): void {
		$sales   = Departments::add( 'Sales' );
		$it      = Departments::add( 'IT' );
		$hamburg = Locations::add();
		foreach ( range( 1, 23 ) as $number ) {
			$this->person(
				array(
					'department' => $number > 20 ? $it : $sales,
					'location'   => $hamburg,
				)
			);
		}
		$ask = static function ( int $user_id, Rule ...$rules ): string {
			wp_set_current_user( $user_id );
			$reach = Reach::for_user( $user_id, $rules, Capabilities::may_address( Module::News ) );

			return $reach instanceof WP_Error ? $reach->get_error_data()['status'] : $reach->text();
		};

		$editor = Grants::person( 'editor' );
		$this->assertSame( 'Reaches at least 20 people now.', $ask( $editor, Rule::organization() ), 'An editor may write to all but not see who works where.' );
		$this->assertSame( 'Reaches at least 20 people now.', $ask( $editor, Rule::place( $sales ) ) );
		$this->assertSame( 'Reaches fewer than 10 people now, or nobody.', $ask( $editor, Rule::place( $it ) ) );
		$this->assertSame( 'Reaches fewer than 10 people now, or nobody.', $ask( $editor, Rule::place( $it, 0, 0, Departments::add_position() ) ), 'Whether there is anybody is not said.' );
		$this->assertSame( 'Reaches nobody now.', $ask( $editor ), 'No rule tells nothing about people.' );

		$head = Grants::person( 'head_of_department', Scope::department( $sales ) );
		$this->assertSame( 'Reaches 20 people now.', $ask( $head, Rule::place( $sales ) ) );
		$this->assertSame( '403', $ask( $head, Rule::place( $it ) ) );
		$this->assertSame( '403', $ask( $head, Rule::place( $sales ), Rule::place( $it ) ), 'One area without a right is enough.' );
		$this->assertSame( '403', $ask( $head, Rule::place( 0, $hamburg ) ) );
		$this->assertSame( 'Reaches 23 people now.', $ask( Grants::person( 'human_resources' ), Rule::place( $sales ), Rule::place( $it ), Rule::organization() ), 'Who may see them may count them.' );
		$this->assertSame( '403', $ask( Grants::person( 'auditor' ), Rule::organization() ) );
		$this->assertSame( '403', $ask( Grants::person(), Rule::place( $sales ) ) );
		$this->assertSame( '401', $ask( 0, Rule::place( $sales ) ) );

		// Seeing the people of one area is not seeing those of the other, whichever comes last.
		Grants::add( $head, 'editor', Scope::department( $it ) );
		$this->assertSame( 'Reaches at least 20 people now.', $ask( $head, Rule::place( $it ), Rule::place( $sales ) ) );
		$this->assertSame( 'Reaches at least 20 people now.', $ask( $head, Rule::place( $sales ), Rule::place( $it ) ) );

		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		foreach ( array( 'intrapress_grants', 'field.meta_value AS value' ) as $part ) {
			$break = static fn ( string $query ): string => str_contains( $query, $part ) ? 'SELECT NOTHING FROM' : $query;
			Access::forget();
			add_filter( 'query', $break );
			$this->assertSame( '500', $ask( $head, Rule::place( $sales ) ), 'Not knowing is something else than refusing, and no number either.' );
			remove_filter( 'query', $break );
		}
		$wpdb->suppress_errors( $suppress );
	}
}
