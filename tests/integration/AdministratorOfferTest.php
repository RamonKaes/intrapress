<?php
/**
 * Tests for the offer to become administrator of the intranet.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Administrator_Offer;
use IntraPress\Admin\Settings_Screen;
use IntraPress\Admin\Site_Health;
use IntraPress\Assignments\Days;
use IntraPress\Capabilities;
use IntraPress\Options;
use IntraPress\Permissions\Administrators;
use IntraPress\Permissions\Editor;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Grants as Reader;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Table_Audit;
use IntraPress\User_Options;
use RuntimeException;
use WP_Error;
use WP_UnitTestCase;
use WPDieException;

/**
 * Covers who can take the role, what it leaves behind, and the reminder.
 *
 * @covers \IntraPress\Admin\Administrator_Offer
 * @covers \IntraPress\Permissions\Administrators
 * @covers \IntraPress\Permissions\Editor
 */
final class AdministratorOfferTest extends WP_UnitTestCase {

	/**
	 * Administrator of WordPress who came later.
	 *
	 * @var int
	 */
	private int $later;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->later = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->later );
		Log_Data::clear();
	}

	public function tear_down(): void {
		$_GET             = array();
		$_REQUEST         = array();
		$GLOBALS['title'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Sends one of the actions.
	 *
	 * @param string      $action Action.
	 * @param string|null $nonce  Nonce, or null for the right one.
	 * @return string Address the browser is sent to, or the reason why the request was refused.
	 */
	private function send( string $action, ?string $nonce = null ): string {
		$_REQUEST['_wpnonce'] = $nonce ?? wp_create_nonce( $action );
		$go                   = static function ( string $address ): string {
			throw new RuntimeException( $address ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read below.
		};
		add_filter( 'wp_redirect', $go );
		try {
			do_action( "admin_post_$action" ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		} catch ( WPDieException $refusal ) {
			return 'refused: ' . $refusal->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $go );
		}

		return '';
	}

	/**
	 * Returns what a function shows.
	 *
	 * @param callable(): mixed $show   Function.
	 * @param string            $screen Screen.
	 * @return string HTML.
	 */
	private static function html( callable $show, string $screen ): string {
		set_current_screen( $screen );
		$GLOBALS['title'] = 'IntraPress'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		ob_start();
		$show();

		return (string) ob_get_clean();
	}

	/**
	 * Returns the notices of a screen.
	 *
	 * @param string $screen Screen.
	 * @return string HTML.
	 */
	private static function notices( string $screen = 'dashboard' ): string {
		return self::html( array( Administrator_Offer::class, 'show_notice' ), $screen );
	}

	/**
	 * Returns the settings.
	 *
	 * @return string HTML.
	 */
	private static function settings(): string {
		return self::html( array( Settings_Screen::class, 'render' ), 'settings_page_intrapress' );
	}

	public function test_somebody_who_became_administrator_of_wordpress_later_takes_the_role(): void {
		$is_super = is_multisite() && is_super_admin();
		$this->assertFalse( $is_super );
		$this->assertFalse( current_user_can( Capabilities::MANAGE_POSITIONS ), 'It is not theirs by itself.' );
		$this->assertStringContainsString( 'You are not an administrator of the intranet.', self::notices() );
		$this->assertStringContainsString( 'Become Intranet Administrator', self::settings() );
		$this->assertSame( array(), Reader::read( $this->later ), 'Nothing happens by the way.' );

		$this->assertStringContainsString( 'options-general.php?page=intrapress&intrapress_administrator=1', $this->send( Administrator_Offer::TAKE ) );
		$this->assertTrue( current_user_can( Capabilities::MANAGE_POSITIONS ) );
		$this->assertContains( $this->later, Administrators::ids() );
		$own = Reader::read( $this->later );
		$this->assertCount( 1, $own );
		$this->assertSame( Days::today( Days::zone( 0 ) ), $own[0]->first_day );
		$this->assertNull( $own[0]->last_day );

		$_GET['intrapress_administrator'] = '1';
		$this->assertStringContainsString( 'You are intranet administrator now.', self::notices( 'settings_page_intrapress' ) );
		$this->assertStringNotContainsString( 'Become Intranet Administrator', self::settings() );
		$this->assertSame( '', self::notices() );
		$this->assertStringContainsString( 'refused: You are intranet administrator already.', $this->send( Administrator_Offer::TAKE ) );
		$this->assertCount( 1, Reader::read( $this->later ) );
	}

	public function test_the_audit_log_has_an_action_of_its_own(): void {
		$this->send( Administrator_Offer::TAKE );
		$rows = Log_Data::rows();
		$this->assertSame( array( 'administrator_taken' ), array_column( $rows, 'action' ) );
		$this->assertSame( array( $this->later, $this->later ), array( (int) $rows[0]['actor_id'], (int) $rows[0]['user_id'] ) );
	}

	/**
	 * A role for a time must not stand in the way, now or later.
	 */
	public function test_a_role_for_a_time_gives_way(): void {
		$limited = array(
			array( '2020-01-01', '2020-12-31' ),
			array( '2021-01-01', Assignments::day( 10 ) ),
			array( Assignments::day( 20 ), '' ),
		);
		foreach ( $limited as list( $first, $last ) ) {
			Grants::add( $this->later, Roles::ADMINISTRATOR, null, $first, $last );
		}
		Grants::add( $this->later, 'auditor' );
		$this->assertTrue( Administrators::can_take(), 'They have the role, but not for good.' );
		$this->send( Administrator_Offer::TAKE );
		$periods = array_map( static fn ( Grant $grant ): string => "$grant->role $grant->first_day $grant->last_day", Reader::read( $this->later ) );
		$this->assertEqualsCanonicalizing( array( 'administrator 2020-01-01 2020-12-31', 'administrator ' . Days::today( Days::zone( 0 ) ) . ' ', 'auditor 2020-01-01 ' ), $periods );
	}

	/**
	 * The core knows no exception: only the action of its own does it.
	 */
	public function test_nobody_else_can_take_it_and_no_other_way_gives_it(): void {
		$today = Days::today( Days::zone( 0 ) );
		$this->assertWPError( Editor::add( $this->later, Roles::ADMINISTRATOR, Scope::organization(), $today, '', Capabilities::may_grant() ) );
		$request = new \WP_REST_Request( 'POST', '/intrapress/v1/grants' );
		$request->set_body_params(
			array(
				'user'      => $this->later,
				'role'      => Roles::ADMINISTRATOR,
				'scope'     => 'organization',
				'first_day' => $today,
			)
		);
		$this->assertSame( 403, rest_do_request( $request )->get_status() );

		$people = array(
			self::factory()->user->create( array( 'role' => 'editor' ) ),
			Grants::person( 'head_of_department', Scope::department( \IntraPress\Tests\Support\Departments::add() ) ),
			0,
		);
		foreach ( $people as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertFalse( Administrators::can_take() );
			$this->assertStringStartsWith( 'refused: ', $this->send( Administrator_Offer::TAKE ) );
			$this->assertSame( '', self::notices() );
			$this->assertWPError( Editor::take( Capabilities::may_take() ) );
		}
		$this->assertNotContains( $people[0], Administrators::ids() );
	}

	/**
	 * What is new here answers requests without a screen, and needs the same questions as these two. WordPress adds `wp_ajax_add-` for each
	 * taxonomy by itself, and asks there for the right to edit its terms.
	 */
	public function test_there_are_no_other_actions(): void {
		$actions = preg_grep( '/^(admin_post|wp_ajax|admin_action|post_action)_(nopriv_)?intrapress/', array_keys( $GLOBALS['wp_filter'] ) );
		sort( $actions );
		$this->assertSame( array( 'admin_post_' . Administrator_Offer::DISMISS, 'admin_post_' . Administrator_Offer::TAKE ), $actions, 'None is for visitors, who would come by "nopriv".' );
	}

	public function test_the_nonce_is_asked_for(): void {
		$this->assertStringContainsString( 'expired', $this->send( Administrator_Offer::TAKE, 'x' ) );
		$this->assertStringContainsString( 'expired', $this->send( Administrator_Offer::DISMISS, 'x' ) );
		$this->assertStringContainsString( 'expired', $this->send( Administrator_Offer::TAKE, wp_create_nonce( Administrator_Offer::DISMISS ) ) );
		$this->assertSame( array(), Reader::read( $this->later ) );
		$this->assertStringContainsString( 'You are not an administrator', self::notices() );
	}

	public function test_the_right_is_asked_for_under_the_lock(): void {
		$locks = array();
		$taken = Editor::take(
			static function () use ( &$locks ): bool {
				$wpdb    = $GLOBALS['wpdb'];
				$locks[] = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE option_name = %s', $wpdb->options, Options::ORGANIZATION_LOCK ) );

				return false;
			}
		);
		$this->assertSame( array( '1' ), $locks, 'Asked once, while nobody else can change anything.' );
		$this->assertWPError( $taken );
		$this->assertSame( array(), Reader::read( $this->later ) );
	}

	public function test_the_reminder_ends_and_the_offer_stays(): void {
		$this->assertSame( '', self::notices( 'edit-post' ), 'Only on the dashboard.' );
		$this->assertSame( admin_url(), $this->send( Administrator_Offer::DISMISS ) );
		$this->assertSame( '', self::notices() );
		$this->assertStringContainsString( 'Become Intranet Administrator', self::settings() );
		$this->assertSame( '1', get_user_meta( $this->later, User_Options::NO_ADMINISTRATOR_REMINDER, true ) );
		$this->assertContains( User_Options::NO_ADMINISTRATOR_REMINDER, User_Options::names(), 'The uninstall removes it.' );
	}

	/**
	 * Only a network has super admins.
	 *
	 * @group ms-required
	 */
	public function test_a_super_admin_is_not_reminded(): void {
		grant_super_admin( $this->later );
		$this->assertSame( '', self::notices(), 'They have all rights in the intranet anyway.' );
		$this->assertStringContainsString( 'Become Intranet Administrator', self::settings() );
	}

	/**
	 * Only a network has people who are no members of a site.
	 *
	 * @group ms-required
	 */
	public function test_nothing_is_offered_to_a_super_admin_who_is_no_member(): void {
		$user_id = self::factory()->user->create();
		grant_super_admin( $user_id );
		remove_user_from_blog( $user_id, get_current_blog_id() );
		wp_set_current_user( $user_id );
		$this->assertStringContainsString( 'refused: There is no such person on this site.', $this->send( Administrator_Offer::TAKE ) );
		$this->assertStringNotContainsString( 'Become Intranet Administrator', self::settings(), 'It would always fail.' );
	}

	public function test_a_network_can_ask_for_another_right(): void {
		add_filter( 'map_meta_cap', static fn ( array $caps, string $cap ): array => Capabilities::BECOME_ADMINISTRATOR === $cap ? array( 'do_not_allow' ) : $caps, 20, 2 );
		$this->assertStringStartsWith( 'refused: ', $this->send( Administrator_Offer::TAKE ) );
		$this->assertStringNotContainsString( 'Become Intranet Administrator', self::settings() );
		$this->assertSame( '', self::notices() );
	}

	public function test_the_site_health_shows_the_way_if_there_is_no_administrator(): void {
		$this->assertSame( '', Site_Health::run_administrators()['actions'] );
		foreach ( Administrators::ids() as $id ) {
			Editor::delete_all_of( $id );
		}
		$health = Site_Health::run_administrators();
		$this->assertStringContainsString( 'can take the role under Settings &gt; IntraPress', $health['description'] );
		$this->assertStringContainsString( 'options-general.php?page=intrapress#intrapress_take_administration', $health['actions'] );
		$this->send( Administrator_Offer::TAKE );
		$this->assertSame( 'good', Site_Health::run_administrators()['status'] );
	}

	public function test_if_the_database_does_not_answer_nothing_is_offered_or_given(): void {
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		Reader::forget();
		wp_cache_flush();
		$this->assertTrue( current_user_can( 'manage_options' ) );
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$can   = Administrators::can_take();
		$taken = Editor::take( Capabilities::may_take() );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		$this->assertFalse( $can );
		$this->assertInstanceOf( WP_Error::class, $taken );
		$this->assertSame( array(), Reader::read( $this->later ) );
	}
}
