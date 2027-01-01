<?php
/**
 * Tests for the screens of the roles.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Grants_Screen;
use IntraPress\Admin\Position_Roles_Screen;
use IntraPress\Assignments\Assignment;
use IntraPress\Capabilities;
use IntraPress\Database\Schema;
use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Position_Role;
use IntraPress\Organization\Positions;
use IntraPress\Permissions\Editor;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Grants as Reader;
use IntraPress\Permissions\Role_By_Position;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Tests\Support\Table_Audit;
use IntraPress\User_Options;
use RuntimeException;
use WP_UnitTestCase;
use WPDieException;

// phpcs:disable WordPress.Security.NonceVerification -- The tests fill in what a browser sends.

/**
 * Covers the lists of roles, the forms to grant them, the decisions about roles by position, the profile and the field of a position.
 *
 * @covers \IntraPress\Admin\Grants_Screen
 * @covers \IntraPress\Admin\Grants_List_Table
 * @covers \IntraPress\Admin\Grant_Form
 * @covers \IntraPress\Admin\Own_Areas
 * @covers \IntraPress\Admin\Position_Roles_Screen
 * @covers \IntraPress\Admin\Position_Roles_List_Table
 * @covers \IntraPress\Admin\Position_Role_Field
 * @covers \IntraPress\Admin\User_Roles
 * @covers \IntraPress\Admin\User_Roles_List_Table
 */
final class RolesScreenTest extends WP_UnitTestCase {

	/**
	 * Person who gets roles.
	 *
	 * @var int
	 */
	private int $ann;

	/**
	 * Head of Sales, who is a subscriber in WordPress.
	 *
	 * @var int
	 */
	private int $head;

	/**
	 * Department.
	 *
	 * @var int
	 */
	private int $sales;

	/**
	 * Its sub-department.
	 *
	 * @var int
	 */
	private int $field;

	/**
	 * Another department.
	 *
	 * @var int
	 */
	private int $service;

	/**
	 * Location.
	 *
	 * @var int
	 */
	private int $hamburg;

	/**
	 * Another location.
	 *
	 * @var int
	 */
	private int $munich;

	/**
	 * Position that comes with the role Team Lead.
	 *
	 * @var int
	 */
	private int $lead;

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->ann     = Grants::person(
			'',
			null,
			array(
				'user_login'   => 'ann',
				'display_name' => 'Ann & Archer',
			)
		);
		$this->sales   = Departments::add( 'Sales' );
		$this->field   = Departments::add( 'Field Sales', $this->sales );
		$this->service = Departments::add( 'Service' );
		$this->hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$this->munich  = Locations::add( array(), array( 'post_title' => 'Munich' ) );
		$this->lead    = Departments::add_position( 'Team Lead', 'team_lead' );
		$this->head    = Grants::person( 'head_of_department', Scope::department( $this->sales ), array( 'display_name' => 'Hedy Head' ) );
		wp_set_current_user( Grants::administrator() );
	}

	public function tear_down(): void {
		$_GET                   = array();
		$_POST                  = array();
		$_REQUEST               = array();
		$GLOBALS['hook_suffix'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		$GLOBALS['title']       = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Opens a page.
	 *
	 * @param string                    $page  Page: `grants` or `position-roles`.
	 * @param array<string, mixed>      $query Parameters of the address.
	 * @param array<string, mixed>|null $form  Fields that were sent, or null for none.
	 * @return string HTML, the address the browser is sent to, or the reason why the request was refused.
	 */
	private function open( string $page, array $query = array(), ?array $form = null ): string {
		$screen                 = "intrapress_location_page_intrapress-$page";
		$_GET                   = wp_slash( array( 'page' => "intrapress-$page" ) + $query );
		$_POST                  = null === $form ? array() : array( 'intrapress_grant' => wp_slash( $form ) );
		$_REQUEST               = $_GET + $_POST;
		$GLOBALS['hook_suffix'] = $screen; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		$GLOBALS['title']       = 'Roles'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		set_current_screen( $screen );
		if ( null !== $form && ! isset( $query['_wpnonce'] ) ) {
			$_REQUEST['_wpnonce'] = wp_create_nonce( 'intrapress_grant_' . $query['do'] . '_' . ( $query['id'] ?? 0 ) );
		}
		$go = static function ( string $address ): string {
			throw new RuntimeException( $address ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read below.
		};
		add_filter( 'wp_redirect', $go );
		$class = 'grants' === $page ? Grants_Screen::class : Position_Roles_Screen::class;
		$level = ob_get_level();
		try {
			$class::load();
			ob_start();
			$class::render();

			return (string) ob_get_clean();
		} catch ( RuntimeException $redirect ) {
			return $redirect->getMessage();
		} catch ( WPDieException $refusal ) {
			return 'refused: ' . $refusal->getMessage();
		} finally {
			remove_filter( 'wp_redirect', $go );
			while ( ob_get_level() > $level ) {
				ob_end_clean();
			}
		}
	}

	/**
	 * Fields to grant Team Lead in Sales in Hamburg.
	 *
	 * @param array<string, mixed> $values Other values.
	 * @return array<string, mixed>
	 */
	private function fields( array $values = array() ): array {
		return $values + array(
			'state'      => '',
			'person'     => 'ann',
			'role'       => 'team_lead',
			'department' => (string) $this->sales,
			'location'   => (string) $this->hamburg,
			'first_day'  => '2020-01-01',
			'last_day'   => '',
		);
	}

	/**
	 * Returns the granted roles of a person.
	 *
	 * @param int|null $user_id ID, or null for Ann.
	 * @return string[] Such as "team_lead team 12 34: 2020-01-01 to open".
	 */
	private function granted( ?int $user_id = null ): array {
		$found = Reader::read( $user_id ?? $this->ann );
		$this->assertIsArray( $found );

		return array_map( static fn ( Grant $it ): string => "$it->role {$it->scope?->type->value} {$it->scope?->id} {$it->scope?->location_id}: $it->first_day to " . ( $it->last_day ?? 'open' ), $found );
	}

	/**
	 * Assigns a person as Team Lead without a confirmation.
	 *
	 * @param int                  $user_id ID of the person.
	 * @param array<string, mixed> $values  Values by field.
	 * @return Role_By_Position
	 */
	private function lead( int $user_id, array $values = array() ): Role_By_Position {
		$it = Assignments::add(
			$user_id,
			$values + array(
				'department' => $this->sales,
				'location'   => $this->hamburg,
				'position'   => $this->lead,
			)
		);

		return $this->role( $it );
	}

	/**
	 * Returns the role of an assignment as it is now.
	 *
	 * @param Assignment $assignment Assignment.
	 * @return Role_By_Position
	 */
	private function role( Assignment $assignment ): Role_By_Position {
		$role = Role_By_Position::of( \IntraPress\Assignments\Assignments::get( $assignment->id ) );
		$this->assertInstanceOf( Role_By_Position::class, $role );

		return $role;
	}

	/**
	 * Holds that a form says why a field was refused, at the field and for screen readers.
	 *
	 * @param string $field Field.
	 * @param string $html  HTML.
	 */
	private function assert_refused( string $field, string $html ): void {
		$this->assertStringContainsString( 'notice-error', $html, $field );
		$this->assertMatchesRegularExpression( "/<(input|select)[^>]* id=\"intrapress_grant-$field\" aria-describedby=\"intrapress_grant-$field-error[^>]* aria-invalid=\"true\"/", $html );
		$this->assertStringContainsString( "id=\"intrapress_grant-$field-error\"", $html );
	}

	/**
	 * Returns the values a list of the form offers.
	 *
	 * @param string $field Field.
	 * @param string $html  HTML.
	 * @return string[] Names in the order of the form, without the empty one.
	 */
	private function offered( string $field, string $html ): array {
		$this->assertSame( 1, preg_match( "/<select[^>]* id=\"intrapress_grant-$field\".*?<\/select>/s", $html, $select ), $field );
		preg_match_all( '/<option value="([^"]+)"[^>]*>([^<]*)/', $select[0], $options );

		return array_map( static fn ( string $name ): string => trim( html_entity_decode( $name ), " \u{00A0}" ), $options[2] );
	}

	/**
	 * After a role is granted the list shows who got it. Whoever grants the next one from there means somebody else, unless they choose the link with the name.
	 */
	public function test_the_next_role_is_not_for_the_same_person(): void {
		$address = $this->open( 'grants', array( 'do' => 'add' ), $this->fields() );
		$this->assertStringContainsString( "user=$this->ann&message=add", $address );
		wp_parse_str( (string) wp_parse_url( $address, PHP_URL_QUERY ), $after );
		foreach ( array( $after, array( 'user' => (string) $this->ann ) ) as $query ) {
			$html = $this->open( 'grants', $query );
			$this->assertSame( 1, preg_match( '/<a href="([^"]*)" class="page-title-action">Grant Role</', $html, $button ) );
			wp_parse_str( (string) wp_parse_url( html_entity_decode( $button[1] ), PHP_URL_QUERY ), $add );
			$this->assertStringContainsString( 'name="intrapress_grant[person]"', $this->open( 'grants', $add ) );
			$this->assertSame( 1, preg_match( '/<a href="([^"]*)">Grant role to Ann &amp; Archer</', $html, $link ) );
			wp_parse_str( (string) wp_parse_url( html_entity_decode( $link[1] ), PHP_URL_QUERY ), $add );
			$form = $this->open( 'grants', $add );
			$this->assertStringContainsString( 'Ann &amp; Archer', $form );
			$this->assertStringNotContainsString( 'name="intrapress_grant[person]"', $form );
		}
		foreach ( array( array(), array( 'user' => '999999' ) ) as $query ) {
			$this->assertStringNotContainsString( 'do=add&#038;user=', $this->open( 'grants', $query ) );
		}
		// The head of a department enters whom they know, and the form would not take a person from the address.
		wp_set_current_user( $this->head );
		$html = $this->open( 'grants', array( 'user' => (string) $this->ann ) );
		$this->assertStringContainsString( 'page-title-action', $html );
		$this->assertStringNotContainsString( 'do=add&#038;user=', $html );
	}

	public function test_a_role_is_granted_changed_and_withdrawn(): void {
		wp_set_current_user( $this->head );
		$this->assertStringContainsString( "user=$this->ann&message=add", $this->open( 'grants', array( 'do' => 'add' ), $this->fields() ) );
		$this->assertSame( array( "team_lead team $this->sales $this->hamburg: 2020-01-01 to open" ), $this->granted() );

		$html = $this->open(
			'grants',
			array(
				'user'    => (string) $this->ann,
				'message' => 'add',
			)
		);
		$this->assertStringContainsString( 'Role granted.', $html );
		$this->assertStringContainsString( 'Ann &amp; Archer', $html );
		$this->assertStringContainsString( 'Sales, Hamburg', $html );

		$grant = Reader::read( $this->ann )[0];
		$edit  = array(
			'do' => 'edit',
			'id' => $grant->id,
		);
		$html  = $this->open( 'grants', $edit );
		$this->assertStringContainsString( 'value="2020-01-01"', $html );
		$this->assertStringNotContainsString( '<select', $html, 'Another role or area is another grant.' );
		$form = array(
			'state'     => $grant->state(),
			'first_day' => '2020-01-01',
			'last_day'  => '2030-12-31',
		);
		$this->assertStringContainsString( 'message=edit', $this->open( 'grants', $edit, $form ) );
		$this->assertSame( array( "team_lead team $this->sales $this->hamburg: 2020-01-01 to 2030-12-31" ), $this->granted() );

		$withdraw = array( 'do' => 'withdraw' ) + $edit;
		$this->assertStringContainsString( 'loses the rights of this role at once', $this->open( 'grants', $withdraw ) );
		$this->assertCount( 1, $this->granted(), 'Opening the page changes nothing.' );
		$html = $this->open( 'grants', $withdraw, $form );
		$this->assertStringContainsString( 'Somebody has changed this role in the meantime', $html, 'The state is the one from before.' );
		$this->assertStringContainsString( 'December 31, 2030', $html );
		preg_match( '/\[state\]" value="(\w+)"/', $html, $state );
		$this->assertStringContainsString( 'message=withdraw', $this->open( 'grants', $withdraw, array( 'state' => $state[1] ) ) );
		$this->assertSame( array(), $this->granted() );
	}

	public function test_wrong_input_stays_in_the_form_with_a_reason(): void {
		$add = array( 'do' => 'add' );
		foreach ( array(
			'person'     => array( '', 'nobody', 'nobody@example.org', array( 'ann' ) ),
			'role'       => array( '' ),
			'department' => array( '', '-1', 'x', '999999', array( '1' ) ),
			'location'   => array( '', '-1', 'x' ),
			'first_day'  => array( '', '2027-02-30', 'tomorrow', str_repeat( '9', 5000 ) ),
			'last_day'   => array( '2019-12-31', "\xff" ),
		) as $field => $values ) {
			foreach ( $values as $value ) {
				$html = $this->open( 'grants', $add, $this->fields( array( $field => $value ) ) );
				$this->assert_refused( $field, $html );
				if ( 'department' !== $field ) {
					$this->assertMatchesRegularExpression( "/value=\"$this->sales\" selected/", $html, 'What was chosen stays.' );
				}
			}
		}
		$this->assertStringContainsString( 'value="&quot; onfocus=&quot;x"', $this->open( 'grants', $add, $this->fields( array( 'person' => '" onfocus="x' ) ) ) );
		// A browser cannot send these. There is nobody who may grant them.
		foreach ( array( 'nonsense', 'member', 'committee_chair', "\xff" ) as $role ) {
			$this->assertStringContainsString( 'notice-error', $this->open( 'grants', $add, $this->fields( array( 'role' => $role ) ) ) );
		}
		$this->assertSame( array(), $this->granted() );
	}

	/**
	 * A choice that stops at the area is no check. But it tells nobody how the rest is built, and offers nothing that is refused afterwards.
	 */
	public function test_the_form_offers_what_somebody_may_grant(): void {
		$add  = array( 'do' => 'add' );
		$html = $this->open( 'grants', $add );
		$this->assertContains( 'Intranet Administrator (whole organization)', $this->offered( 'role', $html ) );
		$this->assertSame( array( 'All departments', 'Sales', 'Field Sales', 'Service' ), $this->offered( 'department', $html ) );
		$this->assertSame( array( 'All locations', 'Hamburg', 'Munich' ), $this->offered( 'location', $html ) );

		wp_set_current_user( $this->head );
		$html = $this->open( 'grants', $add );
		$this->assertSame( array( 'Editor', 'Team Lead (department)' ), array_values( $this->offered( 'role', $html ) ) );
		$this->assertSame( array( 'Sales', 'Field Sales' ), $this->offered( 'department', $html ) );
		$this->assertSame( array( 'All locations', 'Hamburg', 'Munich' ), $this->offered( 'location', $html ) );
		$this->assertStringNotContainsString( 'Service', $html );

		update_term_meta( $this->sales, Department_Field::Locations->key(), array( $this->munich ) );
		update_term_meta( $this->field, Department_Field::Locations->key(), array( $this->munich ) );
		$this->assertSame( array( 'All locations', 'Munich' ), $this->offered( 'location', $this->open( 'grants', $add ) ) );
		update_term_meta( $this->sales, Department_Field::Inheritance->key(), false );
		$this->assertSame( array( 'Sales' ), $this->offered( 'department', $this->open( 'grants', $add ) ), 'Without inheritance it stops here.' );

		wp_set_current_user( Grants::person( 'head_of_location', Scope::location( $this->hamburg ) ) );
		$html = $this->open( 'grants', $add );
		$this->assertSame( array( 'Editor' ), $this->offered( 'role', $html ) );
		$this->assertSame( array( 'All departments', 'Service' ), $this->offered( 'department', $html ), 'The others are not in Hamburg.' );
		$this->assertSame( array( 'Hamburg' ), $this->offered( 'location', $html ) );
	}

	/**
	 * Whatever the form offers, the editor asks. Here a head sends what the form does not have.
	 */
	public function test_a_form_gives_nothing_beyond_the_own_right(): void {
		$theirs = Grants::add( $this->ann, 'editor', Scope::department( $this->service ) );
		$own    = Grants::add( $this->ann, 'editor', Scope::department( $this->sales ) );
		$before = $this->granted();
		wp_set_current_user( $this->head );
		$add = array( 'do' => 'add' );
		foreach ( array(
			array( 'department' => (string) $this->service ),
			array( 'department' => '0' ),
			array(
				'department' => '0',
				'location'   => '0',
				'role'       => 'intranet_administrator',
			),
			array( 'role' => 'human_resources' ),
			array( 'role' => 'head_of_department' ),
		) as $values ) {
			$this->assertStringContainsString( 'notice-error', $this->open( 'grants', $add, $this->fields( $values ) ), (string) wp_json_encode( $values ) );
		}
		$this->assertStringContainsString( 'nobody can give themselves a role', $this->open( 'grants', $add, $this->fields( array( 'person' => get_userdata( $this->head )->user_login ) ) ) );
		foreach ( array( 'edit', 'withdraw' ) as $does ) {
			$query = array(
				'do' => $does,
				'id' => $theirs->id,
			);
			$gone  = array( 'id' => 999999 ) + $query;
			$this->assertStringContainsString( 'refused: Sorry, you are not allowed', $this->open( 'grants', $query ) );
			$this->assertSame( $this->open( 'grants', $gone ), $this->open( 'grants', $query ), 'Nobody is told whether it exists.' );
			$this->assertStringContainsString( 'refused: Sorry, you are not allowed', $this->open( 'grants', $query, $this->fields( array( 'state' => $theirs->state() ) ) ) );
		}
		$this->assertSame( $before, $this->granted() );
		$this->assertStringContainsString( 'do=withdraw&#038;id=' . $own->id, $this->open( 'grants' ) );

		foreach ( array( $this->ann, Grants::person( 'human_resources' ), Grants::person( '', null, array( 'role' => 'administrator' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			$this->assertFalse( current_user_can( Capabilities::READ_SOME_GRANTS ) );
			foreach ( array( 'edit', 'withdraw', 'add' ) as $does ) {
				$query = array(
					'do' => $does,
					'id' => $own->id,
				);
				$this->assertStringContainsString( 'refused: Sorry, you are not allowed', $this->open( 'grants', $query ) );
				$this->assertStringContainsString( 'refused: Sorry, you are not allowed', $this->open( 'grants', $query, $this->fields() ) );
			}
		}
		$this->assertSame( $before, $this->granted() );
	}

	public function test_a_form_asks_for_the_nonce(): void {
		$grant = Grants::add( $this->ann, 'editor', Scope::department( $this->sales ) );
		foreach ( array( 'add', 'edit', 'withdraw' ) as $does ) {
			$query = array(
				'do'       => $does,
				'id'       => $grant->id,
				'_wpnonce' => wp_create_nonce( 'intrapress_grant_other_0' ),
			);
			$this->assertStringContainsString( 'expired', $this->open( 'grants', $query, $this->fields( array( 'state' => $grant->state() ) ) ) );
		}
		$this->assertCount( 1, $this->granted() );
	}

	public function test_the_name_of_a_person_is_told_only_to_who_may_see_all_of_their_roles(): void {
		$add = array(
			'do'   => 'add',
			'user' => (string) $this->ann,
		);
		$this->assertStringContainsString( 'Ann &amp; Archer', $this->open( 'grants', $add ) );
		$this->assertStringContainsString( 'no such person', $this->open( 'grants', array( 'user' => '999999' ) + $add ) );
		wp_set_current_user( $this->head );
		$html = $this->open( 'grants', $add );
		$this->assertStringNotContainsString( 'Ann', $html );
		$this->assertStringContainsString( 'name="intrapress_grant[person]"', $html );
		$this->assertSame( $html, $this->open( 'grants', array( 'user' => '999999' ) + $add ) );

		// The lists as well: somebody without a role in the own area is nobody there.
		$bea = Grants::person( 'editor', Scope::department( $this->service ), array( 'display_name' => 'Bea' ) );
		$this->lead( $bea, array( 'department' => $this->service ) );
		$this->lead( $this->ann );
		Grants::add( $this->ann, 'editor', Scope::department( $this->field ) );
		foreach ( array( 'grants', 'position-roles' ) as $page ) {
			$html = $this->open( $page, array( 'user' => (string) $bea ) );
			$this->assertStringNotContainsString( 'Bea', $html, $page );
			$this->assertStringContainsString( "Roles of: Unknown person (ID $bea)", $html );
			// WordPress counts the boxes in the head of all tables.
			$same = static fn ( string $html, int $id ): string => (string) preg_replace( array( '/cb-select-all-\d+/', "/(user=|\"user\" value=\"|ID )$id\b/" ), array( '', '$1' ), $html );
			$this->assertSame( $same( $html, $bea ), $same( $this->open( $page, array( 'user' => '999999' ) ), 999999 ), 'The answer is that for somebody who does not exist.' );
			$this->assertStringContainsString( 'Roles of: Ann &amp; Archer', $this->open( $page, array( 'user' => (string) $this->ann ) ) );
			$status = 'grants' === $page ? 'ended' : 'declined';
			$html   = $this->open(
				$page,
				array(
					'user'   => (string) $this->ann,
					'status' => $status,
				)
			);
			$this->assertCount( 0, $this->people( $html ) );
			$this->assertStringContainsString( 'Roles of: Ann &amp; Archer', $html, 'The links above the list count what she has.' );
		}
		wp_set_current_user( Grants::administrator() );
		$this->assertStringContainsString( 'Roles of: Cem', $this->open( 'grants', array( 'user' => (string) Grants::person( '', null, array( 'display_name' => 'Cem' ) ) ) ), 'Whoever may read all roles learns that somebody has none.' );
	}

	/**
	 * Only a network has people who are no members of a site.
	 *
	 * @group ms-required
	 */
	public function test_the_name_of_somebody_from_another_site_is_told_to_nobody(): void {
		$stranger = Grants::person( '', null, array( 'display_name' => 'Sten Stranger' ) );
		remove_user_from_blog( $stranger, get_current_blog_id() );
		foreach ( array( 'grants', 'position-roles' ) as $page ) {
			$html = $this->open( $page, array( 'user' => (string) $stranger ) );
			$this->assertStringContainsString( "Roles of: Unknown person (ID $stranger)", $html );
			$this->assertStringNotContainsString( 'Sten', $html );
		}
	}

	/**
	 * Returns the people in the rows of a list.
	 *
	 * @param string $html HTML.
	 * @return string[]
	 */
	private function people( string $html ): array {
		preg_match_all( '/<strong><a [^>]*user=\d+[^>]*>([^<]*)<\/a><\/strong>/', $html, $names );

		return $names[1];
	}

	public function test_a_list_has_the_roles_of_the_own_areas(): void {
		Grants::add( $this->ann, 'editor', Scope::team( $this->field, $this->hamburg ) );
		Grants::person( 'editor', Scope::department( $this->service ), array( 'display_name' => 'Bea' ) );
		$this->lead( $this->ann );
		$this->lead( Grants::person( '', null, array( 'display_name' => 'Cem' ) ), array( 'department' => $this->service ) );

		$html = $this->open( 'grants' );
		$this->assertEqualsCanonicalizing( array( 'Ann &amp; Archer', 'Bea', 'Hedy Head', wp_get_current_user()->display_name, 'admin' ), $this->people( $html ) );
		$this->assertStringNotContainsString( 'in your area', $html );
		$this->assertStringContainsString( 'Current <span class="count">(5)</span>', $html );
		$this->assertSame( array( 'Ann &amp; Archer', 'Cem' ), $this->people( $this->open( 'position-roles' ) ) );

		wp_set_current_user( $this->head );
		$html = $this->open( 'grants' );
		$this->assertSame( array( 'Ann &amp; Archer', 'Hedy Head' ), $this->people( $html ) );
		$this->assertStringContainsString( 'You see the roles in your area: Sales, All locations.', $html );
		$this->assertStringContainsString( 'Current <span class="count">(2)</span>', $html, 'The numbers count nothing else.' );
		$this->assertStringNotContainsString( 'Service', $html, 'Not even in a filter.' );
		$html = $this->open( 'position-roles' );
		$this->assertSame( array( 'Ann &amp; Archer' ), $this->people( $html ) );
		$this->assertStringNotContainsString( 'Service', $html );

		Grants::add( $this->head, 'head_of_location', Scope::location( $this->munich ) );
		wp_set_current_user( $this->head );
		$html = $this->open( 'grants' );
		$this->assertStringContainsString( '<li>Sales, All locations</li><li>All departments, Munich</li>', $html );
	}

	public function test_the_lists_filter_and_say_so(): void {
		Grants::add( $this->ann, 'editor', Scope::department( $this->field ) );
		Grants::add( $this->ann, 'editor', Scope::location( $this->hamburg ), '2020-01-01', '2020-12-31' );
		$this->lead( $this->ann );
		foreach ( array( 'grants', 'position-roles' ) as $page ) {
			foreach ( array(
				array( array( 'user' => (string) $this->ann ), 'grants' === $page ? 2 : 1 ),
				array( array( 'department' => (string) $this->sales ), 'grants' === $page ? 2 : 1 ),
				array( array( 'department' => (string) $this->service ), 0 ),
				array( array( 'location' => (string) $this->hamburg ), 1 ),
				array( array( 'role' => 'editor' ), 'grants' === $page ? 2 : 0 ),
				array( array( 'status' => 'grants' === $page ? 'ended' : 'waiting' ), 1 ),
				array( array( 'status' => 'grants' === $page ? 'future' : 'confirmed' ), 0 ),
				array( array( 's' => 'Archer' ), 'grants' === $page ? 2 : 1 ),
				array( array( 'status' => 'nonsense' ), 'grants' === $page ? 5 : 1 ),
			) as list( $query, $rows ) ) {
				$this->assertCount( $rows, $this->people( $this->open( $page, $query ) ), $page . wp_json_encode( $query ) );
			}
			$this->assertStringContainsString( 'Roles of: Ann &amp; Archer', $this->open( $page, array( 'user' => (string) $this->ann ) ) );
			foreach ( array( 'user', 'department', 'location', 'role', 'status', 'paged', 'message', 'do', 'id', 'action', 'state', 'confirmed', 'skipped', 'changed' ) as $name ) {
				foreach ( array( array( 'x' ), str_repeat( '9', 5000 ), "\xff", '-1' ) as $value ) {
					// WordPress reads the action itself and hands on what it finds.
					if ( 'action' !== $name || ! is_array( $value ) ) {
						$this->assertStringContainsString( '<table', $this->open( $page, array( $name => $value ) ), "$page $name" );
					}
				}
			}
		}
	}

	/**
	 * Returns the links of the rows.
	 *
	 * @param string $html HTML.
	 * @return array<string, string> What each does to its address.
	 */
	private function links( string $html ): array {
		preg_match_all( '/<a href="([^"]*action=(\w+)[^"]*)" aria-label/', $html, $links );

		return array_combine( $links[2], array_map( static fn ( string $link ): string => html_entity_decode( $link ), $links[1] ) );
	}

	/**
	 * Follows a link of a row.
	 *
	 * @param string $address Address.
	 * @return string
	 */
	private function follow( string $address ): string {
		wp_parse_str( (string) wp_parse_url( $address, PHP_URL_QUERY ), $query );

		return $this->open( 'position-roles', $query );
	}

	public function test_a_role_by_position_is_confirmed_declined_and_withdrawn_with_a_click(): void {
		$role = $this->lead( $this->ann );
		wp_set_current_user( $this->head );
		$status = fn (): string => $this->role( $role->assignment )->status()->value;
		$links  = $this->links( $this->open( 'position-roles' ) );
		$this->assertSame( array( 'confirm', 'decline' ), array_keys( $links ) );
		$old = $links['decline'];

		$this->assertStringContainsString( 'confirmed=1', $this->follow( $links['confirm'] ) );
		$this->assertSame( 'confirmed', $status() );
		$this->assertStringContainsString( '1 role confirmed.', $this->open( 'position-roles', array( 'confirmed' => '1' ) ) );
		$this->assertStringContainsString( 'changed=1', $this->follow( $old ), 'A link from before the change.' );
		$this->assertSame( 'confirmed', $status() );
		$this->assertStringContainsString( 'nothing was changed', $this->open( 'position-roles', array( 'changed' => '1' ) ) );

		$links = $this->links( $this->open( 'position-roles' ) );
		$this->assertSame( array( 'withdraw' ), array_keys( $links ) );
		$this->assertStringContainsString( 'withdrawn=1', $this->follow( $links['withdraw'] ) );
		$this->assertSame( 'declined', $status() );
		$this->assertStringContainsString( 'The assignment stays as it is.', $this->open( 'position-roles', array( 'withdrawn' => '1' ) ) );
		$this->assertSame( array( 'confirm' ), array_keys( $this->links( $this->open( 'position-roles' ) ) ), 'It can still be confirmed.' );
	}

	public function test_a_decision_asks_for_nonce_state_and_right(): void {
		$role  = $this->lead( $this->ann );
		$id    = $role->assignment->id;
		$other = $this->lead( Grants::person(), array( 'department' => $this->service ) )->assignment->id;
		wp_set_current_user( $this->head );
		$query = static fn ( string $action, int $id, array $more = array() ): array => $more + array(
			'action'   => $action,
			'id'       => (string) $id,
			'state'    => '',
			'_wpnonce' => wp_create_nonce( Position_Roles_Screen::nonce( $action, $id ) ),
		);
		foreach ( array( 'confirm', 'decline', 'withdraw' ) as $action ) {
			$this->assertStringContainsString( 'expired', $this->open( 'position-roles', $query( $action, $id, array( '_wpnonce' => 'x' ) ) ) );
			$this->assertStringContainsString( 'expired', $this->open( 'position-roles', array( 'action' => $action ) ), 'Several at once.' );
			$this->assertStringContainsString( 'changed=1', $this->open( 'position-roles', $query( $action, $id ) ), 'Without the state it is a decision about something nobody has seen.' );
			$this->assertStringContainsString( 'refused: Sorry, you are not allowed', $this->open( 'position-roles', $query( $action, $other ) ) );
			$this->assertStringContainsString( 'changed=1', $this->open( 'position-roles', $query( $action, 999999 ) ) );
		}
		$this->assertSame( 'waiting', $this->role( $role->assignment )->status()->value );
	}

	public function test_the_list_says_why_somebody_cannot_confirm(): void {
		$this->lead( $this->ann );
		wp_set_current_user( $this->head );
		$why = array( 'Somebody else has to confirm your own role.', 'It lasts longer than your own role, so you cannot confirm it.', 'You may not grant this role.' );
		$say = fn (): array => array_values( array_filter( $why, fn ( string $text ): bool => str_contains( $this->open( 'position-roles' ), $text ) ) );
		$this->assertSame( array(), $say(), 'It can be confirmed.' );

		$own = $this->lead( $this->head );
		$this->assertSame( array( $why[0] ), $say() );
		\IntraPress\Assignments\Editor::delete( $own->assignment->id );
		$head = Reader::read( $this->head )[0];
		$this->assertInstanceOf( Grant::class, Editor::change( $head->id, $head->first_day, ( (int) gmdate( 'Y' ) + 1 ) . '-12-31' ) );
		$this->assertSame( array( $why[1] ), $say() );

		$location = Grants::person( 'head_of_location', Scope::location( $this->hamburg ) );
		wp_set_current_user( $location );
		$this->assertSame( array( $why[2] ), $say() );
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( array(), $say() );
	}

	public function test_several_roles_are_decided_at_once(): void {
		$own    = $this->lead( $this->head );
		$roles  = array_map( fn ( int $user_id ): Role_By_Position => $this->lead( $user_id ), self::factory()->user->create_many( 3 ) );
		$theirs = $this->lead( Grants::person(), array( 'department' => $this->service ) );
		wp_set_current_user( $this->head );
		$box  = static fn ( Role_By_Position $role ): string => "{$role->assignment->id}-{$role->state()}";
		$html = $this->open( 'position-roles' );
		preg_match_all( '/<input type="checkbox" name="intrapress-position-role\[\]"[^>]* value="([^"]+)"/', $html, $boxes );
		$this->assertEqualsCanonicalizing( array_map( $box, array( ...$roles, $own ) ), $boxes[1], 'The own role can be declined.' );
		$this->assertStringContainsString( '<option value="confirm">', $html );
		$this->assertStringNotContainsString( '<option value="withdraw">', $html );

		$decide = function ( string $action, array $chosen ): string {
			return $this->open(
				'position-roles',
				array(
					'action'                   => $action,
					'action2'                  => '-1',
					'intrapress-position-role' => $chosen,
					'_wpnonce'                 => wp_create_nonce( 'bulk-intrapress-position-roles' ),
				)
			);
		};
		$answer = $decide( 'confirm', array( $box( $roles[0] ), $box( $roles[1] ), $box( $own ), $box( $theirs ), "{$roles[2]->assignment->id}-old", (string) $roles[2]->assignment->id, "{$roles[2]->assignment->id}-", 'x', array( 'x' ) ) );
		$this->assertStringContainsString( 'confirmed=2&skipped=7', $answer );
		$statuses = fn (): array => array_map( fn ( Role_By_Position $role ): string => $this->role( $role->assignment )->status()->value, array( ...$roles, $own, $theirs ) );
		$this->assertSame( array( 'confirmed', 'confirmed', 'waiting', 'waiting', 'waiting' ), $statuses() );
		$html     = $this->open(
			'position-roles',
			array(
				'confirmed' => '2',
				'skipped'   => '6',
			)
		);
		$this->assertStringContainsString( '2 roles confirmed.', $html );
		$this->assertStringContainsString( '6 roles were left as they were', $html );
		$this->assertStringContainsString( 'declined=1', $decide( 'decline', array( $box( $roles[2] ) ) ) );
		$this->assertSame( array( 'confirmed', 'confirmed', 'declined', 'waiting', 'waiting' ), $statuses() );
		$this->assertStringEndsWith( 'page=intrapress-position-roles', $decide( 'decline', array() ), 'Nothing was chosen.' );
	}

	public function test_a_decision_leads_back_to_the_list_as_it_was(): void {
		$role                    = $this->lead( $this->ann );
		$list                    = Position_Roles_Screen::url(
			array(
				'status'    => 'waiting',
				'confirmed' => '3',
			)
		);
		$_SERVER['HTTP_REFERER'] = $list;
		$_SERVER['REQUEST_URI']  = '/wp-admin/edit.php';
		$address                 = $this->open(
			'position-roles',
			array(
				'action'   => 'confirm',
				'id'       => (string) $role->assignment->id,
				'state'    => $role->state(),
				'_wpnonce' => wp_create_nonce( Position_Roles_Screen::nonce( 'confirm', $role->assignment->id ) ),
			)
		);
		$this->assertStringContainsString( 'status=waiting&confirmed=1', $address );
	}

	/**
	 * Returns the entries of the menu.
	 *
	 * @return array<string, string> Name of the page to its text.
	 */
	private function menu(): array {
		$GLOBALS['submenu'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Filled anew.
		Grants_Screen::add_page();
		Position_Roles_Screen::add_page();

		return array_column( $GLOBALS['submenu']['edit.php?post_type=intrapress_location'] ?? array(), 0, 2 );
	}

	public function test_the_menu_says_how_many_wait(): void {
		$this->assertSame( array( 'intrapress-grants', 'intrapress-position-roles' ), array_keys( $this->menu() ) );
		$this->assertStringNotContainsString( 'count', $this->menu()['intrapress-position-roles'] );
		$this->lead( $this->ann );
		$this->lead( Grants::person(), array( 'department' => $this->service ) );
		$this->assertStringContainsString( '2 roles waiting for your decision', $this->menu()['intrapress-position-roles'] );
		wp_set_current_user( $this->head );
		$this->assertStringContainsString( '<span class="pending-count" aria-hidden="true">1</span><span class="screen-reader-text">1 role waiting for your decision</span>', $this->menu()['intrapress-position-roles'] );
		wp_set_current_user( $this->ann );
		$this->assertSame( array(), $this->menu(), 'Whoever may see no roles has no such entry.' );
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

	public function test_everybody_sees_their_own_roles_in_their_profile(): void {
		Grants::add( $this->ann, 'editor', Scope::department( $this->service ) );
		Grants::add( $this->ann, 'editor', Scope::location( $this->munich ), '2020-01-01', '2020-12-31' );
		$this->lead( $this->ann );
		$this->assertStringContainsString( 'Manage roles', $this->profile( $this->ann ) );

		wp_set_current_user( $this->ann );
		$html = $this->profile( $this->ann );
		$this->assertStringContainsString( 'Roles in the Intranet', $html );
		$this->assertStringContainsString( 'Service, All locations', $html );
		$this->assertStringContainsString( 'Position: Team Lead', $html );
		$this->assertStringContainsString( 'Waiting', $html );
		$this->assertStringNotContainsString( 'All departments, Munich', $html, 'What is over.' );
		$this->assertStringNotContainsString( 'intrapress-grants&', $html, 'No link to a screen they may not open.' );
		$this->assertStringNotContainsString( '<form', $html, 'A form cannot be in another.' );
		$this->assertStringNotContainsString( '_wpnonce', $html, 'The profile has one of its own.' );
		$this->assertStringNotContainsString( 'Roles in the Intranet', $this->profile( $this->head ) );
		wp_set_current_user( $this->head );
		$this->assertStringNotContainsString( 'Roles in the Intranet', $this->profile( $this->ann ), 'They see the ones of their area in the list.' );
	}

	/**
	 * Roles of committees are for the committees. The own ones are always there.
	 */
	public function test_the_profile_of_somebody_else_and_the_forms_keep_protected_areas(): void {
		$GLOBALS['wpdb']->insert(
			Schema::table( 'grants' ),
			array(
				'user_id'     => $this->ann,
				'role'        => 'committee_member',
				'scope'       => 'committee',
				'scope_id'    => 5,
				'location_id' => 0,
				'first_day'   => '2020-01-01',
				'starts_at'   => '2020-01-01 00:00:00',
				'granted_by'  => 0,
			)
		);
		$this->assertSame( '', $GLOBALS['wpdb']->last_error );
		Reader::forget();
		$id = $GLOBALS['wpdb']->insert_id;
		$this->assertStringNotContainsString( 'Committee', $this->profile( $this->ann ) );
		foreach ( array( 'edit', 'withdraw' ) as $does ) {
			$refused = $this->open(
				'grants',
				array(
					'do' => $does,
					'id' => $id,
				)
			);
			$this->assertSame( 'refused: The person does not have this role any more.', $refused, 'As if it did not exist.' );
		}
		wp_set_current_user( $this->ann );
		$this->assertStringContainsString( 'Committee (ID 5)', $this->profile( $this->ann ) );
	}

	public function test_the_list_of_users_leads_to_the_roles(): void {
		$links = apply_filters( 'user_row_actions', array(), get_userdata( $this->ann ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$this->assertStringContainsString( "page=intrapress-grants&#038;user=$this->ann", $links['intrapress_roles'] );
		wp_set_current_user( $this->head );
		$this->assertArrayNotHasKey( 'intrapress_roles', apply_filters( 'user_row_actions', array(), get_userdata( $this->ann ) ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
	}

	public function test_a_position_gets_its_role_in_its_form(): void {
		$name = 'intrapress_position_role';
		$role = fn (): ?string => Position_Role::of( $this->lead )?->key;
		$send = function ( string $value, ?string $nonce = null ) use ( $name ): void {
			$_POST = array(
				$name           => $value,
				"{$name}_nonce" => $nonce ?? wp_create_nonce( "{$name}_$this->lead" ),
			);
			wp_update_term( $this->lead, Positions::NAME );
		};
		ob_start();
		do_action( Positions::NAME . '_edit_form_fields', get_term( $this->lead ), Positions::NAME ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '/<option value="team_lead" selected/', $html );
		$this->assertStringNotContainsString( 'intranet_administrator', $html, 'No place says who that would be.' );
		$this->assertSame( 'Team Lead', apply_filters( 'manage_' . Positions::NAME . '_custom_column', '', $name, $this->lead ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.

		$send( 'editor' );
		$this->assertSame( 'editor', $role() );
		$send( 'intranet_administrator' );
		$this->assertSame( 'editor', $role(), 'One that does not fit changes nothing.' );
		$send( '', 'x' );
		$this->assertSame( 'editor', $role() );
		$_POST = array();
		wp_update_term( $this->lead, Positions::NAME, array( 'description' => 'By code' ) );
		$this->assertSame( 'editor', $role(), 'Only the form changes it.' );
		// Other code can change a position while somebody sends the field who may not.
		wp_set_current_user( $this->head );
		$send( 'team_lead' );
		$this->assertSame( 'editor', $role() );
		wp_set_current_user( Grants::administrator() );
		$send( '' );
		$this->assertNull( $role() );

		$_POST = array(
			$name           => 'head_of_location',
			"{$name}_nonce" => wp_create_nonce( "{$name}_0" ),
		);
		$new   = wp_insert_term( 'Site Manager', Positions::NAME );
		$this->assertSame( 'head_of_location', Position_Role::of( $new['term_id'] )?->key );
	}

	public function test_the_number_of_queries_does_not_grow(): void {
		$add = function ( int $number ): void {
			$person     = Grants::person();
			$department = Departments::add( "Department $number", $this->sales );
			$location   = Locations::add();
			Grants::add( $person, 'editor', Scope::team( $department, $location ) );
			Grants::add( $this->ann, 'editor', Scope::team( $department, $location ) );
			$this->lead(
				$person,
				array(
					'department' => $department,
					'location'   => $location,
					'position'   => Departments::add_position( "Position $number", 'editor' ),
				)
			);
		};
		$add( 0 );
		foreach ( array( get_current_user_id(), $this->head ) as $user_id ) {
			wp_set_current_user( $user_id );
			$count = array(
				'grants'         => fn (): array => Query_Count::of( fn (): string => $this->open( 'grants' ) ),
				'position-roles' => fn (): array => Query_Count::of( fn (): string => $this->open( 'position-roles' ) ),
				'form'           => fn (): array => Query_Count::of( fn (): string => $this->open( 'grants', array( 'do' => 'add' ) ) ),
				'profile'        => fn (): array => Query_Count::of( fn (): string => $this->profile( $this->ann ) ),
			);
			$few   = array_map( static fn ( callable $of ): array => $of(), $count );
			array_map( $add, range( $user_id * 10, $user_id * 10 + 6 ) );
			foreach ( $count as $what => $of ) {
				$this->assertSame( array(), Query_Count::grown( $few[ $what ], $of() ), $what );
			}
		}
	}

	public function test_a_database_that_does_not_answer_is_said(): void {
		$this->lead( $this->ann );
		$suppress = $GLOBALS['wpdb']->suppress_errors();
		wp_cache_flush();
		$this->assertTrue( current_user_can( Capabilities::READ_GRANTS ), 'From now on it is in the cache.' );
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$screens = array( $this->open( 'grants' ), $this->open( 'position-roles' ), $this->profile( $this->ann ) );
		$menu    = $this->menu();
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$GLOBALS['wpdb']->suppress_errors( $suppress );
		foreach ( $screens as $html ) {
			$this->assertStringContainsString( 'could not be read', $html );
			$this->assertStringNotContainsString( 'No roles', $html );
		}
		$this->assertSame( 'Roles by Position', $menu['intrapress-position-roles'], 'No number is better than a wrong one.' );
	}

	public function test_help_and_the_names_of_the_options_are_there(): void {
		$this->open( 'grants', array( 'do' => 'add' ) );
		$this->assertSame( 'Grant Role', $GLOBALS['title'], 'What the tab of the browser says.' );
		foreach ( array(
			'grants'         => array( 4, User_Options::GRANTS_PER_PAGE ),
			'position-roles' => array( 3, User_Options::POSITION_ROLES_PER_PAGE ),
		) as $page => list( $tabs, $option ) ) {
			$this->open( $page );
			$screen = get_current_screen();
			$this->assertCount( $tabs, $screen->get_help_tabs() );
			$this->assertStringContainsString( 'permissions.md', $screen->get_help_sidebar() );
			$this->assertSame( $option, $screen->get_option( 'per_page', 'option' ) );
			$this->assertContains( $option, User_Options::names() );
			$this->assertContains( "manage{$screen->id}columnshidden", User_Options::names(), 'The name the uninstall removes.' );
			$this->assertStringContainsString( '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '"><input type="hidden" name="post_type" value="intrapress_location" />', $this->open( $page ), 'It also works without another entry of the menu.' );
		}
	}

	/**
	 * Whoever withdraws their own role is not sent to a page they may not open any more.
	 */
	public function test_somebody_can_give_up_their_own_role(): void {
		$user_id = get_current_user_id();
		$own     = Reader::read( $user_id )[0];
		$this->assertStringContainsString( 'do=withdraw&#038;id=' . $own->id, $this->open( 'grants' ) );
		$answer = $this->open(
			'grants',
			array(
				'do' => 'withdraw',
				'id' => $own->id,
			),
			array( 'state' => $own->state() )
		);
		$this->assertSame( admin_url(), $answer );
		$this->assertSame( array(), $this->granted( $user_id ) );
	}

	/**
	 * Another request ends the role of the head while their form is on its way.
	 */
	public function test_a_right_that_ends_while_the_form_is_sent_does_not_count(): void {
		wp_set_current_user( $this->head );
		$own = Reader::read( $this->head )[0];
		add_action(
			'check_admin_referer',
			static function () use ( $own ): void {
				// Past the cache of this request, as another process does it.
				$GLOBALS['wpdb']->delete( Schema::table( 'grants' ), array( 'id' => $own->id ) );
			}
		);
		$this->assertStringContainsString( 'not allowed', $this->open( 'grants', array( 'do' => 'add' ), $this->fields() ) );
		$this->assertSame( array(), $this->granted() );
	}

	public function test_the_last_administrator_stays_and_the_form_says_why(): void {
		// The one of the installation.
		$this->assertInstanceOf( Grant::class, Editor::delete( Reader::read( 1 )[0]->id ) );
		$last = Reader::read( get_current_user_id() )[0];
		$html = $this->open(
			'grants',
			array(
				'do' => 'withdraw',
				'id' => $last->id,
			),
			array( 'state' => $last->state() )
		);
		$this->assertStringContainsString( 'notice-error', $html );
		$this->assertCount( 1, $this->granted( get_current_user_id() ) );
	}
}
