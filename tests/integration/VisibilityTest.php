<?php
/**
 * Tests for who sees a content.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Assignments as Assigned;
use IntraPress\Audience\Areas;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Contents;
use IntraPress\Audience\Membership;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Rule_Type;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Database\Schema;
use IntraPress\Database\Term_Map;
use IntraPress\Options;
use IntraPress\Organization\Department_Field;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Visibility\Queries;
use IntraPress\Visibility\Reader;
use IntraPress\Visibility\References;
use WP_Post;
use WP_Query;
use WP_UnitTestCase;

/**
 * Covers the rules in docs/visibility.md: audience, authors, rights, committees and statuses, and that the answer for one content and that for a list are the same.
 *
 * @covers \IntraPress\Visibility\Reader
 * @covers \IntraPress\Visibility\Rule_Set
 * @covers \IntraPress\Visibility\Queries
 * @covers \IntraPress\Visibility\Single
 * @covers \IntraPress\Audience\Rule_Terms
 */
final class VisibilityTest extends WP_UnitTestCase {

	/**
	 * A second content type, of a module where other roles have rights.
	 */
	private const OTHER = 'test_other';

	/**
	 * A third one of the same module as the first, in which nobody writes in the name of an area.
	 */
	private const PLAIN = 'test_plain';

	public function set_up(): void {
		parent::set_up();
		Notices::register();
		register_post_type(
			self::OTHER,
			array(
				'public'            => true,
				'intrapress_module' => 'assignments',
				'taxonomies'        => array( Audiences::TAXONOMY ),
			)
		);
		register_post_type(
			self::PLAIN,
			array(
				'public'            => true,
				'intrapress_module' => 'news',
				'taxonomies'        => array( Audiences::TAXONOMY ),
			)
		);
	}

	public function tear_down(): void {
		Notices::unregister();
		unregister_post_type( self::PLAIN );
		unregister_post_type( self::OTHER );
		parent::tear_down();
	}

	/**
	 * Adds a content with rules that could not all be chosen.
	 *
	 * @param string[]             $keys Keys of the rules.
	 * @param array<string, mixed> $post Values of the post.
	 * @return int ID.
	 */
	private function content( array $keys, array $post = array() ): int {
		$id = Notices::add( array(), $post );
		foreach ( $keys as $key ) {
			Notices::force( $id, $key );
		}

		return $id;
	}

	/**
	 * Gives a role past the editor, such as one in a committee, which cannot be given yet. The same one twice is one.
	 *
	 * @param int    $user_id ID of the person.
	 * @param string $role    Key of the role.
	 * @param Scope  $scope   Area.
	 */
	private function grant( int $user_id, string $role, Scope $scope ): void {
		global $wpdb;
		$wpdb->replace(
			"{$wpdb->prefix}intrapress_grants",
			array(
				'user_id'     => $user_id,
				'role'        => $role,
				'scope'       => $scope->type->value,
				'scope_id'    => $scope->id,
				'location_id' => $scope->location_id,
				'first_day'   => '2020-01-01',
				'starts_at'   => '2020-01-01 00:00:00',
			)
		);
		$this->assertSame( '', $wpdb->last_error );
		\IntraPress\Permissions\Grants::forget();
		Access::forget();
	}

	/**
	 * Returns the contents somebody finds, and checks that every single one says the same.
	 *
	 * @param int                  $user_id ID of the person.
	 * @param array<string, mixed> $query   Arguments of the query.
	 * @return int[] IDs.
	 */
	private function seen( int $user_id, array $query = array() ): array {
		wp_set_current_user( $user_id );
		$found = new WP_Query(
			$query + array(
				'post_type'      => array( Notices::TYPE, self::OTHER, self::PLAIN ),
				'post_status'    => array_values( get_post_stati() ),
				'posts_per_page' => -1,
				'orderby'        => 'ID',
				'order'          => 'ASC',
			)
		);
		$ids   = wp_list_pluck( $found->posts, 'ID' );
		$this->assertSame( count( $ids ), $found->found_posts );

		return $ids;
	}

	/**
	 * Works out who sees a content from the rules and senders as they are written down, with the questions of steps 8 to 10 for one rule at a time. It shares no list with the code under test.
	 *
	 * @param int     $user_id ID of the person.
	 * @param WP_Post $post    Content.
	 * @return bool
	 */
	private static function should_see( int $user_id, WP_Post $post ): bool {
		$module = self::OTHER === $post->post_type ? Module::Assignments : Module::News;
		if ( Module::News === $module && '0' === get_option( Options::MODULE_NEWS ) ) {
			return false;
		}
		$keys  = Audiences::keys( $post->ID );
		$rules = array_map( array( Rule::class, 'from_key' ), $keys );
		$reads = static function ( ?Rule $rule, Right $right ) use ( $user_id, $module ): bool {
			$areas = null === $rule ? array() : Areas::of( array( $rule ) );
			return array() !== $areas && array() === array_filter( $areas, static fn ( Scope $area ): bool => ! Access::may( $user_id, $module, $right, array( $area ) ) );
		};
		$is_in = static fn ( ?Rule $rule ): bool => null !== $rule && Membership::has( $user_id, array( $rule ) );

		if ( 'publish' === $post->post_status && array() !== array_filter( $rules, $is_in ) ) {
			return true;
		}
		$has_sender = Notices::TYPE === $post->post_type;
		$is_out     = 'publish' === $post->post_status && array() !== $rules;
		$senders    = $has_sender ? array_map( array( Senders::class, 'from_key' ), Term_Store::stored( $post->ID, Senders::TAXONOMY ) ) : array();
		$is_closed  = static fn ( ?Rule $rule ): bool => null === $rule || Rule_Type::Committee === $rule->type;
		$writes     = static fn ( ?Scope $sender, Right $right ): bool => null !== $sender && Access::may( $user_id, $module, $right, array( $sender ) );
		$rights     = array_filter( Right::cases(), static fn ( Right $right ): bool => Right::Create !== $right );
		foreach ( $rights as $right ) {
			$has_everything = Access::may( $user_id, $module, $right, array( Scope::organization() ) );
			$is_sender      = array() === $senders ? $has_everything : array() === array_filter( $senders, static fn ( ?Scope $sender ): bool => ! $writes( $sender, $right ) );
			$is_reached     = array() === $rules ? $has_everything : array() === array_filter( $rules, static fn ( ?Rule $rule ): bool => ! $reads( $rule, $right ) );
			if ( $is_reached && ( ! $has_sender || $is_sender || $is_out ) ) {
				return true;
			}
			$is_in_own_name = array() !== $senders && array() === array_filter( $senders, static fn ( ?Scope $sender ): bool => ! in_array( $sender?->type, array( Scope_Type::Human_Resources, Scope_Type::Committee ), true ) );
			if ( $is_in_own_name && $is_sender && array() === array_filter( $rules, static fn ( ?Rule $rule ): bool => $is_closed( $rule ) && ! $reads( $rule, $right ) ) ) {
				return true;
			}
		}
		$is_opened = static fn ( ?Rule $rule ): bool => $is_in( $rule ) || array() !== array_filter( $rights, static fn ( Right $right ): bool => $reads( $rule, $right ) );
		$is_hidden = static fn ( ?Scope $sender ): bool => null === $sender || Scope_Type::Committee === $sender->type;

		return $user_id === (int) $post->post_author && ( $is_out || array() === array_filter( $senders, $is_hidden ) ) && array() === array_filter( $rules, static fn ( ?Rule $rule ): bool => $is_closed( $rule ) && ! $is_opened( $rule ) );
	}

	/**
	 * If one of the two answers is changed alone, or a rule is forgotten in both, this fails.
	 */
	public function test_everybody_sees_what_the_rules_say(): void {
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$departments = array( Departments::add( 'A' ) );
		foreach ( array( 'B', 'C', 'D', 'E' ) as $index => $name ) {
			$departments[] = Departments::add( $name, 3 === $index ? 0 : $departments[ intdiv( $index, 2 ) ] );
		}
		update_term_meta( $departments[1], Department_Field::Inheritance->key(), false );
		$locations = array( Locations::add(), Locations::add() );
		$region    = self::factory()->term->create( array( 'taxonomy' => \IntraPress\Locations\Post_Type::REGION ) );
		wp_set_object_terms( $locations[0], $region, \IntraPress\Locations\Post_Type::REGION );
		$position = Departments::add_position();
		$pick     = static fn ( array $from ): mixed => $from[ wp_rand( 0, count( $from ) - 1 ) ];

		$people = array( self::factory()->user->create( array( 'role' => 'administrator' ) ), self::factory()->user->create( array( 'role' => 'editor' ) ) );
		for ( $i = 0; $i < 24; $i++ ) {
			$person = self::factory()->user->create( array( 'role' => 'subscriber' ) );
			if ( 0 !== $i % 4 ) {
				Assignments::add(
					$person,
					array(
						'department' => $pick( $departments ),
						'location'   => $pick( array( 0, ...$locations ) ),
						'position'   => $pick( array( 0, $position ) ),
					)
				);
			}
			for ( $j = 0; $j < $i % 3; $j++ ) {
				switch ( wp_rand( 0, 7 ) ) {
					case 7:
						$this->grant( $person, 'human_resources', Scope::organization() );
						break;
					case 0:
						$this->grant( $person, $pick( array( Roles::ADMINISTRATOR, 'editor', 'human_resources' ) ), Scope::organization() );
						break;
					case 1:
						$this->grant( $person, $pick( array( 'editor', 'head_of_location' ) ), Scope::location( $pick( $locations ) ) );
						break;
					case 2:
						$this->grant( $person, $pick( array( 'editor', 'committee_chair' ) ), Scope::committee( $pick( array( 4, 5 ) ) ) );
						break;
					case 3:
						$this->grant( $person, $pick( array( 'editor', 'team_lead' ) ), Scope::team( $pick( $departments ), $pick( $locations ) ) );
						break;
					default:
						$this->grant( $person, $pick( array( 'editor', 'team_lead', 'head_of_department' ) ), Scope::department( $pick( $departments ) ) );
				}
			}
			$people[] = $person;
		}
		$keys = array( 'organization', 'committee-4', 'committee-5', 'committee-5', 'future-7', "position-$position", "region-$region" );
		foreach ( $locations as $location ) {
			$keys[] = "location-$location";
		}
		foreach ( $departments as $department ) {
			array_push( $keys, "department-$department-future-7", "department-$department", "departments-$department", "departments-$department", "department-$department-location-$locations[0]", "departments-$department-region-$region", "departments-$department-position-$position" );
		}
		$senders  = array( 'organization', 'human_resources', 'human_resources', 'committee-4', 'committee-5', 'future-7', "location-$locations[0]", "location-$locations[1]", ...array_map( static fn ( int $id ): string => "department-$id", $departments ), ...array_map( static fn ( int $id ): string => "department-$id-location-{$pick( $locations )}", $departments ) );
		$contents = array();
		for ( $i = 0; $i < 240; $i++ ) {
			$rules = array();
			for ( $j = 0; $j < array( 1, 1, 1, 2, 2, 3, 0 )[ $i % 7 ]; $j++ ) {
				$rules[] = $pick( $keys );
			}
			$contents[] = $this->content(
				array_unique( $rules ),
				array(
					'post_type'   => array( self::OTHER, self::PLAIN )[ $i % 8 ] ?? Notices::TYPE,
					'post_status' => $pick( array( 'publish', 'publish', 'publish', 'draft', 'pending', 'private', 'future', 'trash' ) ),
					'post_date'   => '2020-01-01 00:00:00',
					'post_author' => $pick( $people ),
				)
			);
			// Other code can have given it several.
			for ( $j = $i % 8 > 1 ? array( 1, 1, 1, 1, 0, 2 )[ $i % 6 ] : 0; $j > 0; $j-- ) {
				wp_set_object_terms( end( $contents ), $pick( $senders ), Senders::TAXONOMY, true );
			}
		}

		// A comment on each of them, on files of some, on a post without an audience and on one that is not there.
		$comments = array();
		foreach ( $contents as $index => $content ) {
			$comments[ $content ][] = $content;
			if ( 0 === $index % 4 ) {
				$comments[ $content ][] = self::factory()->attachment->create( array( 'post_parent' => $content ) );
			}
		}
		$comments[0] = array( self::factory()->post->create(), self::factory()->attachment->create(), 999999 );
		$comments    = array_map( static fn ( array $posts ): array => array_map( static fn ( int $id ): int => self::factory()->comment->create( array( 'comment_post_ID' => $id ) ), $posts ), $comments );
		$commented   = array_map( static fn ( int $id ): int => (int) get_comment( $id )->comment_post_ID, array_merge( ...$comments ) );

		// The last ones find a module switched off, everybody else finds it on.
		$total = array( 0, 0 );
		foreach ( array( 0, ...$people, 'off', ...$people ) as $person ) {
			if ( 'off' === $person ) {
				update_option( Options::MODULE_NEWS, '0' );
				continue;
			}
			$expected = array_values( array_filter( $contents, static fn ( int $id ): bool => $person > 0 && self::should_see( $person, get_post( $id ) ) ) );
			$found    = $this->seen( $person );
			$wrong    = array_map( static fn ( int $id ): array => array( in_array( $id, $found, true ), Audiences::keys( $id ), Term_Store::stored( $id, Senders::TAXONOMY ), get_post_status( $id ), get_post_type( $id ), (int) get_post( $id )->post_author ), array( ...array_diff( $found, $expected ), ...array_diff( $expected, $found ) ) );
			$this->assertSame( $expected, $found, "Person $person finds something else: " . wp_json_encode( array( $wrong, \IntraPress\Permissions\Grants::of( $person ), \IntraPress\Assignments\Assignments::of( $person ) ) ) );
			$this->assertSame( $expected, array_values( array_filter( $contents, static fn ( int $id ): bool => Reader::of( $person )->may_read( get_post( $id ) ) ) ), "Person $person: the answer for one content is another one than that for a list." );
			$this->assertSame( $expected, array_values( array_filter( $contents, static fn ( int $id ): bool => user_can( $person, 'read_post', $id ) ) ), "Person $person: WordPress says something else for one content." );
			$on_seen = array_merge( ...array_values( array_intersect_key( $comments, array_flip( array( 0, ...$expected ) ) ) ) );
			sort( $on_seen );
			$ask = array( 'fields' => 'ids', 'orderby' => 'comment_ID', 'order' => 'ASC' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One question.
			$this->assertSame( $on_seen, array_map( 'intval', get_comments( $ask ) ), "Person $person: the list of all comments." );
			$this->assertSame( $on_seen, array_map( 'intval', get_comments( $ask + array( 'post__in' => $commented ) ) ), "Person $person: the comments on some posts." );
			$this->assertSame( count( $on_seen ), get_comments( array( 'count' => true ) ) );
			$this->assertSame( array( ...$expected, get_comment( $comments[0][0] )->comment_post_ID + 0 ), $this->seen( $person, array( 'post_type' => array( Notices::TYPE, self::OTHER, self::PLAIN, 'post' ) ) ), "Person $person: together with posts." );
			$total[0] += count( $expected );
			$total[1] += count( $contents ) - count( $expected );
		}
		$this->assertGreaterThan( 300, min( $total ), 'Nothing would be compared.' );
	}

	/**
	 * The random test says that both answers follow the reference. This one says in words what the reference has to say.
	 */
	public function test_the_table_of_the_documentation(): void {
		$sales  = Departments::add( 'Sales' );
		$it     = Departments::add( 'IT' );
		$member = Grants::person();
		Assignments::add( $member, array( 'department' => $sales ) );
		$author  = Grants::person( '', null, array( 'role' => 'editor' ) );
		$head    = Grants::person( 'head_of_department', Scope::department( $sales ) );
		$editor  = Grants::person( 'editor' );
		$admin   = Grants::administrator();
		$outside = Grants::person( '', null, array( 'role' => 'administrator' ) );
		$hr      = Grants::person( 'human_resources' );
		$chair   = Grants::person();
		$this->grant( $chair, 'committee_chair', Scope::committee( 4 ) );
		$before   = Locations::add();
		$place    = Locations::add();
		$after    = Locations::add();
		$leader   = Grants::person( 'team_lead', Scope::team( $sales, $place ) );
		$people   = compact( 'member', 'author', 'head', 'editor', 'admin', 'outside', 'hr', 'chair', 'leader' ) + array( 'visitor' => 0 );
		$everyone = array( 'editor', 'admin' );
		$cases    = array(
			// In the order of the numbers one of the other teams comes after this one.
			'a team, draft by itself'               => array( array( "departments-$sales-location-$place" ), 'draft', array( 'author', 'head', 'leader', ...$everyone ), "department-$sales-location-$place" ),
			'a team, draft by the team before'      => array( array( "departments-$sales-location-$place" ), 'draft', array( 'author', 'head', ...$everyone ), "department-$sales-location-$before" ),
			'a team, draft by the team after'       => array( array( "departments-$sales-location-$place" ), 'draft', array( 'author', 'head', ...$everyone ), "department-$sales-location-$after" ),
			'a team, draft by Sales'                => array( array( "departments-$sales-location-$place" ), 'draft', array( 'author', 'head', ...$everyone ), "department-$sales" ),
			'a team, published by Sales'            => array( array( "departments-$sales-location-$place" ), 'publish', array( 'member', 'author', 'head', 'leader', ...$everyone ), "department-$sales" ),
			'Sales, published'                      => array( array( "departments-$sales" ), 'publish', array( 'member', 'author', 'head', ...$everyone ) ),
			'Sales, draft by Sales'                 => array( array( "departments-$sales" ), 'draft', array( 'author', 'head', ...$everyone ), "department-$sales" ),
			'Sales, private by Sales'               => array( array( "departments-$sales" ), 'private', array( 'author', 'head', ...$everyone ), "department-$sales" ),
			'Sales, in the Trash by Sales'          => array( array( "departments-$sales" ), 'trash', array( 'author', 'head', ...$everyone ), "department-$sales" ),
			'Sales, draft without a sender'         => array( array( "departments-$sales" ), 'draft', array( 'author', ...$everyone ) ),
			'Sales, draft by the organization'      => array( array( "departments-$sales" ), 'draft', array( 'author', ...$everyone ), 'organization' ),
			'Sales, draft by human resources'       => array( array( "departments-$sales" ), 'draft', array( 'author', 'hr', ...$everyone ), 'human_resources' ),
			'Sales, published by human resources'   => array( array( "departments-$sales" ), 'publish', array( 'member', 'author', 'head', 'hr', ...$everyone ), 'human_resources' ),
			'IT, published by Sales'                => array( array( "departments-$it" ), 'publish', array( 'author', ...$everyone ), "department-$sales" ),
			'IT, draft by Sales'                    => array( array( "departments-$it" ), 'draft', array( 'author', ...$everyone ), "department-$sales" ),
			'no rule, draft by human resources'     => array( array(), 'draft', array( 'author', 'hr', ...$everyone ), 'human_resources' ),
			'no rule, draft by Sales'               => array( array(), 'draft', array( 'author', ...$everyone ), "department-$sales" ),
			'a committee, draft by human resources' => array( array( 'committee-4' ), 'draft', array(), 'human_resources' ),
			'everybody, published by a committee'   => array( array( 'organization' ), 'publish', array( 'member', 'author', 'chair', ...$everyone ), 'committee-4' ),
			'no rule, published by a committee'     => array( array(), 'publish', array( 'chair' ), 'committee-4' ),
			'no rule, published by Sales'           => array( array(), 'publish', array( 'author', ...$everyone ), "department-$sales" ),
			'everybody, draft by a committee'       => array( array( 'organization' ), 'draft', array( 'chair' ), 'committee-4' ),
			'another committee, by a committee'     => array( array( 'committee-5' ), 'publish', array(), 'committee-4' ),
			'Sales, draft by a later version'       => array( array( "departments-$sales" ), 'draft', array(), 'future-7' ),
			'Sales or IT, published'                => array( array( "departments-$sales", "departments-$it" ), 'publish', array( 'member', 'author', ...$everyone ) ),
			'Sales and IT, draft'                   => array( array( "departments-$sales", "departments-$it" ), 'draft', array( 'author', ...$everyone ) ),
			'no rule, published'                    => array( array(), 'publish', array( 'author', ...$everyone ) ),
			'no rule, draft'                        => array( array(), 'draft', array( 'author', ...$everyone ) ),
			'a committee, published'                => array( array( 'committee-4' ), 'publish', array( 'chair' ) ),
			'a committee, draft by itself'          => array( array( 'committee-4' ), 'draft', array( 'chair' ), 'committee-4' ),
			'another committee'                     => array( array( 'committee-5' ), 'publish', array() ),
			'a rule of a later version'             => array( array( 'future-7' ), 'publish', array() ),
			'Sales, in a rule of a later version'   => array( array( "departments-$sales-future-7" ), 'publish', array() ),
			'Sales or a committee, published'       => array( array( "departments-$sales", 'committee-4' ), 'publish', array( 'member' ) ),
			'Sales or a rule of a later version'    => array( array( "departments-$sales", 'future-7' ), 'publish', array( 'member' ) ),
			'a department that is gone'             => array( array( 'departments-987654321' ), 'publish', array( 'author', ...$everyone ) ),
			'the whole organization, by its member' => array( array( 'organization' ), 'publish', array( 'member', 'author', ...$everyone ) ),
		);
		foreach ( $cases as $name => $case ) {
			list( $keys, $status, $expected ) = $case;

			$id  = Notices::send_as(
				$this->content(
					$keys,
					array(
						'post_status' => $status,
						'post_author' => $author,
					)
				),
				$case[3] ?? ''
			);
			$see = array_filter( $people, fn ( int $person ): bool => in_array( $id, $this->seen( $person ), true ) );
			$this->assertEqualsCanonicalizing( $expected, array_keys( $see ), $name );
			$this->assertEqualsCanonicalizing( $expected, array_keys( array_filter( $people, static fn ( int $person ): bool => user_can( $person, 'read_post', $id ) ) ), $name );
			foreach ( array_diff_key( $people, $see ) as $person ) {
				foreach ( array( 'edit_post', 'delete_post', 'publish_post' ) as $cap ) {
					$this->assertFalse( user_can( $person, $cap, $id ), "$name: whoever does not see it cannot change it." );
				}
			}
		}
		$in_committee = array( 'post_author' => $chair, 'post_status' => 'draft' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertContains( $this->content( array( 'committee-4' ), $in_committee ), $this->seen( $chair ) );
		foreach ( array( Notices::TYPE, self::OTHER ) as $type ) {
			$this->assertContains( $this->content( array( "departments-$sales" ), $in_committee + array( 'post_type' => $type ) ), $this->seen( $chair ), 'What they wrote for others.' );
		}
		$this->assertNotContains( $this->content( array( 'committee-4' ), $in_committee + array( 'post_type' => self::OTHER ) ), $this->seen( $chair ), 'Their right in the committee is one for another module.' );
		// Without a sender the audience alone decides, and nobody has a name of their own.
		$plain = $this->content( array( "departments-$sales" ), array( 'post_type' => self::PLAIN, 'post_status' => 'draft', 'post_author' => $author ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( true, true, false, false ), array_map( fn ( int $person ): bool => in_array( $plain, $this->seen( $person ), true ), array( $head, $editor, $hr, $chair ) ) );
		$chosen = $this->content( array( "departments-$sales" ), array( 'post_type' => self::OTHER ) );
		$this->assertContains( $chosen, $this->seen( $hr ), 'The right to read belongs to the module of the type.' );
		$this->assertNotContains( $chosen, $this->seen( $editor ) );
	}

	public function test_a_file_and_a_revision_are_seen_with_their_content(): void {
		$sales   = Departments::add( 'Sales' );
		$member  = Grants::person();
		$other   = Grants::person( '', null, array( 'role' => 'administrator' ) );
		$content = $this->content( array( "departments-$sales" ) );
		Assignments::add( $member, array( 'department' => $sales ) );
		$add      = static fn ( string $type, int $parent_id ): int => wp_insert_post(
			array(
				'post_type'   => $type,
				'post_status' => 'inherit',
				'post_parent' => $parent_id,
				'post_title'  => 'Part',
			)
		);
		$file     = $add( 'attachment', $content );
		$revision = $add( 'revision', $content );
		$free     = $add( 'attachment', 0 );
		$orphan   = $add( 'attachment', 999999 );
		$at_post  = $add( 'attachment', self::factory()->post->create() );
		$query    = array( 'post_type' => array( 'attachment', 'revision' ) );
		$this->assertSame( array( $file, $revision, $free, $orphan, $at_post ), $this->seen( $member, $query ) );
		$this->assertSame( array( $free, $orphan, $at_post ), $this->seen( $other, $query ) );
		$this->assertTrue( user_can( $member, 'read_post', $file ) );
		$this->assertFalse( user_can( $other, 'read_post', $file ) );
		$this->assertFalse( user_can( $other, 'edit_post', $file ) );
		$this->assertFalse( user_can( $other, 'edit_post', $revision ) );
		$this->assertTrue( user_can( $other, 'edit_post', $free ) );
		// For WordPress no parent is the post that is shown.
		$GLOBALS['post'] = get_post( $content ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As on the page of a content.
		$this->assertTrue( user_can( $other, 'read_post', $free ) );
		unset( $GLOBALS['post'] );
		wp_trash_post( $content );
		$this->assertNotContains( $file, $this->seen( $member, $query ), 'A content in the Trash takes them along.' );
	}

	/**
	 * Several people are asked for in one request, such as for a preview or by a task that writes mails.
	 */
	public function test_nothing_is_kept_for_the_next_person(): void {
		$sales   = Departments::add( 'Sales' );
		$member  = Grants::person();
		$other   = Grants::person();
		$content = $this->content( array( "departments-$sales" ) );
		Assignments::add( $member, array( 'department' => $sales ) );
		self::factory()->comment->create( array( 'comment_post_ID' => $content ) );
		foreach ( array( $member, $other, 0, $member ) as $person ) {
			$has = $person === $member ? 1 : 0;
			$this->assertCount( $has, $this->seen( $person ) );
			$this->assertCount( $has, get_posts( array( 'post_type' => Notices::TYPE ) ) );
			$this->assertCount( $has, get_comments() );
			$this->assertSame( $has, get_comments( array( 'count' => true ) ) );
			$this->assertSame( $has, (int) wp_count_posts( Notices::TYPE )->publish );
			$this->assertSame( $has, wp_count_comments()->approved );
			$this->assertSame( 1 === $has ? 'Notice' : '', get_the_title( $content ) );
		}
	}

	/**
	 * A task that runs for days, and a page that is open while somebody changes something.
	 */
	public function test_a_change_counts_at_once(): void {
		$sales   = Departments::add( 'Sales' );
		$content = Notices::send_as( $this->content( array( "departments-$sales" ), array( 'post_status' => 'draft' ) ), "department-$sales" );
		$person  = Grants::person();
		$this->assertSame( array(), $this->seen( $person ) );
		$grant = Grants::add( $person, 'editor', Scope::department( $sales ) );
		$this->assertSame( array( $content ), $this->seen( $person ) );
		\IntraPress\Permissions\Editor::delete( $grant->id );
		$this->assertSame( array(), $this->seen( $person ) );

		$above = Departments::add( 'Above' );
		Grants::add( $person, 'editor', Scope::department( $above ) );
		$this->assertSame( array(), $this->seen( $person ) );
		wp_set_current_user( Grants::administrator() );
		wp_update_term( $sales, \IntraPress\Organization\Departments::NAME, array( 'parent' => $above ) );
		$this->assertSame( array( $content ), $this->seen( $person ), 'The department is below theirs now.' );
		update_term_meta( $above, Department_Field::Inheritance->key(), false );
		$this->assertSame( array(), $this->seen( $person ), 'And nothing goes down to it any more.' );
		wp_update_post(
			array(
				'ID'          => $content,
				'post_author' => $person,
			)
		);
		$this->assertSame( array( $content ), $this->seen( $person ) );
		get_userdata( $person )->set_role( '' );
		$this->assertSame( array(), $this->seen( $person ), 'Without a role on the site not even what they wrote.' );
	}

	/**
	 * What is known about a person is kept within a second. Here nothing changes but the one thing, while the plugin itself has everything read again after a change.
	 */
	public function test_a_single_change_counts_within_the_same_second(): void {
		$sales   = Departments::add( 'Sales' );
		$content = $this->content( array( "departments-$sales" ) );
		$person  = Grants::person();
		$this->assertSame( array(), $this->seen( $person ) );
		Assignments::add( $person, array( 'department' => $sales ) );
		$this->assertSame( array( $content ), $this->seen( $person ) );
		$administrator = Grants::administrator();
		wp_set_current_user( $administrator );
		$above = Departments::add( 'Above' );
		$other = $this->content( array( "departments-$above" ) );
		$this->assertSame( array( $content ), $this->seen( $person ) );
		wp_set_current_user( $administrator );
		wp_update_term( $sales, \IntraPress\Organization\Departments::NAME, array( 'parent' => $above ) );
		$this->assertSame( array( $content, $other ), $this->seen( $person ), 'Their department is below the other one now.' );
		wp_delete_post( $other, true );
		$this->assertSame( array( $content ), $this->seen( $person ) );
		$wpdb = $GLOBALS['wpdb'];
		$wpdb->delete( Schema::table( 'assignments' ), array( 'user_id' => $person ) );
		Assigned::forget();
		$this->assertSame( array(), $this->seen( $person ) );

		// As WordPress gives them what somebody has written whose account is deleted.
		$wpdb->update( $wpdb->posts, array( 'post_author' => $person ), array( 'ID' => $content ) );
		clean_post_cache( $content );
		$this->assertSame( array( $content ), $this->seen( $person ) );

		$this->assertSame( array( $content ), $this->seen( $administrator ) );
		update_option( Options::DB_VERSION, Schema::SINCE_GRANTS - 1 );
		$this->assertSame( array(), $this->seen( $administrator ), 'Without the table nobody has a right.' );
		update_option( Options::DB_VERSION, Schema::VERSION );
		$this->assertSame( array( $content ), $this->seen( $administrator ) );

		$writer = Grants::person( 'editor', Scope::department( $sales ) );
		$draft  = $this->content( array( "departments-$sales" ), array( 'post_status' => 'draft' ) );
		foreach ( array( '', 'organization', "department-$sales", 'human_resources' ) as $sender ) {
			Notices::send_as( $draft, $sender );
			$this->assertSame( "department-$sales" === $sender ? array( $content, $draft ) : array( $content ), $this->seen( $writer ), $sender );
		}
	}

	/**
	 * A plugin can ask before the content types are registered, and that a type is registered changes no stamp.
	 */
	public function test_a_content_type_counts_from_when_it_is_registered(): void {
		$sales   = Departments::add( 'Sales' );
		$author  = Grants::person();
		$editor  = Grants::person( 'editor', Scope::department( $sales ) );
		$content = $this->content( array( "departments-$sales" ), array( 'post_author' => $author ) );
		Notices::unregister();
		foreach ( array( $author, $editor ) as $person ) {
			$this->assertSame( array(), $this->seen( $person, array( 'post_type' => self::OTHER ) ) );
		}
		Notices::register();
		foreach ( array( $author, $editor ) as $person ) {
			$this->assertSame( array( $content ), $this->seen( $person ) );
		}
		get_post_type_object( Notices::TYPE )->intrapress_module = 'assignments';
		$this->assertSame( array(), $this->seen( $editor ), 'Their role has no right in that module.' );

		$draft = $this->content( array( "departments-$sales" ), array( 'post_type' => self::PLAIN, 'post_status' => 'draft', 'post_author' => $author ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( $draft ), $this->seen( $editor, array( 'post_type' => self::PLAIN ) ) );
		register_taxonomy_for_object_type( Senders::TAXONOMY, self::PLAIN );
		$this->assertSame( array(), $this->seen( $editor, array( 'post_type' => self::PLAIN ) ), 'From now on somebody writes in the name of an area, and here nobody has said in which.' );
	}

	/**
	 * A command can run for hours, and nothing tells it that an assignment has ended.
	 */
	public function test_time_goes_on_during_a_request(): void {
		$sales   = Departments::add( 'Sales' );
		$content = $this->content( array( "departments-$sales" ) );
		$person  = Grants::person();
		Assignments::add( $person, array( 'department' => $sales ) );
		$wpdb = $GLOBALS['wpdb'];
		$wpdb->update( Schema::table( 'assignments' ), array( 'ends_at' => gmdate( 'Y-m-d H:i:s', time() + 2 ) ), array( 'user_id' => $person ) );
		Assigned::forget();
		$this->assertSame( array( $content ), $this->seen( $person ) );
		sleep( 3 );
		$this->assertSame( array(), $this->seen( $person ) );
	}

	/**
	 * A right that ends at midnight ends in a request that began before.
	 */
	public function test_a_right_ends_with_its_last_day(): void {
		$sales   = Departments::add( 'Sales' );
		$content = Notices::send_as( $this->content( array( "departments-$sales" ), array( 'post_status' => 'draft' ) ), "department-$sales" );
		$person  = Grants::person();
		$this->assertSame( array(), $this->seen( $person ) );
		Grants::add( $person, 'editor', Scope::department( $sales ), '2020-01-01', Assignments::day( 0 ) );
		$this->assertSame( array( $content ), $this->seen( $person ) );
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE {$GLOBALS['wpdb']->prefix}intrapress_grants SET last_day = %s, ends_at = %s WHERE user_id = %d", Assignments::day( -2 ), gmdate( 'Y-m-d H:i:s', time() - DAY_IN_SECONDS ), $person ) );
		\IntraPress\Permissions\Grants::forget();
		$this->assertSame( array(), $this->seen( $person ) );
	}

	/**
	 * A search service or a cache of another plugin answers instead of the database, and another one takes conditions out or asks without filters.
	 */
	public function test_a_query_without_the_condition_finds_nothing(): void {
		$sales = Departments::add( 'Sales' );
		$id    = $this->content( array( "departments-$sales" ) );
		$other = Grants::person();
		$admin = Grants::administrator();
		$given = static fn (): array => array( get_post( $id ), get_post( $id ) );
		add_filter( 'posts_pre_query', $given );
		$this->assertSame( array(), $this->seen( $other ) );
		$this->assertSame( array( $id ), $this->seen( $admin ), 'The database is asked instead.' );
		wp_set_current_user( $other );
		remove_filter( 'posts_pre_query', $given );
		$given = static function ( ?array $posts, WP_Query $query ) use ( $id ): array {
			$query->found_posts   = 17;
			$query->max_num_pages = 3;
			return array( get_post( $id ) );
		};
		add_filter( 'posts_pre_query', $given, 10, 2 );
		$query = new WP_Query( array( 'post_type' => Notices::TYPE ) );
		$this->assertSame( array( array(), 0, 0 ), array( $query->posts, $query->found_posts, $query->max_num_pages ), 'The number would tell as well.' );
		remove_filter( 'posts_pre_query', $given );

		$request = static fn (): string => "SELECT ID FROM {$GLOBALS['wpdb']->posts}";
		add_filter( 'posts_request', $request, PHP_INT_MAX );
		$this->assertSame( array( array(), array( $id ) ), array( $this->seen( $other ), $this->seen( $admin ) ), 'The statement of WordPress is asked.' );
		remove_filter( 'posts_request', $request, PHP_INT_MAX );

		$less = static fn ( array $clauses ): array => array( 'join' => '' ) + $clauses;
		add_filter( 'posts_clauses_request', $less, PHP_INT_MAX );
		$this->assertSame( array(), $this->seen( $admin ), 'Nobody gets more than the condition allows, so nothing is found if it is missing.' );
		remove_filter( 'posts_clauses_request', $less, PHP_INT_MAX );
		$loose = static fn ( array $clauses ): array => array( 'join' => str_replace( 'INNER JOIN', 'LEFT JOIN', $clauses['join'] ) ) + $clauses;
		add_filter( 'posts_clauses_request', $loose, PHP_INT_MAX );
		$this->assertSame( array(), $this->seen( $admin ), 'The same if it does not hold any more.' );
		remove_filter( 'posts_clauses_request', $loose, PHP_INT_MAX );
		$this->assertSame( array( $id ), $this->seen( $admin ) );
		$query = new WP_Query( array( 'post_type' => Notices::TYPE, 'posts_per_page' => 1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( $id ), wp_list_pluck( $query->posts, 'ID' ) );
		$this->assertStringNotContainsString( '.*', $query->request, 'WordPress asks for the IDs first, and takes what it knows of the posts from its cache.' );
		remove_all_filters( 'posts_clauses_request' );
		$this->assertSame( array(), $this->seen( $admin ), 'The same if the condition was never asked for.' );
		add_filter( 'posts_clauses_request', array( Queries::class, 'limit_posts' ), PHP_INT_MAX - 1, 2 );

		foreach ( array( Notices::TYPE, 'any', array( 'post', Notices::TYPE ) ) as $type ) {
			$query = array(
				'post_type'        => $type,
				'suppress_filters' => true,
				'fields'           => 'ids',
			);
			wp_set_current_user( $other );
			$this->assertSame( array(), get_posts( $query ) );
			$this->assertSame( array(), get_posts( $query + array( 'post__in' => array( $id ) ) ) );
			$this->assertSame( array(), get_posts( $query + array( 'include' => array( $id ) ) ) );
			wp_set_current_user( $admin );
			$this->assertSame( array( $id ), get_posts( $query ) );
		}
	}

	/**
	 * A site without a content type, or another one with contents of WordPress alone, is as it was.
	 */
	public function test_posts_without_an_audience_are_left_alone(): void {
		$post  = self::factory()->post->create();
		$page  = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$draft = self::factory()->post->create( array( 'post_status' => 'draft' ) );
		$ask   = static function (): string {
			$query = new WP_Query( array( 'post_type' => 'post' ) );
			get_posts( array( 'post_type' => 'page' ) );
			return $query->request;
		};
		wp_set_current_user( 0 );
		$with = $ask();
		$this->assertStringNotContainsString( 'term_relationships', $with );
		$this->assertSame( array( $post, $page ), $this->seen( 0, array( 'post_type' => 'any', 'post_status' => 'publish' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertTrue( user_can( self::factory()->user->create( array( 'role' => 'editor' ) ), 'edit_post', $draft ) );
		$this->assertFalse( user_can( self::factory()->user->create( array( 'role' => 'subscriber' ) ), 'read_post', $draft ) );
		unregister_post_type( self::OTHER );
		Notices::unregister();
		$plain = static fn ( string $sql ): string => (string) preg_replace( '/post_type NOT IN \( [^)]*/', 'post_type NOT IN ( ', str_replace( '.ID', '.*', $sql ) );
		$this->assertSame( $plain( $with ), $plain( $ask() ) );
		$query = new WP_Query( array( 'post_type' => 'any' ) );
		$this->assertStringNotContainsString( 'term_relationships', $query->request );
		$this->set_up_types_again();

		$types = Audiences::types();
		array_map( static fn ( string $type ): bool => unregister_taxonomy_for_object_type( Audiences::TAXONOMY, $type ), $types );
		$left  = Audiences::types();
		$query = new WP_Query( array( 'post_type' => 'post' ) );
		$joins = array( apply_filters( 'getarchives_join', '', array( 'post_type' => 'post' ) ), apply_filters( 'get_next_post_join', '', false, '', 'category', get_post( $post ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Hooks of WordPress.
		array_map( static fn ( string $type ): bool => register_taxonomy_for_object_type( Audiences::TAXONOMY, $type ), $types );
		$this->assertSame( array(), $left );
		$this->assertStringNotContainsString( 'JOIN', $query->request . implode( '', $joins ) );
	}

	private function set_up_types_again(): void {
		Notices::register();
		register_post_type( self::OTHER, array( 'taxonomies' => array( Audiences::TAXONOMY ) ) );
	}

	/**
	 * A type that names no module, or one this version does not have, is open to its audience and authors only.
	 */
	public function test_a_type_without_a_module_gives_rights_to_nobody(): void {
		$sales = Departments::add( 'Sales' );
		foreach ( array( null, 'unknown', array( 'news' ) ) as $module ) {
			register_post_type( self::OTHER, array( 'taxonomies' => array( Audiences::TAXONOMY ), 'public' => true ) + ( null === $module ? array() : array( 'intrapress_module' => $module ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$member = Grants::person();
			Assignments::add( $member, array( 'department' => $sales ) );
			$id = $this->content( array( "departments-$sales" ), array( 'post_type' => self::OTHER ) );
			$this->assertSame( array( $id ), $this->seen( $member ) );
			$this->assertSame( array(), $this->seen( Grants::administrator() ) );
			wp_delete_post( $id, true );
		}
	}

	public function test_the_database_that_does_not_answer_means_nobody(): void {
		global $wpdb;
		$sales   = Departments::add( 'Sales' );
		$content = $this->content( array( "departments-$sales" ) );
		$head    = Grants::person( 'head_of_department', Scope::department( $sales ), array( 'role' => 'editor' ) );
		$free    = self::factory()->post->create();
		$place   = Locations::add();
		$local   = Notices::send_as( $this->content( array( "departments-$sales-location-$place" ), array( 'post_status' => 'draft' ) ), "department-$sales-location-$place" );
		$leader  = Grants::person( 'head_of_location', Scope::location( $place ) );
		Assignments::add( $head, array( 'department' => $sales ) );
		$suppress = $wpdb->suppress_errors();
		foreach ( array(
			'grants'      => 'intrapress_grants',
			'assignments' => 'intrapress_assignments',
			'tree'        => 'parent AS value',
			'inheritance' => 'field.meta_value AS value',
			'rules'       => 'kind.taxonomy',
			'own'         => "AND post_type IN ( '" . implode( "', '", Audiences::types() ) . "' ) LIMIT 1",
		) as $name => $part ) {
			\IntraPress\Permissions\Grants::forget();
			\IntraPress\Assignments\Assignments::forget();
			Term_Map::forget();
			Access::forget();
			wp_cache_set_posts_last_changed();
			$break = static fn ( string $query ): string => str_contains( $query, $part ) ? 'SELECT NOTHING FROM' : $query;
			add_filter( 'query', $break );
			$this->assertSame( array(), $this->seen( $leader ), "$name: a rule that cannot be read is not within an area." );
			$this->assertSame( array(), $this->seen( $head ), $name );
			$this->assertFalse( current_user_can( 'read_post', $content ), $name );
			$this->assertFalse( current_user_can( 'edit_post', $content ), $name );
			$this->assertTrue( current_user_can( 'edit_post', $free ), 'What has no audience goes on.' );
			remove_filter( 'query', $break );
			$this->assertSame( array( $content, $local ), $this->seen( $head ), "$name: an error is not kept." );
			$this->assertSame( array( $local ), $this->seen( $leader ), "$name: an error is not kept." );
		}

		// Which ones are closed is only a question for authors, for the whole organization, and for whoever writes to everybody.
		$own    = $this->content( array( "departments-$sales" ), array( 'post_author' => $leader ) );
		$people = array( $leader, Grants::administrator(), Grants::person( 'human_resources', Scope::organization() ) );
		Assignments::add( $people[2], array( 'department' => $sales ) );
		$expected = array( array( $local, $own ), array( $content, $local, $own ), array( $content, $own ) );
		foreach ( Term_Store::names() as $taxonomy ) {
			$break = static fn ( string $query ): string => str_contains( $query, "kind.taxonomy IN ( '$taxonomy' )" ) ? 'SELECT NOTHING FROM' : $query;
			Term_Map::forget();
			add_filter( 'query', $break );
			$this->assertSame( array( array(), array(), array() ), array_map( fn ( int $person ): array => $this->seen( $person ), $people ), $taxonomy );
			remove_filter( 'query', $break );
			$this->assertSame( $expected, array_map( fn ( int $person ): array => $this->seen( $person ), $people ), "$taxonomy: an error is not kept." );
		}
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * The rules of one content are not read one by one, and a page with many contents asks nothing for each.
	 */
	/**
	 * WordPress keeps that a post has no terms if the database gives no answer. A content without a rule is open to its author, and one of a committee is not.
	 */
	public function test_an_empty_list_of_rules_is_checked(): void {
		global $wpdb;
		$author = Grants::person( '', null, array( 'role' => 'editor' ) );
		$closed = $this->content( array(), array( 'post_author' => $author ) );
		$draft  = $this->content( array(), array( 'post_author' => $author, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		Notices::force( $closed, 'committee-4' );
		$suppress = $wpdb->suppress_errors();
		$break    = static fn ( string $query ): string => str_contains( $query, 'object_id IN' ) ? 'SELECT NOTHING FROM' : $query;
		wp_cache_flush();
		add_filter( 'query', $break );
		_prime_post_caches( array( $closed, $draft ), true );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( array(), get_object_term_cache( $closed, Audiences::TAXONOMY ), 'As WordPress has it.' );
		$sees = static fn ( int $id ): bool => Reader::of( $author )->may_read( get_post( $id ) );
		$this->assertFalse( $sees( $closed ) );
		$this->assertTrue( $sees( $draft ) );
		$before = $wpdb->num_queries;
		$this->assertTrue( $sees( $draft ) );
		$this->assertSame( $before, $wpdb->num_queries, 'It is checked once.' );
		Notices::force( $draft, 'committee-4' );
		$this->assertFalse( $sees( $draft ), 'And again after a change.' );

		$other = $this->content( array( 'organization' ), array( 'post_author' => $author, 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertTrue( $sees( $other ) );
		$break = static fn ( string $query ): string => str_contains( $query, 'relation.object_id = ' ) && str_contains( $query, Senders::TAXONOMY ) ? 'SELECT NOTHING FROM' : $query;
		wp_cache_flush();
		$wpdb->suppress_errors();
		add_filter( 'query', $break );
		$this->assertFalse( $sees( $other ), 'It could be one of a committee.' );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		$this->assertTrue( $sees( $other ) );

		$sales = 'departments-' . Departments::add( 'Sales' );
		Notices::force( $draft, $sales );
		wp_cache_set( $draft, array( get_term_by( 'slug', $sales, Audiences::TAXONOMY )->term_id, 987654321 ), Audiences::TAXONOMY . '_relationships' );
		$this->assertCount( 2, get_object_term_cache( $draft, Audiences::TAXONOMY ) );
		$this->assertFalse( $sees( $draft ), 'A rule WordPress cannot find is not one less.' );
	}

	/**
	 * What stands below a content, such as a page of a manual, has an audience of its own. It is no part of the other one, as a file is.
	 */
	public function test_a_content_below_another_one_has_its_own_audience(): void {
		$sales = Departments::add( 'Sales' );
		$it    = Departments::add( 'IT' );
		$above = $this->content( array( "departments-$sales" ) );
		$below = $this->content( array( "departments-$it" ), array( 'post_parent' => $above ) );
		$this->assertSame( $above, get_post( $below )->post_parent );
		foreach ( array(
			array( $sales, $above ),
			array( $it, $below ),
		) as list( $department, $content ) ) {
			$person = Grants::person();
			Assignments::add( $person, array( 'department' => $department ) );
			$this->assertSame( array( $content ), $this->seen( $person ) );
			$this->assertSame( array( $content === $above, $content === $below ), array( user_can( $person, 'read_post', $above ), user_can( $person, 'read_post', $below ) ) );
		}
	}

	/**
	 * On a site without contents other plugins and themes notice nothing.
	 */
	public function test_without_contents_every_query_is_left_as_it_is(): void {
		Notices::without_types(
			function (): void {
				$query = new WP_Query( array( 'post_type' => 'any', 'suppress_filters' => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPressVIPMinimum -- A pair.
				$this->assertTrue( $query->get( 'suppress_filters' ) );
				$this->assertSame( array( '1 = 1', '1 = 1' ), array( Reader::of( 0 )->where( 'p' ), Reader::of( 0 )->where_comment( 'c' ) ) );
				$this->assertFalse( Contents::has_written( Grants::administrator() ) );
			}
		);
	}

	/**
	 * With the audience alone MariaDB reads every content from the table instead of the index by date: 630 ms instead of 20 with 50,000 of them. It was so for whoever wrote nothing.
	 */
	public function test_the_condition_keeps_the_database_in_its_index(): void {
		$person = Grants::person();
		$this->content( array( 'organization' ) );
		Assignments::add( $person, array( 'location' => Locations::add() ) );
		$where = Reader::of( $person )->where( 'p', array( Notices::TYPE ) );
		$this->assertStringContainsString( ' OR ', $where );
		$this->assertStringNotContainsString( 'NOT EXISTS', $where, 'Most people need no more than their rules.' );
		$this->assertStringNotContainsString( 'NOT IN', $where, 'The shorter form asks for no other types.' );
		$this->assertStringNotContainsString( 'post_parent', Reader::of( $person )->where( 'p', array( 'post', Notices::TYPE ) ), 'Without files nobody has to ask for the content of one: 1,700 ms for ten posts.' );
		$this->assertStringContainsString( 'post_parent', Reader::of( $person )->where( 'p', array( 'any' ) ) );
		$all = Reader::of( $person )->where( 'p' ) . Reader::of( $person )->where_comment( 'c' );
		$this->assertSame( $all, $GLOBALS['wpdb']->remove_placeholder_escape( $all ), 'WordPress writes another word for each percent sign in every request, so nothing would be found again in a persistent cache.' );
		$lists = substr_count( Reader::of( $person )->where_comment( 'c' ), 'LIMIT' );
		$this->assertSame( 2, $lists, 'Without it the database reads the post of each comment: 880 ms to count 5,000, on every screen.' );
	}

	public function test_the_number_of_queries_does_not_grow_with_the_contents(): void {
		$departments = Departments::add_many();
		$person      = Grants::person( 'head_of_department', Scope::department( $departments[0] ) );
		Assignments::add( $person, array( 'department' => $departments[3] ) );
		$ask = function () use ( $person ): array {
			wp_cache_flush();
			return Query_Count::of( fn (): array => array_filter( $this->seen( $person ), static fn ( int $id ): bool => current_user_can( 'read_post', $id ) && current_user_can( 'edit_post', $id ) ) );
		};
		Notices::send_as( $this->content( array( "departments-$departments[3]" ), array( 'post_author' => $person ) ), "department-$departments[0]" );
		$few = $ask();
		foreach ( array_slice( $departments, 0, 40 ) as $department ) {
			Notices::send_as( $this->content( array( "departments-$department", "department-$department" ) ), "department-$department" );
		}
		$this->assertSame( array(), Query_Count::grown( $few, $ask() ) );
		$this->assertGreaterThan( 5, count( $this->seen( $person ) ) );
	}

	/**
	 * The keys hold IDs of departments and committees. No template tag and no part of the API may print them.
	 */
	public function test_no_reader_gets_the_rules_or_the_sender(): void {
		$sales  = Departments::add( 'Sales' );
		$member = Grants::person();
		Assignments::add( $member, array( 'department' => $sales ) );
		$id = Notices::send_as( $this->content( array( "departments-$sales" ) ), "department-$sales" );
		wp_set_current_user( $member );
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test does not know the type.
		$GLOBALS['post']           = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
		setup_postdata( $GLOBALS['post'] );
		$printed = get_echo( 'the_taxonomies' ) . implode( ' ', get_the_taxonomies( $id ) ) . implode( ' ', get_post_class( '', $id ) ) . implode( ' ', array_map( static fn ( string $name ): string => get_echo( 'wp_list_categories', array( array( 'taxonomy' => $name ) ) ), Term_Store::names() ) ) . wp_json_encode( array( get_terms(), get_terms( array( 'taxonomy' => array( 'category', ...Term_Store::names() ) ) ) ) ) . wp_json_encode( rest_do_request( "/wp/v2/notices/$id" )->get_data() );
		$this->assertDoesNotMatchRegularExpression( "/departments?-$sales/", $printed );
		$this->assertStringContainsString( 'Notice', $printed );
		$this->assertSame( '', trim( implode( '', get_the_taxonomies( $id ) ) ), 'Not even that there is an audience.' );
		foreach ( Term_Store::names() as $name ) {
			// A block can name terms by their ID.
			$term = get_the_terms( $id, $name )[0];
			$this->assertSame( array(), get_terms( array( 'include' => $term->term_id, 'hide_empty' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertSame( array(), get_terms( array( 'name' => $term->name, 'hide_empty' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertSame( array(), get_terms( array( 'taxonomy' => $name, 'hide_empty' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertNotContains( $name, array_column( get_terms( array( 'get' => 'all' ) ), 'taxonomy' ) );
			$this->assertNotNull( term_exists( $term->term_id, $name ), 'WordPress asks so before it sets one.' );
			foreach ( array( "/wp/v2/taxonomies/$name", "/wp/v2/$name" ) as $route ) {
				$this->assertContains( rest_do_request( $route )->get_status(), array( 403, 404 ) );
			}
			$this->assertTrue( References::is_never_in_menus( $name ) );
			$this->assertSame( '_update_generic_term_count', get_taxonomy( $name )->update_count_callback, 'The number is that of all, and nobody sees it.' );
		}
	}
}
