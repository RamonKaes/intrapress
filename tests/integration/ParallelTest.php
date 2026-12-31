<?php
/**
 * Tests with real requests at the same time.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Assignments\Editor;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Database\Schema;
use IntraPress\Info_Pages\Post_Type as Info_Type;
use IntraPress\Locations\Post_Type;
use IntraPress\Options;
use IntraPress\Organization\Departments as Type;
use IntraPress\Organization\Positions;
use IntraPress\Permissions\Administrators;
use IntraPress\Permissions\Editor as Permissions_Editor;
use IntraPress\Permissions\Grants as Reader;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Role_Status;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Parallel;
use WP_UnitTestCase;

/**
 * Covers what has to hold when two people change the organization in the same moment.
 *
 * What it sees was red without the lock, each test by itself. It does not see other changes than those it names.
 *
 * @covers \IntraPress\Database\Lock
 * @covers \IntraPress\Assignments\Editor
 * @covers \IntraPress\Audience\Editor
 * @covers \IntraPress\Info_Pages\Creation
 * @covers \IntraPress\Permissions\Editor
 * @covers \IntraPress\Permissions\Last_Administrator
 * @covers \IntraPress\Locations\Deletion
 * @covers \IntraPress\Visibility\Tree_Changes
 * @covers \IntraPress\Organization\Departments
 * @covers \IntraPress\Organization\Term_Deletion
 */
final class ParallelTest extends WP_UnitTestCase {

	/**
	 * Number of processes that do the same.
	 */
	private const MANY = 6;

	/**
	 * Accounts that were there before.
	 *
	 * @var int[]
	 */
	private array $users;

	/**
	 * Grants that were there before.
	 *
	 * @var int[]
	 */
	private array $grants;

	/**
	 * Commits everything from here on, so that the processes see it.
	 */
	public function set_up(): void {
		parent::set_up();
		$this->users  = array_map( 'intval', $GLOBALS['wpdb']->get_col( "SELECT ID FROM {$GLOBALS['wpdb']->users}" ) );
		$this->grants = array_map( 'intval', $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SELECT id FROM %i', Schema::table( 'grants' ) ) ) );
		$this->assertNotEmpty( $this->grants, 'That of the administrator, with whom the processes ask the REST API.' );
	}

	/**
	 * Removes what the processes and this test have written, since no transaction is left that could be rolled back.
	 */
	public function tear_down(): void {
		global $wpdb;
		self::commit_transaction();
		wp_cache_flush();
		$wpdb->delete( $wpdb->options, array( 'option_name' => Options::ORGANIZATION_LOCK ) );
		foreach ( array( 'assignments', 'audit_log' ) as $table ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::table( $table ) ) );
		}
		foreach ( array_diff( array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i', Schema::table( 'grants' ) ) ) ), $this->grants ) as $id ) {
			$wpdb->delete( Schema::table( 'grants' ), array( 'id' => $id ) );
		}
		// Nobody is logged in here, so a query of WordPress finds no contents.
		foreach ( $wpdb->get_col( $wpdb->prepare( 'SELECT ID FROM %i WHERE post_type IN ( %s, %s, %s )', $wpdb->posts, Notices::TYPE, Post_Type::NAME, Info_Type::NAME ) ) as $id ) {
			wp_delete_post( (int) $id, true );
		}
		delete_option( Options::AUDIENCE_REGIONS );
		foreach ( array( ...Term_Store::names(), Post_Type::REGION, Type::NAME, Positions::NAME ) as $taxonomy ) {
			$ids = get_terms(
				array(
					'taxonomy'   => $taxonomy,
					'hide_empty' => false,
					'fields'     => 'ids',
				)
			);
			// Children first, since they have the higher ID or were moved to the top.
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET parent = 0 WHERE taxonomy = %s', $wpdb->term_taxonomy, $taxonomy ) );
			wp_cache_flush();
			foreach ( $ids as $id ) {
				wp_delete_term( $id, $taxonomy );
			}
		}
		foreach ( array_diff( array_map( 'intval', $wpdb->get_col( "SELECT ID FROM {$wpdb->users}" ) ), $this->users ) as $user_id ) {
			self::delete_user( $user_id );
		}
		delete_option( Parallel::COUNTER );
		$wpdb->delete( $wpdb->options, array( 'option_name' => Options::ORGANIZATION_LOCK ) );
		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i', Schema::table( 'audit_log' ) ) );
		self::commit_transaction();
		Notices::unregister();
		parent::tear_down();
	}

	/**
	 * Lets the processes see what this test has written, runs them, and lets this test see what they have written.
	 *
	 * @param array<int, array{0: callable-string|array{string, string}, 1: mixed[], 2?: int}> $calls Functions with their arguments.
	 * @return string[]
	 */
	private function run_at_once( array $calls ): array {
		self::commit_transaction();
		$answers = Parallel::run( $calls );
		self::commit_transaction();
		wp_cache_flush();

		return $answers;
	}

	/**
	 * Returns a call that adds an assignment.
	 *
	 * @param int                  $user_id ID of the person.
	 * @param array<string, mixed> $values  Values.
	 * @return array{array{string, string}, mixed[]}
	 */
	private static function adding( int $user_id, array $values ): array {
		return array( array( Editor::class, 'add' ), array( array( 'user' => $user_id ) + $values + array( 'first_day' => '2020-01-01' ) ) );
	}

	public function test_only_one_of_many_has_the_lock_also_after_one_died_with_it(): void {
		global $wpdb;
		update_option( Parallel::COUNTER, '0', false );
		// It is there already if somebody was made administrator when the tables were created.
		$wpdb->replace(
			$wpdb->options,
			array(
				'option_name'  => Options::ORGANIZATION_LOCK,
				'option_value' => ( time() - 1 ) . ' dead',
			)
		);
		$answers = $this->run_at_once( array_fill( 0, 8, array( array( Parallel::class, 'count_up' ), array() ) ) );

		$this->assertSame( array_fill( 0, 8, 'ok' ), $answers );
		$this->assertSame( '8', get_option( Parallel::COUNTER ), 'Nobody has overwritten the number of another.' );
		$this->assertSame( '0', $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, Options::ORGANIZATION_LOCK ) ), 'It is free again.' );
	}

	public function test_nothing_changes_while_somebody_else_keeps_the_lock(): void {
		global $wpdb;
		$person   = self::factory()->user->create();
		$top      = Departments::add( 'Top' );
		$other    = Departments::add( 'Other' );
		$location = Locations::add();
		$wpdb->delete( $wpdb->options, array( 'option_name' => Options::ORGANIZATION_LOCK ) );
		$wpdb->insert(
			$wpdb->options,
			array(
				'option_name'  => Options::ORGANIZATION_LOCK,
				'option_value' => ( time() + MINUTE_IN_SECONDS ) . ' another',
			)
		);
		$answers = $this->run_at_once(
			array(
				self::adding( $person, array( 'department' => $top ) ),
				array( 'wp_update_term', array( $other, Type::NAME, array( 'parent' => $top ) ) ),
				array( 'wp_delete_post', array( $location, true ) ),
				array( 'wp_delete_term', array( $other, Type::NAME ) ),
				array( array( Parallel::class, 'request' ), array( 'POST', "/intrapress/v1/departments/$other", array( 'parent' => $top ) ) ),
				array( array( Parallel::class, 'request' ), array( 'POST', '/intrapress/v1/departments', array( 'name' => 'New' ) ) ),
				array( array( Parallel::class, 'request' ), array( 'DELETE', "/intrapress/v1/departments/$other", array( 'force' => true ) ) ),
			)
		);

		$locked = 'intrapress_organization_locked';
		$this->assertStringContainsString( 'Somebody else is changing the organization right now', $answers[3] );
		unset( $answers[3] );
		// WordPress has no way to refuse a parent there, so the old one stays and the form says why.
		$this->assertSame(
			array(
				$locked,
				'ok',
				'refused',
				4 => $locked,
				5 => $locked,
				6 => $locked,
			),
			$answers
		);
		$this->assertSame( array(), Assignments::of( $person ) );
		$this->assertSame( 0, get_term( $other )->parent );
		$this->assertSame(
			array(),
			get_terms(
				array(
					'taxonomy'   => Type::NAME,
					'hide_empty' => false,
					'name'       => 'New',
				)
			)
		);
		$this->assertNotNull( get_post( $location ) );
		$this->assertStringEndsWith( ' another', $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, Options::ORGANIZATION_LOCK ) ), 'Nobody has freed the lock of another.' );
	}

	public function test_a_person_gets_one_main_location_only(): void {
		$person = self::factory()->user->create();
		$calls  = array();
		for ( $i = 0; $i < self::MANY; $i++ ) {
			$calls[] = self::adding( $person, array( 'location' => Locations::add() ) );
		}
		$answers = $this->run_at_once( $calls );

		sort( $answers );
		$this->assertSame( array( ...array_fill( 0, self::MANY - 1, 'intrapress_assignment_refused' ), 'ok' ), $answers );
		$this->assertCount( 1, Assignments::of( $person ) );
	}

	public function test_a_person_gets_one_marked_task_only(): void {
		$person = self::factory()->user->create();
		$calls  = array();
		for ( $i = 0; $i < self::MANY; $i++ ) {
			$calls[] = self::adding(
				$person,
				array(
					'department' => Departments::add( "Department $i" ),
					'main_task'  => true,
				)
			);
		}
		$answers = $this->run_at_once( $calls );

		$this->assertSame( array_fill( 0, self::MANY, 'ok' ), $answers );
		$this->assertCount( self::MANY, Assignments::of( $person ) );
		$this->assertCount( 1, preg_grep( '/ main$/', Assignments::of( $person ) ) );
	}

	public function test_a_double_click_transfers_once(): void {
		$person  = self::factory()->user->create();
		$old     = Assignments::add( $person, array( 'department' => Departments::add( 'Sales' ) ) );
		$new     = Departments::add( 'IT' );
		$values  = array(
			'department' => $new,
			'first_day'  => '2021-01-01',
		);
		$answers = $this->run_at_once( array_fill( 0, 3, array( array( Editor::class, 'transfer' ), array( $old->id, $values, $old->state() ) ) ) );

		sort( $answers );
		$this->assertSame( array( 'intrapress_assignment_changed', 'intrapress_assignment_changed', 'ok' ), $answers );
		$this->assertSame( array( "$old->department_id at 0 as 0: 2020-01-01 to 2020-12-31", "$new at 0 as 0: 2021-01-01 to open" ), Assignments::of( $person ) );
	}

	/**
	 * Returns what somebody is assigned to.
	 *
	 * @return array<string, array{string}>
	 */
	public function data_kinds(): array {
		return array(
			'department' => array( 'department' ),
			'position'   => array( 'position' ),
			'location'   => array( 'location' ),
		);
	}

	/**
	 * One of both has to be refused.
	 *
	 * @dataProvider data_kinds
	 *
	 * @param string $kind What is deleted.
	 */
	public function test_nobody_is_assigned_to_what_is_deleted_in_that_moment( string $kind ): void {
		$person = self::factory()->user->create();
		$values = array( 'department' => Departments::add( 'Base' ) );
		$id     = match ( $kind ) {
			'department' => Departments::add( 'Gone' ),
			'position'   => Departments::add_position(),
			default      => Locations::add(),
		};
		$delete = match ( $kind ) {
			'department' => array( 'wp_delete_term', array( $id, Type::NAME ) ),
			'position'   => array( 'wp_delete_term', array( $id, Positions::NAME ) ),
			default      => array( 'wp_delete_post', array( $id, true ) ),
		};

		list( $deleted, $added ) = $this->run_at_once( array( $delete, self::adding( $person, array( $kind => $id ) + $values ) ) );

		$this->assertNotSame( 'ok' === $deleted, 'ok' === $added, "One of both, not: $deleted, $added" );
		$this->assertCount( 'ok' === $added ? 1 : 0, Assignments::of( $person ) );
		$left = 'location' === $kind ? get_post( $id ) : get_term( $id );
		$this->assertSame( 'ok' === $added, is_object( $left ) );
	}

	/**
	 * One of both has to be refused, or nobody would have a right for the content any more.
	 *
	 * @testWith ["department"]
	 *           ["location"]
	 *
	 * @param string $kind What is deleted.
	 */
	public function test_no_content_is_written_in_the_name_of_what_is_deleted_in_that_moment( string $kind ): void {
		Notices::register();
		$content = Notices::add();
		$id      = 'department' === $kind ? Departments::add( 'Gone' ) : Locations::add();
		$delete  = 'department' === $kind ? array( 'wp_delete_term', array( $id, Type::NAME ) ) : array( 'wp_delete_post', array( $id, true ) );

		list( $deleted, $chosen ) = $this->run_at_once( array( $delete, array( array( Parallel::class, 'choose_sender' ), array( $content, "$kind-$id" ) ) ) );

		$this->assertNotSame( 'ok' === $deleted, 'ok' === $chosen, "One of both, not: $deleted, $chosen" );
		$this->assertSame( 'ok' === $chosen ? array( "$kind-$id" ) : array(), Term_Store::stored( $content, Senders::TAXONOMY ) );
		$this->assertSame( 'ok' === $chosen, is_object( 'location' === $kind ? get_post( $id ) : get_term( $id ) ) );
	}

	/**
	 * Human resources may write to everybody and Sales may not. Whoever may write for both could get there with two requests, each of which was allowed when it began.
	 */
	public function test_sender_and_audience_changed_at_once_fit_together(): void {
		Notices::register();
		$sales  = Departments::add( 'Sales' );
		$person = Grants::person( 'human_resources' );
		Grants::add( $person, 'editor', Scope::department( $sales ) );
		$calls = array();
		$ids   = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$ids[] = Notices::send_as( Notices::add(), 'human_resources' );
			array_push( $calls, array( array( Parallel::class, 'choose_audience' ), array( end( $ids ), array( 'organization' ), $person ) ), array( array( Parallel::class, 'choose_sender' ), array( end( $ids ), "department-$sales", $person ) ) );
		}
		$answers = $this->run_at_once( $calls );
		foreach ( $ids as $index => $id ) {
			list( $audience, $sender ) = array_slice( $answers, 2 * $index, 2 );
			$this->assertNotSame( 'ok' === $audience, 'ok' === $sender, "One of both, not: $audience, $sender" );
			$this->assertSame( 'ok' === $audience ? array( array( 'organization' ), array( 'human_resources' ) ) : array( array(), array( "department-$sales" ) ), array( Notices::keys( $id ), Term_Store::stored( $id, Senders::TAXONOMY ) ) );
		}
	}

	/**
	 * Returns what a content can be meant for.
	 *
	 * @return array<string, array{string}>
	 */
	public function data_audiences(): array {
		return $this->data_kinds() + array( 'region' => array( 'region' ) );
	}

	/**
	 * One of both has to be refused. Otherwise the content would have a rule that names nothing any more.
	 *
	 * @dataProvider data_audiences
	 *
	 * @param string $kind What is deleted.
	 */
	public function test_no_content_is_meant_for_what_is_deleted_in_that_moment( string $kind ): void {
		Notices::register();
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$content = Notices::add();
		$id      = match ( $kind ) {
			'department' => Departments::add( 'Gone' ),
			'position'   => Departments::add_position(),
			'region'     => wp_insert_term( 'Gone', Post_Type::REGION )['term_id'],
			default      => Locations::add(),
		};
		$delete = match ( $kind ) {
			'department' => array( 'wp_delete_term', array( $id, Type::NAME ) ),
			'position'   => array( 'wp_delete_term', array( $id, Positions::NAME ) ),
			'region'     => array( 'wp_delete_term', array( $id, Post_Type::REGION ) ),
			default      => array( 'wp_delete_post', array( $id, true ) ),
		};

		list( $deleted, $chosen ) = $this->run_at_once( array( $delete, array( array( Parallel::class, 'choose_audience' ), array( $content, array( "$kind-$id" ) ) ) ) );

		$this->assertNotSame( 'ok' === $deleted, 'ok' === $chosen, "One of both, not: $deleted, $chosen" );
		$this->assertSame( 'ok' === $chosen ? array( "$kind-$id" ) : array(), Notices::keys( $content ) );
		$left = 'location' === $kind ? get_post( $id ) : get_term( $id );
		$this->assertSame( 'ok' === $chosen, is_object( $left ) );
	}

	/**
	 * Otherwise the content would reach the people of all of them, which nobody has chosen.
	 */
	public function test_audiences_chosen_at_once_are_not_mixed(): void {
		Notices::register();
		$content = Notices::add();
		$keys    = array();
		for ( $i = 0; $i < self::MANY; $i++ ) {
			$keys[] = 'location-' . Locations::add();
		}
		$answers = $this->run_at_once( array_map( static fn ( string $key ): array => array( array( Parallel::class, 'choose_audience' ), array( $content, array( $key ) ) ), $keys ) );

		$this->assertSame( array_fill( 0, self::MANY, 'ok' ), $answers );
		$this->assertCount( 1, Notices::keys( $content ) );
		$this->assertContains( Notices::keys( $content )[0], $keys );
	}

	public function test_departments_moved_at_once_make_no_loop(): void {
		$calls = array();
		$pairs = array();
		for ( $i = 0; $i < 3; $i++ ) {
			$one     = Departments::add( "One $i" );
			$two     = Departments::add( "Two $i" );
			$pairs[] = array( $one, $two );
			array_push( $calls, array( 'wp_update_term', array( $one, Type::NAME, array( 'parent' => $two ) ) ), array( 'wp_update_term', array( $two, Type::NAME, array( 'parent' => $one ) ) ) );
		}
		$this->run_at_once( $calls );

		foreach ( $pairs as list( $one, $two ) ) {
			$parents = array( get_term( $one )->parent, get_term( $two )->parent );
			sort( $parents );
			$this->assertSame( 0, $parents[0], 'One of both is still at the top.' );
			$this->assertContains( $parents[1], array( $one, $two ) );
		}
	}

	/**
	 * WordPress looks into its cache and lets both of them through.
	 */
	public function test_contents_moved_at_once_make_no_circle(): void {
		Notices::register( true );
		$calls = array();
		$pairs = array();
		for ( $i = 0; $i < 4; $i++ ) {
			$one     = Notices::add( array( 'organization' ) );
			$two     = Notices::add( array( 'organization' ) );
			$pairs[] = array( $one, $two );
			array_push( $calls, array( array( Parallel::class, 'move' ), array( $one, $two, $i < 2 ) ), array( array( Parallel::class, 'move' ), array( $two, $one, $i < 2 ) ) );
		}
		$answers = $this->run_at_once( $calls );

		foreach ( $pairs as $i => list( $one, $two ) ) {
			$parents = array( get_post( $one )->post_parent, get_post( $two )->post_parent );
			$this->assertContains( $parents, array( array( $two, 0 ), array( 0, $one ) ), 'One of both is still at the top.' );
			$said = array( $answers[ 2 * $i ], $answers[ 2 * $i + 1 ] );
			$this->assertSame( $i < 2 ? array( 0 === $parents[0] ? 'intrapress_below_itself' : 'ok', 0 === $parents[1] ? 'intrapress_below_itself' : 'ok' ) : array( 'ok', 'ok' ), $said, 'The REST API says which of them was refused.' );
		}
	}

	/**
	 * Two clicks on the button, or two people who begin with the same area.
	 */
	public function test_pages_created_at_once_are_not_there_twice(): void {
		$keys = array( 'intrapress/page-about-us', 'intrapress/page-rules', 'intrapress/page-first-steps' );
		// For the processes it is not on by itself.
		add_option( Options::MODULE_INFO_PAGES, '1' );
		$answers = $this->run_at_once( array_fill( 0, 3, array( array( Parallel::class, 'create_pages' ), array( $keys ), 10 ) ) );
		$titles  = $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SELECT post_title FROM %i WHERE post_type = %s ORDER BY menu_order', $GLOBALS['wpdb']->posts, Info_Type::NAME ) );
		$orders  = $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SELECT menu_order FROM %i WHERE post_type = %s ORDER BY menu_order', $GLOBALS['wpdb']->posts, Info_Type::NAME ) );
		delete_option( Options::MODULE_INFO_PAGES );
		$this->assertSame( array( 'ok', 'ok', 'ok' ), $answers );
		$this->assertSame( array( 'About Us', 'Rules', 'First Steps' ), $titles );
		$this->assertSame( array( '1', '2', '3' ), $orders );
	}

	/**
	 * Whoever comes first: if the page is put there first, it goes up again when the one above gets its other area.
	 */
	public function test_no_page_is_put_below_one_that_gets_another_area_in_that_moment(): void {
		$sales = Departments::add( 'Sales' );
		$it    = Departments::add( 'IT' );
		$calls = array();
		$pairs = array();
		for ( $i = 0; $i < 6; $i++ ) {
			$above   = Info_Pages::add( "department-$sales" );
			$page    = Info_Pages::add( "department-$sales" );
			$pairs[] = array( $page, $above );
			array_push(
				$calls,
				0 === $i % 2 ? array( array( Parallel::class, 'request' ), array( 'POST', "/intrapress/v1/info-pages/$page", array( 'parent' => $above ) ) ) : array( 'wp_update_post', array( array( 'ID' => $page, 'post_parent' => $above ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
				array( array( Parallel::class, 'choose_sender' ), array( $above, "department-$it" ) )
			);
		}
		$this->run_at_once( $calls );

		foreach ( $pairs as list( $page, $above ) ) {
			$this->assertSame( array( 0, "department-$it" ), array( get_post( $page )->post_parent, Senders::key( Senders::of( $above ) ) ) );
		}
	}

	/**
	 * Whoever runs an import does not see each content of others, and it would lose its tree. An import has a process of its own here, since WordPress knows it by a constant.
	 */
	public function test_an_import_keeps_what_is_above(): void {
		Notices::register( true );
		$above   = Notices::add( array(), array( 'post_author' => self::factory()->user->create() ) );
		$answers = $this->run_at_once( array( array( array( Parallel::class, 'import' ), array( $above, self::factory()->user->create( array( 'role' => 'editor' ) ) ) ) ) );

		$this->assertSame( array( 'ok' ), $answers );
		$this->assertSame( array( 'Imported' ), $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SELECT post_title FROM %i WHERE post_parent = %d', $GLOBALS['wpdb']->posts, $above ) ) );
	}

	public function test_no_department_is_put_below_one_that_is_deleted_in_that_moment(): void {
		$gone  = Departments::add( 'Gone' );
		$moved = Departments::add( 'Moved' );
		// Without the lock it would be put there after WordPress has moved up what is below, and before the parent is gone.
		$this->run_at_once( array( array( 'wp_delete_term', array( $gone, Type::NAME ), 60 ), array( 'wp_update_term', array( $moved, Type::NAME, array( 'parent' => $gone ) ), 90 ) ) );

		$this->assertSame( null === get_term( $gone ) ? 0 : $gone, get_term( $moved )->parent );
	}

	public function test_nobody_is_assigned_whose_account_is_deleted_in_that_moment(): void {
		$person = self::factory()->user->create();
		// Without the lock the account is there when it is looked for, and gone with all assignments when the new one is written.
		$add    = array( ...self::adding( $person, array( 'department' => Departments::add() ) ), 400 );
		$delete = is_multisite() ? array( 'remove_user_from_blog', array( $person, get_current_blog_id() ), 10 ) : array( 'wp_delete_user', array( $person ), 5 );
		$this->run_at_once( array( $add, $delete ) );

		$this->assertSame( array(), Assignments::of( $person ) );
	}

	/**
	 * Returns ways to get rid of an administrator.
	 *
	 * @return array<string, array{callable(int): array{0: callable-string|array{string, string}, 1: mixed[], 2: int}}>
	 */
	public function data_ways_to_lose_an_administrator(): array {
		return array(
			'account deleted' => array( static fn ( int $user_id ): array => is_multisite() ? array( 'remove_user_from_blog', array( $user_id, get_current_blog_id() ), 60 ) : array( 'wp_delete_user', array( $user_id ), 20 ) ),
			'role withdrawn'  => array( static fn ( int $user_id ): array => array( array( Permissions_Editor::class, 'delete' ), array( Reader::of( $user_id )[0]->id ), 60 ) ),
			'role ended'      => array( static fn ( int $user_id ): array => array( array( Permissions_Editor::class, 'change' ), array( Reader::of( $user_id )[0]->id, '2020-01-01', '2020-12-31' ), 60 ) ),
		);
	}

	/**
	 * Each alone may go. Without the lock both see the other one and go.
	 *
	 * @dataProvider data_ways_to_lose_an_administrator
	 *
	 * @param callable(int): array{0: callable-string|array{string, string}, 1: mixed[], 2: int} $way Returns the call for a person.
	 */
	public function test_two_administrators_do_not_go_at_the_same_time( callable $way ): void {
		global $wpdb;
		$both = array( Grants::administrator(), Grants::administrator() );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ends_at = %s WHERE id IN ( ' . implode( ',', $this->grants ) . ' )', Schema::table( 'grants' ), '2020-01-02 00:00:00' ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Numbers.
		Reader::forget();
		$this->assertSame( $both, Administrators::ids( true ) );

		$answers = $this->run_at_once( array_map( $way, $both ) );
		$left    = Administrators::ids( true );
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET ends_at = NULL WHERE id IN ( ' . implode( ',', $this->grants ) . ' )', Schema::table( 'grants' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Numbers.
		Reader::forget();

		$this->assertCount( 1, $left, implode( ' | ', $answers ) );
		$this->assertCount( 1, array_keys( $answers, 'ok', true ), implode( ' | ', $answers ) );
		$this->assertTrue( is_user_member_of_blog( $left[0] ) );
	}

	public function test_the_same_role_is_granted_once_by_a_double_click(): void {
		$person  = Grants::person();
		$answers = $this->run_at_once( array_fill( 0, 3, array( array( Parallel::class, 'grant' ), array( $person, 'auditor' ) ) ) );
		sort( $answers );
		$this->assertSame( array( 'intrapress_grant_refused', 'intrapress_grant_refused', 'ok' ), $answers );
		$this->assertCount( 1, Reader::read( $person ) );
	}

	/**
	 * One of both has to be refused.
	 */
	public function test_no_role_is_granted_for_a_department_that_is_deleted_in_that_moment(): void {
		$person                  = Grants::person();
		$gone                    = Departments::add( 'Gone' );
		list( $deleted, $added ) = $this->run_at_once( array( array( 'wp_delete_term', array( $gone, Type::NAME ) ), array( array( Parallel::class, 'grant' ), array( $person, 'editor', $gone ) ) ) );
		$this->assertNotSame( 'ok' === $deleted, 'ok' === $added, "One of both, not: $deleted, $added" );
		$this->assertCount( 'ok' === $added ? 1 : 0, Reader::read( $person ) );
		$this->assertSame( 'ok' === $added, is_object( get_term( $gone ) ) );
	}

	/**
	 * Somebody confirms the role in Sales while the person is moved to IT. Without the lock the confirmation brings the person back to Sales, or
	 * holds for IT, about which nobody was asked.
	 */
	public function test_a_role_is_not_confirmed_for_a_place_the_person_gets_in_that_moment(): void {
		$sales = Departments::add( 'Sales' );
		$it    = Departments::add( 'IT' );
		$old   = Assignments::add(
			self::factory()->user->create(),
			array(
				'department' => $sales,
				'position'   => Departments::add_position( 'Team Lead', 'team_lead' ),
			)
		);
		$state = Role_By_Position::of( $old )->state();
		$calls = array(
			array( array( Editor::class, 'confirm' ), array( $old->id, $state ), 60 ),
			array( array( Editor::class, 'change' ), array( $old->id, array( 'department' => $it ) ), 30 ),
		);

		list( $confirmed, $moved ) = $this->run_at_once( $calls );
		$this->assertContains( $confirmed, array( 'ok', 'intrapress_assignment_changed' ) );
		$this->assertSame( 'ok', $moved );
		$now = \IntraPress\Assignments\Assignments::get( $old->id );
		$this->assertSame( $it, $now->department_id );
		$this->assertSame( Role_Status::Waiting, Role_By_Position::of( $now )->status() );
	}
}
