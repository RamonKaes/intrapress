<?php
/**
 * Tests for the senders of contents.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Rule_Terms;
use IntraPress\Audience\Rule_Type;
use IntraPress\Audience\Sender_Terms;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Capabilities;
use IntraPress\Database\Term_Map;
use IntraPress\Locations\Deletion;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Departments as Type;
use IntraPress\Organization\Obstacle;
use IntraPress\Organization\Term_Deletion;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Table_Audit;
use WP_Error;
use WP_Query;
use WP_UnitTestCase;
use WPDieException;

/**
 * Holds in whose name a content is written, what is refused, and that nothing it names can be deleted. That WordPress shows and writes no sender is held together with the audience, by `VisibilityTest`, `AudienceRulesTest` and `LeakTest`.
 *
 * @covers \IntraPress\Audience\Editor
 * @covers \IntraPress\Audience\Sender_Terms
 * @covers \IntraPress\Audience\Senders
 * @covers \IntraPress\Audience\Term_Store
 * @covers \IntraPress\Audit\Audience_Changes
 * @covers \IntraPress\Locations\Deletion
 * @covers \IntraPress\Organization\Term_Deletion
 */
final class SendersTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Notices::register();
		Departments::restore_fields();
	}

	public function tear_down(): void {
		Notices::unregister();
		parent::tear_down();
	}

	/**
	 * Returns the keys a content has.
	 *
	 * @param int $post_id ID of the content.
	 * @return string[]
	 */
	private static function keys( int $post_id ): array {
		return Term_Store::stored( $post_id, Senders::TAXONOMY );
	}

	/**
	 * Stored is what stands here. If a key gets another form, contents lose their sender.
	 */
	public function test_each_sender_has_a_key_that_never_changes(): void {
		$keys = array(
			'organization'             => Scope::organization(),
			'human_resources'          => Scope::human_resources(),
			'location-3'               => Scope::location( 3 ),
			'department-12'            => Scope::department( 12 ),
			'department-12-location-3' => Scope::team( 12, 3 ),
			'committee-9'              => Scope::committee( 9 ),
		);
		foreach ( $keys as $key => $sender ) {
			$this->assertSame( $key, Senders::key( $sender ) );
			$this->assertEquals( $sender, Senders::from_key( $key ) );
			$this->assertSame( $key, sanitize_title( $key ), 'WordPress stores it as it is.' );
		}
		$this->assertSame( '', Senders::key( Scope::person( 1 ) ) );
		foreach ( array( '', 'person-1', 'departments-12', 'department-0', 'department-012', 'department-12-location-0', 'department-0-location-3', 'location-3-department-12', 'location-3x', "location-3\n", 'location--3', 'location-99999999999999999999', 'region-4', 'organization-1', 'Organization', 'project_group-4' ) as $key ) {
			$this->assertNull( Senders::from_key( $key ), $key );
		}
	}

	public function test_a_content_has_one_sender(): void {
		$sales = Departments::add( 'Sales' );
		$id    = Notices::add();
		$this->assertNull( Senders::of( $id ) );
		Log_Data::clear();
		$this->assertEquals( Scope::department( $sales ), Editor::send_as( $id, Scope::department( $sales ) ) );
		$this->assertEquals( Scope::department( $sales ), Senders::of( $id ) );
		Editor::send_as( $id, Scope::department( $sales ) );
		Editor::send_as( $id, Scope::human_resources() );
		$this->assertSame( array( 'human_resources' ), self::keys( $id ) );
		$this->assertSame(
			array(
				"sender_changed 0 {\"sender\":\"\"}>{\"sender\":\"department-$sales\"}",
				"sender_changed 0 {\"sender\":\"department-$sales\"}>{\"sender\":\"human_resources\"}",
			),
			Log_Data::lines(),
			'The same one again is no change.'
		);

		wp_set_object_terms( $id, 'location-3', Senders::TAXONOMY, true );
		$this->assertSame( 'intrapress_sender_unclear', Senders::of( $id )->get_error_code(), 'Other code gave it a second one.' );
		Editor::send_as( $id, Scope::organization() );
		$this->assertSame( array( 'organization' ), self::keys( $id ) );
		Notices::send_as( $id, 'project_group-4' );
		$this->assertSame( 'intrapress_sender_unclear', Senders::of( $id )->get_error_code(), 'One of a later version is not none.' );
		// As in a list, for which WordPress reads the terms of all posts at once.
		update_object_term_cache( $id, Notices::TYPE );
		$this->assertSame( 'intrapress_sender_unclear', Senders::of( $id )->get_error_code() );
		$this->assertSame( array( 'project_group-4' ), Term_Store::keys( $id, Senders::TAXONOMY ) );
	}

	/**
	 * Who may read the log does not belong to a committee because of that.
	 */
	public function test_the_log_says_nothing_about_a_committee(): void {
		$id = Notices::send_as( Notices::add(), 'committee-9' );
		Log_Data::clear();
		Editor::send_as( $id, Scope::organization() );
		$this->assertSame( array( 'sender_changed 0 >' ), Log_Data::lines() );
	}

	public function test_what_is_no_sender_is_refused_and_changes_nothing(): void {
		$sales    = Departments::add( 'Sales' );
		$archived = Departments::add( 'Archived' );
		update_term_meta( $archived, Archive::KEY, true );
		$draft = Locations::add( array(), array( 'post_status' => 'draft' ) );
		$id    = Notices::add();
		Editor::send_as( $id, Scope::organization() );
		Log_Data::clear();
		foreach ( array(
			'The department does not exist.'        => Scope::department( 987654321 ),
			'The department is archived'            => Scope::department( $archived ),
			'The location does not exist.'          => Scope::location( 987654321 ),
			'The location is a draft'               => Scope::location( $draft ),
			'The location is a draft or'            => Scope::team( $sales, $draft ),
			'There are no committees yet.'          => Scope::committee( 9 ),
			'A person cannot be the sender.'        => Scope::person( 1 ),
			'The department is archived, so no new' => Scope::team( $archived, Locations::add() ),
		) as $reason => $sender ) {
			$error = Editor::send_as( $id, $sender );
			$this->assertInstanceOf( WP_Error::class, $error );
			$this->assertStringStartsWith( $reason, $error->get_error_message() );
			$this->assertSame( 'intrapress_sender_refused', $error->get_error_code() );
			$this->assertSame( array( 'sender' => $error->get_error_message() ), $error->get_error_data()['params'] );
			$this->assertSame( 400, $error->get_error_data()['status'] );
		}
		$this->assertSame( array( 'organization' ), self::keys( $id ) );
		$this->assertStringNotContainsString( 'sender_changed', implode( ' ', Log_Data::lines() ) );
		foreach ( array( self::factory()->post->create(), 987654321 ) as $other ) {
			$this->assertSame( 'intrapress_sender_unknown', Editor::send_as( $other, Scope::organization() )->get_error_code() );
		}
	}

	/**
	 * What somebody could give away without a right there would be taken from those who have it.
	 */
	public function test_the_right_is_asked_for_the_old_and_the_new_sender(): void {
		$sales = Departments::add( 'Sales' );
		$it    = Departments::add( 'IT' );
		$id    = Notices::add();
		$asked = array();
		$may   = function ( Scope $sender, array $areas ) use ( &$asked, $sales ): bool {
			$asked[] = Senders::key( $sender );
			$this->assertSame( array(), $areas );
			return "department-$sales" === Senders::key( $sender );
		};
		$this->assertEquals( Scope::department( $sales ), Editor::send_as( $id, Scope::department( $sales ), $may ) );
		$this->assertSame( array( "department-$sales" ), $asked );
		$asked = array();
		$error = Editor::send_as( $id, Scope::department( $it ), $may );
		$this->assertSame( array( "department-$sales", "department-$it" ), $asked );
		$this->assertSame( 'You are not allowed to write in the name of this sender.', $error->get_error_message() );
		Notices::send_as( $id, "department-$it" );
		$this->assertInstanceOf( WP_Error::class, Editor::send_as( $id, Scope::department( $sales ), $may ) );
		$this->assertSame( array( "department-$it" ), self::keys( $id ) );
		Notices::send_as( $id, 'project_group-4' );
		$this->assertInstanceOf( WP_Error::class, Editor::send_as( $id, Scope::department( $sales ), static fn (): bool => true ), 'Nobody has a right for one this version does not know.' );
		// A department that is not there gets the same answer as one without a right.
		$this->assertSame( $error->get_error_message(), Editor::send_as( $id, Scope::department( 987654321 ), $may )->get_error_message() );
	}

	/**
	 * If the request ends in the middle, the content must not be there for more people than before or than wanted.
	 */
	public function test_between_the_old_and_the_new_sender_nobody_gets_more(): void {
		wp_set_current_user( Grants::administrator() );
		$sales = Departments::add( 'Sales' );
		$id    = Notices::send_as( Notices::add( array( 'organization', "departments-$sales" ) ), 'human_resources' );
		$seen  = array();
		$look  = static function () use ( &$seen, $id ): void {
			clean_object_term_cache( $id, Notices::TYPE );
			$seen[] = array( ...self::keys( $id ), ...Notices::keys( $id ) );
		};
		add_action( 'added_term_relationship', $look );
		add_action( 'deleted_term_relationships', $look );
		$rule = Rule::from_key( "departments-$sales" );
		$this->assertNull( Editor::address( $id, Scope::department( $sales ), array( $rule ), Capabilities::may_send_as( $id ) ) );
		$this->assertSame( array( 'human_resources', "departments-$sales" ), $seen[0], 'The rule that goes is gone first.' );
		$this->assertSame( array( "department-$sales", "departments-$sales" ), end( $seen ) );
		$this->assertSame( array(), array_filter( $seen, static fn ( array $keys ): bool => in_array( "department-$sales", $keys, true ) && in_array( 'organization', $keys, true ) ) );

		$seen = array();
		$this->assertNull( Editor::address( $id, Scope::human_resources(), array( $rule, Rule::from_key( 'organization' ) ), Capabilities::may_send_as( $id ) ) );
		$this->assertSame( array(), array_filter( $seen, static fn ( array $keys ): bool => in_array( "department-$sales", $keys, true ) && in_array( 'organization', $keys, true ) ), 'The new rule comes last.' );
		$this->assertSame( array( 'human_resources', "departments-$sales", 'organization' ), end( $seen ) );
	}

	/**
	 * Whoever may write to everybody in one name could give the content another one afterwards that may not.
	 */
	public function test_another_sender_needs_the_right_for_the_whole_audience(): void {
		$sales  = Departments::add( 'Sales' );
		$person = Grants::person( 'human_resources' );
		Grants::add( $person, 'editor', Scope::department( $sales ) );
		wp_set_current_user( $person );
		$reason = static function ( string $before, array $rules, Scope $sender ): string {
			$id = Notices::send_as( Notices::add(), $before );
			foreach ( $rules as $rule ) {
				Notices::force( $id, $rule );
			}
			$answer = Editor::send_as( $id, $sender, Capabilities::may_send_as( $id ) );
			return $answer instanceof WP_Error ? $answer->get_error_message() : '';
		};
		$here   = Scope::department( $sales );
		$hr     = Scope::human_resources();
		$name   = 'You are not allowed to write in the name of this sender.';
		$reach  = 'You are not allowed to write to everybody this content is meant for in the name of this sender.';
		$rule   = "departments-$sales";
		foreach ( array(
			'human resources to Sales, for everybody'  => array( $reach, 'human_resources', array( 'organization' ), $here ),
			'... for Sales and everybody'              => array( $reach, 'human_resources', array( $rule, 'organization' ), $here ),
			'... for Sales'                            => array( '', 'human_resources', array( $rule ), $here ),
			'... for nobody yet'                       => array( '', 'human_resources', array(), $here ),
			'Sales to human resources, for everybody'  => array( $reach, "department-$sales", array( 'organization' ), $hr ),
			'... for Sales, and then for more'         => array( '', "department-$sales", array( $rule ), $hr ),
			'the first one, for everybody'             => array( $reach, '', array( 'organization' ), $here ),
			'the first one, for everybody, their name' => array( '', '', array( 'organization' ), $hr ),
			'the organization'                         => array( $name, '', array( $rule ), Scope::organization() ),
			'taken from the organization'              => array( $name, 'organization', array( $rule ), $here ),
			'for a committee'                          => array( $reach, '', array( 'committee-4' ), $hr ),
			'for something of a later version'         => array( 'This content has a rule for its audience that this version does not know.', '', array( $rule, 'project-4' ), $here ),
		) as $case => $values ) {
			$expected = array_shift( $values );
			$this->assertSame( $expected, $reason( ...$values ), $case );
		}
		$id = Notices::add( array( $rule ) );
		Notices::force( $id, 'project-4' );
		wp_set_current_user( Grants::person() );
		$this->assertSame( $name, Editor::send_as( $id, $here, Capabilities::may_send_as( $id ) )->get_error_message(), 'Without the right nobody learns of the rule either.' );
	}

	public function test_what_is_a_sender_is_not_deleted(): void {
		wp_set_current_user( Grants::administrator() );
		$refusal = function ( int $term_id ): string {
			try {
				wp_delete_term( $term_id, Type::NAME );
			} catch ( WPDieException $e ) {
				return $e->getMessage();
			}
			return '';
		};
		$sales   = Departments::add( 'Sales' );
		$team    = Departments::add( 'Team' );
		$free    = Departments::add( 'Free' );
		$hamburg = Locations::add();
		$munich  = Locations::add();
		$one     = Notices::send_as( Notices::add(), "department-$sales" );
		$two     = Notices::send_as( Notices::add(), "department-$team-location-$hamburg" );
		$three   = Notices::send_as( Notices::add(), "location-$munich" );
		// An ID that only begins the same is another one.
		Notices::send_as( Notices::add(), 'department-' . $free * 10 );
		foreach ( array( 'publish', 'draft', 'trash' ) as $status ) {
			foreach ( array( $one, $two, $three ) as $id ) {
				wp_update_post(
					array(
						'ID'          => $id,
						'post_status' => $status,
					)
				);
			}
			foreach ( array( $sales, $team ) as $used ) {
				$this->assertStringContainsString( 'cannot be deleted while a content is written in its name, also one in the Trash.', $refusal( $used ), $status );
				$this->assertFalse( current_user_can( 'delete_term', $used ) );
				$this->assertSame( Obstacle::Sender, Term_Deletion::obstacle( $used, Type::NAME ) );
			}
			foreach ( array( $hamburg, $munich ) as $used ) {
				$this->assertTrue( Deletion::is_used( $used ) );
				$this->assertFalse( wp_delete_post( $used, true ) );
			}
		}
		$this->assertTrue( Term_Deletion::prime( Type::NAME ) );
		$this->assertSame( array( Obstacle::Sender, Obstacle::Sender, null ), array_map( static fn ( int $id ): ?Obstacle => Term_Deletion::obstacle( $id, Type::NAME ), array( $sales, $team, $free ) ) );
		Term_Deletion::forget();
		$this->assertSame( '', $refusal( $free ) );

		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		$break    = Table_Audit::breaks_terms_of( Senders::TAXONOMY );
		$other    = Departments::add( 'Other' );
		$place    = Locations::add();
		add_filter( 'query', $break );
		$this->assertStringContainsString( 'could not be read, so nothing was deleted.', $refusal( $other ) );
		$this->assertNotNull( get_term( $other, Type::NAME ) );
		$this->assertFalse( Term_Deletion::prime( Type::NAME ) );
		$this->assertNull( Deletion::is_used( $place ) );
		$this->assertInstanceOf( WP_Error::class, Editor::send_as( $one, Scope::organization() ) );
		$this->assertInstanceOf( WP_Error::class, Term_Store::term_ids( $one, Senders::TAXONOMY ) );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );

		foreach ( array( $one, $two, $three ) as $id ) {
			wp_delete_post( $id, true );
		}
		$this->assertSame( array( '', '' ), array( $refusal( $sales ), $refusal( $team ) ) );
		$this->assertNotFalse( wp_delete_post( $hamburg, true ) );
	}

	/**
	 * Code of another plugin can change a term while it is added.
	 */
	public function test_a_sender_that_is_stored_in_another_way_is_an_error(): void {
		$id     = Notices::add();
		$change = static fn ( string $slug, object $term ): string => Senders::TAXONOMY === $term->taxonomy ? 'location-1' : $slug;
		add_filter( 'wp_unique_term_slug', $change, 10, 2 );
		$this->assertSame( 'intrapress_sender_unwritten', Editor::send_as( $id, Scope::department( Departments::add( 'New' ) ) )->get_error_code() );
		$this->assertSame( array(), self::keys( $id ) );
	}

	/**
	 * WordPress keeps the result of a query until a post changes, and what somebody sees depends on the sender.
	 */
	public function test_lists_are_asked_again_after_another_sender(): void {
		$id    = Notices::add();
		$stamp = wp_cache_get_last_changed( 'posts' );
		usleep( 1100 );
		Editor::send_as( $id, Scope::organization() );
		$first = wp_cache_get_last_changed( 'posts' );
		$this->assertNotSame( $stamp, $first );
		usleep( 1100 );
		wp_remove_object_terms( $id, 'organization', Senders::TAXONOMY );
		$this->assertNotSame( $first, wp_cache_get_last_changed( 'posts' ) );
	}

	/**
	 * Whoever leads one team has no right for the others of the department, whichever of them the database hands over first.
	 */
	public function test_the_senders_within_an_area(): void {
		$above = Departments::add( 'Above' );
		$sales = Departments::add( 'Sales', $above );
		$keys  = array( "department-$above", "department-$sales-location-7", "department-$sales-location-8", "department-$sales-location-9", 'location-8', 'location-88', 'committee-8', 'human_resources', 'organization', 'future-8' );
		foreach ( $keys as $key ) {
			Notices::send_as( Notices::add(), $key );
		}
		// WordPress finds no list of these terms.
		$wpdb  = $GLOBALS['wpdb'];
		$slugs = array_column( $wpdb->get_results( $wpdb->prepare( 'SELECT kind.term_taxonomy_id AS id, term.slug FROM %i AS kind INNER JOIN %i AS term ON term.term_id = kind.term_id WHERE kind.taxonomy = %s', $wpdb->term_taxonomy, $wpdb->terms, Senders::TAXONOMY ) ), 'slug', 'id' );
		$teams = array_slice( $keys, 1, 3 );
		foreach ( array(
			array( array( Scope::team( $sales, 7 ) ), array( $keys[1] ) ),
			array( array( Scope::team( $sales, 8 ) ), array( $keys[2] ) ),
			array( array( Scope::team( $sales, 9 ) ), array( $keys[3] ) ),
			array( array( Scope::department( $sales ) ), $teams ),
			array( array( Scope::department( $above ) ), array( $keys[0], ...$teams ) ),
			array( array( Scope::location( 8 ) ), array( $keys[2], 'location-8' ) ),
			array( array( Scope::location( 9 ), Scope::team( $sales, 8 ) ), array( $keys[2], $keys[3] ) ),
			array( array( Scope::committee( 8 ), Scope::human_resources() ), array( 'committee-8', 'human_resources' ) ),
			array( array( Scope::organization() ), array() ),
			array( array(), array() ),
		) as list( $areas, $expected ) ) {
			$found = Sender_Terms::within( $areas );
			$this->assertIsArray( $found );
			$this->assertEqualsCanonicalizing( $expected, array_map( static fn ( int $id ): string => $slugs[ $id ], $found ), (string) wp_json_encode( $areas ) );
		}
	}

	/**
	 * The database leaves out the keys that are known and open. One it leaves out by mistake would open what a committee writes, or a rule of a later version, to everybody with a right for the whole organization.
	 */
	public function test_the_database_and_the_plugin_agree_which_keys_are_closed(): void {
		global $wpdb;
		$parts = array( 'organization', 'human_resources', 'department-', 'departments-', 'location-', 'region-', 'position-', 'committee-', '-location-', '-region-', '-position-', '-', '0', '1', '12', '999999999999999999', '9999999999999999999' );
		$keys  = array( 'organization', 'human_resources', 'department-5', 'department-5-location-7', 'location-7', 'committee-4', 'departments-5-region-3-position-2', 'department-5-location-7-', 'future-7', '' );
		for ( $i = 0; $i < 600; $i++ ) {
			$keys[] = implode( '', array_map( static fn (): string => $parts[ wp_rand( 0, count( $parts ) - 1 ) ], range( 1, wp_rand( 1, 5 ) ) ) );
		}
		$keys   = array_values( array_unique( $keys ) );
		$closed = array_fill_keys( Term_Store::names(), array() );
		foreach ( $keys as $key ) {
			$wpdb->insert( $wpdb->terms, array( 'name' => $key, 'slug' => $key ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$term_id = $wpdb->insert_id;
			$is_open = array(
				Audiences::TAXONOMY => Rule_Type::Committee !== ( Rule::from_key( $key )->type ?? Rule_Type::Committee ),
				Senders::TAXONOMY   => Scope_Type::Committee !== ( Senders::from_key( $key )->type ?? Scope_Type::Committee ),
			);
			foreach ( $is_open as $taxonomy => $is ) {
				$wpdb->insert( $wpdb->term_taxonomy, array( 'term_id' => $term_id, 'taxonomy' => $taxonomy, 'description' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
				if ( ! $is ) {
					$closed[ $taxonomy ][] = $wpdb->insert_id;
				}
			}
		}
		Term_Map::forget();
		$this->assertSame( '', $wpdb->last_error );
		$this->assertEqualsCanonicalizing( $closed[ Audiences::TAXONOMY ], Rule_Terms::closed() );
		$this->assertEqualsCanonicalizing( $closed[ Senders::TAXONOMY ], Sender_Terms::closed() );
		$this->assertLessThan( count( $keys ), count( $closed[ Audiences::TAXONOMY ] ) );
	}
}
