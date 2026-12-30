<?php
/**
 * Tests for the core of the permissions.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignment;
use IntraPress\Capabilities;
use IntraPress\Database\Schema;
use IntraPress\Locations\Field;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use IntraPress\Organization\Archive;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Grants as Reader;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Permission;
use IntraPress\Permissions\Publishing;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use IntraPress\Permissions\Source;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_UnitTestCase;

/**
 * Covers who may do what, where, when and why. The rules stand in docs/permissions.md.
 *
 * @covers \IntraPress\Permissions\Access
 * @covers \IntraPress\Permissions\Publishing
 * @covers \IntraPress\Permissions\Scope
 * @covers \IntraPress\Permissions\Roles
 * @covers \IntraPress\Permissions\Role
 * @covers \IntraPress\Capabilities
 */
final class PermissionsTest extends WP_UnitTestCase {

	/**
	 * Every role with its rights in each module, as decided. A change of a role is red until it is changed here and in the document as well.
	 */
	private const RIGHTS = array(
		'editor'             => array(
			'news'       => 'create edit publish delete',
			'info_pages' => 'create edit publish delete',
		),
		'team_lead'          => array(
			'news'        => 'create edit publish delete',
			'info_pages'  => 'create edit publish delete',
			'assignments' => 'read edit',
		),
		'head_of_department' => array(
			'news'        => 'create edit publish approve delete',
			'info_pages'  => 'create edit publish approve delete',
			'assignments' => 'read edit',
			'departments' => 'read edit',
			'grants'      => 'read edit delete',
		),
		'head_of_location'   => array(
			'news'       => 'create edit publish approve delete',
			'info_pages' => 'create edit publish approve delete',
			'locations'  => 'read edit',
			'grants'     => 'read edit delete',
		),
		'human_resources'    => array(
			'assignments' => 'read edit delete',
			'locations'   => 'read',
			'departments' => 'read',
			'positions'   => 'read',
		),
		'committee_chair'    => array(
			'news'       => 'create edit publish approve delete',
			'info_pages' => 'create edit publish approve delete',
		),
		'auditor'            => array(
			'audit_log'   => 'read',
			'locations'   => 'read',
			'departments' => 'read',
			'positions'   => 'read',
		),
		'administrator'      => array(
			'locations'   => 'read create edit publish approve delete manage',
			'departments' => 'read create edit publish approve delete manage',
			'positions'   => 'read create edit publish approve delete manage',
			'assignments' => 'read create edit publish approve delete manage',
			'grants'      => 'read create edit publish approve delete manage',
			'audit_log'   => 'read create edit publish approve delete manage',
			'news'        => 'read create edit publish approve delete manage',
			'info_pages'  => 'read create edit publish approve delete manage',
		),
		'employee'           => array(
			'assignments' => 'read',
			'grants'      => 'read',
		),
	);

	/**
	 * What a role allows in the area that comes with it, and only there.
	 */
	private const NAME_RIGHTS = array(
		'human_resources' => array(
			'news'       => 'create edit publish approve delete',
			'info_pages' => 'create edit publish approve delete',
		),
	);

	/**
	 * Every role that may grant others, with those roles.
	 */
	private const GRANTS = array(
		'head_of_department' => array( 'editor', 'team_lead' ),
		'head_of_location'   => array( 'editor' ),
		'administrator'      => array( 'editor', 'team_lead', 'head_of_department', 'head_of_location', 'human_resources', 'auditor', 'administrator' ),
	);

	/**
	 * Department with its ID.
	 *
	 * @var int
	 */
	private int $sales;

	/**
	 * Location with its ID.
	 *
	 * @var int
	 */
	private int $hamburg;

	public function set_up(): void {
		parent::set_up();
		$this->sales   = Departments::add( 'Sales' );
		$this->hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
	}

	/**
	 * Stores a grant without any check, as an older or newer version or somebody in the database could have done.
	 *
	 * @param int                  $user_id ID of the person.
	 * @param array<string, mixed> $row     Columns.
	 */
	private static function store( int $user_id, array $row ): void {
		$GLOBALS['wpdb']->insert(
			Schema::table( 'grants' ),
			array( 'user_id' => $user_id ) + $row + array(
				'role'      => Roles::ADMINISTRATOR,
				'scope'     => 'organization',
				'first_day' => '2020-01-01',
				'starts_at' => '2020-01-01 00:00:00',
			)
		);
		Reader::forget();
	}

	/**
	 * Returns the capabilities of the plugin.
	 *
	 * @return array<string, string>
	 */
	private static function capabilities(): array {
		return ( new \ReflectionClass( Capabilities::class ) )->getConstants( \ReflectionClassConstant::IS_PUBLIC );
	}

	/**
	 * Returns the keys of the roles somebody has now.
	 *
	 * @param int      $user_id ID of the person.
	 * @param int|null $time    Time, or null for now.
	 * @return string[]
	 */
	private static function roles( int $user_id, ?int $time = null ): array {
		return array_map( static fn ( Permission $permission ): string => $permission->role->key, Access::permissions( $user_id, $time ) );
	}

	public function test_each_role_has_the_rights_that_were_decided(): void {
		$found = array( array(), array() );
		foreach ( Roles::all() as $key => $role ) {
			$this->assertSame( $key, $role->key );
			$this->assertNotSame( $key, $role->label(), 'A name for people.' );
			foreach ( Module::cases() as $module ) {
				foreach ( array_filter( array( Scope::organization(), $role->name ) ) as $index => $area ) {
					$rights = array_filter( Right::cases(), static fn ( Right $right ): bool => $role->allows( $module, $right, $area ) );
					if ( array() !== $rights ) {
						$found[ $index ][ $key ][ $module->value ] = implode( ' ', array_column( $rights, 'value' ) );
					}
				}
			}
		}
		$this->assertEquals( array( self::RIGHTS, self::NAME_RIGHTS ), $found );
		$this->assertEquals( array( 'human_resources' => Scope::human_resources() ), array_filter( array_map( static fn ( Role $role ): ?Scope => $role->name, Roles::all() ) ) );
		$this->assertEquals( self::GRANTS, array_filter( array_map( static fn ( Role $role ): array => $role->grants, Roles::all() ) ) );
		$this->assertSame( 'x', Roles::label( 'x' ), 'A role of another version.' );
	}

	public function test_the_document_names_every_role_right_module_and_area(): void {
		$document = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/permissions.md' );
		foreach ( array( Right::cases(), Module::cases(), array_filter( Scope_Type::cases(), static fn ( Scope_Type $type ): bool => Scope_Type::Person !== $type ) ) as $cases ) {
			foreach ( $cases as $case ) {
				$this->assertStringContainsString( "`$case->value`", $document );
			}
		}
		foreach ( Roles::all() as $role ) {
			if ( array() !== $role->scopes ) {
				$grants = Roles::ADMINISTRATOR === $role->key ? 'All but Committee Chair' : implode( ', ', array_map( array( Roles::class, 'label' ), $role->grants ) );
				$this->assertMatchesRegularExpression( '/^\\| ' . $role->label() . " \\| `$role->key` \\|.*\\| " . ( '' === $grants ? '–' : $grants ) . ' \\|$/mu', $document );
			}
		}
	}

	public function test_nobody_has_a_right_without_a_grant(): void {
		$location   = array( 'read_post', 'edit_post', 'delete_post', 'publish_post' );
		$region     = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
		$department = array( 'edit_term', 'delete_term' );
		$people     = array( 0 );
		foreach ( array( '', ...array_keys( wp_roles()->roles ) ) as $role ) {
			$people[ "WordPress: $role" ] = self::factory()->user->create( array( 'role' => $role ) );
		}
		$this->assertCount( 35, self::capabilities() );
		foreach ( $people as $name => $user_id ) {
			// That one is a right in WordPress.
			$this->assertSame( user_can( $user_id, 'manage_options' ), user_can( $user_id, Capabilities::BECOME_ADMINISTRATOR ) );
			foreach ( array_diff( self::capabilities(), array( Capabilities::BECOME_ADMINISTRATOR ) ) as $capability ) {
				$this->assertFalse( user_can( $user_id, $capability ), "$name, $capability" );
			}
			foreach ( $location as $capability ) {
				$this->assertFalse( user_can( $user_id, $capability, $this->hamburg ), "$name, $capability" );
			}
			foreach ( array( ...$department, 'assign_term' ) as $capability ) {
				$this->assertFalse( user_can( $user_id, $capability, $region ), "$name, $capability" );
			}
			foreach ( $department as $capability ) {
				$this->assertFalse( user_can( $user_id, $capability, $this->sales ), "$name, $capability" );
			}
		}
	}

	public function test_an_administrator_has_every_right_outside_of_the_protected_areas(): void {
		$admin  = Grants::person( Roles::ADMINISTRATOR );
		$region = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
		foreach ( self::capabilities() as $capability ) {
			$is_other = in_array( $capability, array( Capabilities::PUBLISH_NEWS, Capabilities::APPROVE_NEWS, Capabilities::PUBLISH_INFO_PAGES, Capabilities::APPROVE_INFO_PAGES, Capabilities::BECOME_ADMINISTRATOR ), true );
			$this->assertSame( ! $is_other, user_can( $admin, $capability ), "$capability. Contents need a sender and audiences, and the last one is a right in WordPress." );
		}
		foreach ( array( 'read_post', 'edit_post', 'delete_post', 'publish_post' ) as $capability ) {
			$this->assertTrue( user_can( $admin, $capability, $this->hamburg ), $capability );
		}
		foreach ( array( $region, $this->sales, Departments::add_position() ) as $term_id ) {
			$this->assertTrue( user_can( $admin, 'edit_term', $term_id ) );
			$this->assertTrue( user_can( $admin, 'delete_term', $term_id ) );
		}
		$this->assertTrue( user_can( $admin, 'assign_term', $region ) );
		$this->assertFalse( user_can( $admin, 'assign_term', $this->sales ), 'There is nothing to assign it to.' );

		$this->assertFalse( Access::may( $admin, Module::News, Right::Read, array( Scope::committee( 5 ) ) ) );
		$this->assertFalse( user_can( $admin, Capabilities::PUBLISH_NEWS, Scope::organization(), array( Scope::committee( 5 ) ) ) );
	}

	/**
	 * Returns each kind of area with the areas it reaches.
	 *
	 * @return array<string, array{Scope, string[]}>
	 */
	public function data_areas(): array {
		return array(
			'organization'    => array( Scope::organization(), array( 'organization', 'location 1', 'location 2', 'department 1', 'department 2', 'team 1/1', 'team 1/2', 'team 2/1', 'human resources', 'person 1' ) ),
			'location'        => array( Scope::location( 1 ), array( 'location 1', 'team 1/1', 'team 2/1' ) ),
			'department'      => array( Scope::department( 1 ), array( 'department 1', 'team 1/1', 'team 1/2' ) ),
			'team'            => array( Scope::team( 1, 1 ), array( 'team 1/1' ) ),
			'committee'       => array( Scope::committee( 1 ), array( 'committee 1' ) ),
			'human resources' => array( Scope::human_resources(), array( 'human resources' ) ),
			'person'          => array( Scope::person( 1 ), array( 'person 1' ) ),
		);
	}

	/**
	 * An area reaches itself and what is smaller. IDs are the same on purpose: a committee 1 is no department 1.
	 *
	 * @dataProvider data_areas
	 *
	 * @param Scope    $area    Area.
	 * @param string[] $reached Names of the areas it reaches.
	 */
	public function test_an_area_reaches_itself_and_what_is_smaller( Scope $area, array $reached ): void {
		$others = array(
			'organization'    => Scope::organization(),
			'location 1'      => Scope::location( 1 ),
			'location 2'      => Scope::location( 2 ),
			'department 1'    => Scope::department( 1 ),
			'department 2'    => Scope::department( 2 ),
			'team 1/1'        => Scope::team( 1, 1 ),
			'team 1/2'        => Scope::team( 1, 2 ),
			'team 2/1'        => Scope::team( 2, 1 ),
			'committee 1'     => Scope::committee( 1 ),
			'committee 2'     => Scope::committee( 2 ),
			'human resources' => Scope::human_resources(),
			'person 1'        => Scope::person( 1 ),
		);
		$this->assertSame( $reached, array_keys( array_filter( $others, array( $area, 'covers' ) ) ) );
	}

	public function test_a_right_holds_in_its_area_only(): void {
		$munich  = Locations::add();
		$service = Departments::add( 'Service' );
		$here    = Assignment::make( self::values( $this->sales, $this->hamburg ) );
		$there   = Assignment::make( self::values( $this->sales, $munich ) );
		$else    = Assignment::make( self::values( $service, $this->hamburg ) );
		$all     = Assignment::make( self::values( $this->sales, 0 ) );
		$main    = Assignment::make( self::values( 0, $this->hamburg ) );
		$edits   = static fn ( int $user_id ): array => array_map( static fn ( Assignment $it ): bool => user_can( $user_id, Capabilities::EDIT_ASSIGNMENTS, $it ), array( $here, $there, $else, $all, $main ) );

		$this->assertSame( array( true, false, false, false, false ), $edits( Grants::person( 'team_lead', Scope::team( $this->sales, $this->hamburg ) ) ) );
		$this->assertSame( array( true, true, false, true, false ), $edits( Grants::person( 'team_lead', Scope::department( $this->sales ) ) ) );
		$this->assertSame( array( false, false, false, false, false ), $edits( Grants::person( 'head_of_location', Scope::location( $this->hamburg ) ) ), 'A role without that right.' );
		$this->assertSame( array( true, true, true, true, true ), $edits( Grants::person( 'human_resources' ) ) );

		$lead = Grants::person( 'team_lead', Scope::team( $this->sales, $this->hamburg ) );
		$this->assertFalse( user_can( $lead, Capabilities::EDIT_ASSIGNMENTS ), 'Not for the whole organization.' );
		$this->assertFalse( user_can( $lead, Capabilities::EDIT_ASSIGNMENTS, 1 ), 'Not for all of a person.' );
		$this->assertFalse( user_can( $lead, Capabilities::DELETE_ASSIGNMENTS, $here ) );
	}

	/**
	 * Returns values of an assignment.
	 *
	 * @param int $department ID of the department.
	 * @param int $location   ID of the location.
	 * @return array<string, mixed>
	 */
	private static function values( int $department, int $location ): array {
		return array(
			'user'       => 1,
			'department' => $department,
			'location'   => $location,
			'position'   => 0,
			'main_task'  => false,
			'first_day'  => '2020-01-01',
			'last_day'   => '',
		);
	}

	public function test_the_questions_of_wordpress_are_about_the_object(): void {
		$munich   = Locations::add();
		$head     = Grants::person( 'head_of_location', Scope::location( $this->hamburg ) );
		$revision = wp_save_post_revision( $this->hamburg );
		foreach ( array( 'read_post', 'edit_post' ) as $capability ) {
			$this->assertTrue( user_can( $head, $capability, $this->hamburg ), $capability );
			$this->assertTrue( user_can( $head, $capability, get_post( $this->hamburg ) ), $capability );
			$this->assertTrue( user_can( $head, $capability, $revision ), "$capability of a revision" );
			$this->assertFalse( user_can( $head, $capability, $munich ), $capability );
		}
		$this->assertTrue( user_can( $head, 'edit_post_meta', $this->hamburg, Field::Country->key() ) );
		$this->assertFalse( user_can( $head, 'edit_post_meta', $munich, Field::Country->key() ) );
		$this->assertFalse( user_can( $head, 'delete_post', $this->hamburg ) );
		$this->assertFalse( user_can( $head, 'publish_post', $this->hamburg ), 'The status is about the whole organization.' );
		$this->assertFalse( user_can( $head, 'edit_post', self::factory()->post->create() ), 'A post of the blog.' );
		foreach ( array( 'edit_posts', 'create_posts', 'delete_posts' ) as $capability ) {
			$this->assertFalse( user_can( $head, get_post_type_object( Post_Type::NAME )->cap->$capability ), $capability );
		}

		$service = Departments::add( 'Service' );
		$head    = Grants::person( 'head_of_department', Scope::department( $this->sales ) );
		$this->assertTrue( user_can( $head, 'edit_term', $this->sales ) );
		$this->assertTrue( user_can( $head, Capabilities::EDIT_DEPARTMENTS, get_term( $this->sales ) ) );
		foreach ( array( '_intrapress_locations', Archive::KEY ) as $key ) {
			$this->assertTrue( user_can( $head, 'edit_term_meta', $this->sales, $key ), $key );
			$this->assertFalse( user_can( $head, 'edit_term_meta', $service, $key ), $key );
		}
		$this->assertFalse( user_can( $head, 'edit_term_meta', $this->sales, '_intrapress_inheritance' ), 'It moves the rights of others.' );
		$this->assertFalse( user_can( $head, Capabilities::MANAGE_DEPARTMENTS, $this->sales ) );
		$this->assertFalse( user_can( $head, 'edit_term', $service ) );
		$this->assertFalse( user_can( $head, 'delete_term', $this->sales ) );
		$this->assertFalse( user_can( $head, Capabilities::EDIT_DEPARTMENTS ) );
		$this->assertFalse( user_can( Grants::person( 'head_of_department', Scope::team( $this->sales, $this->hamburg ) ), 'edit_term', $this->sales ), 'The department is more than the team.' );
	}

	/**
	 * WordPress asks `assign_term` with the right to edit locations and the ID of a region.
	 */
	public function test_a_term_with_the_id_of_a_location_opens_nothing(): void {
		$head = Grants::person( 'head_of_location', Scope::location( $this->hamburg ) );
		do {
			$region = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
		} while ( null !== get_post( $region ) );
		$GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->posts,
			array(
				'ID'                    => $region,
				'post_type'             => Post_Type::NAME,
				'post_status'           => 'publish',
				'post_content'          => '',
				'post_title'            => 'Same ID',
				'post_excerpt'          => '',
				'to_ping'               => '',
				'pinged'                => '',
				'post_content_filtered' => '',
			)
		);
		clean_post_cache( $region );
		self::store(
			$head,
			array(
				'role'        => 'head_of_location',
				'scope'       => 'location',
				'location_id' => $region,
			)
		);
		$this->assertTrue( user_can( $head, 'edit_post', $region ) );
		$this->assertFalse( user_can( $head, 'assign_term', $region ) );
		$this->assertFalse( user_can( $head, Capabilities::EDIT_LOCATIONS, $region ) );
		$this->assertTrue( user_can( $head, Capabilities::EDIT_LOCATIONS, Scope::location( $region ) ), 'Whoever says what it is gets an answer.' );
	}

	/**
	 * Objects of WordPress of different kinds share their numbers. Everybody may read their own assignments, and nothing but the number of
	 * the person says that they are their own.
	 */
	public function test_an_object_with_the_id_of_a_person_is_not_that_person(): void {
		$person        = Grants::person();
		$term          = clone get_term( $this->sales );
		$term->term_id = $person;
		$post          = clone get_post( $this->hamburg );
		$post->ID      = $person;
		$this->assertTrue( user_can( $person, Capabilities::READ_ASSIGNMENTS, $person ) );
		$this->assertFalse( user_can( $person, Capabilities::READ_ASSIGNMENTS, $term ) );
		$this->assertFalse( user_can( $person, Capabilities::READ_ASSIGNMENTS, $post ) );

		$head = Grants::person( 'head_of_department', Scope::department( $this->sales ) );
		$this->assertTrue( user_can( $head, Capabilities::EDIT_DEPARTMENTS, get_term( $this->sales ) ) );
		$post->ID = $this->sales;
		$this->assertFalse( user_can( $head, Capabilities::EDIT_DEPARTMENTS, $post ) );
	}

	/**
	 * Returns values that are nothing the plugin knows.
	 *
	 * @return array<string, array{mixed}>
	 */
	public function data_unknown_objects(): array {
		return array(
			'null'        => array( null ),
			'zero'        => array( 0 ),
			'negative'    => array( -1 ),
			'text'        => array( 'x' ),
			'list'        => array( array( 1 ) ),
			'object'      => array( new \stdClass() ),
			'gone'        => array( 987654 ),
			'huge number' => array( '99999999999999999999' ),
		);
	}

	/**
	 * Holds that somebody with rights in one area only gets none from a question that makes no sense.
	 *
	 * @dataProvider data_unknown_objects
	 *
	 * @param mixed $about Value.
	 */
	public function test_what_is_not_known_is_about_the_whole_organization( mixed $about ): void {
		$user_id = Grants::person( 'team_lead', Scope::department( $this->sales ) );
		Grants::add( $user_id, 'head_of_location', Scope::location( $this->hamburg ) );
		Grants::add( $user_id, 'head_of_department', Scope::department( $this->sales ) );
		// Another post of a loop must not be taken for it.
		$GLOBALS['post'] = get_post( $this->hamburg ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in a loop.
		foreach ( self::capabilities() as $capability ) {
			// These ask whether there is any area, whatever comes with the question.
			$is_somewhere = str_contains( $capability, '_some_' );
			$this->assertSame( $is_somewhere, user_can( $user_id, $capability, $about ), $capability );
		}
		unset( $GLOBALS['post'] );
		$this->assertTrue( user_can( Grants::person( Roles::ADMINISTRATOR ), Capabilities::EDIT_ASSIGNMENTS, $about ) );
	}

	public function test_a_grant_begins_and_ends_by_its_days(): void {
		update_option( 'timezone_string', 'Europe/Berlin' );
		$tokyo   = Locations::add( array( Field::Time_Zone->value => 'Asia/Tokyo' ) );
		$user_id = Grants::person();
		Grants::add( $user_id, 'auditor', null, '2027-07-01', '2027-07-31' );
		Grants::add( $user_id, 'head_of_location', Scope::location( $tokyo ), '2027-07-01', '2027-07-31' );
		$at = static fn ( string $time ): array => array_values( array_diff( self::roles( $user_id, (int) strtotime( $time ) ), array( Roles::EMPLOYEE ) ) );

		$this->assertSame( array(), $at( '2027-06-30 16:59:59 Asia/Tokyo' ) );
		$this->assertSame( array( 'head_of_location' ), $at( '2027-07-01 00:00:00 Asia/Tokyo' ), 'By the clock at the location.' );
		$this->assertSame( array( 'head_of_location' ), $at( '2027-06-30 23:59:59 Europe/Berlin' ) );
		$this->assertSame( array( 'head_of_location', 'auditor' ), $at( '2027-07-01 00:00:00 Europe/Berlin' ), 'And without a location by that of the site.' );
		$this->assertSame( array( 'head_of_location', 'auditor' ), $at( '2027-07-31 23:59:59 Asia/Tokyo' ), 'The last day counts.' );
		$this->assertSame( array( 'auditor' ), $at( '2027-08-01 00:00:00 Asia/Tokyo' ) );
		$this->assertSame( array(), $at( '2027-08-01 00:00:00 Europe/Berlin' ) );

		$this->assertTrue( Access::may( $user_id, Module::Audit_Log, Right::Read, array( Scope::organization() ), (int) strtotime( '2027-07-15' ) ) );
		$this->assertFalse( user_can( $user_id, Capabilities::READ_AUDIT_LOG ), 'It has not begun.' );
		Grants::add( $user_id, 'auditor', null, '2020-01-01', '2020-12-31' );
		$this->assertFalse( user_can( $user_id, Capabilities::READ_AUDIT_LOG ), 'It is over.' );
		Grants::add( $user_id, 'auditor', null, Assignments::day( 0 ), Assignments::day( 0 ) );
		$this->assertTrue( user_can( $user_id, Capabilities::READ_AUDIT_LOG ), 'Today only.' );
	}

	public function test_permissions_add_up(): void {
		$user_id = Grants::person( 'auditor' );
		$all     = static fn (): array => array_keys( array_filter( array_combine( self::capabilities(), self::capabilities() ), static fn ( string $capability ): bool => user_can( $user_id, $capability ) ) );
		$first   = $all();
		$second  = Grants::add( $user_id, 'human_resources' );
		$both    = $all();
		$this->assertSame( array(), array_diff( $first, $both ), 'A second role takes nothing away.' );
		$this->assertContains( Capabilities::EDIT_ASSIGNMENTS, $both );
		$this->assertContains( Capabilities::READ_AUDIT_LOG, $both );

		\IntraPress\Permissions\Editor::delete( $second->id );
		$this->assertSame( $first, $all() );
	}

	public function test_nobody_without_a_role_in_wordpress_has_a_right(): void {
		Grants::administrator();
		$user_id = Grants::person( Roles::ADMINISTRATOR );
		$this->assertTrue( user_can( $user_id, Capabilities::READ_AUDIT_LOG ) );

		( new \WP_User( $user_id ) )->set_role( '' );
		$this->assertSame( array(), Access::permissions( $user_id ) );
		$this->assertFalse( user_can( $user_id, Capabilities::READ_AUDIT_LOG ) );
		$this->assertFalse( user_can( $user_id, Capabilities::READ_ASSIGNMENTS, $user_id ), 'Not their own either.' );

		( new \WP_User( $user_id ) )->set_role( 'subscriber' );
		$this->assertTrue( user_can( $user_id, Capabilities::READ_AUDIT_LOG ), 'The grant was not lost.' );
	}

	public function test_everybody_may_read_their_own_assignments_and_only_those(): void {
		$user_id = Grants::person();
		$own     = Assignments::add( $user_id, array( 'department' => $this->sales ) );
		$other   = Assignments::add( 1, array( 'department' => $this->sales ) );
		$this->assertTrue( user_can( $user_id, Capabilities::READ_ASSIGNMENTS, $user_id ) );
		$this->assertTrue( user_can( $user_id, Capabilities::READ_ASSIGNMENTS, $own ) );
		$this->assertFalse( user_can( $user_id, Capabilities::READ_ASSIGNMENTS, 1 ) );
		$this->assertFalse( user_can( $user_id, Capabilities::READ_ASSIGNMENTS, $other ) );
		$this->assertFalse( user_can( $user_id, Capabilities::EDIT_ASSIGNMENTS, $user_id ) );
		$this->assertFalse( user_can( $user_id, Capabilities::DELETE_ASSIGNMENTS, $own ) );
	}

	public function test_the_answer_is_no_if_the_database_does_not_answer(): void {
		$user_id = Grants::administrator();
		if ( is_multisite() ) {
			grant_super_admin( $user_id );
		}
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		Reader::forget();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$answers = array( Access::permissions( $user_id ), Access::reasons( $user_id, Module::Audit_Log, Right::Read, array( Scope::organization() ) ), Publishing::parts( $user_id, Module::News, Right::Publish, Scope::organization(), array( Scope::organization() ) ) );
		$may     = array( user_can( $user_id, Capabilities::READ_AUDIT_LOG ), user_can( $user_id, Capabilities::READ_ASSIGNMENTS, $user_id ), user_can( $user_id, Capabilities::PUBLISH_NEWS, Scope::organization(), array( Scope::organization() ) ) );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$GLOBALS['wpdb']->suppress_errors( $suppress );

		foreach ( $answers as $answer ) {
			$this->assertInstanceOf( WP_Error::class, $answer );
		}
		$this->assertSame( array( false, false, false ), $may );
		$this->assertTrue( user_can( $user_id, Capabilities::READ_AUDIT_LOG ), 'The error was not kept.' );
	}

	public function test_a_site_without_the_table_gives_nobody_a_right(): void {
		$user_id = Grants::administrator();
		update_option( Options::DB_VERSION, Schema::SINCE_GRANTS - 1 );
		$this->assertSame( array(), Access::permissions( $user_id ) );
		$this->assertFalse( user_can( $user_id, Capabilities::READ_AUDIT_LOG ) );
	}

	public function test_only_the_roles_of_a_committee_reach_into_it(): void {
		$chair = Grants::person();
		self::store(
			$chair,
			array(
				'role'     => 'committee_chair',
				'scope'    => 'committee',
				'scope_id' => 5,
			)
		);
		$may = static fn ( int $user_id, Scope $area ): bool => Access::may( $user_id, Module::News, Right::Approve, array( $area ) );
		$this->assertTrue( $may( $chair, Scope::committee( 5 ) ) );
		$this->assertFalse( $may( $chair, Scope::committee( 6 ) ) );
		$this->assertFalse( $may( $chair, Scope::department( 5 ) ) );
		$this->assertFalse( $may( $chair, Scope::organization() ) );

		$admin = Grants::administrator();
		$head  = Grants::person( 'head_of_department', Scope::department( $this->sales ) );
		if ( is_multisite() ) {
			grant_super_admin( $admin );
		}
		$this->assertFalse( $may( $admin, Scope::committee( 5 ) ) );
		$this->assertFalse( $may( $head, Scope::committee( $this->sales ) ), 'The same ID.' );
		$this->assertSame( array( 'do_not_allow' ), map_meta_cap( Capabilities::PUBLISH_NEWS, $admin, Scope::committee( 5 ), array( Scope::committee( 5 ) ) ), 'What stops a super admin as well.' );
	}

	public function test_a_grant_this_version_does_not_understand_gives_nothing(): void {
		$user_id = Grants::person();
		foreach ( array(
			array( 'role' => 'invented' ),
			array( 'role' => '' ),
			array( 'scope' => 'region' ),
			array( 'scope' => 'project_group' ),
			array( 'scope' => 'person' ),
			array( 'scope' => 'human_resources' ),
			array(
				'role'  => 'human_resources',
				'scope' => 'human_resources',
			),
			array( 'scope_id' => 3 ),
			array( 'scope' => 'location' ),
			array(
				'scope'       => 'location',
				'location_id' => $this->hamburg,
			),
			array(
				'role'     => 'human_resources',
				'scope'    => 'department',
				'scope_id' => $this->sales,
			),
			array(
				'role'     => 'team_lead',
				'scope'    => 'team',
				'scope_id' => $this->sales,
			),
			array( 'role' => Roles::EMPLOYEE ),
		) as $index => $row ) {
			self::store( $user_id, $row + array( 'starts_at' => gmdate( 'Y-m-d H:i:s', 1577836800 + $index ) ) );
		}
		$this->assertCount( 13, Reader::of( $user_id ), 'They are there and can be shown.' );
		$this->assertCount( 8, array_filter( Reader::of( $user_id ), static fn ( Grant $grant ): bool => null === $grant->scope ), 'Areas that are none, or that nobody can be granted.' );
		$this->assertSame( array( Roles::EMPLOYEE ), self::roles( $user_id ) );
	}

	public function test_the_answer_says_why(): void {
		$admin = Grants::administrator();
		wp_set_current_user( $admin );
		$user_id = Grants::person();
		$grant   = Grants::add( $user_id, 'head_of_department', Scope::department( $this->sales ), '2020-01-01', '2199-12-31' );
		Grants::add( $user_id, 'team_lead', Scope::team( $this->sales, $this->hamburg ) );
		Grants::add( $user_id, 'auditor' );

		$reasons = Access::reasons( $user_id, Module::Assignments, Right::Edit, array( Scope::team( $this->sales, $this->hamburg ) ) );
		$this->assertSame( array( 'head_of_department', 'team_lead' ), array_map( static fn ( Permission $reason ): string => $reason->role->key, $reasons ), 'Every role that is enough, and no other.' );
		$this->assertEquals( Scope::department( $this->sales ), $reasons[0]->scope );
		$this->assertSame( Source::Grant, $reasons[0]->source );
		$this->assertEquals( $grant, $reasons[0]->grant );
		$this->assertSame( array( '2020-01-01', '2199-12-31', $admin ), array( $reasons[0]->grant->first_day, $reasons[0]->grant->last_day, $reasons[0]->grant->granted_by ) );

		$own = Access::reasons( $user_id, Module::Assignments, Right::Read, array( Scope::person( $user_id ) ) );
		$this->assertSame( array( Source::Own_Data, null ), array( $own[0]->source, $own[0]->grant ) );
		$this->assertSame( array(), Access::reasons( $user_id, Module::Positions, Right::Manage, array( Scope::organization() ) ) );
		$this->assertSame( array(), Access::reasons( $user_id, Module::Assignments, Right::Edit, array() ), 'A question about nothing.' );
	}

	/**
	 * Needs a network.
	 *
	 * @group ms-required
	 */
	public function test_a_super_admin_is_administrator_of_each_site(): void {
		$user_id = self::factory()->user->create( array( 'role' => '' ) );
		grant_super_admin( $user_id );
		$reasons = Access::reasons( $user_id, Module::Audit_Log, Right::Read, array( Scope::organization() ) );
		$this->assertSame( array( Source::Super_Admin, Roles::ADMINISTRATOR ), array( $reasons[0]->source, $reasons[0]->role->key ) );
		$this->assertTrue( user_can( $user_id, Capabilities::MANAGE_DEPARTMENTS ) );

		$other = self::factory()->blog->create();
		$admin = Grants::administrator();
		switch_to_blog( $other );
		\IntraPress\Database\Installer::maybe_upgrade();
		$answers = array( user_can( $user_id, Capabilities::READ_AUDIT_LOG ), user_can( $admin, Capabilities::READ_AUDIT_LOG ) );
		restore_current_blog();
		$this->assertSame( array( true, false ), $answers, 'A grant is for its site.' );
	}

	/**
	 * On a single site WordPress calls everybody a super admin who may delete users.
	 *
	 * @group ms-excluded
	 */
	public function test_there_is_no_super_admin_without_a_network(): void {
		$user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		$this->assertTrue( is_super_admin( $user_id ) );
		$this->assertFalse( user_can( $user_id, Capabilities::READ_AUDIT_LOG ) );
	}

	public function test_whoever_publishes_needs_the_right_for_the_sender_and_every_audience(): void {
		$munich  = Locations::add();
		$team    = Scope::team( $this->sales, $this->hamburg );
		$here    = Scope::location( $this->hamburg );
		$there   = Scope::location( $munich );
		$all     = Scope::organization();
		$sales   = Scope::department( $this->sales );
		$editor  = Grants::person( 'editor', $here );
		$both    = Grants::person( 'editor', $here );
		$central = Grants::person( 'editor' );
		Grants::add( $both, 'editor', $there );
		$may = static fn ( int $user_id, mixed ...$arguments ): bool => user_can( $user_id, Capabilities::PUBLISH_NEWS, ...$arguments );

		$this->assertTrue( $may( $editor, $here, array( $here ) ) );
		$this->assertTrue( $may( $editor, $here, array( $here, $team ) ) );
		$this->assertFalse( $may( $editor, $here, array( $all ) ), 'The sender alone is not enough.' );
		$this->assertFalse( $may( $editor, $all, array( $here ) ), 'Nor is the audience.' );
		$this->assertFalse( $may( $editor, $here, array( $here, $there ) ), 'Every audience counts.' );
		$this->assertFalse( $may( $editor, $here, array( $sales ) ) );
		$this->assertTrue( $may( $both, $here, array( $here, $there ) ) );
		$this->assertTrue( $may( $central, $all, array( $all ) ) );
		$this->assertTrue( $may( $central, $here, array( $sales ) ) );

		$chair = Grants::person();
		self::store(
			$chair,
			array(
				'role'     => 'committee_chair',
				'scope'    => 'committee',
				'scope_id' => 5,
			)
		);
		$this->assertTrue( $may( $chair, Scope::committee( 5 ), array( Scope::committee( 5 ) ) ) );

		foreach ( array( array(), array( $all ), array( $all, array() ), array( $all, $all ), array( $all, null ), array( null, array( $all ) ), array( 1, array( $all ) ), array( $all, array( $all, 'x' ) ), array( $all, array( 'x' ) ) ) as $arguments ) {
			$this->assertFalse( $may( $central, ...$arguments ), 'Sender, audience or an answer is missing: ' . wp_json_encode( $arguments ) );
		}
		$this->assertFalse( user_can( $editor, Capabilities::APPROVE_NEWS, $here, array( $here ) ), 'An editor does not approve.' );
		$this->assertTrue( user_can( Grants::person( 'head_of_location', $here ), Capabilities::APPROVE_NEWS, $here, array( $here ) ) );

		$parts = Publishing::parts( $editor, Module::News, Right::Publish, $here, array( $here, $there ) );
		$this->assertSame( array( true, false, false ), array_column( $parts, 'is_sender' ) );
		$this->assertSame( array( 1, 1, 0 ), array_map( 'count', array_column( $parts, 'reasons' ) ), 'What is missing can be said.' );
	}

	/**
	 * The one exception. It is about whom somebody writes to, never about in whose name.
	 */
	public function test_human_resources_and_committees_write_to_everybody_in_their_own_name_only(): void {
		$sales  = Scope::department( $this->sales );
		$here   = Scope::location( $this->hamburg );
		$all    = Scope::organization();
		$name   = Scope::human_resources();
		$people = Grants::person( 'human_resources' );
		$chair  = Grants::person();
		self::store(
			$chair,
			array(
				'role'     => 'committee_chair',
				'scope'    => 'committee',
				'scope_id' => 5,
			)
		);
		foreach ( array( Capabilities::PUBLISH_NEWS, Capabilities::APPROVE_NEWS ) as $capability ) {
			$may = static fn ( int $user_id, Scope $sender, Scope ...$audiences ): bool => user_can( $user_id, $capability, $sender, $audiences );
			foreach ( array(
				array( $people, $name ),
				array( $chair, Scope::committee( 5 ) ),
			) as list( $writer, $own ) ) {
				$this->assertTrue( $may( $writer, $own, $all ) );
				$this->assertTrue( $may( $writer, $own, $sales, $here ) );
				$this->assertFalse( $may( $writer, $own ), 'For nobody is no way to publish.' );
				foreach ( array( $all, $sales, $here, Scope::team( $this->sales, $this->hamburg ), Scope::committee( 6 ) ) as $other ) {
					$this->assertFalse( $may( $writer, $other, $other ), 'No rights in the name of others.' );
				}
				$this->assertFalse( $may( $writer, $own, $all, Scope::committee( 6 ) ), 'Nobody gets into a committee that way.' );
			}
			$this->assertTrue( $may( $chair, Scope::committee( 5 ), $all, Scope::committee( 5 ) ) );
			$this->assertFalse( $may( $people, $name, Scope::committee( 5 ) ) );
			$this->assertFalse( $may( $people, Scope::committee( 5 ), $all ) );
			$this->assertFalse( $may( $chair, $name, $all ) );
			$admin = Grants::administrator();
			$this->assertTrue( $may( $admin, $name, $all ), 'Whoever has every right has this one too.' );
			$this->assertFalse( $may( $admin, $name, Scope::committee( 5 ) ) );
			foreach ( array( 'head_of_location' => $here, 'head_of_department' => $sales ) as $role => $area ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
				$this->assertFalse( $may( Grants::person( $role, $area ), $name, $area ), 'Not even to their own people.' );
			}
			$this->assertFalse( $may( Grants::person( 'auditor' ), $name, $all ) );
		}

		// In the whole organization the role has none, or it would open what all others write.
		$this->assertEquals( array_fill_keys( array( 'create', 'edit', 'publish', 'approve', 'delete' ), array( $name ) ), Access::rights( $people, Module::News ) );
		$this->assertTrue( user_can( $people, Capabilities::PUBLISH_SOME_NEWS ) );
		foreach ( Right::cases() as $right ) {
			$this->assertSame( ! in_array( $right, array( Right::Read, Right::Manage ), true ), Access::may( $people, Module::News, $right, array( $name ) ), $right->value );
			$this->assertFalse( Access::may( $people, Module::News, $right, array( $all ) ), $right->value );
		}
		$reason = Access::reasons( $people, Module::News, Right::Publish, array( $name ) );
		$this->assertCount( 1, $reason );
		$this->assertEquals( array( 'human_resources', $name, Source::Grant, $all ), array( $reason[0]->role->key, $reason[0]->scope, $reason[0]->source, $reason[0]->grant->scope ), 'It says from which grant it comes.' );
		$parts = Publishing::parts( $people, Module::News, Right::Publish, $name, array( $sales, $all, Scope::committee( 5 ) ) );
		$this->assertEquals( array( array( true, $name, 1 ), array( false, Scope::committee( 5 ), 0 ) ), array_map( static fn ( array $part ): array => array( $part['is_sender'], $part['scope'], count( $part['reasons'] ) ), $parts ) );

		// Only what is chosen in a list. None of it is a right.
		$this->assertEquals( array( $all ), Publishing::audiences( array( $sales, $name ) ) );
		$this->assertEquals( array( $all, Scope::committee( 5 ) ), Publishing::audiences( array( $here, Scope::committee( 5 ) ) ) );
		$this->assertEquals( array( $sales, $here ), Publishing::audiences( array( $sales, $here ) ) );
		$this->assertSame( array(), Publishing::audiences( array() ) );
	}

	/**
	 * The areas are those of a small company: Sales and IT, each in Hamburg and Munich. What each role reaches stands here and not in the code.
	 */
	public function test_every_role_with_every_sender_and_every_audience(): void {
		$it        = Departments::add( 'IT' );
		$munich    = Locations::add();
		$areas     = array(
			'all'           => Scope::organization(),
			'hamburg'       => Scope::location( $this->hamburg ),
			'munich'        => Scope::location( $munich ),
			'sales'         => Scope::department( $this->sales ),
			'it'            => Scope::department( $it ),
			'sales hamburg' => Scope::team( $this->sales, $this->hamburg ),
			'sales munich'  => Scope::team( $this->sales, $munich ),
			'it hamburg'    => Scope::team( $it, $this->hamburg ),
			'committee 5'   => Scope::committee( 5 ),
			'committee 6'   => Scope::committee( 6 ),
		);
		$open      = array( 'all', 'hamburg', 'munich', 'sales', 'it', 'sales hamburg', 'sales munich', 'it hamburg' );
		$at        = array(
			'all'           => array( ...$open, 'human resources' ),
			'hamburg'       => array( 'hamburg', 'sales hamburg', 'it hamburg' ),
			'sales'         => array( 'sales', 'sales hamburg', 'sales munich' ),
			'sales hamburg' => array( 'sales hamburg' ),
			'committee 5'   => array( 'committee 5' ),
		);
		$writers   = array(
			'editor'             => array( 'all', 'hamburg', 'sales', 'sales hamburg', 'committee 5' ),
			'team_lead'          => array( 'sales', 'sales hamburg' ),
			'head_of_department' => array( 'sales', 'sales hamburg' ),
			'head_of_location'   => array( 'hamburg' ),
			'human_resources'    => array( 'all' ),
			'committee_chair'    => array( 'committee 5' ),
			'auditor'            => array( 'all' ),
			'administrator'      => array( 'all' ),
		);
		$approvers = array( 'head_of_department', 'head_of_location', 'human_resources', 'committee_chair', 'administrator' );
		$this->assertSame( array(), array_diff( array_keys( Roles::all() ), array_keys( $writers ), array( Roles::EMPLOYEE ) ), 'A new role belongs into this test.' );
		$allowed = 0;
		foreach ( $writers as $role => $places ) {
			foreach ( $places as $place ) {
				$user_id = Grants::person();
				self::store(
					$user_id,
					array(
						'role'        => $role,
						'scope'       => $areas[ $place ]->type->value,
						'scope_id'    => $areas[ $place ]->id,
						'location_id' => $areas[ $place ]->location_id,
					)
				);
				$reached = match ( $role ) {
					'auditor'         => array(),
					'human_resources' => array( 'human resources' ),
					default           => $at[ $place ],
				};
				foreach ( $areas + array( 'human resources' => Scope::human_resources() ) as $from => $sender ) {
					foreach ( $areas as $to => $audience ) {
						$is_free  = in_array( $from, array( 'human resources', 'committee 5', 'committee 6' ), true ) && ( $from === $to || in_array( $to, $open, true ) );
						$expected = in_array( $from, $reached, true ) && ( $is_free || in_array( $to, $reached, true ) );
						$allowed += (int) $expected;
						$this->assertSame( $expected, user_can( $user_id, Capabilities::PUBLISH_NEWS, $sender, array( $audience ) ), "$role for $place publishes from $from to $to" );
						$this->assertSame( $expected && in_array( $role, $approvers, true ), user_can( $user_id, Capabilities::APPROVE_NEWS, $sender, array( $audience ) ), "$role for $place approves from $from to $to" );
					}
				}
			}
		}
		$this->assertSame( 218, $allowed, 'Counted by hand, so that not everything is refused.' );
	}

	public function test_the_right_for_an_audience_depends_on_the_sender_of_the_content(): void {
		Notices::register();
		$all    = array( Scope::organization() );
		$sales  = Scope::department( $this->sales );
		$here   = Scope::location( $this->hamburg );
		$id     = Notices::add();
		$ask    = static fn ( array $areas ): bool => Capabilities::may_change_audience( $id )( $areas );
		$people = Grants::person( 'human_resources' );
		$both   = Grants::person( 'head_of_location', $here );
		Grants::add( $both, 'editor', $sales );

		wp_set_current_user( $people );
		$this->assertFalse( $ask( $all ), 'Without a sender the strict answer.' );
		wp_set_current_user( $both );
		$this->assertTrue( $ask( array( $sales, $here ) ) );
		$this->assertFalse( $ask( array( $sales, $all[0] ) ) );
		$this->assertFalse( $ask( array() ) );

		Notices::send_as( $id, 'human_resources' );
		$this->assertFalse( $ask( array( $sales ) ), 'It is no longer theirs.' );
		wp_set_current_user( $people );
		$late = Capabilities::may_change_audience( $id );
		$this->assertTrue( $ask( $all ) );
		$this->assertFalse( $ask( array( ...$all, Scope::committee( 5 ) ) ) );
		Notices::send_as( $id, "department-$this->sales" );
		$this->assertFalse( $late( $all ), 'The sender is read when somebody asks.' );
		wp_set_current_user( Grants::person( 'editor' ) );
		$this->assertTrue( $ask( $all ) );
		foreach ( array( 'project_group-4', 'committee-5' ) as $key ) {
			Notices::send_as( $id, $key );
			$this->assertFalse( $ask( $all ), $key );
		}
		Notices::send_as( $id, '' );
		$this->assertTrue( $ask( $all ) );

		$this->assertTrue( Capabilities::may_address( Module::News )( $all ) );
		$this->assertFalse( Capabilities::may_address( null )( $all ), 'Rights belong to a module.' );
		$this->assertFalse( Capabilities::may_change_audience( self::factory()->post->create() )( $all ) );
		wp_set_current_user( Grants::administrator() );
		$this->assertFalse( Capabilities::may_address( Module::Locations )( $all ), 'One that publishes nothing.' );
		Notices::unregister();
	}

	public function test_a_person_is_read_once(): void {
		$user_id = Grants::person( 'team_lead', Scope::department( $this->sales ) );
		Grants::add( $user_id, 'auditor' );
		$assignment = Assignment::make( self::values( $this->sales, $this->hamburg ) );
		$ask        = static function ( int $times ) use ( $user_id, &$assignment ): int {
			Access::forget();
			$before = $GLOBALS['wpdb']->num_queries;
			for ( $i = 0; $i < $times; $i++ ) {
				user_can( $user_id, Capabilities::EDIT_ASSIGNMENTS, $assignment );
				user_can( $user_id, Capabilities::READ_AUDIT_LOG );
			}

			return $GLOBALS['wpdb']->num_queries - $before;
		};
		$ask( 1 ); // WordPress reads the person once.
		$this->assertSame( 2, $ask( 1 ), 'Their grants and their assignments.' );
		$this->assertSame( 2, $ask( 50 ) );

		$below = Assignment::make( self::values( Departments::add( 'Field Sales', $this->sales ), $this->hamburg ) );
		Assignments::add(
			$user_id,
			array(
				'department' => $this->sales,
				'position'   => Departments::add_position( 'Team Lead', 'team_lead' ),
			)
		);
		$assignment = $below;
		$this->assertTrue( user_can( $user_id, Capabilities::EDIT_ASSIGNMENTS, $below ) );
		$this->assertSame( 4, $ask( 1 ), 'And the tree and the positions, each with one query.' );
		$this->assertSame( 4, $ask( 50 ) );
	}

	public function test_broken_values_of_other_plugins_do_no_harm(): void {
		$this->assertNull( Capabilities::map( null ) );
		$this->assertSame( array( null, 'x' ), Capabilities::map( array( null, 'x' ), 'x', 1, null ) );
		$this->assertSame( array( 'do_not_allow' ), Capabilities::map( array( Capabilities::READ_AUDIT_LOG ), Capabilities::READ_AUDIT_LOG, 987654, null ) );
	}
}
