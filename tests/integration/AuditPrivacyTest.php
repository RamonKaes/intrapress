<?php
/**
 * Tests for the privacy tools.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audit\Privacy;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Table_Audit;
use WP_UnitTestCase;

/**
 * Covers what a person gets, and what stays when their data is erased.
 *
 * @covers \IntraPress\Audit\Privacy
 */
final class AuditPrivacyTest extends WP_UnitTestCase {

	/**
	 * Person whose data is asked for.
	 *
	 * @var int
	 */
	private int $anna;

	public function set_up(): void {
		parent::set_up();
		$this->anna = self::factory()->user->create(
			array(
				'user_email'      => 'anna@example.org',
				'user_registered' => gmdate( 'Y-m-d H:i:s', time() - 10 * DAY_IN_SECONDS ),
			)
		);
		Log_Data::clear();
	}

	/**
	 * Runs an exporter or eraser as WordPress does.
	 *
	 * @param string $kind  `exporters` or `erasers`.
	 * @param string $email Email address.
	 * @param int    $page  Page.
	 * @return array<string, mixed>
	 */
	private function run_tool( string $kind, string $email, int $page = 1 ): array|\WP_Error {
		$tools = apply_filters( "wp_privacy_personal_data_$kind", array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.

		return call_user_func( $tools['intrapress-audit-log']['callback'], $email, $page );
	}

	public function test_a_person_gets_the_entries_by_and_about_them_without_other_names(): void {
		$boss = self::factory()->user->create( array( 'display_name' => 'Boss Person' ) );
		Log_Data::clear();
		$about = Log_Data::add(
			array(
				'actor_id' => $boss,
				'user_id'  => $this->anna,
			),
			3
		);
		$by    = Log_Data::add(
			array(
				'actor_id' => $this->anna,
				'user_id'  => $boss,
			),
			2
		);
		$both  = Log_Data::add(
			array(
				'actor_id' => $this->anna,
				'user_id'  => $this->anna,
			),
			1
		);
		Log_Data::add(
			array(
				'actor_id' => $boss,
				'user_id'  => $boss,
			)
		);
		// Before the account existed: the ID belonged to somebody else.
		Log_Data::add( array( 'user_id' => $this->anna ), 20 );

		$export = $this->run_tool( 'exporters', 'anna@example.org' );
		$this->assertTrue( $export['done'] );
		$this->assertSame( array( "intrapress-audit-log-$about", "intrapress-audit-log-$by", "intrapress-audit-log-$both" ), array_column( $export['data'], 'item_id' ) );
		$parts = array_map( static fn ( array $item ): string => $item['data'][3]['value'], $export['data'] );
		$this->assertSame( array( 'The change is about this person', 'This person made the change', 'This person made the change, and it is about them' ), $parts );
		$this->assertSame( array( 'Role added', 'Role: Editor' ), array( $export['data'][0]['data'][1]['value'], $export['data'][0]['data'][2]['value'] ) );
		$this->assertStringNotContainsString( 'Boss', (string) wp_json_encode( $export ) );
	}

	public function test_a_long_export_goes_in_steps(): void {
		for ( $count = 0; $count < 101; $count++ ) {
			Log_Data::add( array( 'user_id' => $this->anna ) );
		}

		$first  = $this->run_tool( 'exporters', 'anna@example.org' );
		$second = $this->run_tool( 'exporters', 'anna@example.org', 2 );
		$this->assertSame( array( 100, false, 1, true ), array( count( $first['data'] ), $first['done'], count( $second['data'] ), $second['done'] ) );
	}

	public function test_an_erasure_keeps_the_entries_and_says_why(): void {
		Log_Data::add( array( 'actor_id' => $this->anna ) );
		$rows = Log_Data::rows();

		$erasure = $this->run_tool( 'erasers', 'anna@example.org' );
		$this->assertSame( $rows, Log_Data::rows(), 'Nobody can erase the traces of what they did.' );
		$this->assertSame( array( false, true, true ), array( $erasure['items_removed'], $erasure['items_retained'], $erasure['done'] ) );
		$this->assertStringContainsString( '1 entry of the IntraPress audit log was kept', $erasure['messages'][0] );
		$this->assertStringContainsString( '365 days', $erasure['messages'][0] );
	}

	public function test_nothing_is_claimed_for_people_without_entries(): void {
		foreach ( array( 'anna@example.org', 'nobody@example.org' ) as $email ) {
			$this->assertSame(
				array(
					'data' => array(),
					'done' => true,
				),
				$this->run_tool( 'exporters', $email )
			);
			$this->assertSame(
				array(
					'items_removed'  => false,
					'items_retained' => false,
					'messages'       => array(),
					'done'           => true,
				),
				$this->run_tool( 'erasers', $email )
			);
		}
	}

	public function test_another_plugin_may_break_the_lists(): void {
		$this->assertFalse( Privacy::add_exporter( false ) );
		$this->assertNull( Privacy::add_eraser( null ) );
	}

	public function test_a_text_is_suggested_for_the_privacy_policy(): void {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-privacy-policy-content.php';
		set_current_screen( 'dashboard' );
		$this->assertSame( 10, has_action( 'admin_init', array( Privacy::class, 'add_policy_text' ) ) );
		global $wp_current_filter;
		$wp_current_filter[] = 'admin_init'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress accepts the text during this hook only.
		Privacy::add_policy_text();
		array_pop( $wp_current_filter );

		$texts = array_column( \WP_Privacy_Policy_Content::get_suggested_policy_text(), 'policy_text', 'plugin_name' );
		$this->assertStringContainsString( 'deleted after 365 days', $texts['IntraPress'] );
	}

	public function test_a_log_that_cannot_be_read_is_no_finished_request(): void {
		global $wpdb;
		Log_Data::add( array( 'user_id' => $this->anna ) );
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$answers = array( $this->run_tool( 'exporters', 'anna@example.org' ), $this->run_tool( 'erasers', 'anna@example.org' ) );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$wpdb->suppress_errors( $suppress );

		// WordPress stops the request and shows the message.
		$this->assertContainsOnlyInstancesOf( \WP_Error::class, $answers );
	}
}
