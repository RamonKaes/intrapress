<?php
/**
 * Tests for the screens of the assignments.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Assignments_Screen;
use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Editor;
use IntraPress\Capabilities;
use IntraPress\Database\Schema;
use IntraPress\Organization\Archive;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Tests\Support\Table_Audit;
use IntraPress\User_Options;
use WP_UnitTestCase;
use WPDieException;

// phpcs:disable WordPress.Security.NonceVerification -- The tests fill in what a browser sends.

/**
 * Covers the list, the forms, the profile and the column in the list of users.
 *
 * @covers \IntraPress\Admin\Assignments_Screen
 * @covers \IntraPress\Admin\Assignments_List_Table
 * @covers \IntraPress\Admin\Assignment_Form
 * @covers \IntraPress\Admin\Choices
 * @covers \IntraPress\Admin\User_Assignments
 */
final class AssignmentsScreenTest extends WP_UnitTestCase {

	private const SCREEN = 'intrapress_location_page_intrapress-assignments';

	/**
	 * Person who is assigned.
	 *
	 * @var int
	 */
	private int $ann;

	/**
	 * Department.
	 *
	 * @var int
	 */
	private int $sales;

	/**
	 * Location.
	 *
	 * @var int
	 */
	private int $hamburg;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->ann     = self::factory()->user->create(
			array(
				'user_login'   => 'ann',
				'user_email'   => 'ann@example.org',
				'display_name' => 'Ann & Archer',
				'role'         => 'subscriber',
			)
		);
		$this->sales   = Departments::add( 'Sales' );
		$this->hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		wp_set_current_user( Grants::administrator() );
	}

	public function tear_down(): void {
		$_GET                     = array();
		$_POST                    = array();
		$_REQUEST                 = array();
		$GLOBALS['wp_list_table'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		$GLOBALS['hook_suffix']   = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		$GLOBALS['title']         = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Shows the screen.
	 *
	 * @param array<string, mixed>      $query Parameters of the address.
	 * @param array<string, mixed>|null $form  Fields that were sent, or null for none.
	 * @return string HTML.
	 */
	private function show( array $query = array(), ?array $form = null ): string {
		$_GET                   = wp_slash( $query );
		$_POST                  = null === $form ? array() : array( 'intrapress_assignment' => wp_slash( $form ) );
		$_REQUEST               = $_GET + $_POST;
		$GLOBALS['hook_suffix'] = self::SCREEN; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		$GLOBALS['title']       = 'Assignments'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		set_current_screen( self::SCREEN );
		if ( null !== $form ) {
			$_REQUEST['_wpnonce'] = wp_create_nonce( 'intrapress_assignment_' . $query['do'] . '_' . ( $query['id'] ?? 0 ) );
		}
		Assignments_Screen::load();
		ob_start();
		Assignments_Screen::render();

		return (string) ob_get_clean();
	}

	/**
	 * Sends a form.
	 *
	 * @param array<string, mixed> $query Parameters of the address.
	 * @param array<string, mixed> $form  Fields.
	 * @return string Address the browser is sent to, or the HTML of the form with the reason.
	 */
	private function send( array $query, array $form ): string {
		$go = static function ( string $address ): string {
			throw new \RuntimeException( $address ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read below.
		};
		add_filter( 'wp_redirect', $go );
		try {
			return $this->show( $query, $form );
		} catch ( \RuntimeException $redirect ) {
			return $redirect->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $go );
		}
	}

	/**
	 * Fields of a new task in Sales in Hamburg.
	 *
	 * @param array<string, mixed> $values Other values.
	 * @return array<string, mixed>
	 */
	private function fields( array $values = array() ): array {
		return $values + array(
			'state'      => '',
			'department' => (string) $this->sales,
			'location'   => (string) $this->hamburg,
			'position'   => '0',
			'first_day'  => '2020-01-01',
			'last_day'   => '',
		);
	}

	/**
	 * Holds that a form says why a field was refused, at the field and for screen readers.
	 *
	 * @param string $field Field.
	 * @param string $html  HTML.
	 */
	private function assert_refused( string $field, string $html ): void {
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertMatchesRegularExpression( "/<(input|select)[^>]* id=\"intrapress_assignment-$field\" aria-describedby=\"intrapress_assignment-$field-error[^>]* aria-invalid=\"true\"/", $html );
		$this->assertStringContainsString( "id=\"intrapress_assignment-$field-error\"", $html );
	}

	public function test_a_person_is_assigned_by_username_or_address(): void {
		$add = array( 'do' => 'add' );
		$this->assertStringContainsString( 'name="intrapress_assignment[person]"', $this->show( $add ) );
		foreach ( array( '', 'nobody', 'nobody@example.org' ) as $nobody ) {
			$html = $this->send( $add, $this->fields( array( 'person' => $nobody ) ) );
			$this->assert_refused( 'person', $html );
			$this->assertStringContainsString( 'value="2020-01-01"', $html, 'What was typed stays.' );
			$this->assertMatchesRegularExpression( "/value=\"$this->sales\" selected/", $html );
		}
		$this->assertStringContainsString( "user=$this->ann&message=add", $this->send( $add, $this->fields( array( 'person' => 'ann' ) ) ) );
		$this->assertStringContainsString(
			"user=$this->ann&message=add",
			$this->send(
				$add + array( 'kind' => 'main_location' ),
				$this->fields( array( 'person' => 'ann@example.org' ) )
			)
		);
		$this->assertSame( array( "$this->sales at $this->hamburg as 0: 2020-01-01 to open", "0 at $this->hamburg as 0: 2020-01-01 to open" ), Assignments::of( $this->ann ) );
	}

	public function test_wrong_input_stays_in_the_form_with_a_reason(): void {
		$add = array(
			'do'   => 'add',
			'user' => $this->ann,
		);
		foreach ( array(
			'department' => array( '', '0', 'x', '999999', array( '1' ) ),
			'location'   => array( '', '-1', '999999' ),
			'position'   => array( 'x', '999999' ),
			'first_day'  => array( '', '2027-02-30', 'tomorrow', str_repeat( '9', 5000 ), array( '2027-01-01' ) ),
			'last_day'   => array( '2019-12-31', "\xff" ),
		) as $field => $values ) {
			foreach ( $values as $value ) {
				$this->assert_refused( $field, $this->send( $add, $this->fields( array( $field => $value ) ) ) );
			}
		}
		$this->assertStringContainsString( 'notice-error', $this->show( $add, array() ), 'Nothing but the name of the form.' );
		$this->assertStringContainsString( 'value="&quot; onfocus=&quot;x"', $this->show( array( 'do' => 'add' ), $this->fields( array( 'person' => '" onfocus="x' ) ) ) );
		$this->assertSame( array(), Assignments::of( $this->ann ) );
	}

	public function test_a_person_is_transferred_and_the_assignment_ended_corrected_and_deleted(): void {
		$munich = Locations::add( array(), array( 'post_title' => 'Munich' ) );
		$it     = Assignments::add(
			$this->ann,
			array(
				'department' => $this->sales,
				'location'   => $this->hamburg,
				'main_task'  => true,
			)
		);
		$does   = static fn ( string $what, Assignment $it ): array => array(
			'do' => $what,
			'id' => $it->id,
		);
		$html   = $this->show( $does( 'transfer', $it ) );
		$this->assertStringContainsString( 'Sales, Hamburg, since January 1, 2020', $html );
		$this->assertMatchesRegularExpression( "/value=\"$this->hamburg\" selected/", $html );
		$this->assertStringContainsString( " checked='checked'", $html );
		$this->assertMatchesRegularExpression( '/type="date"[^>]* value=""[^>]* name="intrapress_assignment\[first_day\]"/', $html, 'The day is a decision.' );
		$this->assertStringContainsString(
			'message=transfer',
			$this->send(
				$does( 'transfer', $it ),
				$this->fields(
					array(
						'state'     => $it->state(),
						'location'  => (string) $munich,
						'first_day' => '2021-01-01',
					)
				)
			)
		);
		$this->assertSame( array( "$this->sales at $this->hamburg as 0: 2020-01-01 to 2020-12-31 main", "$this->sales at $munich as 0: 2021-01-01 to open" ), Assignments::of( $this->ann ), 'An empty box is no mark.' );

		$new  = \IntraPress\Assignments\Assignments::read( array( $this->ann ) )[1];
		$html = $this->show( $does( 'end', $new ) );
		$this->assertStringContainsString( 'value="' . Assignments::day( 0 ) . '"', $html, 'Today is offered.' );
		$this->assertStringNotContainsString( '[department]', $html );
		$end = array( 'state' => $new->state() );
		$this->assert_refused( 'last_day', $this->send( $does( 'end', $new ), $end + array( 'last_day' => '' ) ) );
		$this->assertStringContainsString( 'message=end', $this->send( $does( 'end', $new ), $end + array( 'last_day' => '2021-06-30' ) ) );
		$this->assertStringContainsString( 'message=edit', $this->send( $does( 'edit', $it ), $this->fields( array( 'state' => \IntraPress\Assignments\Assignments::get( $it->id )->state() ) + array( 'last_day' => '2020-11-30' ) ) ) );
		$this->assertSame( array( "$this->sales at $this->hamburg as 0: 2020-01-01 to 2020-11-30", "$this->sales at $munich as 0: 2021-01-01 to 2021-06-30" ), Assignments::of( $this->ann ) );

		$this->assertStringContainsString( 'cannot be undone', $this->show( $does( 'delete', $it ) ) );
		$this->assertCount( 2, Assignments::of( $this->ann ), 'Opening the page deletes nothing.' );
		$this->assertStringContainsString( 'message=delete', $this->send( $does( 'delete', $it ), array( 'state' => \IntraPress\Assignments\Assignments::get( $it->id )->state() ) ) );
		$this->assertCount( 1, Assignments::of( $this->ann ) );
	}

	public function test_nobody_overwrites_the_change_in_another_tab(): void {
		$it    = Assignments::add( $this->ann, array( 'department' => $this->sales ) );
		$query = array(
			'do' => 'end',
			'id' => $it->id,
		);
		$form  = array(
			'state'    => $it->state(),
			'last_day' => '2027-12-31',
		);
		Editor::change( $it->id, array( 'last_day' => '2028-01-31' ) );
		$html = $this->send( $query, $form );
		$this->assertStringContainsString( 'Somebody has changed this assignment in the meantime', $html );
		$this->assertStringContainsString( 'January 31, 2028', $html );
		$this->assertStringContainsString( 'value="2027-12-31"', $html );
		preg_match( '/\[state\]" value="(\w+)"/', $html, $state );
		$this->assertStringContainsString( 'message=end', $this->send( $query, array( 'state' => $state[1] ) + $form ), 'The second time it is a decision.' );
		$this->assertStringContainsString( 'nothing was changed', $this->send( $query, array( 'last_day' => '2027-12-31' ) ), 'A form without the state.' );
	}

	/**
	 * Returns why a request was refused.
	 *
	 * @param array<string, mixed>      $query Parameters.
	 * @param array<string, mixed>|null $form  Fields.
	 * @return string
	 */
	private function refusal( array $query, ?array $form = null ): string {
		try {
			$this->show( $query, $form );
		} catch ( WPDieException $refusal ) {
			return $refusal->getMessage();
		}

		return '';
	}

	public function test_forms_ask_for_the_right_and_the_nonce(): void {
		$it    = Assignments::add( $this->ann, array( 'department' => $this->sales ) );
		$forms = array( array( 'do' => 'add' ), array( 'do' => 'add' ) + array( 'user' => $this->ann ) );
		foreach ( array( 'transfer', 'end', 'edit', 'delete' ) as $does ) {
			$forms[] = array(
				'do' => $does,
				'id' => $it->id,
			);
		}
		$gone = array(
			'do' => 'edit',
			'id' => 999999,
		);
		$this->assertStringContainsString( 'does not exist any more', $this->refusal( $gone ) );
		$this->assertStringContainsString( 'no such person', $this->refusal( array( 'user' => 999999 ) + $forms[0] ) );
		foreach ( $forms as $query ) {
			$_REQUEST = array();
			$_POST    = array( 'intrapress_assignment' => $this->fields() );
			$_GET     = $query;
			set_current_screen( self::SCREEN );
			try {
				Assignments_Screen::load();
				$this->fail( 'Without a nonce.' );
			} catch ( WPDieException $refusal ) {
				$this->assertStringContainsString( 'expired', $refusal->getMessage() );
			}
		}
		foreach ( array( $this->ann, self::factory()->user->create( array( 'role' => 'editor' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			foreach ( array( ...$forms, $gone ) as $query ) {
				$this->assertStringContainsString( 'not allowed', $this->refusal( $query ) );
				$this->assertStringContainsString( 'not allowed', $this->refusal( $query, $this->fields() ) );
			}
		}
		$this->assertCount( 1, Assignments::of( $this->ann ) );
	}

	public function test_what_is_not_active_is_offered_only_if_it_was_chosen(): void {
		$old = Departments::add( 'Old' );
		$sub = Departments::add( 'Below', $old );
		Assignments::add( $this->ann, array( 'department' => $old ) );
		update_term_meta( $old, Archive::KEY, true );
		$draft = Locations::add(
			array(),
			array(
				'post_title'  => 'Soon',
				'post_status' => 'draft',
			)
		);
		$html  = $this->show( array( 'do' => 'add' ) );
		$this->assertStringContainsString( "<option value=\"$old\" disabled>Old (Archived)</option>", $html, 'As a heading.' );
		$this->assertStringContainsString( "<option value=\"$sub\">\u{00A0}\u{00A0}\u{00A0}Below</option>", $html );
		$this->assertStringNotContainsString( 'Soon', $html );
		$it   = \IntraPress\Assignments\Assignments::read( array( $this->ann ) )[0];
		$html = $this->show(
			array(
				'do' => 'edit',
				'id' => $it->id,
			)
		);
		$this->assertMatchesRegularExpression( "/<option value=\"$old\" selected='selected'>Old \(Archived\)/", $html );
		$this->assertStringContainsString( 'Soon (Draft)', $this->show(), "The filters offer everything: $draft" );
	}

	/**
	 * Returns the number of rows.
	 *
	 * @param string $html HTML.
	 * @return int
	 */
	private function rows( string $html ): int {
		return preg_match_all( '/<tr>\s*<t[dh][^>]* data-colname=/', $html );
	}

	public function test_the_list_filters_and_says_so(): void {
		$sub = Departments::add( 'Field Sales', $this->sales );
		Assignments::add( $this->ann, array( 'department' => $sub ) );
		Assignments::add(
			$this->ann,
			array(
				'location' => $this->hamburg,
				'last_day' => '2020-12-31',
			)
		);
		Assignments::add( 1, array( 'department' => Departments::add( 'IT' ) ) );
		$html = $this->show();
		$this->assertSame( 3, $this->rows( $html ) );
		$this->assertStringContainsString( 'Ann &amp; Archer', $html );
		$this->assertStringContainsString( '<strong>Field Sales (Sales)</strong> — Main task', $html );
		$this->assertStringContainsString( 'Current <span class="count">(2)</span>', $html );
		foreach ( array(
			array( array( 'user' => (string) $this->ann ), 2 ),
			array( array( 'department' => (string) $this->sales ), 1 ),
			array( array( 'department' => '0' ), 1 ),
			array( array( 'location' => (string) $this->hamburg ), 1 ),
			array( array( 'status' => 'ended' ), 1 ),
			array( array( 's' => 'Archer' ), 2 ),
			array( array( 'status' => 'nonsense' ), 3 ),
			array( array( 'paged' => '99' ), 0 ),
		) as list( $query, $rows ) ) {
			$this->assertSame( $rows, $this->rows( $this->show( $query ) ), (string) wp_json_encode( $query ) );
		}
		$this->assertStringContainsString( 'Assignments of: Ann', $this->show( array( 'user' => (string) $this->ann ) ) );
		$this->assertStringContainsString( 'Unknown person', $this->show( array( 'user' => '999999' ) ) );
		foreach ( array( 's', 'user', 'department', 'location', 'position', 'status', 'orderby', 'order', 'paged', 'message', 'do', 'id', 'kind' ) as $name ) {
			foreach ( array( array( 'x' ), str_repeat( '9', 5000 ), "\xff", '-1' ) as $value ) {
				// The search box of WordPress reads these itself and warns about a list, as on its own screens.
				if ( ! is_array( $value ) || ! in_array( $name, array( 's', 'orderby', 'order' ), true ) ) {
					$this->assertStringContainsString( '<table', $this->show( array( $name => $value ) ), $name );
				}
			}
		}
	}

	public function test_an_ended_assignment_can_only_be_corrected_or_deleted(): void {
		Assignments::add(
			$this->ann,
			array(
				'department' => $this->sales,
				'last_day'   => '2020-12-31',
			)
		);
		$links = static function ( string $html ): array {
			preg_match_all( '/do=(\w+)&#038;id=/', $html, $found );
			return array_values( array_unique( $found[1] ) );
		};
		$this->assertSame( array( 'edit', 'delete' ), $links( $this->show() ) );
		Editor::change( \IntraPress\Assignments\Assignments::read( array( $this->ann ) )[0]->id, array( 'last_day' => '' ) );
		$this->assertSame( array( 'transfer', 'end', 'edit', 'delete' ), $links( $this->show() ) );
	}

	/**
	 * Shows the part of the profile.
	 *
	 * @param int $user_id ID of the person.
	 * @return string HTML.
	 */
	private function profile( int $user_id ): string {
		set_current_screen( get_current_user_id() === $user_id ? 'profile' : 'user-edit' );
		ob_start();
		do_action( get_current_user_id() === $user_id ? 'show_user_profile' : 'edit_user_profile', get_userdata( $user_id ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.

		return (string) ob_get_clean();
	}

	public function test_everybody_sees_their_own_on_their_profile(): void {
		Assignments::add( $this->ann, array( 'department' => $this->sales ) );
		$html = $this->profile( $this->ann );
		$this->assertStringContainsString( 'Manage assignments', $html );
		wp_set_current_user( $this->ann );
		$html = $this->profile( $this->ann );
		$this->assertStringContainsString( 'Sales', $html );
		$this->assertStringNotContainsString( 'intrapress-assignments&', $html, 'No link to a screen they may not open.' );
		$this->assertStringNotContainsString( '<form', $html, 'A form cannot be in another.' );
		$this->assertStringNotContainsString( '_wpnonce', $html, 'The profile has one of its own.' );
		$this->assertStringNotContainsString( 'Sales', $this->profile( 1 ) );
	}

	public function test_the_number_of_queries_of_a_profile_does_not_grow(): void {
		$add   = fn ( int $number ): Assignment => Assignments::add(
			$this->ann,
			array(
				'department' => Departments::add( "Department $number", Departments::add( "Division $number" ) ),
				'location'   => Locations::add(),
				'position'   => Departments::add_position( "Position $number" ),
			)
		);
		$add( 0 );
		$count = fn (): array => Query_Count::of( fn (): string => $this->profile( $this->ann ) );
		$few   = $count();
		array_map( $add, range( 1, 8 ) );
		$this->assertSame( array(), Query_Count::grown( $few, $count() ) );
	}

	/**
	 * Shows the list of users.
	 *
	 * @return string HTML.
	 */
	private function users(): string {
		set_current_screen( 'users' );
		$GLOBALS['wp_list_table'] = _get_list_table( 'WP_Users_List_Table', array( 'screen' => 'users' ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/users.php does.
		$GLOBALS['wp_list_table']->prepare_items();
		ob_start();
		$GLOBALS['wp_list_table']->display();

		return (string) ob_get_clean();
	}

	public function test_the_list_of_users_says_where_they_work(): void {
		Assignments::add( $this->ann, array( 'location' => $this->hamburg ) );
		Assignments::add( $this->ann, array( 'department' => $this->sales ) );
		Assignments::add(
			$this->ann,
			array(
				'department' => Departments::add( 'Past' ),
				'last_day'   => '2020-12-31',
			)
		);
		$html = $this->users();
		$this->assertStringContainsString( 'Sales, All locations<br />Main location, Hamburg', $html, 'The main task first.' );
		$this->assertStringNotContainsString( 'Past', $html );
		$this->assertStringContainsString( 'No assignments', $html );
		$this->assertStringContainsString( "page=intrapress-assignments&#038;user=$this->ann", $html );

		$count = fn (): array => Query_Count::of( fn (): string => $this->users() );
		$few   = $count();
		foreach ( self::factory()->user->create_many( 8 ) as $person ) {
			Assignments::add( $person, array( 'department' => Departments::add( "Department $person", $this->sales ) ) );
		}
		// WordPress asks for the posts of users in one query as well.
		$this->assertSame( array(), Query_Count::grown( $few, $count() ) );
	}

	public function test_the_number_of_queries_of_the_list_does_not_grow(): void {
		Assignments::add(
			$this->ann,
			array(
				'department' => Departments::add( 'Sub', $this->sales ),
				'location'   => $this->hamburg,
				'position'   => Departments::add_position(),
			)
		);
		$count = fn (): array => Query_Count::of( fn (): string => $this->show() );
		$few   = $count();
		foreach ( self::factory()->user->create_many( 10 ) as $person ) {
			Assignments::add(
				$person,
				array(
					'department' => Departments::add( "Department $person", $this->sales ),
					'location'   => Locations::add(),
					'position'   => Departments::add_position( "Position $person" ),
				)
			);
		}
		$this->assertSame( array(), Query_Count::grown( $few, $count() ) );
	}

	public function test_a_database_that_does_not_answer_is_said(): void {
		Assignments::add( $this->ann, array( 'department' => $this->sales ) );
		// Whoever looks has one as well. Their own are read with their rights, before the database stops to answer.
		Assignments::add( get_current_user_id(), array( 'department' => $this->sales ) );
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		wp_cache_flush();
		$this->assertTrue( current_user_can( Capabilities::READ_ASSIGNMENTS ), 'From now on it is in the cache.' );
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$screens = array( $this->show(), $this->profile( $this->ann ), $this->users() );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		foreach ( $screens as $html ) {
			$this->assertStringContainsString( 'could not be read', $html );
			$this->assertStringNotContainsString( 'No assignments', $html );
		}
	}

	/**
	 * No role of ours reads all assignments without changing them, but another plugin can take the right.
	 */
	public function test_who_may_only_read_gets_no_button(): void {
		$this->assertStringContainsString( 'Add Main Location', $this->show() );
		add_filter( 'map_meta_cap', static fn ( array $needed, string $asked ): array => Capabilities::EDIT_ASSIGNMENTS === $asked ? array( 'do_not_allow' ) : $needed, 99, 2 );
		$html = $this->show();
		$this->assertStringContainsString( 'wp-list-table', $html );
		$this->assertStringNotContainsString( 'do=add', $html );
	}

	/**
	 * After a change the list shows the person it was about. Whoever adds the next assignment from there means somebody else, unless they choose the link with the name.
	 */
	public function test_the_next_assignment_is_not_for_the_same_person(): void {
		$address = $this->send( array( 'do' => 'add' ), $this->fields( array( 'person' => 'ann' ) ) );
		wp_parse_str( (string) wp_parse_url( $address, PHP_URL_QUERY ), $after );
		$this->assertSame( (string) $this->ann, $after['user'] ?? '' );
		// WordPress takes the message out of the address, so the page can also be opened again without it.
		foreach ( array( $after, array( 'user' => (string) $this->ann ) ) as $query ) {
			$html = $this->show( $query );
			preg_match_all( '/<a href="([^"]*)" class="page-title-action">([^<]*)</', $html, $buttons );
			$this->assertSame( array( 'Add Assignment', 'Add Main Location' ), $buttons[2] );
			foreach ( $buttons[1] as $button ) {
				wp_parse_str( (string) wp_parse_url( html_entity_decode( $button ), PHP_URL_QUERY ), $add );
				$this->assertStringContainsString( 'name="intrapress_assignment[person]"', $this->show( $add ) );
			}
			preg_match_all( '/<a href="([^"]*)">(Add [a-z ]+ for [^<]*)</', $html, $links );
			$this->assertSame( array( 'Add assignment for Ann &amp; Archer', 'Add main location for Ann &amp; Archer' ), $links[2] );
			foreach ( $links[1] as $index => $link ) {
				wp_parse_str( (string) wp_parse_url( html_entity_decode( $link ), PHP_URL_QUERY ), $add );
				$form = $this->show( $add );
				$this->assertStringContainsString( 'Ann &amp; Archer', $form );
				$this->assertStringNotContainsString( 'name="intrapress_assignment[person]"', $form );
				$this->assertSame( 1 === $index, ! str_contains( $form, 'name="intrapress_assignment[department]"' ) );
			}
		}
		$this->assertStringNotContainsString( 'do=add&#038;user=', $this->show() );
		$this->assertStringNotContainsString( 'do=add&#038;user=', $this->show( array( 'user' => '999999' ) ), 'Nobody is assigned who is not there.' );
	}

	public function test_help_and_the_names_of_the_options_are_there(): void {
		$this->show( array( 'do' => 'add' ) );
		$this->assertSame( 'Add Assignment', $GLOBALS['title'], 'What the tab of the browser says.' );
		$this->show();
		$screen = get_current_screen();
		$this->assertCount( 5, $screen->get_help_tabs() );
		$this->assertStringContainsString( 'assignments.md', $screen->get_help_sidebar() );
		$this->assertSame( User_Options::ASSIGNMENTS_PER_PAGE, $screen->get_option( 'per_page', 'option' ) );
		$this->assertContains( "manage{$screen->id}columnshidden", User_Options::names(), 'The name the uninstall removes.' );
	}

	public function test_the_style_for_narrow_screens_is_only_where_our_lists_are(): void {
		$this->show();
		foreach ( array(
			'index.php'     => false,
			'user-edit.php' => true,
			self::SCREEN    => true,
		) as $page => $is_expected ) {
			wp_styles()->add_data( 'list-tables', 'after', array() );
			do_action( 'admin_enqueue_scripts', $page ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
			$this->assertSame( $is_expected, str_contains( implode( '', (array) wp_styles()->get_data( 'list-tables', 'after' ) ), '.intrapress-assignments' ), $page );
		}
	}

	public function test_an_archived_department_is_marked_in_its_form_and_its_list(): void {
		$name  = 'intrapress_archived';
		$_POST = array(
			$name           => '1',
			"{$name}_nonce" => wp_create_nonce( "{$name}_$this->sales" ),
		);
		wp_update_term( $this->sales, 'intrapress_department' );
		$this->assertTrue( Archive::has( $this->sales ) );
		$this->assertSame( 'Archived', apply_filters( 'manage_intrapress_department_custom_column', '', $name, $this->sales ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		ob_start();
		do_action( 'intrapress_department_edit_form_fields', get_term( $this->sales ), 'intrapress_department' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertMatchesRegularExpression( "/name=\"$name\"[^>]* checked/", (string) ob_get_clean() );

		$_POST = array();
		wp_update_term( $this->sales, 'intrapress_department', array( 'description' => 'By code' ) );
		$this->assertTrue( Archive::has( $this->sales ), 'Only the form changes it.' );
		$_POST = array( "{$name}_nonce" => wp_create_nonce( "{$name}_$this->sales" ) );
		wp_update_term( $this->sales, 'intrapress_department' );
		$this->assertFalse( Archive::has( $this->sales ) );
	}

	public function test_a_form_changes_nothing_outside_of_the_area(): void {
		$service = Departments::add( 'Service' );
		$it      = Assignments::add( $this->ann, array( 'department' => $this->sales ) + array( 'location' => $this->hamburg ) );
		$theirs  = Assignments::add( $this->ann, array( 'department' => $service ) );
		$before  = Assignments::of( $this->ann );
		wp_set_current_user( Grants::person( 'head_of_department', Scope::department( $this->sales ) ) );

		$edit = array(
			'do' => 'edit',
			'id' => $it->id,
		);
		$this->assertStringContainsString( 'notice-error', $this->send( $edit, $this->fields( array( 'department' => (string) $service ) + array( 'state' => $it->state() ) ) ) );
		$this->assertStringContainsString( 'not allowed', $this->send( array( 'do' => 'transfer' ) + $edit, $this->fields( array( 'department' => (string) $service ) + array( 'state' => $it->state() ) + array( 'first_day' => '2021-01-01' ) ) ) );
		foreach ( array( 'edit', 'end', 'transfer', 'delete' ) as $does ) {
			$query = array(
				'do' => $does,
				'id' => $theirs->id,
			);
			$this->assertStringContainsString( 'not allowed', $this->refusal( $query ) );
			$this->assertStringContainsString( 'not allowed', $this->refusal( $query, $this->fields() ) );
		}
		$this->assertStringContainsString( 'not allowed', $this->refusal( array( 'do' => 'delete' ) + $edit ), 'A right of its own.' );
		$this->assertSame( $before, Assignments::of( $this->ann ) );

		$this->assertStringContainsString( 'intrapress-assignments', $this->send( $edit, $this->fields( array( 'state' => $it->state() ) + array( 'last_day' => '2030-12-31' ) ) ) );
		$this->assertContains( "$this->sales at $this->hamburg as 0: 2020-01-01 to 2030-12-31", Assignments::of( $this->ann ) );
	}

	/**
	 * Returns the names a list of the form offers.
	 *
	 * @param string $field Field.
	 * @param string $html  HTML.
	 * @return string[]
	 */
	private function offered( string $field, string $html ): array {
		$this->assertSame( 1, preg_match( "/<select[^>]* id=\"intrapress_assignment-$field\".*?<\/select>/s", $html, $select ), $field );
		preg_match_all( '/<option value="[^"]+"[^>]*>([^<]*)/', $select[0], $options );

		return array_map( static fn ( string $name ): string => trim( html_entity_decode( $name ), " \u{00A0}" ), $options[1] );
	}

	/**
	 * A Team Lead sees their team, assigns people in it, and gets to what they have done. What the list has of others holds `AssignmentListsTest`.
	 */
	public function test_a_team_lead_assigns_people_in_their_team(): void {
		$field   = Departments::add( 'Field Sales', $this->sales );
		$service = Departments::add( 'Service' );
		Locations::add( array(), array( 'post_title' => 'Munich' ) );
		$elsewhere = Assignments::add( $this->ann, array( 'department' => $service ) + array( 'position' => Departments::add_position( 'Leads', 'team_lead' ) ) );
		$lead      = Grants::person( 'team_lead', Scope::team( $this->sales, $this->hamburg ) );
		wp_set_current_user( $lead );

		$html = $this->show();
		$this->assertStringContainsString( '<p>You see the assignments in your area: Sales, Hamburg. People can have other assignments elsewhere.</p>', $html );
		$this->assertStringContainsString( 'Add Assignment', $html );
		$this->assertStringNotContainsString( 'Add Main Location', $html );
		$this->assertStringContainsString( 'No assignments', $html );
		$this->assertStringNotContainsString( 'Ann', $html );
		foreach ( array(
			'user'       => $this->ann,
			'department' => $service,
			'id'         => $elsewhere->id,
		) as $name => $id ) {
			$there = $this->show( array( $name => (string) $id ) + array( 'message' => 'edit' ) );
			$this->assertStringNotContainsString( 'Ann', $there );
			$this->assertSame( str_replace( '999999', (string) $id, $this->show( array( $name => '999999' ) + array( 'message' => 'edit' ) ) ), $there, "The same as for a $name that does not exist." );
		}

		$form = $this->show( array( 'do' => 'add' ) );
		$this->assertSame( array( 'Sales', 'Field Sales' ), $this->offered( 'department', $form ) );
		$this->assertSame( array( 'Hamburg' ), $this->offered( 'location', $form ) );
		$this->assertStringNotContainsString( 'Service', $form );
		$this->assertStringContainsString( 'name="intrapress_assignment[person]"', $form );
		foreach ( array( (string) $this->ann, '999999' ) as $user ) {
			$this->assertSame(
				$form,
				$this->show(
					array(
						'do'   => 'add',
						'user' => $user,
					)
				),
				'The name behind a number is told only to those who may change all of their assignments.'
			);
		}
		$this->assertStringContainsString(
			'not allowed',
			$this->refusal(
				array(
					'do'   => 'add',
					'kind' => 'main_location',
				)
			)
		);

		foreach ( array(
			array( 'department' => (string) $service ),
			array( 'location' => '0' ),
			array( 'department' => '0' ),
		) as $values ) {
			$this->assertStringContainsString( 'notice-error', $this->send( array( 'do' => 'add' ), $this->fields( $values + array( 'person' => 'ann' ) ) ) );
		}
		$this->assertCount( 1, Assignments::of( $this->ann ) );

		$address = $this->send( array( 'do' => 'add' ), $this->fields( array( 'person' => 'ann' ) + array( 'department' => (string) $field ) ) );
		$this->assertStringContainsString( "user=$this->ann&message=add", $address );
		$this->assertContains( "$field at $this->hamburg as 0: 2020-01-01 to open", Assignments::of( $this->ann ) );
		wp_parse_str( (string) wp_parse_url( $address, PHP_URL_QUERY ), $query );
		$html = $this->show( $query );
		$this->assertStringContainsString( 'Assignment added.', $html );
		$this->assertStringContainsString( 'Assignments of: Ann &amp; Archer', $html );
		$this->assertSame( 1, $this->rows( $html ), 'The other one is not theirs to see.' );
		$this->assertStringContainsString( 'Field Sales (Sales)', $html );
		preg_match_all( '/do=(\w+)&#038;id=(\d+)/', $html, $links );
		$this->assertSame( array( 'transfer', 'end', 'edit' ), $links[1], 'No right to delete.' );
		$this->assertSame( array( $query['id'] ), array_values( array_unique( $links[2] ) ) );

		// It is the main task because it is the only one now. That is not theirs to say, so the form does not ask, and saves all the same.
		$ben  = self::factory()->user->create( array( 'user_login' => 'ben' ) );
		$only = Assignments::add(
			$ben,
			array(
				'department' => $this->sales,
				'location'   => $this->hamburg,
			)
		);
		foreach ( array( 'edit', 'transfer' ) as $do ) {
			$form = array(
				'do' => $do,
				'id' => $only->id,
			);
			$this->assertStringNotContainsString( 'main_task', $this->show( $form ) );
			$address = $this->send( $form, array( 'state' => $only->state() ) + $this->fields( 'edit' === $do ? array( 'first_day' => '2020-02-01' ) : array( 'first_day' => '2021-01-01' ) + array( 'department' => (string) $field ) ) );
			$this->assertStringContainsString( "message=$do", $address );
			wp_parse_str( (string) wp_parse_url( $address, PHP_URL_QUERY ), $done );
			$html = $this->show( $done );
			$this->assertStringContainsString( 'edit' === $do ? 'Assignment corrected.' : 'Person transferred. The list has the old assignment and the new one.', $html );
			$this->assertSame( 'edit' === $do ? 1 : 2, $this->rows( $html ) );
			$only = \IntraPress\Assignments\Assignments::get( $only->id );
		}
		$this->assertSame( array( "$this->sales at $this->hamburg as 0: 2020-02-01 to 2020-12-31", "$field at $this->hamburg as 0: 2021-01-01 to open" ), Assignments::of( $ben ) );

		$last = array(
			'do' => 'end',
			'id' => (int) $query['id'],
		);
		$this->assertStringContainsString(
			'message=end',
			$this->send(
				$last,
				array(
					'state'    => \IntraPress\Assignments\Assignments::get( $last['id'] )->state(),
					'last_day' => '2030-12-31',
				)
			)
		);
		$this->assertContains( "$field at $this->hamburg as 0: 2020-01-01 to 2030-12-31", Assignments::of( $this->ann ) );
	}

	/**
	 * Somebody of Human Resources moves the person out of the team while the form of the Team Lead is open.
	 */
	public function test_a_form_tells_nothing_of_a_place_they_may_not_see(): void {
		$service = Departments::add( 'Service' );
		$it      = Assignments::add(
			$this->ann,
			array(
				'department' => $this->sales,
				'location'   => $this->hamburg,
			)
		);
		$lead    = Grants::person( 'team_lead', Scope::team( $this->sales, $this->hamburg ) );
		wp_set_current_user( $lead );
		$query = array(
			'do' => 'end',
			'id' => $it->id,
		);
		$form  = array(
			'state'    => $it->state(),
			'last_day' => '2030-12-31',
		);
		add_action(
			'check_admin_referer',
			static function () use ( $it, $service ): void {
				Editor::change( $it->id, array( 'department' => $service ) );
			}
		);
		$html = $this->send( $query, $form );
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertStringNotContainsString( 'Service', $html );
		$this->assertSame( array( "$service at $this->hamburg as 0: 2020-01-01 to open" ), Assignments::of( $this->ann ) );
	}

	/**
	 * The same, but the place stays theirs: then they are told what it is now.
	 */
	public function test_a_form_tells_what_changed_in_the_own_team(): void {
		$it = Assignments::add(
			$this->ann,
			array(
				'department' => $this->sales,
				'location'   => $this->hamburg,
			)
		);
		wp_set_current_user( Grants::person( 'team_lead', Scope::team( $this->sales, $this->hamburg ) ) );
		$form = array(
			'state'    => $it->state(),
			'last_day' => '2030-12-31',
		);
		Editor::change( $it->id, array( 'last_day' => '2029-12-31' ) );
		$html = $this->send(
			array(
				'do' => 'end',
				'id' => $it->id,
			),
			$form
		);
		$this->assertStringContainsString( 'Somebody has changed this assignment in the meantime', $html );
		$this->assertStringContainsString( 'December 31, 2029', $html );
	}

	public function test_whoever_assigns_hears_what_becomes_of_the_role(): void {
		$position = Departments::add_position( 'Team Lead', 'team_lead' );
		$fields   = $this->fields(
			array(
				'person'   => 'ann',
				'position' => (string) $position,
			)
		);
		$html     = $this->show( array( 'do' => 'add' ) );
		$this->assertContains( 'Team Lead (role: Team Lead)', $this->offered( 'position', $html ) );
		$says = function ( string $address ): string {
			wp_parse_str( (string) wp_parse_url( $address, PHP_URL_QUERY ), $query );

			return $this->show( $query );
		};
		wp_set_current_user( Grants::person( 'human_resources' ) );
		$html = $says( $this->send( array( 'do' => 'add' ), $fields ) );
		$this->assertStringContainsString( 'Assignment added. The role Team Lead that comes with the position holds once somebody who may grant it has confirmed it.', $html );
		$this->assertStringContainsString( 'Role Team Lead: Waiting', $html );

		wp_set_current_user( Grants::person( 'head_of_department', Scope::department( $this->sales ) ) );
		$address = $this->send( array( 'do' => 'add' ), array( 'person' => get_userdata( 1 )->user_login ) + $fields );
		$html    = $says( $address );
		$this->assertStringContainsString( 'Assignment added. The role Team Lead that comes with the position is confirmed.', $html );

		wp_parse_str( (string) wp_parse_url( $address, PHP_URL_QUERY ), $query );
		$id = (int) $query['id'];
		wp_set_current_user( Grants::person( 'human_resources' ) );
		\IntraPress\Assignments\Editor::change( $id, array( 'last_day' => '2030-12-31' ) );
		\IntraPress\Assignments\Editor::change( $id, array( 'last_day' => '2031-12-31' ) );
		$after = array(
			'message' => 'edit',
			'id'      => $id,
		);
		$this->assertStringContainsString( 'Assignment corrected. The role Team Lead that comes with the position holds only on the days that were confirmed.', $this->show( $after ) );
		\IntraPress\Assignments\Editor::withdraw( $id );
		\IntraPress\Assignments\Editor::decline( $id );
		$this->assertStringContainsString( 'Assignment corrected. The role Team Lead that comes with the position was declined. The person is assigned without it.', $this->show( $after ) );
	}

	/**
	 * Another request withdraws the role that may delete while the form is sent. The one that is left may only edit.
	 */
	public function test_a_right_that_ends_while_the_form_is_sent_does_not_count(): void {
		$it     = Assignments::add( $this->ann, array( 'department' => $this->sales ) );
		$person = Grants::person( 'human_resources' );
		Grants::add( $person, 'head_of_department', Scope::department( $this->sales ) );
		wp_set_current_user( $person );
		$this->assertTrue( current_user_can( Capabilities::DELETE_ASSIGNMENTS, $it ) );
		add_action(
			'check_admin_referer',
			static function () use ( $person ): void {
				// Past the cache of this request, as another process does it.
				$GLOBALS['wpdb']->delete(
					Schema::table( 'grants' ),
					array(
						'user_id' => $person,
						'role'    => 'human_resources',
					)
				);
			}
		);
		$query = array(
			'do' => 'delete',
			'id' => $it->id,
		);
		$this->assertStringContainsString( 'not allowed', $this->send( $query, array( 'state' => $it->state() ) ) );
		$this->assertTrue( current_user_can( Capabilities::EDIT_ASSIGNMENTS, $it ) );
		$this->assertCount( 1, Assignments::of( $this->ann ) );
	}

	/**
	 * With a single entry the menu leads to `admin.php?page=…`. The search answered with an error from there.
	 */
	public function test_the_search_works_for_whoever_sees_no_other_page_of_the_menu(): void {
		wp_set_current_user( Grants::person( 'human_resources' ) );
		$this->assertStringContainsString( '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '"><input type="hidden" name="post_type" value="intrapress_location" />', $this->show() );
	}
}
