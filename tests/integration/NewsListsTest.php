<?php
/**
 * Tests for the lists of news.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Content_List;
use IntraPress\Admin\News_List;
use IntraPress\News\Details;
use IntraPress\News\Field;
use IntraPress\News\Lists;
use IntraPress\News\Post_Type;
use IntraPress\News\Section;
use IntraPress\News\Sections;
use IntraPress\Options;
use IntraPress\Permissions\Scope;
use IntraPress\Rewrite_Rules;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\News;
use IntraPress\Tests\Support\Query_Count;
use WP_Post;
use WP_Query;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Holds what stands in a list of news and in which order, for readers and in the admin.
 *
 * @covers \IntraPress\Admin\Content_List
 * @covers \IntraPress\Admin\News_List
 * @covers \IntraPress\News\Lists
 */
final class NewsListsTest extends WP_UnitTestCase {

	/**
	 * IDs of items by a name.
	 *
	 * @var array<string, int>
	 */
	private array $items = array();

	public function set_up(): void {
		parent::set_up();
		Departments::restore_fields();
		Field::register_all();
		$this->set_permalink_structure( '/%postname%/' );
		Post_Type::register_type();
		Rewrite_Rules::renew();
		$soon = Details::moment( time() + DAY_IN_SECONDS );
		$past = Details::moment( time() - DAY_IN_SECONDS );
		// From the oldest to the newest.
		foreach ( array(
			'pinned'             => new Details( false, true ),
			'urgent and pinned'  => new Details( true, true, $soon ),
			'urgent'             => new Details( true, false, $soon ),
			'old'                => null,
			'pinned, soon over'  => new Details( false, true, $soon ),
			'pinned, over'       => new Details( false, true, $past ),
			'urgent, over'       => new Details( true, false, $past ),
			'urgent, no end'     => new Details( true ),
			'over'               => new Details( false, false, $past ),
			'new, for everybody' => null,
		) as $name => $details ) {
			$day                  = count( $this->items ) + 1;
			$this->items[ $name ] = News::add( post: array( 'post_title' => $name, 'post_date' => sprintf( '2024-%02d-01 12:00:00', $day ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
			// Past the check: an end that has passed is not stored when an item goes live.
			( $details ?? new Details() )->store( $this->items[ $name ] );
		}
		$reader = Grants::person();
		Assignments::add( $reader, array( 'department' => Departments::add( 'Purchasing' ) ) );
		wp_set_current_user( $reader );
	}

	public function tear_down(): void {
		delete_option( Options::MODULE_NEWS );
		unset( $_GET['intrapress_ended'], $GLOBALS['current_screen'] );
		$this->set_permalink_structure( '' );
		Post_Type::register_type();
		parent::tear_down();
	}

	/**
	 * Returns the names of items.
	 *
	 * @param array<mixed> $posts Posts, or their IDs.
	 * @return string[]
	 */
	private function names( array $posts ): array {
		return array_map( fn ( mixed $post ): string => (string) array_search( (int) ( is_object( $post ) ? $post->ID : $post ), $this->items, true ), $posts );
	}

	/**
	 * Holds what five checks of Plugin Check look for: files on pages that do not need them, their size, and scripts that block the page. It opens an item without a login, and nobody sees it then. Asked are the same addresses in the same way, and
	 * what the theme prints around the page as well.
	 */
	public function test_the_pages_of_the_site_load_no_files_of_the_plugin(): void {
		$addresses = array(
			home_url( '/' ),
			get_search_link( 'News' ),
			get_author_posts_url( (int) get_post( self::factory()->post->create() )->post_author ),
			get_permalink( self::factory()->post->create() ),
			get_permalink( self::factory()->post->create( array( 'post_type' => 'page' ) ) ),
			get_post_type_archive_link( Post_Type::NAME ),
			get_permalink( $this->items['old'] ),
		);
		foreach ( $addresses as $address ) {
			unset( $GLOBALS['wp_scripts'], $GLOBALS['wp_styles'] );
			$this->go_to( $address );
			$this->assertFalse( is_404(), $address );
			ob_start();
			wp_head();
			wp_footer();
			ob_end_clean();
			$loaded = array();
			// Also what is there only because something else needs it.
			foreach ( array( wp_scripts(), wp_styles() ) as $files ) {
				foreach ( $files->done as $handle ) {
					$loaded[] = $handle . ' ' . $files->registered[ $handle ]->src;
				}
			}
			$this->assertNotSame( array(), $loaded, 'WordPress has files of its own there.' );
			$this->assertSame( array(), preg_grep( '~intrapress|/plugins/~', $loaded ), $address );
		}
	}

	/**
	 * What a list for readers has, in its order.
	 */
	private const LISTED = array( 'urgent and pinned', 'urgent', 'pinned, soon over', 'pinned', 'new, for everybody', 'urgent, no end', 'old' );

	public function test_the_archive_has_urgent_items_first_then_pinned_ones_and_none_that_have_ended(): void {
		$this->go_to( get_post_type_archive_link( Post_Type::NAME ) );
		$this->assertTrue( is_post_type_archive( Post_Type::NAME ) );
		$this->assertSame( array( self::LISTED, 7 ), array( $this->names( $GLOBALS['wp_query']->posts ), $GLOBALS['wp_query']->found_posts ) );

		// Each item is on one page.
		update_option( 'posts_per_page', 3 );
		$found = array();
		foreach ( array( '', 'page/2/', 'page/3/' ) as $page ) {
			$this->go_to( get_post_type_archive_link( Post_Type::NAME ) . $page );
			array_push( $found, ...$this->names( $GLOBALS['wp_query']->posts ) );
		}
		$this->assertSame( self::LISTED, $found );
		$this->assertSame( 3, $GLOBALS['wp_query']->max_num_pages );

		// A month, and an author.
		$this->go_to( home_url( '/?post_type=' . Post_Type::NAME . '&m=202409' ) );
		$this->assertSame( array(), $GLOBALS['wp_query']->posts, 'It has only one that is over.' );
		$this->go_to( home_url( '/?post_type=' . Post_Type::NAME . '&m=202408' ) );
		$this->assertSame( array( 'urgent, no end' ), $this->names( $GLOBALS['wp_query']->posts ) );
	}

	/**
	 * Adds news with the same date, as if they had been scheduled for the same minute. They are newer than all others, and the two that stand in front were written first.
	 *
	 * @return array{front: list<int>, rest: list<int>} IDs in the order in which they were written, those in front as they stand there.
	 */
	private static function of_one_minute(): array {
		$add = static fn ( ?Details $details = null ): int => News::add( post: array( 'post_date' => '2025-01-01 08:00:00' ), details: $details );

		return array(
			'front' => array( $add( new Details( true, false, Details::moment( time() + DAY_IN_SECONDS ) ) ), $add( new Details( false, true ) ) ),
			'rest'  => array_map( static fn (): int => $add(), range( 1, 6 ) ),
		);
	}

	/**
	 * Has the database put rows that are equal to it in another order on every other page of a list. It may, and real ones do now and then, but nobody can tell when. So a list whose order leaves anything open is wrong here at once.
	 */
	private static function change_the_order_of_equal_rows(): void {
		add_filter(
			'query',
			static fn ( string $query ): string => (string) preg_replace_callback(
				'/(\S+)\.post_date (?:ASC|DESC)(?=\s+LIMIT (?:(\d+), )?(\d+))/',
				static fn ( array $found ): string => "$found[0], $found[1].ID " . ( 0 === intdiv( (int) $found[2], (int) $found[3] ) % 2 ? 'ASC' : 'DESC' ),
				$query
			)
		);
	}

	/**
	 * Each way to a list of news, with the order it is asked for.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function ways_to_a_list(): array {
		return array(
			'archive'                     => array( 'archive', 'desc' ),
			'archive, the oldest first'   => array( 'archive', 'asc' ),
			'block'                       => array( 'block', 'desc' ),
			'block, the oldest first'     => array( 'block', 'asc' ),
			'block of a section'          => array( 'section', 'desc' ),
			'REST API with a section'     => array( 'rest', 'desc' ),
			'REST API, the oldest first'  => array( 'rest', 'asc' ),
			'list of a plugin or a theme' => array( 'query', 'desc' ),
			'the same, the oldest first'  => array( 'query', 'asc' ),
		);
	}

	/**
	 * Each page is asked for on its own, as readers do it.
	 *
	 * @dataProvider ways_to_a_list
	 *
	 * @param string $way   Way.
	 * @param string $order Order.
	 */
	public function test_news_with_the_same_date_stand_on_one_page_each_in_a_fixed_order( string $way, string $order ): void {
		$of_one_minute = self::of_one_minute();
		$page          = match ( $way ) {
			'archive' => function ( int $page ) use ( $order ): array {
				$this->go_to( home_url( '/?post_type=' . Post_Type::NAME . "&paged=$page" . ( 'asc' === $order ? '&orderby=date&order=asc' : '' ) ) );
				return $GLOBALS['wp_query']->posts;
			},
			'query'   => static fn ( int $page ): array => ( new WP_Query( array( 'post_type' => Post_Type::NAME, 'posts_per_page' => 3, 'paged' => $page, 'order' => $order, Lists::VARIABLE => true ) ) )->posts, // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
			'rest'    => static function ( int $page ) use ( $order ): array {
				$request = new WP_REST_Request( 'GET', '/intrapress/v1/news' );
				$request->set_query_params( array( 'section' => Section::Organization->value, 'per_page' => 3, 'page' => $page, 'order' => $order ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One request.
				$answer = rest_do_request( $request );
				return $answer->is_error() ? array() : array_column( $answer->get_data(), 'id' );
			},
			default   => static function ( int $page ) use ( $order, $way ): array {
				$_GET['query-1-page'] = (string) $page;
				Sections::forget();
				$query = array( 'postType' => Post_Type::NAME, 'perPage' => 3, 'inherit' => false, 'orderBy' => 'date', 'order' => $order ) + ( 'section' === $way ? array( Sections::PARAMETER => Section::Organization->value ) : array() ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
				$html  = do_blocks( '<!-- wp:query ' . wp_json_encode( array( 'queryId' => 1, 'query' => $query ) ) . ' --><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --><!-- /wp:query -->' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
				unset( $_GET['query-1-page'] );
				preg_match_all( '~<li class="wp-block-post post-(\d+) ~', $html, $found );
				return $found[1];
			},
		};
		update_option( 'posts_per_page', 3 );
		self::change_the_order_of_equal_rows();
		$found = array();
		for ( $number = 1; $number < 10; $number++ ) {
			$posts = $page( $number );
			if ( array() === $posts ) {
				break;
			}
			array_push( $found, ...array_map( static fn ( mixed $post ): int => (int) ( is_object( $post ) ? $post->ID : $post ), $posts ) );
		}
		$all = array_merge( ...array_values( $of_one_minute ) );
		// Between them in front stand those of `set_up()`.
		$this->assertSame(
			'asc' === $order ? $all : array( ...$of_one_minute['front'], ...array_reverse( $of_one_minute['rest'] ) ),
			array_values( array_intersect( $found, $all ) )
		);
		$this->assertCount( count( self::LISTED ) + count( $all ), $found );
		$this->assertSame( array_unique( $found ), $found, 'None of the others stands on two pages either.' );
		$this->assertGreaterThan( 4, $number, 'The list has several pages.' );
	}

	/**
	 * Returns what WordPress tells the database about the order, without the items in front.
	 *
	 * @param callable $ask Asks for a list.
	 * @return string
	 */
	private static function order_of( callable $ask ): string {
		$statement = '';
		$keep      = static function ( string $request, WP_Query $query ) use ( &$statement ): string {
			$statement = Post_Type::NAME === $query->get( 'post_type' ) || array( Post_Type::NAME ) === $query->get( 'post_type' ) ? $request : $statement;
			return $request;
		};
		add_filter( 'posts_request', $keep, 10, 2 );
		$ask();
		remove_filter( 'posts_request', $keep );
		preg_match( '/ORDER BY (.*?)\s+LIMIT /s', $statement, $order );

		return str_replace( $GLOBALS['wpdb']->posts . '.', '', (string) preg_replace( '/\S+\.ID IN \( [-\d, ]+ \) DESC, /', '', $order[1] ?? '' ) );
	}

	/**
	 * The ID decides only where the date has the last word, and only in the lists of the plugin.
	 */
	public function test_an_order_that_somebody_has_chosen_stays_as_it_is(): void {
		$orders = array(
			'post_date DESC, ID DESC'                 => array(),
			'post_date ASC, ID ASC'                   => array( 'order' => 'asc' ),
			'post_title ASC, post_date DESC, ID DESC' => array( 'orderby' => array( 'title' => 'ASC', 'date' => 'DESC' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'post_title ASC'                          => array( 'orderby' => 'title', 'order' => 'asc' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'post_modified DESC'                      => array( 'orderby' => 'modified' ),
			'post_date DESC, ID ASC'                  => array( 'orderby' => array( 'date' => 'DESC', 'ID' => 'ASC' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'ID ASC, post_date DESC'                  => array( 'orderby' => array( 'ID' => 'ASC', 'date' => 'DESC' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'RAND()'                                  => array( 'orderby' => 'rand' ),
		);
		foreach ( $orders as $expected => $query ) {
			$this->assertSame( $expected, self::order_of( static fn () => new WP_Query( $query + array( 'post_type' => Post_Type::NAME, Lists::VARIABLE => true ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
		$this->assertSame( 'post_date DESC, ID DESC', self::order_of( fn () => $this->go_to( get_post_type_archive_link( Post_Type::NAME ) ) ) );

		// Another plugin has written the same, or its own, before the plugin comes.
		foreach ( array( 'post_date DESC, ID DESC', 'ID DESC, post_date DESC', 'menu_order ASC', 'post_date DESC, comment_count DESC' ) as $theirs ) {
			$change = static fn (): string => $GLOBALS['wpdb']->posts . '.' . str_replace( ', ', ', ' . $GLOBALS['wpdb']->posts . '.', $theirs );
			add_filter( 'posts_orderby', $change );
			$this->assertSame( $theirs, self::order_of( static fn () => new WP_Query( array( 'post_type' => Post_Type::NAME, Lists::VARIABLE => true ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			remove_filter( 'posts_orderby', $change );
		}

		// The lists of WordPress are as in WordPress.
		$this->assertSame( 'post_date DESC', self::order_of( static fn () => new WP_Query( array( 'post_type' => Post_Type::NAME ) ) ) );
		$this->assertSame( 'post_date DESC', self::order_of( static fn () => rest_do_request( new WP_REST_Request( 'GET', '/intrapress/v1/news' ) ) ) );
		wp_set_current_user( Grants::administrator() );
		$this->assertSame( 'post_date DESC', self::order_of( fn () => $this->admin_list() ) );
	}

	/**
	 * Before 6.9 WordPress goes from an item to the next other date, and past those with the same one. It never goes back in the list.
	 */
	public function test_previous_and_next_go_through_news_with_the_same_date_as_the_list_does(): void {
		$rest = array_reverse( self::of_one_minute()['rest'] );
		$list = array( ...$rest, ...array_values( array_intersect( array_reverse( $this->items ), array( $this->items['new, for everybody'], $this->items['urgent, no end'], $this->items['old'] ) ) ) );
		// Those in front stand at another place in the list than their date says.
		$only = static fn ( string $where ): string => $where . ' AND p.ID IN ( ' . implode( ', ', $list ) . ' )';
		$walk = static function ( int $post_id, callable $step ): array {
			$found = array();
			$post  = get_post( $post_id );
			while ( $post instanceof WP_Post && ! in_array( $post->ID, $found, true ) ) {
				$found[]         = $post->ID;
				$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- That of the loop.
				$post            = $step();
			}
			unset( $GLOBALS['post'] );
			return $found;
		};
		add_filter( 'get_previous_post_where', $only );
		add_filter( 'get_next_post_where', $only );
		self::change_the_order_of_equal_rows();
		$this->assertSame( $list, array_values( array_intersect( array_map( static fn ( mixed $post ): int => $post->ID, ( new WP_Query( array( 'post_type' => Post_Type::NAME, 'posts_per_page' => 50, Lists::VARIABLE => true ) ) )->posts ), $list ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One query.
		$down = $walk( $list[0], 'get_previous_post' );
		$up   = array_reverse( $walk( end( $list ), 'get_next_post' ) );
		if ( version_compare( get_bloginfo( 'version' ), '6.9', '>=' ) ) {
			$this->assertSame( array( $list, $list ), array( $down, $up ) );
			return;
		}
		$this->assertSame( array( 4, 4 ), array( count( $down ), count( $up ) ), 'One of each date.' );
		$this->assertSame( array( $down, $up ), array( array_values( array_intersect( $list, $down ) ), array_values( array_intersect( $list, $up ) ) ) );
	}

	public function test_what_has_ended_is_still_found_by_address_and_search(): void {
		$this->go_to( get_permalink( $this->items['over'] ) );
		$this->assertTrue( is_singular( Post_Type::NAME ) );
		$this->assertSame( array( 'over' ), $this->names( $GLOBALS['wp_query']->posts ) );
		foreach ( array( '/?s=over', '/?post_type=' . Post_Type::NAME . '&s=over&orderby=date' ) as $address ) {
			$this->go_to( home_url( $address ) );
			$this->assertSame( array( 'over', 'urgent, over', 'pinned, over', 'pinned, soon over' ), $this->names( $GLOBALS['wp_query']->posts ), $address );
		}
		// WordPress offers an order for the archive too, and it is that of whoever asked.
		$this->go_to( home_url( '/?post_type=' . Post_Type::NAME . '&orderby=date&order=asc' ) );
		$this->assertSame( array( 'pinned', 'urgent and pinned', 'urgent', 'old', 'pinned, soon over', 'urgent, no end', 'new, for everybody' ), $this->names( $GLOBALS['wp_query']->posts ) );
	}

	public function test_the_rest_api_and_other_queries_keep_the_order_of_wordpress(): void {
		$newest  = array_reverse( array_keys( $this->items ) );
		$request = new WP_REST_Request( 'GET', '/intrapress/v1/news' );
		$this->assertSame( $newest, $this->names( array_column( rest_do_request( $request )->get_data(), 'id' ) ) );
		$this->assertSame( $newest, $this->names( get_posts( array( 'post_type' => Post_Type::NAME, 'numberposts' => -1 ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( self::LISTED, $this->names( ( new WP_Query( array( 'post_type' => Post_Type::NAME, Lists::VARIABLE => true ) ) )->posts ), 'Whoever writes a list asks for it.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		// Nobody switches it on with an address.
		$this->go_to( home_url( '/?p=' . $this->items['over'] . '&post_type=' . Post_Type::NAME . '&' . Lists::VARIABLE . '=1' ) );
		$this->assertSame( array( 'over' ), $this->names( $GLOBALS['wp_query']->posts ) );
	}

	/**
	 * Returns the items a Query Loop shows.
	 *
	 * @param array<string, mixed> $query Settings of the block.
	 * @return string[]
	 */
	private function loop( array $query ): array {
		$html = do_blocks( '<!-- wp:query ' . wp_json_encode( array( 'queryId' => 1, 'query' => $query + array( 'postType' => Post_Type::NAME, 'perPage' => 20, 'inherit' => false ) ) ) . ' --><!-- wp:post-template --><!-- wp:post-title /--><!-- /wp:post-template --><!-- /wp:query -->' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		preg_match_all( '~<h2[^>]*>(.*?)</h2>~', $html, $found );

		return $found[1];
	}

	public function test_a_query_loop_shows_news_in_the_same_way(): void {
		self::factory()->post->create( array( 'post_title' => 'A post' ) );
		$this->assertSame( self::LISTED, $this->loop( array() ) );
		$this->assertSame( array( 'urgent, no end', 'old' ), $this->loop( array( 'offset' => 5 ) ) );
		$by_title = self::LISTED;
		sort( $by_title );
		$this->assertSame( $by_title, $this->loop( array( 'orderBy' => 'title', 'order' => 'asc' ) ), 'Another order is kept, but what has ended is gone.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array_reverse( $by_title ), $this->loop( array( 'orderBy' => 'title', 'order' => 'desc' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertContains( 'over', $this->loop( array( 'search' => 'over' ) ) );
		$this->assertSame( array( 'A post' ), $this->loop( array( 'postType' => 'post' ) ) );
	}

	public function test_neighbours_and_months_lead_to_nothing_that_has_ended(): void {
		$around = function ( string $name ): array {
			$GLOBALS['post'] = get_post( $this->items[ $name ] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- That of the loop.
			return $this->names( array_filter( array( get_previous_post(), get_next_post() ) ) );
		};
		$this->assertSame( array( 'pinned, soon over', 'new, for everybody' ), $around( 'urgent, no end' ) );
		$this->assertSame( array( 'urgent, no end', 'new, for everybody' ), $around( 'over' ) );

		$months = wp_get_archives( array( 'post_type' => Post_Type::NAME, 'echo' => false, 'format' => 'custom', 'after' => '|' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One call.
		preg_match_all( '~>(\w+) 2024~', $months, $found );
		$this->assertSame( array( 'October', 'August', 'May', 'April', 'March', 'February', 'January' ), $found[1] );
		unset( $GLOBALS['post'] );
	}

	/**
	 * An index stands right behind the table, and everybody who writes there does it before the plugin. An end is compared in a form that MariaDB asks for once, not for each item: 40 ms in place of 200 for 40,000 news.
	 */
	public function test_another_plugin_names_an_index(): void {
		add_filter( 'posts_clauses_request', static fn ( array $clauses ): array => array( 'join' => $clauses['join'] . ' FORCE INDEX (type_status_date)' ) + $clauses, 11 );
		$this->go_to( get_post_type_archive_link( Post_Type::NAME ) );
		$this->assertSame( self::LISTED, $this->names( $GLOBALS['wp_query']->posts ) );
		$this->assertMatchesRegularExpression( '/FORCE INDEX.*NOT IN.*passed.*term_relationships/s', $GLOBALS['wp_query']->request, 'MariaDB begins with the last join, and the audience leaves out more.' );
		$this->assertStringNotContainsString( 'EXISTS', Lists::has_not_ended( 'p' ) );
		wp_set_current_user( Grants::administrator() );
		$this->assertCount( 7, self::cells( $this->admin_list( array( 'intrapress_ended' => 'no' ) ), 'date' ) );
		$_GET['intrapress_ended'] = 'no';
		$this->assertTrue( is_admin() );
		$this->assertSame( array(), News_List::filter( array() ), 'Another plugin asks the hook without a query.' );
	}

	/**
	 * What another plugin adds to a list follows its rules as well.
	 */
	public function test_nothing_that_has_ended_comes_back_with_a_condition_of_another_plugin(): void {
		$ids = $GLOBALS['wpdb']->posts . '.ID IN ( ' . implode( ', ', $this->items ) . ' )';
		$add = static fn ( string $where ): string => "$where OR $ids";
		add_filter( 'posts_where', $add, 5 );
		add_filter( 'posts_where_paged', $add );
		$this->assertSame( self::LISTED, $this->listed() );
		remove_filter( 'posts_where_paged', $add );
		wp_set_current_user( Grants::administrator() );
		$ended = fn ( string $answer ): array => array_keys( self::cells( $this->admin_list( array( 'intrapress_ended' => $answer ) ), 'date' ) );
		$this->assertSame( array( 'over', 'urgent, over', 'pinned, over' ), $ended( 'yes' ) );
		$this->assertCount( 7, $ended( 'no' ) );

		add_filter( 'getarchives_where', $add, 5 );
		$this->assertStringNotContainsString( 'September', wp_get_archives( array( 'post_type' => Post_Type::NAME, 'echo' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		add_filter( 'get_next_post_where', fn ( string $where ): string => "$where OR p.ID = {$this->items['pinned, over']}", 5 );
		$GLOBALS['post'] = get_post( $this->items['pinned, soon over'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- That of the loop.
		$this->assertSame( array( 'urgent, no end' ), $this->names( array( get_next_post() ) ) );
		unset( $GLOBALS['post'] );
	}

	/**
	 * Returns a list without emptying the object cache before, as `go_to()` does.
	 *
	 * @return string[]
	 */
	private function listed(): array {
		return $this->names( ( new WP_Query( array( 'post_type' => Post_Type::NAME, Lists::VARIABLE => true ) ) )->posts ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
	}

	public function test_a_change_shows_at_once_and_an_end_at_its_minute(): void {
		$this->assertSame( self::LISTED, $this->listed() );
		delete_post_meta( $this->items['urgent and pinned'], Field::Urgent->key() );
		$this->assertSame( array( 'urgent', 'pinned, soon over', 'urgent and pinned', 'pinned' ), array_slice( $this->listed(), 0, 4 ) );
		update_post_meta( $this->items['urgent'], Field::End->key(), Details::moment( time() ) );
		$this->assertNotContains( 'urgent', $this->listed(), 'It ends at the beginning of the minute.' );
		$this->assertTrue( Details::of( $this->items['urgent'] )->is_over_at( time() ) );
	}

	public function test_a_list_without_an_answer_about_the_first_ones_is_in_the_order_of_the_date(): void {
		global $wpdb;
		$suppress = $wpdb->suppress_errors();
		$break    = static fn ( string $query ): string => str_contains( $query, 'AS mark' ) ? 'SELECT NOTHING FROM' : $query;
		add_filter( 'query', $break );
		$names    = $this->listed();
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
		$this->assertSame( array( 'new, for everybody', 'urgent, no end', 'pinned, soon over', 'old', 'urgent', 'urgent and pinned', 'pinned' ), $names );
		$this->assertSame( self::LISTED, $this->listed(), 'It is asked again.' );
	}

	public function test_private_items_are_in_no_list_unless_they_are_asked_for(): void {
		$reader = get_current_user_id();
		// Nobody is asked for a right.
		wp_set_current_user( 0 );
		wp_update_post(
			array(
				'ID'          => $this->items['old'],
				'post_status' => 'private',
				'post_author' => $reader,
			)
		);
		wp_set_current_user( $reader );
		$this->assertSame( 'private', get_post_status( $this->items['old'] ) );
		$this->go_to( get_post_type_archive_link( Post_Type::NAME ) );
		$this->assertSame( array_values( array_diff( self::LISTED, array( 'old' ) ) ), $this->names( $GLOBALS['wp_query']->posts ) );
		$this->assertStringNotContainsString( "'private'", $GLOBALS['wp_query']->request, 'It would read all items for that.' );
		$this->go_to( get_permalink( $this->items['pinned, soon over'] ) );
		$this->assertSame( $this->items['urgent'], get_previous_post()->ID );
		$private = new WP_Query( array( 'post_type' => Post_Type::NAME, 'post_status' => 'private', Lists::VARIABLE => true ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 'old' ), $this->names( $private->posts ) );
	}

	public function test_lists_of_other_contents_are_left_alone(): void {
		foreach ( array( '/', '/?s=over', '/?post_type=any' ) as $address ) {
			$this->go_to( home_url( $address ) );
			$this->assertStringNotContainsString( Field::End->key(), $GLOBALS['wp_query']->request );
		}
		$this->go_to( get_post_type_archive_link( Post_Type::NAME ) );
		$this->assertStringContainsString( Field::End->key(), $GLOBALS['wp_query']->request );
	}

	public function test_pictures_of_a_longer_list_take_no_more_queries(): void {
		$add  = static function ( bool $is_uploaded_there ): void {
			$post_id = News::add( post: array( 'post_title' => uniqid( 'With a picture ' ) ) );
			$other   = $is_uploaded_there ? $post_id : News::add( post: array( 'post_status' => 'draft' ) );
			foreach ( array( $other, 0 ) as $parent ) {
				$picture = self::factory()->attachment->create_object( "$post_id-$parent.jpg", $parent, array( 'post_mime_type' => 'image/jpeg' ) );
				wp_update_attachment_metadata( $picture, array( 'width' => 100, 'height' => 100, 'file' => "$post_id-$parent.jpg", 'sizes' => array() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			}
			set_post_thumbnail( $post_id, $is_uploaded_there ? $picture - 1 : $picture );
		};
		$html = '';
		$show = function () use ( &$html ): void {
			$html = do_blocks( '<!-- wp:query ' . wp_json_encode( array( 'queryId' => 1, 'query' => array( 'postType' => Post_Type::NAME, 'perPage' => 50, 'inherit' => false ) ) ) . ' --><!-- wp:post-template --><!-- wp:post-featured-image /--><!-- /wp:post-template --><!-- /wp:query -->' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One block.
		};
		$add( true );
		$add( false );
		$add( true );
		$add( false );
		$few = Query_Count::of( $show );
		$this->assertSame( 4, substr_count( $html, '<img' ) );
		for ( $index = 0; $index < 4; $index++ ) {
			$add( true );
			$add( false );
		}
		$this->assertSame( array(), Query_Count::grown( $few, Query_Count::of( $show ) ) );
		$this->assertSame( 12, substr_count( $html, '<img' ) );
	}

	/**
	 * Shows the list of the news in the admin.
	 *
	 * @param array<string, string> $query Parameters of the address.
	 * @return string HTML.
	 */
	private function admin_list( array $query = array() ): string {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$_GET                = $query + array( 'post_type' => Post_Type::NAME );
		$GLOBALS['wp_query'] = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- The same.
		$GLOBALS['wp_the_query'] = $GLOBALS['wp_query'];
		set_current_screen( 'edit-' . Post_Type::NAME );
		$_REQUEST['post_type'] = Post_Type::NAME;
		$table                 = _get_list_table( 'WP_Posts_List_Table', array( 'screen' => get_current_screen() ) );
		$table->prepare_items();
		ob_start();
		$table->display();
		unset( $_REQUEST['post_type'] );
		$_GET = array();

		return (string) ob_get_clean();
	}

	/**
	 * Returns the cells of the list by the title of the item.
	 *
	 * @param string $html   HTML of the list.
	 * @param string $column Column.
	 * @return array<string, string> Text of the cell, its lines separated by `|`.
	 */
	private static function cells( string $html, string $column ): array {
		preg_match_all( '~<tr id="post-.*?</tr>~s', $html, $rows );
		$cells = array();
		foreach ( $rows[0] as $row ) {
			preg_match( '~class="(?:row-title)"[^>]*>(.*?)</a>|<strong>(?:<span>)?([^<]+)~s', $row, $title );
			preg_match( "~<td class='[^']*column-$column'[^>]*>(.*?)</td>~s", $row, $cell );
			$cells[ trim( end( $title ) ) ] = html_entity_decode( trim( wp_strip_all_tags( str_replace( '<br />', '|', $cell[1] ?? 'none' ) ) ) );
		}

		return $cells;
	}

	public function test_the_list_in_the_admin_says_what_counts_and_filters_what_has_ended(): void {
		wp_set_current_user( Grants::administrator() );
		$html = $this->admin_list();
		preg_match_all( '~<tr id="post-(\d+)".*?<strong>.*?</strong>~s', $html, $rows );
		$this->assertSame( array_reverse( array_keys( $this->items ) ), $this->names( $rows[1] ), 'The newest first.' );
		$states = array();
		foreach ( $rows[0] as $index => $row ) {
			preg_match_all( "~<span class='post-state'>(.*?)</span>~", $row, $found );
			$states[ $this->names( array( $rows[1][ $index ] ) )[0] ] = array_map( static fn ( string $state ): string => trim( $state, ', ' ), $found[1] );
		}
		$this->assertSame(
			array(
				'new, for everybody' => array(),
				'over'               => array( 'Ended' ),
				'urgent, no end'     => array(),
				'urgent, over'       => array( 'Ended' ),
				'pinned, over'       => array( 'Ended' ),
				'pinned, soon over'  => array( 'Pinned' ),
				'old'                => array(),
				'urgent'             => array( 'Urgent' ),
				'urgent and pinned'  => array( 'Urgent', 'Pinned' ),
				'pinned'             => array( 'Pinned' ),
			),
			$states
		);
		$listed = static fn ( string $html ): array => array_keys( self::cells( $html, 'date' ) );
		$this->assertSame( array( 'over', 'urgent, over', 'pinned, over' ), $listed( $this->admin_list( array( 'intrapress_ended' => 'yes' ) ) ) );
		$this->assertCount( 7, $listed( $this->admin_list( array( 'intrapress_ended' => 'no' ) ) ) );
		$this->assertCount( 10, $listed( $this->admin_list( array( 'intrapress_ended' => 'maybe' ) ) ) );
		foreach ( array( '' => 'Ended or not', 'no' => 'Not ended', 'yes' => 'Ended' ) as $value => $text ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			preg_match_all( "~<option value=\"\w*\" selected='selected'>([^<]*ended[^<]*)<~i", $this->admin_list( array( 'intrapress_ended' => $value ) ), $chosen );
			$this->assertSame( array( $text ), $chosen[1] );
		}
	}

	/**
	 * WordPress 6.7 asks so for a menu item whose content is gone, and the page with the menu stopped there.
	 */
	public function test_a_content_that_is_gone_has_no_state(): void {
		$this->assertSame( array(), apply_filters( 'display_post_states', array(), null ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Of WordPress.
	}

	public function test_the_end_is_shown_in_the_time_zone_of_the_site(): void {
		wp_set_current_user( Grants::administrator() );
		update_option( 'timezone_string', 'Europe/Berlin' );
		update_option( 'date_format', 'Y-m-d' );
		update_option( 'time_format', 'H:i' );
		( new Details( false, false, '2030-07-01 22:30:00' ) )->store( $this->items['old'] );
		$cells = self::cells( $this->admin_list(), 'intrapress_end' );
		$this->assertSame( array( '2030-07-02, 00:30', '—None' ), array( $cells['old'], $cells['new, for everybody'] ) );
	}

	public function test_the_list_names_sender_and_audience(): void {
		$sales   = Departments::add( 'Sales & Service' );
		$hamburg = Locations::add( post: array( 'post_title' => 'Hamburg' ) );
		$other   = Departments::add( 'IT' );
		News::add( "department-$sales-location-$hamburg", array( "departments-$sales", "department-$sales-location-$hamburg" ), array( 'post_title' => 'From Sales' ) );
		News::add( 'human_resources', array( "departments-$sales", 'organization' ), array( 'post_title' => 'From HR' ) );
		News::add( '', array(), array( 'post_title' => 'Begun', 'post_status' => 'draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.

		wp_set_current_user( Grants::administrator() );
		$html   = $this->admin_list();
		$sender = self::cells( $html, 'intrapress_sender' );
		preg_match_all( '/<th[^>]* id=[\'"]([a-z_]+)[\'"]/', $html, $columns );
		$this->assertSame( array( 'author', 'date' ), array_slice( $columns[1], (int) array_search( 'author', $columns[1], true ), 2 ), 'WordPress leaves the author out, since nobody can choose another one.' );
		$this->assertSame( array( 'Sales & Service, Hamburg', 'Human Resources', '—None' ), array( $sender['From Sales'], $sender['From HR'], $sender['Begun'] ) );
		$audience = self::cells( $html, 'intrapress_audience' );
		$this->assertSame( array( 'Sales & Service without sub-departments, Hamburg|Sales & Service with sub-departments', '—None', 'The whole organization' ), array( $audience['From Sales'], $audience['Begun'], $audience['old'] ) );

		// Somebody from Sales who writes for IT reads both, but works on neither of them.
		$writer = Grants::person( 'editor', Scope::department( $other ) );
		Assignments::add( $writer, array( 'department' => $sales ) );
		wp_set_current_user( $writer );
		$html = $this->admin_list();
		$this->assertSame( 'Human Resources', self::cells( $html, 'intrapress_sender' )['From HR'] );
		$this->assertSame( '—Only shown to those who can edit it', self::cells( $html, 'intrapress_audience' )['From HR'] );
	}

	public function test_a_longer_list_in_the_admin_takes_no_more_queries(): void {
		wp_set_current_user( Grants::administrator() );
		$count = fn (): array => Query_Count::of( fn (): string => $this->admin_list() );
		$add   = static function (): void {
			$department = Departments::add( uniqid( 'Department ' ), Departments::add( uniqid( 'Division ' ) ) );
			$location   = Locations::add( post: array( 'post_title' => uniqid( 'Location ' ) ) );
			News::add( "department-$department-location-$location", array( "departments-$department", "location-$location" ) );
			// Somebody has begun it, and has not chosen anything yet.
			News::add( '', array(), array( 'post_status' => 'draft' ) );
		};
		$add();
		$add();
		$few = $count();
		for ( $index = 0; $index < 6; $index++ ) {
			$add();
		}
		$this->assertSame( array(), Query_Count::grown( $few, $count() ) );
	}
}
