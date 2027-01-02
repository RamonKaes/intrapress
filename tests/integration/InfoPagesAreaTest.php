<?php
/**
 * Tests for the lists of the areas with info pages.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Senders;
use IntraPress\Info_Pages\Area_Page;
use IntraPress\Info_Pages\Page_Areas;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Options;
use IntraPress\Organization\Archive;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Query_Count;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_REST_Response;
use WP_UnitTestCase;

/**
 * Holds that each area has a list of its pages, and that nobody can tell an area with hidden pages from one that does not exist.
 *
 * @covers \IntraPress\Info_Pages\Area_Page
 * @covers \IntraPress\Info_Pages\Branches
 * @covers \IntraPress\Info_Pages\Page_Areas
 * @covers \IntraPress\REST\Info_Page_Areas_Controller
 * @covers \IntraPress\REST\Info_Pages_Controller
 */
final class InfoPagesAreaTest extends WP_UnitTestCase {

	/**
	 * Keys of areas by name.
	 *
	 * @var array<string, string>
	 */
	private array $keys;

	public function set_up(): void {
		parent::set_up();
		$this->keys = array(
			'sales'   => 'department-' . Departments::add( 'Sales' ),
			'it'      => 'department-' . Departments::add( 'IT' ),
			'hamburg' => 'location-' . Locations::add( array(), array( 'post_title' => 'Hamburg' ) ),
		);

		$this->keys['team'] = "{$this->keys['it']}-{$this->keys['hamburg']}";
		$this->use_addresses( '/%postname%/' );
		// The rule for the whole organization is for those who have an assignment.
		$reader = self::factory()->user->create();
		Assignments::add( $reader, array( 'location' => (int) substr( $this->keys['hamburg'], strlen( 'location-' ) ) ) );
		wp_set_current_user( $reader );
	}

	public function tear_down(): void {
		$GLOBALS['wp_rest_server'] = null;
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Registers the type and its addresses, as at the beginning of a request.
	 *
	 * @param string $structure Form of the addresses, empty for plain ones.
	 */
	private function use_addresses( string $structure ): void {
		// What an earlier registration in this process has left behind. A request begins without it.
		$GLOBALS['wp_rewrite']->extra_rules_top    = array();
		$GLOBALS['wp_rewrite']->extra_permastructs = array();
		$this->set_permalink_structure( $structure );
		create_initial_taxonomies();
		Post_Type::register_type();
		Area_Page::add_address();
		flush_rewrite_rules( false );
	}

	/**
	 * Adds a page.
	 *
	 * @param string               $area  Name of the area, or a key.
	 * @param string               $title Title.
	 * @param bool                 $shown Whether it is meant for the reader.
	 * @param array<string, mixed> $post  Data of the post.
	 * @return int ID.
	 */
	private function page( string $area, string $title, bool $shown = true, array $post = array() ): int {
		return Info_Pages::add( $this->keys[ $area ] ?? $area, array( $shown ? 'organization' : $this->keys['it'] ), $post + array( 'post_title' => $title ) );
	}

	/**
	 * Opens an address and returns everything of the answer that could tell something.
	 *
	 * @param string $address Address.
	 * @return array<string, mixed>
	 */
	private function open( string $address ): array {
		$sent    = array();
		$status  = static function ( mixed $header, mixed $code ) use ( &$sent ): string {
			$sent[] = $code;

			return (string) $header;
		};
		$headers = static function ( mixed $headers ) use ( &$sent ): mixed {
			$sent[] = $headers;

			return $headers;
		};
		add_filter( 'status_header', $status, 10, 2 );
		add_filter( 'nocache_headers', $headers );
		$this->go_to( $address );
		remove_filter( 'nocache_headers', $headers );
		remove_filter( 'status_header', $status );
		$query = $GLOBALS['wp_query'];
		$shown = array( 'class' => get_body_class() );
		ob_start();
		wp_head();
		// Scripts and styles are printed once in a process.
		preg_match_all( '~<(?:title>|meta |link (?!rel=.stylesheet))[^\n]*~', (string) ob_get_clean(), $lines );
		$shown['head'] = $lines[0];

		return $shown + array(
			'sent'        => $sent,
			'is_404'      => is_404(),
			'titles'      => array_map( static fn ( WP_Post $post ): string => $post->post_title, $query->posts ),
			'numbers'     => array( $query->post_count, $query->found_posts, $query->max_num_pages ),
			'document'    => wp_get_document_title(),
			'archive'     => is_archive() ? get_the_archive_title() : null,
			'description' => get_the_archive_description(),
			'canonical'   => redirect_canonical( $address, false ),
		);
	}

	/**
	 * Returns what WordPress sends so that no cache keeps an answer, as the filter gets it.
	 *
	 * @return array<string, mixed>
	 */
	private static function not_cached(): array {
		return array_diff_key( wp_get_nocache_headers(), array( 'Last-Modified' => false ) );
	}

	/**
	 * Returns the forms of addresses, and how the list of an area is found with each of them.
	 *
	 * @return array<string, array{string, callable(string): string}>
	 */
	public static function forms(): array {
		return array(
			'pretty'          => array( '/%postname%/', static fn ( string $key ): string => "/info/$key/" ),
			'without a slash' => array( '/%postname%', static fn ( string $key ): string => "/info/$key" ),
			'with a front'    => array( '/blog/%postname%/', static fn ( string $key ): string => "/info/$key/" ),
			'with index.php'  => array( '/index.php/%year%/%postname%/', static fn ( string $key ): string => "/index.php/info/$key/" ),
			'plain'           => array( '', static fn ( string $key ): string => "/?post_type=intrapress_page&intrapress_area=$key" ),
		);
	}

	/**
	 * The pages stand in the order of the navigation, and the area is named in each title.
	 *
	 * @dataProvider forms
	 *
	 * @param string                   $structure Form of the addresses.
	 * @param callable(string): string $address   Makes the address from a key.
	 */
	public function test_an_area_has_a_list_of_its_pages( string $structure, callable $address ): void {
		$this->use_addresses( $structure );
		$first  = $this->page( 'hamburg', 'B', true, array( 'menu_order' => 1 ) );
		$hidden = $this->page( 'hamburg', 'B 1', false, array( 'post_parent' => $first ) );
		$this->page( 'hamburg', 'B 1 a', true, array( 'post_parent' => $hidden ) );
		$this->page( 'hamburg', 'C', true, array( 'menu_order' => 2 ) );
		$this->page( 'hamburg', 'A', true, array( 'menu_order' => 3 ) );
		$this->page( 'hamburg', 'B 2', true, array( 'post_parent' => $first ) );
		$this->page( 'hamburg', 'Draft', true, array( 'post_status' => 'draft' ) );
		$this->page( 'sales', 'Of sales' );
		$link = Area_Page::link( $this->keys['hamburg'] );
		$this->assertSame( home_url( $address( $this->keys['hamburg'] ) ), $link );
		update_option( 'posts_per_page', 3 );
		$shown = $this->open( $link );
		// To whoever is logged in WordPress sends each page with the headers against caches.
		$this->assertSame( array( array( 200, self::not_cached() ), false, array( 'B', 'B 1 a', 'B 2' ), array( 3, 5, 2 ) ), array( $shown['sent'], $shown['is_404'], $shown['titles'], $shown['numbers'] ) );
		$this->assertSame( array( 'Info Pages: Hamburg &#8211; ' . get_bloginfo( 'name' ), 'Info Pages: <span>Hamburg</span>', null ), array( $shown['document'], $shown['archive'], $shown['canonical'] ) );
		$next = get_pagenum_link( 2, false );
		$this->assertSame( array( 'C', 'A' ), $this->open( $next )['titles'], $next );
		$this->assertSame( array( array( 404, self::not_cached() ), true ), array_values( array_intersect_key( $this->open( get_pagenum_link( 3, false ) ), array_flip( array( 'sent', 'is_404' ) ) ) ) );
		wp_set_current_user( 1 );
		$this->assertSame( array( 'B', 'B 1', 'B 1 a' ), $this->open( $link )['titles'], 'No draft for whoever may edit it.' );
	}

	/**
	 * Status, headers, title, text, classes and numbers are the same. Only the address itself differs.
	 *
	 * @dataProvider forms
	 *
	 * @param string                   $structure Form of the addresses.
	 * @param callable(string): string $address   Makes the address from a key.
	 */
	public function test_an_area_without_a_page_for_somebody_is_not_there( string $structure, callable $address ): void {
		$this->use_addresses( $structure );
		$hidden = $this->page( 'it', 'Hidden', false );
		$this->page( 'hamburg', 'Draft', true, array( 'post_status' => 'draft' ) );
		$this->page( 'organization', 'Scheduled', true, array( 'post_status' => 'future', 'post_date' => '2040-01-01 00:00:00' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->page( 'human_resources', 'Trash', true, array( 'post_status' => 'trash' ) );
		wp_set_object_terms( $this->page( 'sales', 'Two areas' ), $this->keys['it'], Senders::TAXONOMY, true );
		$missing = $this->open( home_url( $address( 'location-999999' ) ) );
		$this->assertSame( array( true, array(), array( 0, 0, 0 ), null ), array( $missing['is_404'], $missing['titles'], $missing['numbers'], $missing['archive'] ) );
		$this->assertSame( array( 404, self::not_cached() ), $missing['sent'] );
		$this->assertContains( 'error404', $missing['class'] );
		foreach ( array( $this->keys['it'], $this->keys['hamburg'], $this->keys['team'], $this->keys['sales'], 'organization', 'human_resources', 'department-999999', 'committee-3', 'location-99999999999999999999' ) as $key ) {
			$this->assertSame( $missing, $this->open( home_url( $address( $key ) ) ), $key );
		}
		// WordPress answers the same for an info page that is missing, and `Visibility` for one that is hidden.
		foreach ( array( 999999, $hidden ) as $page ) {
			$this->assertSame( $missing, $this->open( home_url( '' === $structure ? "/?post_type=intrapress_page&p=$page" : $address( (string) $page ) ) ), (string) $page );
		}
		$second = static fn ( string $key ): string => home_url( $address( $key ) ) . ( '' === $structure ? '&paged=2' : ( str_ends_with( $structure, '/' ) ? 'page/2/' : '/page/2' ) );
		foreach ( array( 'location-999999', $this->keys['it'], $this->keys['hamburg'], $this->keys['sales'] ) as $key ) {
			$this->assertSame( $missing, $this->open( $second( $key ) ), $second( $key ) );
		}
		// Without a login no area is there. The headers against caches cannot be seen here: WordPress sends them only as long as nothing is printed.
		$this->page( 'hamburg', 'For all' );
		wp_set_current_user( 0 );
		$missing = $this->open( home_url( '' === $structure ? '/?post_type=intrapress_page&p=999999' : $address( '999999' ) ) );
		$this->assertSame( array( 404 ), $missing['sent'] );
		foreach ( array( 'location-999999', $this->keys['it'], $this->keys['hamburg'] ) as $key ) {
			$this->assertSame( $missing, $this->open( home_url( $address( $key ) ) ), $key );
		}
	}

	/**
	 * Contents keep an area that is archived, and the plugin deletes none that has contents. A program that writes into the tables can.
	 */
	public function test_an_archived_area_and_a_deleted_one_are_areas_as_any_other(): void {
		$gone = Departments::add( 'Gone' );
		$left = Departments::add( 'Gone as well' );
		$shut = Departments::add( 'Closed' );
		$this->page( 'it', 'Hidden', false );
		$this->page( "department-$gone", 'Hidden as well', false );
		$this->page( "department-$left", 'Left behind' );
		$this->page( "department-$shut", 'Closed page' );
		$this->page( 'hamburg', 'Page at a closed place' );
		foreach ( array( $shut, (int) substr( $this->keys['it'], strlen( 'department-' ) ) ) as $department ) {
			update_term_meta( $department, Archive::KEY, '1' );
		}
		wp_update_post( array( 'ID' => (int) substr( $this->keys['hamburg'], strlen( 'location-' ) ), 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		foreach ( array( $gone, $left ) as $department ) {
			$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->terms, array( 'term_id' => $department ) );
			$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->term_taxonomy, array( 'term_id' => $department ) );
		}
		wp_cache_flush();
		$missing = $this->open( home_url( '/info/department-999999/' ) );
		$this->assertTrue( $missing['is_404'] );
		foreach ( array( $this->keys['it'], "department-$gone" ) as $key ) {
			$this->assertSame( $missing, $this->open( home_url( "/info/$key/" ) ), $key );
			$this->assertSame( '', do_blocks( "<!-- wp:intrapress/info-pages {\"area\":\"$key\"} /-->" ) );
		}
		$this->assertSame( array( "department-$shut", "department-$left", $this->keys['hamburg'] ), array_keys( Page_Areas::names() ) );
		$this->assertSame( array( 'Closed page' ), $this->open( home_url( "/info/department-$shut/" ) )['titles'] );
		$shown = $this->open( home_url( "/info/department-$left/" ) );
		$this->assertSame( array( array( 'Left behind' ), "Info Pages: <span>Deleted department (ID $left)</span>" ), array( $shown['titles'], $shown['archive'] ) );
	}

	/**
	 * Nobody can write something else into the address and get a list that says more.
	 */
	public function test_the_address_takes_a_known_key_only(): void {
		$this->page( 'hamburg', 'Hamburg page' );
		$this->page( 'organization', 'For all' );
		$plain = static fn ( string $rest ): string => home_url( "/?post_type=intrapress_page$rest" );
		foreach ( array( 'x', 'LOCATION-3', '0', "{$this->keys['hamburg']} ", "0{$this->keys['hamburg']}" ) as $key ) {
			$this->assertTrue( $this->open( $plain( '&intrapress_area=' . rawurlencode( $key ) ) )['is_404'], $key );
		}
		$this->assertTrue( $this->open( $plain( "&intrapress_area[]={$this->keys['hamburg']}" ) )['is_404'] );
		$this->assertSame( array( 'Hamburg page' ), $this->open( home_url( "/info/?intrapress_area={$this->keys['hamburg']}" ) )['titles'] );
		$this->assertCount( 2, $this->open( $plain( '&intrapress_area=' ) )['titles'], 'No area is no area.' );
		// For other lists it means nothing.
		self::factory()->post->create( array( 'post_title' => 'Post' ) );
		$this->assertSame( array( 'Post' ), $this->open( home_url( '/?intrapress_area=location-999999' ) )['titles'] );
		$this->assertSame( array( 'Hamburg page' ), $this->open( $plain( "&intrapress_area={$this->keys['hamburg']}&orderby=title&order=desc" ) )['titles'] );
		// A search in an area finds nothing without saying that the area is not there.
		$this->assertSame( array( false, array() ), array_values( array_intersect_key( $this->open( $plain( "&intrapress_area={$this->keys['hamburg']}&s=nothing" ) ), array_flip( array( 'is_404', 'titles' ) ) ) ) );
		$this->assertSame( array( 'Hamburg page' ), $this->open( $plain( "&intrapress_area={$this->keys['hamburg']}&s=page" ) )['titles'] );
	}

	/**
	 * WordPress shows a search in an archive as a search, with that template and that title.
	 */
	public function test_a_search_in_an_area_is_a_search(): void {
		$this->page( 'hamburg', 'One page' );
		$this->page( 'sales', 'Another page' );
		$shown = $this->open( add_query_arg( 's', 'page', Area_Page::link( $this->keys['hamburg'] ) ) );
		$this->assertSame( array( 'One page' ), $shown['titles'] );
		$this->assertStringStartsWith( 'Search Results for &#8220;page&#8221;', $shown['document'] );
		$this->assertStringNotContainsString( 'Hamburg', $shown['archive'] );
		$this->assertSame( '', do_blocks( '<!-- wp:intrapress/breadcrumbs /-->' ) );
	}

	/**
	 * Only the page somebody opens is limited, and not each list on it, nor one in the admin.
	 */
	public function test_other_lists_are_left_alone(): void {
		$this->page( 'hamburg', 'One' );
		$this->page( 'sales', 'Two' );
		$draft = $this->page( 'hamburg', 'Draft', true, array( 'post_status' => 'draft' ) );
		$this->open( Area_Page::link( $this->keys['hamburg'] ) );
		$list = array( 'post_type' => Post_Type::NAME, Area_Page::VARIABLE => $this->keys['hamburg'], 'orderby' => 'title', 'order' => 'ASC' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
		$this->assertSame( array( 'One', 'Two' ), wp_list_pluck( ( new WP_Query( $list ) )->posts, 'post_title' ) );
		wp_set_current_user( 1 );
		set_current_screen( 'edit-' . Post_Type::NAME );
		$GLOBALS['wp_query']->query( $list + array( 'post_status' => 'draft' ) );
		$this->assertSame( array( $draft ), wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
		$this->assertSame( 'title', $GLOBALS['wp_query']->get( 'orderby' ) );
		set_current_screen( 'front' );
	}

	/**
	 * The address is right also if the type has no pretty one, and if another plugin adds something to it.
	 */
	public function test_the_address_follows_that_of_the_archive(): void {
		$this->page( 'hamburg', 'Page' );
		$language = static fn ( string $link ): string => add_query_arg( 'lang', 'de', $link );
		add_filter( 'post_type_archive_link', $language );
		$this->assertSame( home_url( "/info/{$this->keys['hamburg']}/?lang=de" ), Area_Page::link( $this->keys['hamburg'] ) );
		$this->assertSame( array( 'Page' ), $this->open( Area_Page::link( $this->keys['hamburg'] ) )['titles'] );
		remove_filter( 'post_type_archive_link', $language );
		get_post_type_object( Post_Type::NAME )->rewrite = false;
		$this->assertSame( home_url( "/?post_type=intrapress_page&intrapress_area={$this->keys['hamburg']}" ), Area_Page::link( $this->keys['hamburg'] ) );
	}

	/**
	 * Names are written by people. The title of an archive is HTML.
	 */
	public function test_the_name_is_escaped_in_the_title(): void {
		wp_update_post( array( 'ID' => (int) substr( $this->keys['hamburg'], strlen( 'location-' ) ), 'post_title' => 'Hafen <i>1</i> & "Co"' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->page( 'hamburg', 'Page' );
		$shown = $this->open( Area_Page::link( $this->keys['hamburg'] ) );
		$this->assertSame( 'Info Pages: <span>Hafen &lt;i&gt;1&lt;/i&gt; &amp; &quot;Co&quot;</span>', $shown['archive'] );
		$this->assertStringNotContainsString( '<i>', $shown['document'] . implode( '', $shown['head'] ) );
	}

	/**
	 * Every key a page can have leads somewhere, and everything else below `info` is left to WordPress.
	 */
	public function test_the_addresses_fit_the_keys(): void {
		foreach ( array( Scope::organization(), Scope::human_resources(), Scope::location( 12 ), Scope::department( 7 ), Scope::team( 7, 12 ), Scope::committee( 3 ) ) as $area ) {
			$this->go_to( Area_Page::link( Senders::key( $area ) ) );
			$this->assertSame( Senders::key( $area ), get_query_var( Area_Page::VARIABLE ) );
		}
		$parent = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'info' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$child  = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'location-map', 'post_parent' => $parent ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		$this->go_to( home_url( '/info/location-map/' ) );
		$this->assertSame( $child, get_queried_object_id() );
		$page = $this->page( 'hamburg', 'Page' );
		$this->go_to( get_permalink( $page ) );
		$this->assertSame( $page, get_queried_object_id() );
	}

	/**
	 * The archive names the areas with a page for whoever reads, in the order in which people look for them.
	 */
	public function test_the_archive_names_the_areas(): void {
		$empty = $this->open( home_url( '/info/' ) );
		$this->assertSame( array( false, array() ), array( $empty['is_404'], $empty['titles'] ) );
		$this->assertStringNotContainsString( '<nav', $empty['description'] );
		$this->page( 'it', 'Hidden', false );
		$this->page( 'team', 'Draft', true, array( 'post_status' => 'draft' ) );
		$this->assertSame( $empty, $this->open( home_url( '/info/' ) ), 'Hidden pages change nothing.' );
		$this->page( 'sales', 'One' );
		$this->page( 'sales', 'Two' );
		$this->page( 'hamburg', 'Three' );
		$this->page( 'human_resources', 'Four' );
		$this->assertSame( array( 'human_resources', $this->keys['hamburg'], $this->keys['sales'] ), array_keys( Page_Areas::names() ) );
		$shown = $this->open( home_url( '/info/' ) );
		preg_match_all( '~<a href="([^"]+)">([^<]+)</a>~', $shown['description'], $links );
		$this->assertSame( array( Area_Page::link( 'human_resources' ) => 'Human Resources', Area_Page::link( $this->keys['hamburg'] ) => 'Hamburg', Area_Page::link( $this->keys['sales'] ) => 'Sales' ), array_combine( $links[1], $links[2] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertStringContainsString( get_post_type_object( Post_Type::NAME )->description, wp_strip_all_tags( $shown['description'] ) );
		$this->assertCount( 4, $shown['titles'] );
		$this->assertStringStartsWith( 'Info Pages &#8211; ', $shown['document'] );
		// Older themes do that before they ask for title and text, and WordPress takes the first page of the list for the current one then.
		$this->go_to( home_url( '/info/' ) );
		the_post();
		rewind_posts();
		$this->assertSame( $shown['description'], get_the_archive_description() );
		$this->assertStringEndsWith( '</ul></nav>', $shown['description'], 'WordPress makes paragraphs of the text and not of the list.' );
		foreach ( array_keys( array_flip( $links[1] ) ) as $address ) {
			$this->assertSame( '', $this->open( $address )['description'], 'The text is about all areas.' );
		}
	}

	/**
	 * Without the module there is no address, no variable and no link.
	 */
	public function test_the_addresses_go_with_the_module(): void {
		$this->page( 'hamburg', 'Page' );
		update_option( Options::MODULE_INFO_PAGES, '0' );
		$this->assertFalse( Module::Info_Pages->is_on() );
		$this->use_addresses( '/%postname%/' );
		$this->assertSame( '', Area_Page::link( $this->keys['hamburg'] ) );
		$this->assertSame( array(), preg_grep( '/intrapress_area|intrapress_page/', (array) get_option( 'rewrite_rules' ) ) );
		$this->go_to( home_url( "/info/{$this->keys['hamburg']}/" ) );
		$this->assertTrue( is_404() );
		$this->go_to( home_url( "/?post_type=intrapress_page&intrapress_area={$this->keys['hamburg']}" ) );
		$this->assertSame( '', get_query_var( Area_Page::VARIABLE ) );
		$this->assertSame( array(), $GLOBALS['wp_query']->posts );
		update_option( Options::MODULE_INFO_PAGES, '1' );
		$this->use_addresses( '/%postname%/' );
		$this->assertSame( array( 'Page' ), $this->open( Area_Page::link( $this->keys['hamburg'] ) )['titles'] );
	}

	/**
	 * Another plugin that answers itself is left alone, and a theme that wants no word in front of the title gets none.
	 */
	public function test_other_plugins_and_themes_have_their_say(): void {
		$this->page( 'hamburg', 'Page' );
		add_filter( 'pre_handle_404', '__return_true', 5 );
		$this->assertFalse( $this->open( Area_Page::link( $this->keys['it'] ) )['is_404'] );
		remove_filter( 'pre_handle_404', '__return_true', 5 );
		add_filter( 'get_the_archive_title_prefix', '__return_empty_string', 1 );
		$this->assertSame( 'Hamburg', $this->open( Area_Page::link( $this->keys['hamburg'] ) )['archive'] );
	}

	/**
	 * Asks the REST API.
	 *
	 * @param string               $route Route.
	 * @param array<string, mixed> $query Parameters.
	 * @return WP_REST_Response
	 */
	private static function ask( string $route, array $query = array() ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', "/intrapress/v1/$route" );
		$request->set_query_params( $query );

		return rest_do_request( $request );
	}

	public function test_the_rest_api_names_the_areas(): void {
		$this->page( 'it', 'Hidden', false );
		// A page with two areas is in the list of neither, so none of them is named for it.
		$two = $this->page( 'hamburg', 'Two areas' );
		wp_set_object_terms( $two, $this->keys['team'], Senders::TAXONOMY, true );
		$this->assertSame( array( 200, array() ), array( self::ask( 'info-page-areas' )->get_status(), self::ask( 'info-page-areas' )->get_data() ) );
		$this->page( 'sales', 'One' );
		$this->page( 'organization', 'Two' );
		$this->assertSame(
			array(
				array( 'key' => 'organization', 'name' => 'Organization', 'link' => home_url( '/info/organization/' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One area.
				array( 'key' => $this->keys['sales'], 'name' => 'Sales', 'link' => home_url( "/info/{$this->keys['sales']}/" ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One area.
			),
			self::ask( 'info-page-areas' )->get_data()
		);
		$this->assertSame( array( array( 'name' => 'Organization' ), array( 'name' => 'Sales' ) ), self::ask( 'info-page-areas', array( '_fields' => 'name' ) )->get_data() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertTrue( rest_validate_value_from_schema( self::ask( 'info-page-areas' )->get_data()[0], rest_get_server()->get_route_options( '/intrapress/v1/info-page-areas' )['schema']() ) );
		$this->page( 'human_resources', 'Draft', true, array( 'post_status' => 'draft' ) );
		wp_set_current_user( 1 );
		$this->assertSame( array( 'Organization', 'IT', 'Sales' ), array_column( self::ask( 'info-page-areas' )->get_data(), 'name' ), 'No area for a draft, also for whoever sees it.' );
		wp_set_current_user( 0 );
		$this->assertSame( 401, self::ask( 'info-page-areas' )->get_status() );
		update_option( Options::MODULE_INFO_PAGES, '0' );
		$GLOBALS['wp_rest_server'] = null;
		$this->assertSame( 404, self::ask( 'info-page-areas' )->get_status() );
	}

	/**
	 * The parameter of the list says the same for an area that is hidden, empty or missing, with its numbers.
	 */
	public function test_the_rest_api_limits_a_list_to_an_area(): void {
		$this->page( 'it', 'Hidden', false );
		$first = $this->page( 'hamburg', 'First' );
		$this->page( 'hamburg', 'Second', true, array( 'post_parent' => $first ) );
		$third = $this->page( 'sales', 'Third' );
		wp_set_object_terms( $this->page( 'sales', 'Two areas' ), $this->keys['hamburg'], Senders::TAXONOMY, true );
		$answer = static function ( array $query ): array {
			$answer = self::ask( 'info-pages', $query );

			return array( $answer->get_status(), array_column( array_column( $answer->get_data(), 'title' ), 'rendered' ), $answer->get_headers()['X-WP-Total'] ?? null, $answer->get_headers()['X-WP-TotalPages'] ?? null );
		};
		$list   = array( 'orderby' => 'title', 'order' => 'asc' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( 200, array( 'First', 'Second', 'Third', 'Two areas' ), 4, 1 ), $answer( $list ) );
		$this->assertSame( array( 200, array( 'First', 'Second' ), 2, 1 ), $answer( $list + array( 'area' => $this->keys['hamburg'] ) ) );
		$this->assertSame( array( 200, array( 'Second' ), 1, 1 ), $answer( $list + array( 'area' => $this->keys['hamburg'], 'parent' => array( $first ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		foreach ( array( $this->keys['it'], $this->keys['team'], 'location-999999', 'no area', 'committee-1' ) as $key ) {
			$this->assertSame( array( 200, array(), 0, 0 ), $answer( $list + array( 'area' => $key ) ), $key );
		}
		$this->assertSame( array( 200, array(), 0, 0 ), $answer( $list + array( 'area' => $this->keys['it'], 'include' => array( $first ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( 200, array(), 0, 0 ), $answer( $list + array( 'area' => 'no area', 'include' => array( $first ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( 400, self::ask( 'info-pages', array( 'area' => array( 'x' ) ) )->get_status() );
		// What another plugin asks for holds as well.
		register_taxonomy( 'test_topic', Post_Type::NAME );
		wp_set_object_terms( $first, 'Topic', 'test_topic' );
		wp_set_object_terms( $third, 'Topic', 'test_topic' );
		add_filter( 'rest_' . Post_Type::NAME . '_query', static fn ( array $query ): array => array( 'tax_query' => array( 'relation' => 'OR', array( 'taxonomy' => 'test_topic', 'field' => 'slug', 'terms' => 'topic' ) ) ) + $query ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB.SlowDBQuery -- One condition.
		$this->assertSame( array( 200, array( 'First', 'Third' ), 2, 1 ), $answer( $list ) );
		$this->assertSame( array( 200, array( 'First' ), 1, 1 ), $answer( $list + array( 'area' => $this->keys['hamburg'] ) ) );
		unregister_taxonomy( 'test_topic' );
	}

	/**
	 * Without an answer of the database nobody gets a list that says something wrong, and with the next one everything is there again.
	 */
	public function test_without_the_database_nothing_is_there(): void {
		$page   = $this->page( 'hamburg', 'Page' );
		$link   = Area_Page::link( $this->keys['hamburg'] );
		$block  = sprintf( '<!-- wp:intrapress/info-pages {"area":"%s"} /-->', $this->keys['hamburg'] );
		$before = array( $this->open( $link ), do_blocks( $block ) );
		$this->assertStringContainsString( '>Page</a>', $before[1] );
		$break = static fn ( string $query ): string => str_contains( $query, Post_Type::NAME ) ? 'SELECT NOTHING FROM' : $query;
		$quiet = $GLOBALS['wpdb']->suppress_errors();
		wp_cache_flush();
		add_filter( 'query', $break );
		$this->assertSame( array( true, '' ), array( $this->open( $link )['is_404'], do_blocks( $block ) ) );
		remove_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( $quiet );
		$this->assertSame( $before, array( $this->open( $link ), do_blocks( $block ) ) );
	}

	/**
	 * Areas are named by what people wrote, and read at once.
	 */
	public function test_the_names_of_the_areas_are_read_at_once(): void {
		$add = function ( int $from, int $to ): void {
			for ( $i = $from; $i < $to; $i++ ) {
				$this->page( 'department-' . Departments::add( "Team $i" ), "Page $i" );
				$this->page( 'location-' . Locations::add( array(), array( 'post_title' => "Place $i" ) ), "Page at $i" );
			}
		};
		$add( 0, 2 );
		$few = Query_Count::of( array( Page_Areas::class, 'names' ) );
		$add( 2, 9 );
		$this->assertSame( array(), Query_Count::grown( $few, Query_Count::of( array( Page_Areas::class, 'names' ) ) ) );
		$this->assertCount( 18, Page_Areas::names() );
		$this->assertSame( array( 'Place 0', 'Place 1', 'Place 2' ), array_slice( array_values( Page_Areas::names() ), 0, 3 ) );
	}
}
