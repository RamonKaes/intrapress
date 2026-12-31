<?php
/**
 * Screen Info Pages > Suggested Info Pages.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Departments_Screen;
use IntraPress\Admin\Locations_Screen;
use IntraPress\Admin\Suggested_Info_Pages_Screen;
use IntraPress\Assignments\Days;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Senders;
use IntraPress\Capabilities;
use IntraPress\Database\Lock;
use IntraPress\Database\Schema;
use IntraPress\Info_Pages\Creation;
use IntraPress\Info_Pages\Details;
use IntraPress\Info_Pages\Page_Set;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Info_Pages\Suggestion;
use IntraPress\Info_Pages\Suggestions;
use IntraPress\Locations\Post_Type as Location_Type;
use IntraPress\Options;
use IntraPress\Organization\Archive;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Meanwhile;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Tests\Support\Stopped;
use IntraPress\Tests\Support\Table_Audit;
use WP_HTML_Tag_Processor;
use WP_Post;
use WP_REST_Request;
use WP_UnitTestCase;
use WPDieException;

/**
 * Holds that an area begins with what was chosen for it, that only those create pages who may write for the area, that nothing is made twice by mistake, and that nobody hears of a page they do not see.
 *
 * @covers \IntraPress\Admin\Suggested_Info_Pages_Screen
 * @covers \IntraPress\Admin\Suggestions_List_Table
 * @covers \IntraPress\Info_Pages\Creation
 */
final class InfoPagesCreateTest extends WP_UnitTestCase {

	/**
	 * Keys of two suggestions for a department.
	 */
	private const OVERVIEW = 'intrapress/page-department-overview';
	private const TASKS    = 'intrapress/page-tasks';

	/**
	 * ID of the department Sales.
	 *
	 * @var int
	 */
	private int $sales;

	/**
	 * ID of the department IT.
	 *
	 * @var int
	 */
	private int $it;

	/**
	 * ID of a location.
	 *
	 * @var int
	 */
	private int $hamburg;

	/**
	 * ID of the head of Sales, who works there.
	 *
	 * @var int
	 */
	private int $head;

	/**
	 * Names of the patterns that were registered here.
	 *
	 * @var string[]
	 */
	private array $patterns = array();

	public function set_up(): void {
		parent::set_up();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->sales   = Departments::add( 'Sales' );
		$this->it      = Departments::add( 'IT' );
		$this->hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$this->head    = Grants::person( 'head_of_department', Scope::department( $this->sales ) );
		Assignments::add( $this->head, array( 'department' => $this->sales ) );
		wp_set_current_user( $this->head );
	}

	public function tear_down(): void {
		$_GET                   = array();
		$_POST                  = array();
		$_REQUEST               = array();
		$GLOBALS['hook_suffix'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		$GLOBALS['title']       = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before the test.
		set_current_screen( 'front' );
		delete_option( Options::MODULE_INFO_PAGES );
		array_map( 'unregister_block_pattern', $this->patterns );
		parent::tear_down();
	}

	/**
	 * Opens the screen as a browser does.
	 *
	 * @param array<string, string>     $query Parameters of the address.
	 * @param array<string, mixed>|null $form  Fields that were sent, or null for none.
	 * @param string|null               $nonce Area of the nonce, if it is not that of the address.
	 * @return string HTML, the address the browser is sent to, or why the request was refused.
	 */
	private function open( array $query = array(), ?array $form = null, ?string $nonce = null ): string {
		$sent = null === $form ? array() : array(
			'intrapress_suggested_info_pages' => $form + array( 'sent' => '1' ),
			'_wpnonce'                        => wp_create_nonce( Suggested_Info_Pages_Screen::PAGE . '-' . ( $nonce ?? $query['area'] ?? "department-$this->sales" ) ),
		);

		return $this->request( array( 'post_type' => Post_Type::NAME, 'page' => Suggested_Info_Pages_Screen::PAGE ) + $query, $sent ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
	}

	/**
	 * Sends the form of a page as a browser does: to the address it names, with what stands in it.
	 *
	 * @param string   $html   HTML of the screen.
	 * @param string[] $chosen Keys of the boxes that get a mark.
	 * @return string See `open()`.
	 */
	private function send( string $html, array $chosen ): string {
		$tags = new WP_HTML_Tag_Processor( $html );
		while ( $tags->next_tag( 'form' ) && 'post' !== $tags->get_attribute( 'method' ) ) {
			continue;
		}
		wp_parse_str( (string) wp_parse_url( (string) $tags->get_attribute( 'action' ), PHP_URL_QUERY ), $query );
		$fields = array();
		while ( $tags->next_tag( 'input' ) ) {
			$value = (string) $tags->get_attribute( 'value' );
			$kind  = $tags->get_attribute( 'type' );
			if ( null !== $tags->get_attribute( 'name' ) && ( 'checkbox' === $kind ? in_array( $value, $chosen, true ) : 'hidden' === $kind || 'submit' === $kind ) ) {
				$fields[] = rawurlencode( $tags->get_attribute( 'name' ) ) . '=' . rawurlencode( $value );
			}
		}
		wp_parse_str( implode( '&', $fields ), $sent );

		return $this->request( $query, $sent );
	}

	/**
	 * Sends a request for the screen.
	 *
	 * @param array<string, mixed> $query Parameters of the address.
	 * @param array<string, mixed> $sent  Fields that were sent.
	 * @return string See `open()`.
	 */
	private function request( array $query, array $sent ): string {
		$screen                 = 'intrapress_page_page_intrapress-suggested-info-pages';
		$_GET                   = wp_slash( $query );
		$_POST                  = wp_slash( $sent );
		$_REQUEST               = $_POST + $_GET; // phpcs:ignore WordPress.Security.NonceVerification -- As WordPress does.
		$GLOBALS['hook_suffix'] = $screen; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		$GLOBALS['title']       = 'Suggested Info Pages'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		set_current_screen( $screen );
		$go = static function ( string $address ): string {
			throw new Stopped( $address ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read below.
		};
		add_filter( 'wp_redirect', $go );
		$level = ob_get_level();
		try {
			Suggested_Info_Pages_Screen::load();
			ob_start();
			Suggested_Info_Pages_Screen::render();

			return (string) ob_get_clean();
		} catch ( Stopped $redirect ) {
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
	 * Returns what the form of a page sends if some boxes have a mark.
	 *
	 * @param string   $html   HTML of the screen.
	 * @param string[] $chosen Keys.
	 * @return array{chosen: string[], known: string[]}
	 */
	private static function fields( string $html, array $chosen ): array {
		preg_match_all( '/name="intrapress_suggested_info_pages\[known\]\[\]" value="([^"]+)"/', $html, $known );
		foreach ( $chosen as $key ) {
			self::assertStringContainsString( 'value="' . esc_attr( $key ) . '"', $html );
		}

		return array(
			'chosen' => $chosen,
			'known'  => $known[1],
		);
	}

	/**
	 * Returns the keys of the boxes that have a mark.
	 *
	 * @param string $html HTML of the screen.
	 * @return string[]
	 */
	private static function marked( string $html ): array {
		preg_match_all( '/<input type="checkbox" name="intrapress_suggested_info_pages\[chosen\]\[\]"[^>]*? value="([^"]+)" checked=/', $html, $found );

		return $found[1];
	}

	/**
	 * Returns the messages of a page.
	 *
	 * @param string $html HTML.
	 * @return array<string, string> Text by its kind.
	 */
	private static function messages( string $html ): array {
		preg_match_all( '/class="notice notice-(\w+)[^"]*"><p>(.*?)<\/p>/s', $html, $found );

		return array_combine( $found[1], array_map( 'wp_strip_all_tags', $found[2] ) );
	}

	/**
	 * Returns what came of a form, from the address it leads to.
	 *
	 * @param string $address Address.
	 * @return array<string, string[]> Titles of the pages that were made, and of those that were there.
	 */
	private static function result( string $address ): array {
		parse_str( (string) wp_parse_url( $address, PHP_URL_QUERY ), $query );
		$titles = static fn ( string $ids ): array => array_map( static fn ( string $id ): string => get_post_field( 'post_title', (int) $id, 'raw' ), explode( ',', $ids ) );

		return array_map( $titles, array_intersect_key( $query, array_flip( array( 'created', 'skipped' ) ) ) );
	}

	/**
	 * Returns what each suggestion says about pages that are there. It has to stand in the first column, the only one a narrow screen shows at first.
	 *
	 * @param string $html HTML.
	 * @return array<string, string> Text by the title.
	 */
	private static function existing( string $html ): array {
		preg_match_all( '/<t[dh] [^>]*column-primary[^>]*><strong><label[^>]*>(.*?)<\/label><\/strong>(.*?)<\/t[dh]>/s', $html, $found );
		$pages = array_map( static fn ( string $cell ): string => 1 === preg_match( '/<p[^>]*>(.*?)<\/p>/s', $cell, $text ) ? $text[1] : '', $found[2] );

		return array_map( static fn ( string $text ): string => html_entity_decode( wp_strip_all_tags( $text ) ), array_combine( $found[1], $pages ) );
	}

	/**
	 * Returns all pages in the order of their IDs, whoever sees them.
	 *
	 * @return list<WP_Post>
	 */
	private static function pages(): array {
		global $wpdb;

		return array_map( 'get_post', $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM %i WHERE post_type = %s AND post_status <> 'trash' ORDER BY ID", $wpdb->posts, Post_Type::NAME ) ) );
	}

	/**
	 * Returns the titles of all pages.
	 *
	 * @return string[]
	 */
	private static function titles(): array {
		return array_column( self::pages(), 'post_title' );
	}

	public function test_a_head_begins_with_the_pages_of_the_department(): void {
		$area = "department-$this->sales";
		Info_Pages::add( $area, array( $area ), array( 'post_title' => 'Prices', 'menu_order' => 4 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$html = $this->open();
		$this->assertSame( array( 'Overview' => '', 'Tasks' => '', 'Instructions' => '' ), self::existing( $html ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertStringContainsString( 'Suggestions for “Sales”', $html );
		$this->assertStringContainsString( 'Each page gets the audience “Sales with sub-departments”, you as the responsible person', $html );
		$this->assertStringContainsString( 'only you and others who may edit pages of this area see it', $html );
		$this->assertStringContainsString( 'the review date ' . Days::text( Details::first_review() ) . '.', $html );
		$this->assertStringContainsString( 'cb-select-all', $html );
		$this->assertStringNotContainsString( 'It counts for a department only.', $html, 'There is nothing else to choose.' );
		$this->assertSame( array( 'overview', 'existing', 'own' ), array_values( array_column( get_current_screen()->get_help_tabs(), 'id' ) ) );

		$heard = array();
		$hear  = static function ( int $id ) use ( &$heard ): void {
			$heard[] = array( get_post_type( $id ), Senders::key( Senders::of( $id ) ), Details::of( $id )->responsible );
		};
		add_action( 'wp_after_insert_post', $hear );
		$address = $this->send( $html, array( self::TASKS, self::OVERVIEW ) );
		remove_action( 'wp_after_insert_post', $hear );
		$this->assertSame( array_fill( 0, 2, array( Post_Type::NAME, $area, $this->head ) ), $heard, 'Other plugins hear of a page that has everything.' );

		$suggestions = array_column( Suggestions::of( Page_Set::Department ), null, 'key' );
		$pages       = array_slice( self::pages(), 1 );
		$ids         = implode( ',', array_column( $pages, 'ID' ) );
		$this->assertSame( Suggested_Info_Pages_Screen::url( Scope::department( $this->sales ), array( 'created' => $ids ) ), $address );
		foreach ( array( self::OVERVIEW, self::TASKS ) as $number => $key ) {
			$page = $pages[ $number ];
			$this->assertSame( array( $suggestions[ $key ]->title, $suggestions[ $key ]->content, 'draft', $this->head, 0, 5 + $number ), array( $page->post_title, $page->post_content, $page->post_status, (int) $page->post_author, $page->post_parent, $page->menu_order ) );
			$this->assertSame( array( $area, array( "departments-$this->sales" ) ), array( Senders::key( Senders::of( $page->ID ) ), Audiences::keys( $page->ID ) ) );
			$this->assertEquals( new Details( $this->head, Details::first_review() ), Details::of( $page->ID ) );
			$this->assertSame( $key, get_post_meta( $page->ID, Suggestions::MARK, true ) );
			$request = new WP_REST_Request( 'GET', "/intrapress/v1/info-pages/$page->ID" );
			$request->set_param( 'context', 'edit' );
			$this->assertStringNotContainsString( $key, wp_json_encode( rest_do_request( $request )->get_data() ), 'The mark is no matter of the REST API.' );
		}

		$html = $this->open( array( 'area' => $area, 'created' => $ids ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
		$this->assertSame( array( 'success' => '2 drafts created for “Sales”: Overview, Tasks. Answer the questions in them, and publish them.' ), self::messages( $html ) );
		$this->assertSame( array( 'Overview' => 'Already there: Overview (Draft)', 'Tasks' => 'Already there: Tasks (Draft)', 'Instructions' => '' ), self::existing( $html ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( array( 'Overview', 'Overview (Draft)' ) as $text ) {
			$this->assertMatchesRegularExpression( sprintf( '/<a href="[^"]*post\.php\?post=%d&[^"]*action=edit">%s<\/a>/', $pages[0]->ID, preg_quote( $text, '/' ) ), $html );
		}
		$this->assertStringNotContainsString( 'cb-select-all', $html, 'A single click would make a second one of each.' );
	}

	/**
	 * Each kind of area has suggestions of its own, and a team of a department has those of a department.
	 */
	public function test_the_choice_leads_to_every_area_somebody_may_write_for(): void {
		wp_set_current_user( Grants::administrator() );
		$html = $this->open();
		$this->assertStringNotContainsString( 'Suggestions for', $html, 'Whoever has several areas chooses first.' );
		$this->assertSame( array(), self::messages( $html ) );
		foreach ( array( 'organization', 'human_resources', "department-$this->sales", "department-$this->it", "location-$this->hamburg" ) as $value ) {
			$this->assertStringContainsString( "<option value=\"$value\">", $html );
		}
		$this->assertStringContainsString( 'It counts for a department only.', $html );
		$areas = array(
			'Organization'    => array( array( 'area' => 'organization' ), 'About Us' ),
			'Human Resources' => array( array( 'area' => 'human_resources' ), 'About Us' ),
			'Hamburg'         => array( array( 'area' => "location-$this->hamburg", 'place' => (string) $this->hamburg ), 'Overview' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
			'IT'              => array( array( 'area' => "department-$this->it", 'place' => '' ), 'Overview' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
			'IT, Hamburg'     => array( array( 'area' => "department-$this->it", 'place' => (string) $this->hamburg ), 'Overview' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
		);
		foreach ( $areas as $name => list( $query, $first ) ) {
			$html = $this->open( $query );
			$this->assertStringContainsString( "Suggestions for “{$name}”<", $html );
			$this->assertSame( $first, array_key_first( self::existing( $html ) ), $name );
			$this->assertStringContainsString( "<option value=\"{$query['area']}\" selected='selected'>", $html );
		}
		$address = $this->send( $html, array( self::TASKS ) );
		$this->assertSame( Suggested_Info_Pages_Screen::url( Scope::team( $this->it, $this->hamburg ), array( 'created' => (string) self::pages()[0]->ID ) ), $address );
		$this->assertSame( "department-$this->it-location-$this->hamburg", Senders::key( Senders::of( self::pages()[0]->ID ) ) );
	}

	public function test_an_area_without_the_right_makes_no_page(): void {
		$html = $this->open();
		$this->assertStringNotContainsString( "department-$this->it\"", $html );
		$fields = self::fields( $html, array( self::TASKS ) );
		$places = self::fields( '', array() );

		$places['chosen'] = array( 'intrapress/page-canteen' );
		$areas            = array(
			"department-$this->it"     => $fields,
			"location-$this->hamburg"  => $places,
			'organization'             => array( 'chosen' => array( 'intrapress/page-rules' ) ),
			'human_resources'          => array( 'chosen' => array( 'intrapress/page-rules' ) ),
			'department-999999'        => $fields,
			'committee-1'              => $fields,
			'person-1'                 => $fields,
			'nothing'                  => $fields,
			"departments-$this->sales" => $fields,
		);
		foreach ( $areas as $area => $form ) {
			foreach ( array( null, $form ) as $sent ) {
				$html     = $this->open( array( 'area' => $area ), $sent );
				$messages = self::messages( $html );
				$this->assertSame( array( 'error' ), array_keys( $messages ), $area );
				$this->assertContains( $messages['error'], array( 'You are not allowed to write in the name of this area.', 'You are not allowed to create info pages for this area.' ) );
				$this->assertStringNotContainsString( 'Create Drafts', $html );
			}
		}
		$this->assertSame( array(), self::titles() );

		// Neither without the right to create pages at all, nor with the form of another area.
		$type                    = get_post_type_object( Post_Type::NAME );
		$before                  = $type->cap->create_posts;
		$type->cap->create_posts = 'do_not_allow';
		$html                    = $this->open( array(), $fields );
		$creation                = Creation::run( Scope::department( $this->sales ), array( self::TASKS ), array() );
		$type->cap->create_posts = $before;
		$this->assertSame( array( 'intrapress_cannot_create_pages', array() ), array( $creation->error?->get_error_code(), $creation->created ) );
		$this->assertSame( array( 'error' => 'You are not allowed to create info pages for this area.' ), self::messages( $html ) );
		$this->assertStringStartsWith( 'refused: ', $this->open( array(), $fields, "department-$this->it" ) );
		$this->assertSame( array(), self::titles() );
	}

	public function test_only_those_who_write_pages_have_the_screen(): void {
		$has = static function (): bool {
			$GLOBALS['submenu']            = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh menu.
			$GLOBALS['_wp_submenu_nopriv'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- See above.
			Suggested_Info_Pages_Screen::add_page();

			return array() !== $GLOBALS['submenu'];
		};
		$this->assertTrue( $has() );
		update_option( Options::MODULE_INFO_PAGES, '0' );
		$this->assertFalse( $has() );
		$this->assertStringNotContainsString( 'Create Drafts', $this->open() );
		$this->assertSame( '', Suggested_Info_Pages_Screen::link( Scope::department( $this->sales ), 'Sales' ) );
		delete_option( Options::MODULE_INFO_PAGES );
		wp_set_current_user( Grants::person() );
		$this->assertFalse( $has() );
	}

	/**
	 * A page is found by where it came from, whatever it is called now, and one written by hand by its title.
	 */
	public function test_pages_that_are_there_are_marked_as_far_as_somebody_sees_them(): void {
		$area = "department-$this->sales";
		$add  = static function ( string $title, string $mark = '', string $status = 'draft', array $rules = array(), string $in = '' ) use ( $area ): int {
			$id = Info_Pages::add( '' === $in ? $area : $in, array() === $rules ? array( $area ) : $rules, array( 'post_title' => $title, 'post_status' => $status ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
			update_post_meta( $id, Suggestions::MARK, $mark );
			return $id;
		};
		$add( 'What We Do', self::TASKS, 'publish' );
		$add( ' INSTRUCTIONS ' );
		$add( 'Instructions', '', 'trash' );
		$elsewhere = $add( 'Overview', self::OVERVIEW, 'draft', array( 'organization' ), "department-$this->it" );
		$html      = $this->open();
		$this->assertSame( array( 'Overview' => '', 'Tasks' => 'Already there: What We Do', 'Instructions' => 'Already there: INSTRUCTIONS (Draft)' ), self::existing( $html ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertStringNotContainsString( 'checked', $html );
		$this->assertSame( 2, preg_match_all( '/aria-describedby="(intrapress_suggested_info_pages-\w+-existing)"/', $html, $described ) );
		foreach ( $described[1] as $id ) {
			$this->assertStringContainsString( "<p id=\"$id\">", $html );
		}

		// One of this area that is only for others, by the mark and by the title.
		$hidden = array( $add( 'Secret start', self::OVERVIEW, 'publish', array( "department-$this->it" ) ), $add( 'Overview', '', 'publish', array( "department-$this->it" ) ) );
		foreach ( $hidden as $id ) {
			$this->assertFalse( current_user_can( 'read_post', $id ) );
		}
		$this->assertSame( self::comparable( $html ), self::comparable( $this->open() ) );
		$count = count( self::pages() );
		$this->assertSame( array( 'created' => array( 'Overview' ) ), self::result( $this->open( array(), self::fields( $html, array( self::OVERVIEW ) ) ) ), 'Not a word that there is one.' );
		// Nor if somebody writes its number into the address, or that of a page somewhere else.
		foreach ( array( ...$hidden, $elsewhere ) as $id ) {
			$this->assertSame( array(), self::messages( $this->open( array( 'created' => (string) $id, 'skipped' => (string) $id ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
		}
		$this->assertCount( $count + 1, self::pages() );
	}

	/**
	 * Returns a page without what is new each time.
	 *
	 * @param string $html HTML.
	 * @return string
	 */
	private static function comparable( string $html ): string {
		return (string) preg_replace( array( '/name="_wpnonce" value="\w+"/', '/cb-select-all-\d+/' ), '', $html );
	}

	public function test_a_page_that_is_there_can_be_made_once_more_if_somebody_knows_of_it(): void {
		$html = $this->open();
		$this->assertSame( array( 'created' => array( 'Tasks' ) ), self::result( $this->open( array(), self::fields( $html, array( self::TASKS ) ) ) ) );

		// The same form once more, as after two clicks or in another window.
		$address = $this->open( array(), self::fields( $html, array( self::TASKS, self::OVERVIEW ) ) );
		$this->assertSame( array( 'created' => array( 'Overview' ), 'skipped' => array( 'Tasks' ) ), self::result( $address ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 'Tasks', 'Overview' ), self::titles() );
		$this->assertSame(
			array(
				'success' => '1 draft created for “Sales”: Overview. Answer the questions in it, and publish it.',
				'warning' => '1 page was not created for “Sales”, because it already exists: Tasks. Select it again if you want another one.',
			),
			self::messages( $this->open( array( 'created' => (string) self::pages()[1]->ID, 'skipped' => (string) self::pages()[0]->ID ) ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
		);

		// Now the form names it.
		$html = $this->open();
		$this->assertSame( array( 'created' => array( 'Tasks' ) ), self::result( $this->open( array(), self::fields( $html, array( self::TASKS ) ) ) ) );
		$this->assertSame( array( 'Tasks', 'Overview', 'Tasks' ), self::titles() );
		// A page that is known for one suggestion is not known for another one.
		$fields          = self::fields( $html, array( self::TASKS ) );
		$fields['known'] = array_map( static fn ( string $known ): string => str_replace( self::TASKS, self::OVERVIEW, $known ), $fields['known'] );
		$this->assertSame( array( 'skipped' => array( 'Tasks' ) ), self::result( $this->open( array(), $fields ) ) );
		// The message names the one that is new, not the one that was known.
		$new = Info_Pages::add( "department-$this->sales", array( "department-$this->sales" ), array( 'post_title' => 'What We Do', 'menu_order' => 99 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		update_post_meta( $new, Suggestions::MARK, self::TASKS );
		$this->assertSame( array( 'skipped' => array( 'What We Do' ) ), self::result( $this->open( array(), self::fields( $this->form_without( $new ), array( self::TASKS ) ) ) ) );
		wp_delete_post( $new, true );
		// Whoever has changed the title of one in the meantime has made the other one.
		wp_update_post( array( 'ID' => self::pages()[0]->ID, 'post_title' => 'Instructions' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 'skipped' => array( 'Instructions' ) ), self::result( $this->open( array(), self::fields( $html, array( 'intrapress/page-instructions' ) ) ) ) );
		$this->assertCount( 3, self::pages() );
	}

	/**
	 * Returns the screen as it was before a page was there.
	 *
	 * @param int $id ID of the page.
	 * @return string HTML.
	 */
	private function form_without( int $id ): string {
		return (string) preg_replace( '/<input type="hidden" name="intrapress_suggested_info_pages\[known\]\[\]" value="' . $id . ' [^"]*" \/>/', '', $this->open() );
	}

	/**
	 * What somebody else has made while the request waited counts as well, and also with an object cache that has an older answer.
	 */
	public function test_what_is_made_while_somebody_waits_is_not_made_twice(): void {
		$fields = self::fields( $this->open(), array( self::TASKS ) );
		$area   = "department-$this->sales";
		$answer = Meanwhile::change(
			static function () use ( $area ): void {
				$changed = wp_cache_get_last_changed( 'posts' );
				$terms   = wp_cache_get_last_changed( 'terms' );
				Info_Pages::add( $area, array( $area ), array( 'post_title' => 'Tasks', 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
				// Another process has done it, and this one does not hear of it.
				wp_cache_set( 'last_changed', $changed, 'posts' );
				wp_cache_set( 'last_changed', $terms, 'terms' );
			},
			fn (): string => $this->open( array(), $fields )
		);
		$this->assertSame( array( 'skipped' => array( 'Tasks' ) ), self::result( $answer ) );
		$this->assertCount( 1, self::pages() );
	}

	/**
	 * A role that was withdrawn while the request waited counts no more. Not even a page that was made meanwhile is named, and no page is stored for a moment.
	 */
	public function test_a_role_withdrawn_while_somebody_waits_makes_no_page(): void {
		$fields = self::fields( $this->open(), array( self::OVERVIEW, self::TASKS ) );
		$area   = "department-$this->sales";
		$stored = did_action( 'wp_insert_post' );
		$answer = Meanwhile::change(
			function () use ( $area ): void {
				Info_Pages::add( $area, array( $area ), array( 'post_title' => 'Tasks', 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
				$this->assertTrue( Capabilities::may_write_as( Module::Info_Pages )( Scope::department( $this->sales ), array() ), 'What this request knows is read before the change.' );
				// Another process has done it, and this one does not hear of it.
				$this->assertSame( 1, $GLOBALS['wpdb']->delete( Schema::table( 'grants' ), array( 'user_id' => $this->head ) ) );
			},
			fn (): string => $this->open( array( 'area' => $area ), $fields )
		);
		$this->assertStringNotContainsString( 'skipped=', $answer );
		$this->assertSame( array( 'error' => 'You are not allowed to create info pages for this area.' ), self::messages( $answer ) );
		$this->assertSame( $stored + 1, did_action( 'wp_insert_post' ) );
		$this->assertSame( array( 'Tasks' ), self::titles() );
	}

	public function test_a_request_without_the_lock_makes_nothing_and_keeps_the_choice(): void {
		$fields = self::fields( $this->open(), array( self::TASKS ) );
		update_option( Options::ORGANIZATION_LOCK, ( time() + 60 ) . ' somebody else' );
		$html = $this->open( array(), $fields );
		delete_option( Options::ORGANIZATION_LOCK );
		$this->assertSame( array( 'error' => Lock::refusal()->get_error_message() ), self::messages( $html ) );
		$this->assertSame( array( self::TASKS ), self::marked( $html ) );
		$this->assertSame( array(), self::titles() );

		// Whoever had the lock may have made the page. A mark would make a second one with the next click.
		Info_Pages::add( "department-$this->sales", array( "department-$this->sales" ), array( 'post_title' => 'Tasks' ) );
		$fields['chosen'][] = self::OVERVIEW;
		update_option( Options::ORGANIZATION_LOCK, ( time() + 60 ) . ' somebody else' );
		$html = $this->open( array(), $fields );
		delete_option( Options::ORGANIZATION_LOCK );
		$this->assertSame( array( self::OVERVIEW ), self::marked( $html ) );
		// Whoever wants a second one knows of the first and keeps the mark. The others that are there get none.
		Info_Pages::add( "department-$this->sales", array( "department-$this->sales" ), array( 'post_title' => 'Overview' ) );
		$fields = self::fields( $this->open(), array( self::TASKS ) );
		update_option( Options::ORGANIZATION_LOCK, ( time() + 60 ) . ' somebody else' );
		$html = $this->open( array(), $fields );
		delete_option( Options::ORGANIZATION_LOCK );
		$this->assertSame( array( self::TASKS ), self::marked( $html ) );
		wp_delete_post( self::pages()[1]->ID, true );
		$fields['known'] = array();
		// The same if another one is not suggested any more.
		$fields['chosen'] = array( self::TASKS, 'intrapress/page-canteen' );
		$this->assertSame( array(), self::marked( $this->open( array(), $fields ) ) );
		$this->assertCount( 1, self::pages() );
	}

	/**
	 * A page without its area, or without somebody who is responsible, would be one that nobody finds.
	 */
	public function test_if_one_cannot_be_stored_nothing_of_it_is_left(): void {
		$html = $this->open();
		foreach ( array( 'update_post_metadata', 'add_term_relationship' ) as $where ) {
			$count = 0;
			$fail  = static function ( mixed $check = null, mixed $id = 0, mixed $key = '' ) use ( &$count, $where ): mixed {
				if ( 'update_post_metadata' === $where ) {
					return '_intrapress_responsible' === $key && ++$count > 1 ? false : $check;
				}
				if ( Senders::TAXONOMY === $key && ++$count > 1 ) {
					throw new Stopped( 'The request ends here.' );
				}
				return $check;
			};
			add_filter( $where, $fail, 10, 3 );
			$answer = $this->open( array(), self::fields( $html, array( self::OVERVIEW, self::TASKS, 'intrapress/page-instructions' ) ) );
			remove_filter( $where, $fail, 10 );
			if ( 'update_post_metadata' === $where ) {
				$this->assertSame(
					array(
						'success' => '1 draft created for “Sales”: Overview. Answer the questions in it, and publish it.',
						'error'   => 'The responsible person and the review date could not be stored. Please try again.',
					),
					self::messages( $answer )
				);
				$this->assertSame( array( 'Overview' ), self::titles() );
				$this->assertSame( 'Already there: Overview (Draft)', self::existing( $answer )['Overview'], 'The list has it at once.' );
				$this->assertSame( array( self::TASKS, 'intrapress/page-instructions' ), self::marked( $answer ), 'What is still to be made.' );
				$html = $answer;
			} else {
				// Nobody deletes anything by its ID then: another plugin can have switched to another site of the network. A draft without an area does no harm.
				$this->assertSame( 'The request ends here.', $answer );
				$this->assertSame( array( 'Overview', 'Overview', 'Tasks' ), self::titles() );
				$left = self::pages()[2];
				$this->assertSame( array( 'draft', array() ), array( $left->post_status, wp_get_object_terms( $left->ID, Senders::TAXONOMY ) ) );
				$this->assertTrue( current_user_can( 'edit_post', $left->ID ), 'They find it in the list.' );
				wp_delete_post( $left->ID, true );
			}
		}
		add_filter( 'wp_insert_post_empty_content', '__return_true' );
		$answer = $this->open( array(), self::fields( $html, array( self::TASKS ) ) );
		remove_filter( 'wp_insert_post_empty_content', '__return_true' );
		$this->assertSame( array( 'error' ), array_keys( self::messages( $answer ) ), 'WordPress itself refuses it.' );
		$this->assertSame( array( self::TASKS ), self::marked( $answer ) );
		$this->assertSame( array( 'Overview', 'Overview' ), self::titles() );
		$this->assertSame( '0', $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $GLOBALS['wpdb']->options, Options::ORGANIZATION_LOCK ) ), 'Also if the request ends in the middle, the lock is free again.' );
	}

	public function test_only_what_is_suggested_for_the_area_can_be_made(): void {
		$author = self::factory()->user->create( array( 'role' => 'author' ) );
		$editor = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_insert_term( 'Department', 'wp_pattern_category', array( 'slug' => Page_Set::Department->category() ) );
		foreach ( array( 'By an author' => $author, 'Müller & <em>Söhne</em>' => $editor ) as $title => $user_id ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$id = self::factory()->post->create( array( 'post_type' => 'wp_block', 'post_status' => 'publish', 'post_title' => $title, 'post_name' => sanitize_title( $title, 'x' ), 'post_author' => $user_id, 'post_excerpt' => 'For <b>you</b>', 'post_content' => wp_slash( '<!-- wp:paragraph --><p>Text \\ "text"</p><!-- /wp:paragraph -->' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One pattern.
			wp_set_object_terms( $id, Page_Set::Department->category(), 'wp_pattern_category' );
		}
		$html = $this->open();
		$this->assertStringNotContainsString( 'By an author', $html );
		$this->assertStringContainsString( 'Müller &amp; &lt;em&gt;Söhne&lt;/em&gt;</label>', $html );
		$this->assertStringContainsString( '>For &lt;b&gt;you&lt;/b&gt;</td>', $html );
		$own = array_values( array_filter( Suggestions::of( Page_Set::Department ), static fn ( Suggestion $suggestion ): bool => str_starts_with( $suggestion->key, 'wp_block/' ) ) );
		$this->assertCount( 1, $own );
		foreach ( array( 'wp_block/by-an-author', 'intrapress/page-canteen', 'intrapress/news-urgent', '' ) as $key ) {
			$answer = $this->open( array(), array( 'chosen' => array( $key ) ) );
			$this->assertSame( array( 'error' => 'A page you have chosen is not suggested any more, so it was not created.' ), self::messages( $answer ), $key );
		}
		$this->assertSame( array(), self::titles() );

		$this->assertCount( 1, self::result( $this->open( array(), self::fields( $html, array( $own[0]->key ) ) ) )['created'] );
		$page = self::pages()[0];
		$this->assertSame( $own[0]->content, $page->post_content );
		$this->assertSame( $own[0]->key, get_post_meta( $page->ID, Suggestions::MARK, true ) );
		$this->assertCount( 1, array_filter( self::existing( $this->open() ), static fn ( string $text ): bool => str_contains( $text, 'Müller' ) ) );
	}

	/**
	 * Whoever wrote a page by hand has made it already, however they write its title.
	 */
	public function test_a_title_is_the_same_in_other_letters(): void {
		$this->pattern( 'theme/uebersicht', array( 'title' => 'Überblick für Ämter & Büros' ) );
		$area = "department-$this->sales";
		Info_Pages::add( $area, array( $area ), array( 'post_title' => ' ÜBERBLICK FÜR ÄMTER &amp; BÜROS' ) );
		$this->assertSame( 'Already there: ÜBERBLICK FÜR ÄMTER & BÜROS', self::existing( $this->open() )['Überblick für Ämter &amp; Büros'] );
	}

	/**
	 * Themes build a pattern from others. The page must not change with them, and not be empty without them.
	 */
	public function test_a_page_gets_a_copy_also_of_a_pattern_made_of_others(): void {
		$text = '<!-- wp:paragraph --><p>Text \\ "text"</p><!-- /wp:paragraph -->';
		$this->pattern( 'theme/part', array( 'content' => $text ), false );
		$this->pattern( 'theme/"whole" & <b>', array( 'content' => '<!-- wp:group --><div class="wp-block-group"><!-- wp:pattern {"slug":"theme/part"} /--></div><!-- /wp:group --><!-- wp:pattern {"slug":"theme/none"} /-->' ) );
		$html = $this->open();
		$this->assertCount( 1, self::result( $this->send( $html, array( 'theme/"whole" & <b>' ) ) )['created'] );
		$page = self::pages()[0];
		$this->assertStringContainsString( '<p>Text \\ "text"</p>', $page->post_content );
		$this->assertStringNotContainsString( 'theme/part"} /-->', $page->post_content );
		$this->assertStringContainsString( '<!-- wp:pattern {"slug":"theme/none"} /-->', $page->post_content, 'What nobody knows stays, as in WordPress.' );
		$this->assertSame( 'theme/"whole" & <b>', get_post_meta( $page->ID, Suggestions::MARK, true ) );
		$this->assertCount( 1, self::result( $this->send( $this->open(), array( 'theme/"whole" & <b>' ) ) )['created'] ?? array(), 'The form names the page also for a name with such characters.' );
	}

	/**
	 * WordPress writes a list in place of an empty object if it writes blocks anew. So that is done only where it has to be.
	 */
	public function test_a_pattern_without_others_stays_as_it_is(): void {
		$text = '<!-- wp:paragraph {"style":{}} --><p>Text</p><!-- /wp:paragraph -->';
		$this->assertSame( $text, ( new Suggestion( 'theme/plain', 'Plain', '', $text ) )->blocks() );
	}

	/**
	 * Registers a pattern of a theme until the end of the test.
	 *
	 * @param string               $name         Name.
	 * @param array<string, mixed> $values       What is not as usual.
	 * @param bool                 $is_suggested Whether it is for the pages of a department.
	 */
	private function pattern( string $name, array $values, bool $is_suggested = true ): void {
		$usual = $is_suggested ? array( 'categories' => array( Page_Set::Department->category() ), 'blockTypes' => array( 'core/post-content' ) ) : array(); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		register_block_pattern( $name, $values + $usual + array( 'title' => 'Of a theme', 'content' => '<!-- wp:paragraph --><p>Text</p><!-- /wp:paragraph -->' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->patterns[] = $name;
	}

	public function test_an_area_without_suggestions_says_so(): void {
		foreach ( Suggestions::of( Page_Set::Department ) as $suggestion ) {
			unregister_block_pattern( $suggestion->key );
		}
		$html = $this->open();
		Suggestions::add();
		$this->assertStringContainsString( 'No pages are suggested for this area.', $html );
		$this->assertStringNotContainsString( 'Create Drafts', $html );
	}

	/**
	 * Whoever may write for a department at some of its locations only has to say for which.
	 */
	public function test_a_department_at_some_locations_needs_one_of_them(): void {
		$berlin = Locations::add( array(), array( 'post_title' => 'Berlin' ) );
		wp_set_current_user( Grants::person( 'editor', Scope::team( $this->sales, $this->hamburg ) ) );
		Grants::add( get_current_user_id(), 'editor', Scope::team( $this->sales, $berlin ) );
		$html = $this->open( array( 'area' => "department-$this->sales" ) );
		$this->assertSame( array( 'error' => 'Choose a location of the department as well. You are not allowed to create info pages for all of them.' ), self::messages( $html ) );
		$this->assertStringContainsString( "<option value=\"department-$this->sales\" selected='selected'>", $html );
		$this->assertStringContainsString( '>Berlin</option>', $html );
		$this->assertSame( array( 'error' => 'You are not allowed to create info pages for this area.' ), self::messages( $this->open( array( 'area' => "department-$this->it" ) ) ), 'One of others.' );
		$this->assertStringContainsString( 'Create Drafts', $this->open( array( 'area' => "department-$this->sales", 'place' => (string) $berlin ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.

		// Both lists have what somebody chose, but not together. A location is chosen already.
		$refused = array( 'error' => 'You are not allowed to create info pages for this area.' );
		wp_set_current_user( Grants::person( 'editor', Scope::team( $this->sales, $this->hamburg ) ) );
		Grants::add( get_current_user_id(), 'editor', Scope::team( $this->it, $berlin ) );
		$html = $this->open( array( 'area' => "department-$this->sales", 'place' => (string) $berlin ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
		$this->assertStringContainsString( '>Berlin</option>', $html );
		$this->assertSame( $refused, self::messages( $html ) );

		// Without a location there is nothing to choose there, and nobody is asked to.
		wp_set_current_user( $this->head );
		$this->assertStringContainsString( 'name="place"', $this->open() );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => 'draft' ), array( 'post_type' => Location_Type::NAME ) );
		wp_cache_flush();
		$html = $this->open();
		$this->assertStringContainsString( 'Create Drafts', $html );
		$this->assertStringNotContainsString( 'name="place"', $html );
		wp_set_current_user( Grants::person( 'editor', Scope::team( $this->sales, $this->hamburg ) ) );
		$html = $this->open( array( 'area' => "department-$this->sales" ) );
		$this->assertStringNotContainsString( 'name="place"', $html );
		$this->assertSame( $refused, self::messages( $html ) );
	}

	/**
	 * Whoever writes for the area need not be allowed to edit what others write. They get the page itself, or only its title as long as it has no address to be read at.
	 */
	public function test_a_page_somebody_may_not_edit_leads_to_the_page_itself(): void {
		$area    = "department-$this->sales";
		$page    = Info_Pages::add( $area, array( $area ), array( 'post_title' => 'Overview' ) );
		$private = Info_Pages::add( $area, array( $area ), array( 'post_title' => 'Tasks', 'post_status' => 'private' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.

		Info_Pages::add( $area, array( $area ), array( 'post_title' => 'Instructions', 'post_status' => 'pending' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$refuse = static fn ( array $caps, string $cap ): array => 'edit_post' === $cap ? array( 'do_not_allow' ) : $caps;
		add_filter( 'map_meta_cap', $refuse, 10, 2 );
		$html   = $this->open();
		remove_filter( 'map_meta_cap', $refuse, 10 );
		foreach ( array( 'Overview' => $page, 'Tasks (Private)' => $private ) as $title => $id ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertStringContainsString( sprintf( 'Already there: <a href="%1$s">%2$s</a>', esc_url( get_permalink( $id ) ), $title ), $html );
		}
		$this->assertStringContainsString( 'Already there: Instructions (Pending)</p>', $html );
	}

	/**
	 * If the areas cannot be read, nobody is told that they have none.
	 */
	public function test_areas_that_cannot_be_read_are_said(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		Access::forget();
		$html = $this->open();
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		Access::forget();
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( array( 'error' ), array_keys( self::messages( $html ) ) );
		$this->assertStringNotContainsString( '<form', $html );
	}

	/**
	 * WordPress takes what a message was made of out of the address, or it would come back when the page is loaded again.
	 */
	public function test_the_address_loses_what_a_message_was_made_of(): void {
		$this->open();
		$this->assertSame( array(), array_diff( array( 'created', 'skipped' ), wp_removable_query_args() ) );
		$_GET['page'] = 'another-screen';
		$this->assertNotContains( 'created', wp_removable_query_args(), 'Other plugins may use the name for something else.' );
	}

	/**
	 * What stands in the address can have been written by anybody, and the name of an area by somebody else.
	 */
	public function test_a_message_is_only_what_it_says(): void {
		$berlin = Locations::add( array(), array( 'post_title' => 'Berlin' ) );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_title' => 'Berlin <a href="https://example.org">here</a>' ), array( 'ID' => $berlin ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One row.
		clean_post_cache( $berlin );
		$page = Info_Pages::add( "location-$berlin", array( 'organization' ), array( 'post_title' => 'Overview' ) );
		wp_set_current_user( Grants::administrator() );
		$asked = array( 'area' => "location-$berlin", 'created' => (string) $page, 'skipped' => (string) $page ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
		$html  = $this->open( $asked );
		$this->assertSame( array( 'success', 'warning' ), array_keys( self::messages( $html ) ) );
		$this->assertSame( 2, substr_count( $html, 'is-dismissible' ) );
		$this->assertStringNotContainsString( '<a href="https://example.org">', $html );
		$this->assertStringNotContainsString( '&action=edit', $html, 'Each address in a link is escaped.' );

		// Without the right for the area nothing was made there, whatever the address says.
		wp_set_current_user( $this->head );
		$this->assertTrue( current_user_can( 'read_post', $page ) );
		$html = $this->open( $asked );
		$this->assertSame( array( 'error' => 'You are not allowed to create info pages for this area.' ), self::messages( $html ) );
		$this->assertStringNotContainsString( 'is-dismissible', $html );
	}

	public function test_nothing_chosen_or_something_else_sent_is_said(): void {
		$this->assertSame( array( 'error' => 'Select at least one page.' ), self::messages( $this->send( $this->open(), array() ) ) );
		foreach ( array( array(), array( 'chosen' => array() ), array( 'chosen' => 'intrapress/page-tasks' ), array( 'chosen' => array( array( 'intrapress/page-tasks' ) ) ) ) as $form ) {
			$this->assertSame( array( 'error' => 'Select at least one page.' ), self::messages( $this->open( array(), $form ) ) );
		}
		foreach ( array( 'x', array( 'x' ), array( '12' ), array( '' ), array( array() ) ) as $known ) {
			$this->assertSame( array( 'created' => array( 'Tasks' ) ), self::result( $this->open( array(), array( 'chosen' => array( self::TASKS ), 'known' => $known ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One form.
			wp_delete_post( self::pages()[0]->ID, true );
		}
		$this->assertSame( array(), self::titles() );
		$this->assertSame( array(), self::messages( $this->open( array( 'created' => 'x', 'skipped' => '' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
	}

	public function test_an_address_that_makes_no_sense_leads_to_the_choice(): void {
		wp_set_current_user( Grants::administrator() );
		$refused = array( 'error' => 'You are not allowed to create info pages for this area.' );
		foreach ( array( str_repeat( 'x', 70000 ), 'location-' . str_repeat( '9', 5000 ), 'department--1', 'location-0', 'committee-4', '%' ) as $area ) {
			$html = $this->open( array( 'area' => $area ) );
			$this->assertSame( $refused, self::messages( $html ), substr( $area, 0, 20 ) );
			$this->assertStringContainsString( '— Select —', $html );
			$this->assertStringNotContainsString( 'method="post"', $html );
		}
		// It is no text at all, so nothing was asked for.
		foreach ( array( array( 'organization' ), '', '<b>', "\xff" ) as $area ) {
			$this->assertSame( array(), self::messages( $this->open( array( 'area' => $area ) ) ) );
		}
		foreach ( array( array( 'x' ), str_repeat( '9', 5000 ), "\xff", '-1' ) as $value ) {
			$this->assertIsString( $this->open( array( 'area' => "department-$this->sales", 'place' => $value, 'created' => $value, 'skipped' => $value ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
		}
	}

	public function test_departments_and_locations_link_to_their_pages(): void {
		$old = Departments::add( 'Old', $this->sales );
		update_term_meta( $old, Archive::KEY, '1' );
		$position = Departments::add_position();
		$rows     = fn (): array => array_map(
			static fn ( int $id ): bool => str_contains( Departments_Screen::row_actions( array(), get_term( $id ) )['intrapress_pages'] ?? '', 'area=department-' . $id . '"' ),
			array( 'sales' => $this->sales, 'it' => $this->it, 'old' => $old, 'position' => $position ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		);
		$place    = fn (): bool => str_contains( Locations_Screen::row_actions( array(), get_post( $this->hamburg ) )['intrapress_pages'] ?? '', "area=location-$this->hamburg\"" );
		$this->assertSame( array( 'sales' => true, 'it' => false, 'old' => false, 'position' => false ), $rows() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertFalse( $place() );
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( array( 'sales' => true, 'it' => true, 'old' => false, 'position' => false ), $rows() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertTrue( $place() );
		$this->assertArrayNotHasKey( 'intrapress_pages', Locations_Screen::row_actions( array(), self::factory()->post->create_and_get() ) );
		$this->assertStringContainsString( 'aria-label="Suggested info pages for “Sales”"', Suggested_Info_Pages_Screen::link( Scope::department( $this->sales ), 'Sales' ) );
		wp_trash_post( $this->hamburg );
		$this->assertFalse( $place(), 'In the Trash.' );
		wp_untrash_post( $this->hamburg );
		wp_set_current_user( Grants::person() );
		$this->assertFalse( $place() );

		// Whoever comes by an old link is told why.
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( array( 'error' => 'The department is archived, so no new content can be written in its name.' ), self::messages( $this->open( array( 'area' => "department-$old" ) ) ) );
	}

	/**
	 * Whoever manages the network need not be a member of the site. Then nobody is responsible, and the screen must not say otherwise.
	 *
	 * @group ms-required
	 */
	public function test_somebody_from_outside_is_told_that_nobody_is_responsible(): void {
		$super = Grants::administrator();
		remove_user_from_blog( $super, get_current_blog_id() );
		grant_super_admin( $super );
		wp_set_current_user( $super );
		$area = array( 'area' => "department-$this->sales" );
		$html = $this->open( $area );
		$this->assertStringContainsString( 'It has no responsible person, since you do not belong to this site.', $html );
		$this->assertCount( 1, self::result( $this->open( $area, self::fields( $html, array( self::TASKS ) ) ) )['created'] );
		$this->assertSame( 0, Details::of( self::pages()[0]->ID )->responsible );
	}

	/**
	 * The lists have a link in each row, so it must not cost a query.
	 */
	public function test_the_links_in_a_list_need_no_query_of_their_own(): void {
		wp_set_current_user( Grants::administrator() );
		$count = static function (): array {
			$terms = get_terms( array( 'taxonomy' => \IntraPress\Organization\Departments::NAME, 'hide_empty' => false ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$posts = get_posts( array( 'post_type' => Location_Type::NAME, 'numberposts' => -1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			foreach ( $terms as $term ) {
				Suggested_Info_Pages_Screen::link( Scope::department( $term->term_id ), $term->name );
			}
			foreach ( $posts as $post ) {
				Suggested_Info_Pages_Screen::link( Scope::location( $post->ID ), $post->post_title );
			}
			return array( count( $terms ), count( $posts ) );
		};
		$few   = Query_Count::of( $count );
		for ( $i = 0; $i < 5; $i++ ) {
			Departments::add( "Department $i" );
			Locations::add();
		}
		$this->assertSame( array(), Query_Count::grown( $few, Query_Count::of( $count ) ) );
	}
}
