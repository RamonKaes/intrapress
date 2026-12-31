<?php
/**
 * Tests for the responsible person and the review date of info pages.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Editor;
use IntraPress\Audience\Senders;
use IntraPress\Info_Pages\Details;
use IntraPress\Info_Pages\Field;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Info_Pages\Responsible;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Holds that every page that goes live has somebody who is responsible and a day for the next review, who can be chosen, who learns what, and that nothing of a person is left when their account is gone.
 *
 * @covers \IntraPress\Info_Pages\Details
 * @covers \IntraPress\Info_Pages\Field
 * @covers \IntraPress\Info_Pages\Privacy
 * @covers \IntraPress\Info_Pages\Responsible
 * @covers \IntraPress\REST\Info_Pages_Controller
 */
final class InfoPagesDetailsTest extends WP_UnitTestCase {

	/**
	 * ID of a department.
	 *
	 * @var int
	 */
	private int $sales;

	/**
	 * ID of somebody who works there.
	 *
	 * @var int
	 */
	private int $colleague;

	public function set_up(): void {
		parent::set_up();
		$this->sales     = Departments::add( 'Sales' );
		$this->colleague = Grants::person( '', null, array( 'display_name' => 'Kim Colleague', 'user_email' => 'kim@example.org' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One person.
		Assignments::add( $this->colleague, array( 'department' => $this->sales ) );

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test does not know the type.
	}

	/**
	 * Logs in somebody who works in the department and writes for it.
	 *
	 * @param string $role Key of the role, empty for none.
	 * @return int ID.
	 */
	private function log_in( string $role = 'head_of_department' ): int {
		$user_id = Grants::person( $role, Scope::department( $this->sales ), array( 'display_name' => 'Robin Head' ) );
		Assignments::add( $user_id, array( 'department' => $this->sales ) );
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * Sends a request for info pages.
	 *
	 * @param array<string, mixed> $values Values.
	 * @param string               $route  What stands behind the address of the pages.
	 * @param string               $method Method.
	 * @return array{int, array<string, mixed>} Status and answer.
	 */
	private function send( array $values, string $route = '', string $method = 'POST' ): array {
		$request = new WP_REST_Request( $method, "/intrapress/v1/info-pages$route" );
		foreach ( $values as $name => $value ) {
			$request->set_param( $name, $value );
		}
		$answer = rest_do_request( $request );

		return array( $answer->get_status(), $answer->get_data() );
	}

	/**
	 * Adds a page of the department.
	 *
	 * @param array<string, mixed> $post    Data of the post.
	 * @param Details|null         $details What it has, or null for the colleague and a day.
	 * @return int ID.
	 */
	private function page( array $post = array(), ?Details $details = null ): int {
		$post_id = Info_Pages::add( "department-$this->sales", array( "department-$this->sales" ), $post );
		$this->assertTrue( ( $details ?? new Details( $this->colleague, '2030-04-30' ) )->store( $post_id ) );

		return $post_id;
	}

	/**
	 * Returns what is stored about a page.
	 *
	 * @param int $post_id ID of the page.
	 * @return array{int, string}
	 */
	private function stored( int $post_id ): array {
		$details = Details::of( $post_id );

		return array( $details->responsible, $details->review_date );
	}

	public function test_a_new_page_has_whoever_creates_it_and_a_day_in_a_year(): void {
		$head                    = $this->log_in();
		$in_a_year               = current_datetime()->modify( '+1 year' )->format( 'Y-m-d' );
		list( $status, $answer ) = $this->send( array( 'title' => 'Alpha', 'sender' => "department-$this->sales", 'status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( 201, 'publish', $head, 'Robin Head', $in_a_year ), array( $status, $answer['status'], $answer['responsible'], $answer['responsible_name'], $answer['review_date'] ) );
		$this->assertSame( array( $head, $in_a_year ), $this->stored( $answer['id'] ) );

		// Each by itself, and only what is missing.
		$chosen = $this->send( array( 'title' => 'Beta', 'sender' => "department-$this->sales", 'responsible' => $this->colleague ) )[1]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( $this->colleague, $in_a_year ), $this->stored( $chosen['id'] ) );
		$chosen = $this->send( array( 'title' => 'Beta', 'sender' => "department-$this->sales", 'review_date' => '2031-01-02' ) )[1]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( $head, '2031-01-02' ), $this->stored( $chosen['id'] ) );

		// Without an area it is not complete yet. With one it gets nothing by itself any more.
		$page = $this->send( array( 'title' => 'Gamma' ) )[1]['id'];
		$this->assertSame( array( 0, '' ), $this->stored( $page ) );
		$this->send( array( 'review_date' => '2031-01-02' ), "/$page" );
		$this->send( array( 'sender' => "department-$this->sales" ), "/$page" );
		$this->assertSame( array( $head, '2031-01-02' ), $this->stored( $page ) );
		$this->send( array( 'responsible' => 0, 'review_date' => '' ), "/$page" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->send( array( 'title' => 'Delta', 'sender' => "department-$this->sales" ), "/$page" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( 0, '' ), $this->stored( $page ), 'Somebody has taken it away from a draft.' );
	}

	/**
	 * Lists periods with a day in the time zone of the site, and the day they lead to.
	 *
	 * @testWith [12, "2028-02-29", "2029-02-28"]
	 *           [6, "2027-08-31", "2028-02-29"]
	 *           [1, "2027-12-31", "2028-01-31"]
	 *           [0, "2027-05-05", "2028-05-05"]
	 *           ["many", "2027-05-05", "2028-05-05"]
	 *           [100000, "2027-05-05", "2127-05-05"]
	 *
	 * @param mixed  $months What a plugin says.
	 * @param string $today  Day of today.
	 * @param string $day    Day of the review.
	 */
	public function test_another_plugin_can_choose_the_period( mixed $months, string $today, string $day ): void {
		$seen   = null;
		$choose = static function ( mixed $given ) use ( $months, &$seen ): mixed {
			$seen = $given;

			return $months;
		};
		add_filter( 'intrapress_review_months', $choose );
		$this->assertSame( $day, Details::first_review( new \DateTimeImmutable( "$today 23:30", wp_timezone() ) ) );
		$this->assertSame( 12, $seen );
	}

	public function test_nothing_goes_live_without_them(): void {
		$this->log_in();
		$whole = new Details( $this->colleague, '2030-04-30' );
		foreach ( array( 'responsible' => new Details( 0, '2030-04-30' ), 'review_date' => new Details( $this->colleague ) ) as $name => $details ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two pages.
			$page = $this->page( array( 'post_status' => 'draft' ), $details );
			foreach ( array( array( 'status' => 'publish' ), array( 'status' => 'private' ), array( 'status' => 'future', 'date' => '2031-01-01T10:00:00' ) ) as $change ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Three ways.
				list( $status, $answer ) = $this->send( $change, "/$page" );
				$this->assertSame( array( 400, 'intrapress_cannot_publish', array( $name ) ), array( $status, $answer['code'], array_keys( $answer['data']['params'] ) ) );
			}
			wp_update_post( array( 'ID' => $page, 'post_status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->assertSame( 'draft', get_post_status( $page ), 'No other way either.' );
			$this->assertSame( 200, $this->send( array( 'title' => 'Still a draft' ), "/$page" )[0] );
			$this->assertTrue( $whole->store( $page ) );
			$this->assertSame( 'publish', $this->send( array( 'status' => 'publish' ), "/$page" )[1]['status'] );
		}
	}

	public function test_what_is_out_does_not_lose_them(): void {
		$this->log_in();
		$page = $this->page();
		foreach ( array( array( 'responsible' => 0 ), array( 'review_date' => '' ) ) as $change ) {
			$this->assertSame( 400, $this->send( $change, "/$page" )[0] );
			$this->assertSame( array( $this->colleague, '2030-04-30' ), $this->stored( $page ) );
		}
		$this->assertSame( 200, $this->send( array( 'responsible' => 0, 'status' => 'draft' ), "/$page" )[0], 'A draft can lose them.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( 0, '2030-04-30' ), $this->stored( $page ) );
	}

	/**
	 * An account outside of one's areas and one that does not exist have the same answer, or whoever writes a page could count the accounts.
	 */
	public function test_whoever_can_be_chosen_is_seen_by_who_chooses(): void {
		$head     = $this->log_in();
		$stranger = Grants::person( '', null, array( 'display_name' => 'Sam Stranger' ) );
		Assignments::add( $stranger, array( 'department' => Departments::add( 'IT' ) ) );
		Assignments::add( $this->colleague, array( 'department' => Departments::add( 'Legal' ) ) );
		$page = $this->page( array(), new Details( $head, '2030-04-30' ) );
		$this->assertSame( 200, $this->send( array( 'responsible' => $this->colleague ), "/$page" )[0], 'Somebody of the department, who also works in another one.' );
		$answers = array_map( fn ( int $id ): array => $this->send( array( 'responsible' => $id ), "/$page" ), array( $stranger, 99999999, -1 ) );
		$this->assertSame( array( 400, 'rest_invalid_param' ), array( $answers[0][0], $answers[0][1]['code'] ) );
		$this->assertSame( $answers[0], $answers[1] );
		$this->assertSame( 400, $answers[2][0] );
		$this->assertSame( array( $this->colleague, '2030-04-30' ), $this->stored( $page ) );
		foreach ( array( $stranger, 99999999 ) as $id ) {
			$new = $this->send( array( 'title' => 'Beta', 'sender' => "department-$this->sales", 'responsible' => $id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			$this->assertSame( $answers[0], $new );
			$this->assertSame( $answers[0], $this->send( array( 'title' => 'Beta', 'responsible' => $id ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		}
		$this->assertCount( 1, get_posts( array( 'post_type' => Post_Type::NAME, 'post_status' => 'any' ) ), 'Nothing was stored.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
		$this->assertSame( 200, $this->send( array( 'responsible' => $head ), "/$page" )[0], 'Oneself.' );

		// Whoever is stored can stay, and is named: everybody who sees the page reads the name.
		( new Details( $stranger, '2030-04-30' ) )->store( $page );
		list( $status, $answer ) = $this->send( array( 'title' => 'Beta', 'responsible' => $stranger ), "/$page" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( 200, 'Sam Stranger' ), array( $status, $answer['responsible_name'] ) );
	}

	/**
	 * Whoever only writes sees no assignment, not even their own.
	 */
	public function test_everybody_can_choose_themselves(): void {
		$editor = $this->log_in( 'editor' );
		$answer = $this->send( array( 'title' => 'Alpha', 'sender' => "department-$this->sales" ) )[1]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( $editor, $answer['responsible'] );
		$this->assertSame( 400, $this->send( array( 'responsible' => $this->colleague ), "/{$answer['id']}" )[0] );
		( new Details( $this->colleague, '2030-04-30' ) )->store( $answer['id'] );
		$this->assertSame( 200, $this->send( array( 'responsible' => $editor ), "/{$answer['id']}" )[0] );
		$this->assertSame( $editor, $this->stored( $answer['id'] )[0] );
	}

	public function test_a_day_is_a_day(): void {
		$this->log_in();
		$page = $this->page();
		foreach ( array( '2030-02-30', '30.4.2030', '2030-4-3', 'tomorrow', '2030-04-30T10:00:00', "2030-04-30\n" ) as $day ) {
			$this->assertSame( array( 400, 'rest_invalid_param' ), array( $this->send( array( 'review_date' => $day ), "/$page" )[0], $this->send( array( 'review_date' => $day ), "/$page" )[1]['code'] ), $day ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		}
		$this->assertSame( '2030-04-30', $this->stored( $page )[1] );
		$this->assertSame( 200, $this->send( array( 'review_date' => '2020-01-01' ), "/$page" )[0], 'A page that is due stays out.' );
	}

	public function test_readers_learn_the_name_only(): void {
		$page = $this->page();
		wp_set_current_user( $this->colleague );
		foreach ( array( $this->send( array(), "/$page", 'GET' )[1], $this->send( array(), '', 'GET' )[1][0], $this->send( array( 'context' => 'embed' ), "/$page", 'GET' )[1] ) as $answer ) {
			$this->assertSame( array( 'responsible_name' => 'Kim Colleague' ), array_intersect_key( $answer, array_flip( array( 'responsible', 'responsible_name', 'review_date' ) ) ) );
			$this->assertStringNotContainsString( '2030-04-30', (string) wp_json_encode( $answer ) );
		}
		$this->assertSame( 403, $this->send( array( 'context' => 'edit' ), "/$page", 'GET' )[0] );
		$this->assertSame( array( 'id' ), array_keys( $this->send( array( '_fields' => 'id' ), "/$page", 'GET' )[1] ) );
		$this->assertSame( array( 'id' ), array_keys( $this->send( array( '_fields' => 'id,responsible,review_date' ), "/$page", 'GET' )[1] ) );
		// Another plugin asks the controller itself.
		$answer = get_post_type_object( Post_Type::NAME )->get_rest_controller()->prepare_item_for_response( get_post( $page ), new WP_REST_Request() )->get_data();
		$this->assertSame( array( 'responsible_name' => 'Kim Colleague' ), array_intersect_key( $answer, array_flip( array( 'responsible', 'responsible_name', 'review_date' ) ) ) );
		$this->log_in();
		$answer = $this->send( array( 'context' => 'edit' ), "/$page", 'GET' )[1];
		$this->assertSame( array( $this->colleague, 'Kim Colleague', '2030-04-30' ), array( $answer['responsible'], $answer['responsible_name'], $answer['review_date'] ) );
		$this->assertSame( array(), array_intersect( array( Field::Responsible->key(), Field::Review->key() ), array_keys( $answer['meta'] ?? array() ) ) );
	}

	public function test_a_list_asks_for_all_names_at_once(): void {
		global $wpdb;
		$counts = array();
		$count  = 0;
		$people = static function ( string $query ) use ( &$count, $wpdb ): string {
			$count += (int) preg_match( "/FROM `?($wpdb->users|$wpdb->usermeta)\\b/", $query );

			return $query;
		};
		foreach ( array( 2, 8 ) as $number ) {
			for ( $i = count( $counts ) > 0 ? 2 : 0; $i < $number; $i++ ) {
				$this->page( array(), new Details( Grants::person(), '2030-04-30' ) );
			}
			$this->log_in();
			$this->send( array(), '', 'GET' );
			wp_cache_flush();
			$count = 0;
			add_filter( 'query', $people );
			$answer = $this->send( array(), '', 'GET' )[1];
			remove_filter( 'query', $people );
			$counts[] = $count;
			$this->assertCount( $number, array_filter( array_column( $answer, 'responsible_name' ) ) );
		}
		// Whoever is logged in, and everybody who is responsible: account and fields.
		$this->assertSame( array( 4, 4 ), $counts );
	}

	/**
	 * The page stays, and nobody is responsible until somebody is chosen.
	 */
	public function test_a_page_loses_whoever_has_no_account_any_more(): void {
		$page  = $this->page();
		$draft = $this->page( array( 'post_status' => 'trash' ) );
		$other = $this->page( array(), new Details( 1, '2030-04-30' ) );
		self::delete_user( $this->colleague );
		$this->assertSame( array( array( 0, '2030-04-30' ), array( 0, '2030-04-30' ), array( 1, '2030-04-30' ) ), array_map( array( $this, 'stored' ), array( $page, $draft, $other ) ) );

		$this->log_in();
		list( $status, $answer ) = $this->send( array( 'title' => 'Another title', 'responsible' => 0 ), "/$page" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertSame( array( 200, 'publish', '' ), array( $status, $answer['status'], $answer['responsible_name'] ) );
		$this->assertSame( 200, $this->send( array( 'status' => 'draft' ), "/$page" )[0] );
		$this->assertSame( 400, $this->send( array( 'status' => 'publish' ), "/$page" )[0], 'It does not go live again without somebody.' );
	}

	/**
	 * An ID that was left behind, for example by a restored backup, is nobody.
	 */
	public function test_an_account_that_is_gone_is_nobody(): void {
		$page = $this->page( array(), new Details( 99999999, '2030-04-30' ) );
		$this->log_in();
		$answer = $this->send( array( 'context' => 'edit' ), "/$page", 'GET' )[1];
		$this->assertSame( array( 0, '' ), array( $answer['responsible'], $answer['responsible_name'] ) );
		$this->assertSame( 200, $this->send( array( 'title' => 'Beta' ), "/$page" )[0] );
		$this->assertSame( $this->send( array( 'responsible' => 99999998 ), "/$page" ), $this->send( array( 'responsible' => 99999999 ), "/$page" ), 'It says nothing about who it was.' );
		$this->assertSame( 200, $this->send( array( 'responsible' => 0 ), "/$page" )[0] );
		$this->assertSame( array( 0, '2030-04-30' ), $this->stored( $page ) );
	}

	/**
	 * What was scheduled goes out as what is out stays, also if the account is deleted meanwhile.
	 */
	public function test_a_scheduled_page_can_be_saved_if_the_account_is_gone(): void {
		$date = gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS );
		$page = $this->page( array( 'post_status' => 'future', 'post_date' => get_date_from_gmt( $date ), 'post_date_gmt' => $date ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->log_in();
		$this->assertSame( 400, $this->send( array( 'responsible' => 0 ), "/$page" )[0], 'Nobody takes them away.' );
		Responsible::remove( $this->colleague );
		$this->assertSame( 200, $this->send( array( 'title' => 'Beta' ), "/$page" )[0] );
		$this->assertSame( array( 'future', 'Beta' ), array( get_post_status( $page ), get_post( $page )->post_title ) );
		foreach ( array( array( 'status' => 'publish', 'date_gmt' => gmdate( 'Y-m-d\TH:i:s' ) ), array( 'date_gmt' => gmdate( 'Y-m-d\TH:i:s', time() + DAY_IN_SECONDS ) ) ) as $change ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change each.
			$this->assertSame( 400, $this->send( $change, "/$page" )[0] );
			$this->assertSame( 'future', get_post_status( $page ) );
		}
		$this->assertSame( 400, $this->send( array( 'status' => 'private' ), "/$page" )[0], 'It was never there before.' );
		$this->assertSame( 'future', get_post_status( $page ) );
		// WordPress publishes what is due in less than a minute, or was due already.
		foreach ( array( 30, -300 ) as $seconds ) {
			$date = gmdate( 'Y-m-d H:i:s', time() + $seconds );
			$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => 'future', 'post_date' => get_date_from_gmt( $date ), 'post_date_gmt' => $date ), array( 'ID' => $page ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			clean_post_cache( $page );
			$this->assertSame( 200, $this->send( array( 'title' => "At $seconds" ), "/$page" )[0], "$seconds" );
			$this->assertSame( array( 'publish', "At $seconds", $date ), array( get_post_status( $page ), get_post( $page )->post_title, get_post( $page )->post_date_gmt ) );
		}
		$this->assertSame( 0, $this->stored( $page )[0] );
	}

	/**
	 * Cron asks nobody.
	 */
	public function test_wordpress_publishes_a_scheduled_page_if_the_account_is_gone(): void {
		$date = gmdate( 'Y-m-d H:i:s', time() + WEEK_IN_SECONDS );
		$page = $this->page( array( 'post_status' => 'future', 'post_date' => get_date_from_gmt( $date ), 'post_date_gmt' => $date ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		Responsible::remove( $this->colleague );
		wp_publish_post( $page );
		$this->log_in();
		$this->assertSame( array( 'publish', 0 ), array( get_post_status( $page ), $this->stored( $page )[0] ) );
	}

	/**
	 * On a network.
	 *
	 * @group ms-required
	 */
	public function test_only_a_member_of_the_site_is_responsible(): void {
		$other = self::factory()->blog->create();
		add_user_to_blog( $other, $this->colleague, 'subscriber' );
		$page     = $this->page();
		$stranger = Grants::person();
		remove_user_from_blog( $stranger, get_current_blog_id() );
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( 400, $this->send( array( 'responsible' => $stranger ), "/$page" )[0] );

		remove_user_from_blog( $this->colleague, $other );
		$this->assertSame( $this->colleague, $this->stored( $page )[0], 'The other site.' );
		remove_user_from_blog( $this->colleague, get_current_blog_id() );
		$this->assertSame( 0, $this->stored( $page )[0] );

		// Whoever manages the network need not be a member. Then nobody is responsible until somebody is chosen.
		$super = self::factory()->user->create();
		remove_user_from_blog( $super, get_current_blog_id() );
		grant_super_admin( $super );
		wp_set_current_user( $super );
		$answer = $this->send( array( 'title' => 'Beta', 'sender' => "department-$this->sales" ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->assertContains( $answer[0], array( 201, 403 ) );
		$this->assertSame( 0, 201 === $answer[0] ? $this->stored( $answer[1]['id'] )[0] : 0 );
	}

	/**
	 * Whoever runs the export does not see every page. It says that there is one, or the person would not learn what is stored about them, and not which.
	 */
	public function test_the_person_gets_a_copy_and_can_be_erased(): void {
		$hidden = Info_Pages::add( 'human_resources', array( 'department-' . Departments::add( 'IT' ) ), array( 'post_title' => 'Secret' ) );
		$page   = $this->page( array( 'post_title' => 'Travel "costs"' ) );
		( new Details( $this->colleague, '2030-04-30' ) )->store( $hidden );
		$this->page( array( 'post_title' => 'Of others' ), new Details( 1, '2030-04-30' ) );
		$this->log_in();
		$export = apply_filters( 'wp_privacy_personal_data_exporters', array() )['intrapress-info-pages']['callback']( 'kim@example.org', 1 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertTrue( $export['done'] );
		$text = (string) wp_json_encode( $export['data'] );
		$this->assertSame( array( "intrapress-info-pages-$page", 'intrapress-info-pages-hidden-0' ), array_column( $export['data'], 'item_id' ), 'The place of a hidden page says nothing.' );
		$this->assertStringContainsString( 'Travel &quot;costs&quot;', $text );
		$this->assertStringNotContainsString( 'Secret', $text );
		$this->assertStringNotContainsString( 'Of others', $text );

		$erase  = apply_filters( 'wp_privacy_personal_data_erasers', array() )['intrapress-info-pages']['callback']; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$result = $erase( 'kim@example.org', 1 );
		$this->assertSame( array( true, false, true ), array( $result['items_removed'], $result['items_retained'], $result['done'] ) );
		$this->assertSame( array( 0, 0 ), array( $this->stored( $page )[0], $this->stored( $hidden )[0] ) );
		$this->assertFalse( $erase( 'kim@example.org', 1 )['items_removed'] );
		$this->assertFalse( $erase( 'nobody@example.org', 1 )['items_removed'] );
	}

	/**
	 * On another site the ID belongs to somebody else.
	 */
	public function test_the_account_does_not_leave_the_site(): void {
		$page = $this->page();
		foreach ( array( Field::Responsible->key() => true, Field::Review->key() => false, '_edit_last' => false ) as $key => $is_left_out ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Three fields.
			$this->assertSame( $is_left_out, apply_filters( 'wxr_export_skip_postmeta', false, $key, (object) array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		}

		$metas = array( array( 'key' => Field::Responsible->key(), 'value' => '5' ), array( 'key' => Field::Review->key(), 'value' => '2030-04-30' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two fields.
		$this->assertSame( array( $metas[1] ), array_values( apply_filters( 'wp_import_post_meta', $metas, $page, array() ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of the importer.
		$this->assertSame( 'nothing', apply_filters( 'wp_import_post_meta', 'nothing' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of the importer.
	}

	public function test_nobody_writes_the_fields_by_themselves(): void {
		$page = $this->page();
		wp_set_current_user( Grants::administrator() );
		// Another test can have made WordPress forget them.
		Field::register_all();
		foreach ( Field::cases() as $field ) {
			$this->assertFalse( current_user_can( 'edit_post_meta', $page, $field->key() ) );
			$this->assertFalse( get_registered_meta_keys( 'post', Post_Type::NAME )[ $field->key() ]['show_in_rest'] );
		}
		// What another program writes and is neither an ID nor a day counts as nothing.
		foreach ( array( 'Kim', "$this->colleague people", "$this->colleague.0", '-1' ) as $text ) {
			update_post_meta( $page, Field::Responsible->key(), $text );
			update_post_meta( $page, Field::Review->key(), 'soon' );
			$this->assertSame( array( 0, '' ), $this->stored( $page ), $text );
		}
	}

	/**
	 * Area and audience are changed by programs as well. That is no reason to choose somebody.
	 */
	public function test_another_area_keeps_them(): void {
		$this->log_in();
		$page = $this->page();
		Editor::send_as( $page, Senders::from_key( 'human_resources' ) );
		$this->assertSame( array( $this->colleague, '2030-04-30' ), $this->stored( $page ) );
	}
}
