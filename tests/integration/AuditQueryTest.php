<?php
/**
 * Tests for reading the audit log.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audit\People;
use IntraPress\Audit\Query;
use IntraPress\Options;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Log_Data;
use WP_UnitTestCase;

/**
 * Covers filters, order, pages and the names behind the IDs.
 *
 * @covers \IntraPress\Audit\Query
 * @covers \IntraPress\Audit\People
 */
final class AuditQueryTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Log_Data::clear();
	}

	/**
	 * Returns the IDs that match.
	 *
	 * @param array<string, mixed> $filters  Conditions.
	 * @param int                  $page     Page.
	 * @param int                  $per_page Entries per page.
	 * @param bool                 $newest   Newest first.
	 * @return int[]
	 */
	private function ids( array $filters, int $page = 1, int $per_page = 100, bool $newest = true ): array {
		return array_column( Query::find( $filters, $page, $per_page, $newest )['entries'], 'id' );
	}

	public function test_each_filter_limits_the_entries(): void {
		$a = Log_Data::add(
			array(
				'actor_id' => 1,
				'user_id'  => 2,
			),
			3
		);
		$b = Log_Data::add(
			array(
				'actor_id' => 2,
				'user_id'  => 3,
				'action'   => 'user_role_removed',
			),
			2
		);
		$c = Log_Data::add(
			array(
				'actor_id'    => 0,
				'action'      => 'setting_changed',
				'object_type' => 'setting',
			),
			1
		);

		$this->assertSame( array( $c, $b, $a ), $this->ids( array() ) );
		$this->assertSame( array( $a, $b, $c ), $this->ids( array(), 1, 100, false ) );
		$this->assertSame( array( $a ), $this->ids( array( 'actor_id' => 1 ) ) );
		$this->assertSame( array( $c ), $this->ids( array( 'actor_id' => 0 ) ) );
		$this->assertSame( array( $a ), $this->ids( array( 'user_id' => 2 ) ) );
		$this->assertSame( array( $b, $a ), $this->ids( array( 'people' => array( 2 ) ) ) );
		$this->assertSame( array( $b, $a ), $this->ids( array( 'people' => array( 1, 2, 3 ) ) ), 'Made by and about them, and there once.' );
		$this->assertSame(
			array( $b ),
			$this->ids(
				array(
					'people' => array( 1, 2, 3 ),
					'action' => 'user_role_removed',
				)
			)
		);
		$this->assertSame( array(), $this->ids( array( 'people' => array() ) ), 'Nobody found is not everybody.' );
		$this->assertSame( array( $b ), $this->ids( array( 'action' => 'user_role_removed' ) ) );
		$this->assertSame( array(), $this->ids( array( 'action' => "x' OR '1'='1" ) ), 'A value stays a value.' );
		$this->assertSame(
			array( $c ),
			$this->ids(
				array(
					'object_type' => 'setting',
					'object_id'   => 0,
				)
			)
		);
		$this->assertSame(
			array( $b ),
			$this->ids(
				array(
					'from'  => gmdate( 'Y-m-d H:i:s', time() - 2.5 * DAY_IN_SECONDS ),
					'until' => gmdate( 'Y-m-d H:i:s', time() - 1.5 * DAY_IN_SECONDS ),
				)
			)
		);
		$this->assertSame(
			array(),
			$this->ids(
				array(
					'actor_id' => 1,
					'user_id'  => 3,
				)
			)
		);
	}

	public function test_pages_have_every_entry_of_a_second_once(): void {
		$ids = array();
		for ( $count = 0; $count < 7; $count++ ) {
			$ids[] = Log_Data::add( array( 'created_at' => gmdate( 'Y-m-d H:i:s', time() - 60 ) ) );
		}

		$this->assertSame( array_reverse( $ids ), array_merge( $this->ids( array(), 1, 3 ), $this->ids( array(), 2, 3 ), $this->ids( array(), 3, 3 ) ) );
		$this->assertSame( array( array(), 7 ), array_values( Query::find( array(), 4, 3 ) ) );
		$this->assertSame( array( array(), 7 ), array_values( Query::find( array(), PHP_INT_MAX, 100 ) ) );
	}

	public function test_what_is_over_is_not_shown_even_if_it_was_not_deleted(): void {
		$old = Log_Data::add( array(), 100 );
		$new = Log_Data::add( array(), 80 );
		$this->assertSame( array( $new, $old ), $this->ids( array() ) );

		update_option( Options::AUDIT_LOG_RETENTION_DAYS, 90 );
		Log_Data::add( array(), 100 );
		$this->assertNotContains( $old, $this->ids( array( 'from' => '2000-01-01 00:00:00' ) ) );
		$this->assertContains( $new, $this->ids( array() ) );
		$this->assertNull( Query::get( $old ) );
		$this->assertSame( $new, Query::get( $new )?->id );
	}

	public function test_a_site_without_the_table_has_no_entries(): void {
		$id = Log_Data::add();
		delete_option( Options::DB_VERSION );

		$this->assertSame( array( array(), 0 ), array_values( Query::find( array(), 1, 10 ) ) );
		$this->assertNull( Query::get( $id ) );
	}

	public function test_a_name_is_gone_with_the_account_and_not_given_to_somebody_else(): void {
		$user = self::factory()->user->create_and_get(
			array(
				'display_name'    => 'Anna Example',
				'user_registered' => '2026-01-01 00:00:00',
			)
		);

		$this->assertSame( 'Anna Example', People::name( $user->ID, '2026-01-01 00:00:00' ) );
		$this->assertSame( "Deleted user (ID {$user->ID})", People::name( $user->ID, '2025-12-31 23:59:59' ), 'The ID belonged to somebody else then.' );
		$this->assertSame( 'Deleted user (ID 987654)', People::name( 987654, '2026-01-01 00:00:00' ) );
	}

	public function test_people_are_found_by_parts_of_their_names_and_by_their_id(): void {
		$anna = self::factory()->user->create(
			array(
				'user_login'   => 'anna.x',
				'user_email'   => 'someone@example.org',
				'display_name' => 'Anna Müller',
			)
		);
		wp_set_current_user( 1 );
		Log_Data::clear();
		$this->assertSame( array(), People::search( 'Müll' ), 'Nobody the log does not know.' );
		Log_Data::add( array( 'user_id' => $anna ) );

		foreach ( array( 'anna.x', 'someone@example', 'Müll', (string) $anna ) as $text ) {
			$this->assertContains( $anna, People::search( $text ), $text );
		}
		$this->assertSame( array( 987654 ), People::search( '987654' ), 'A deleted account.' );
		$this->assertSame( array(), People::search( 'nobody has this name' ) );
	}

	public function test_nobody_the_log_does_not_know_is_found_with_a_condition_of_another_plugin(): void {
		$stranger = self::factory()->user->create();
		wp_set_current_user( 1 );
		Log_Data::clear();
		foreach ( array( 10, PHP_INT_MAX ) as $priority ) {
			add_action(
				'pre_user_query',
				static function ( \WP_User_Query $query ) use ( $stranger ): void {
					$query->query_where .= " OR ID = $stranger";
				},
				$priority
			);
		}
		$this->assertSame( array(), People::search( 'nobody has this name' ) );
	}

	public function test_a_search_that_matches_too_many_says_so(): void {
		global $wpdb;
		wp_set_current_user( 1 );
		if ( is_multisite() ) {
			grant_super_admin( 1 );
		}
		for ( $count = 0; $count <= People::SEARCH_LIMIT; $count++ ) {
			$wpdb->insert( $wpdb->users, array( 'user_login' => "crowd$count" ) );
			if ( $count > 0 ) {
				Log_Data::add( array( 0 === $count % 2 ? 'actor_id' : 'user_id' => $wpdb->insert_id ) );
			}
		}
		$this->assertCount( People::SEARCH_LIMIT, People::search( 'crowd' ), 'Whoever is not in the log does not count.' );
		$this->assertCount( 12, People::search( 'crowd1' ), '1, 10 to 19 and 100.' );

		Log_Data::add( array( 'actor_id' => $wpdb->get_var( "SELECT ID FROM {$wpdb->users} WHERE user_login = 'crowd0'" ) ) );
		$this->assertNull( People::search( 'crowd' ) );
	}

	public function test_a_search_by_email_needs_the_right_to_see_the_address(): void {
		$anna = self::factory()->user->create(
			array(
				'user_login'   => 'login.x',
				'user_email'   => 'hidden@example.org',
				'display_name' => 'Anna Example',
			)
		);
		Log_Data::add( array( 'user_id' => $anna ) );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assertSame( array( $anna ), People::search( 'Anna Ex' ) );
		$this->assertSame( array(), People::search( 'hidden@' ) );
		$this->assertSame( array(), People::search( 'login.x' ) );
	}

	/**
	 * Needs several sites.
	 *
	 * @group ms-required
	 */
	public function test_an_administrator_of_a_site_finds_others_by_the_name_the_log_shows_only(): void {
		$member = self::factory()->user->create( array( 'user_email' => 'member@example.org' ) );
		$gone   = self::factory()->user->create(
			array(
				'user_email'   => 'gone@example.org',
				'display_name' => 'Gone Person',
			)
		);
		remove_user_from_blog( $gone, get_current_blog_id() );
		Log_Data::add( array( 'user_id' => $member ) );
		Log_Data::add( array( 'user_id' => $gone ) );
		$admin = Grants::administrator();
		wp_set_current_user( $admin );

		$this->assertSame( array( $member ), People::search( 'member@example' ) );
		$this->assertSame( array( $gone ), People::search( 'Gone' ) );
		$this->assertSame( array(), People::search( 'gone@example' ), 'Letter by letter it would tell the whole address.' );
		grant_super_admin( $admin );
		$this->assertSame( array( $gone ), People::search( 'gone@example' ) );
	}
}
