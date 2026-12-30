<?php
/**
 * Tests for queries another plugin widens.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use Closure;
use IntraPress\Audience\Term_Store;
use IntraPress\News\Post_Type;
use IntraPress\Organization\Departments as Type;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\News;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Queried_Site;
use IntraPress\Tests\Support\Secret;
use IntraPress\Tests\Support\Widening;
use IntraPress\Visibility\Queries;
use WP_Comment_Query;
use WP_Query;
use WP_Term;
use WP_UnitTestCase;
use WP_User_Query;

/**
 * Holds that a condition with an `OR`, wherever another plugin adds it, finds nobody a content they do not see, and no number that tells of one.
 *
 * @covers \IntraPress\Visibility\Queries
 */
final class WidenedQueriesTest extends WP_UnitTestCase {

	use Queried_Site;

	public function set_up(): void {
		parent::set_up();
		Notices::register();
	}

	public function tear_down(): void {
		Widening::remove();
		Notices::unregister();
		parent::tear_down();
	}

	/**
	 * Asks on every way that has such hooks.
	 *
	 * @return array<string, mixed> Answers: what is found, and how many WordPress counts.
	 */
	private function ask(): array {
		$type  = $this->secret->type;
		$found = array();
		$both  = array( 'post', $type );
		// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB.SlowDBQuery -- One line for each question.
		$meta = array( array( 'key' => 'mark', 'value' => 'one' ) );
		foreach ( array(
			'contents'              => array( 'post_type' => $type ),
			'contents, page 2'      => array( 'post_type' => $type, 'posts_per_page' => 3, 'paged' => 2 ),
			'contents, all'         => array( 'post_type' => $type, 'posts_per_page' => -1 ),
			'contents, no total'    => array( 'post_type' => $type, 'no_found_rows' => true ),
			'contents, IDs'         => array( 'post_type' => $type, 'fields' => 'ids', 'posts_per_page' => 2 ),
			'contents, parents'     => array( 'post_type' => $type, 'fields' => 'id=>parent' ),
			'contents, by value'    => array( 'post_type' => $type, 'meta_query' => $meta ),
			'contents, by date'     => array( 'post_type' => $type, 'date_query' => array( array( 'year' => 2024 ) ) ),
			'contents of a feed'    => array( 'post_type' => $type, 'feed' => 'rss2' ),
			'search'                => array( 's' => 'Common words' ),
			'both types'            => array( 'post_type' => $both ),
			'files'                 => array( 'post_type' => 'attachment', 'post_status' => 'inherit' ),
			'comments of the feeds' => array( 'feed' => 'comments-rss2', 'withcomments' => 1 ),
			'posts'                 => array( 'post_type' => 'post' ),
			// Without a status WordPress names the person in the statement, and keeps the result for that one.
			'posts, published'      => array( 'post_type' => 'post', 'post_status' => 'publish' ),
			'posts, page 2'         => array( 'post_type' => 'post', 'posts_per_page' => 3, 'paged' => 2 ),
			'posts, all'            => array( 'post_type' => 'post', 'posts_per_page' => -1 ),
			'posts, IDs'            => array( 'post_type' => 'post', 'fields' => 'ids' ),
			'posts, by value'       => array( 'post_type' => 'post', 'meta_query' => $meta ),
			'posts, by date'        => array( 'post_type' => 'post', 'date_query' => array( array( 'year' => 2024 ) ) ),
			'posts, search'         => array( 'post_type' => 'post', 's' => 'Common words' ),
			'posts, IDs of page 2'  => array( 'post_type' => 'post', 'posts_per_page' => 3, 'paged' => 2, 'fields' => 'ids' ),
		) as $name => $arguments ) {
			$query          = new WP_Query( $arguments );
			$found[ $name ] = array( wp_list_pluck( array_map( 'get_post', $query->posts ), 'ID' ), $query->found_posts, $query->max_num_pages, wp_list_pluck( $query->comments ?? array(), 'comment_ID' ) );
		}
		$comments                      = new WP_Comment_Query( array( 'number' => 5, 'no_found_rows' => false, 'fields' => 'ids' ) );
		$found['comments']             = array( $comments->comments, $comments->found_comments, get_comments( array( 'count' => true ) ) );
		$found['comments of a post']   = get_comments( array( 'post_id' => $this->visible['posts'][0], 'fields' => 'ids' ) );
		$found['terms']                = array_map( static fn ( WP_Term $term ): string => "$term->taxonomy $term->name", get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false ) ) );
		$found['terms of all']         = array_map( static fn ( WP_Term $term ): string => "$term->taxonomy $term->name", get_terms( array( 'hide_empty' => false ) ) );
		$found['terms of an audience'] = get_terms( array( 'taxonomy' => 'intrapress_audience', 'hide_empty' => false, 'fields' => 'names' ) );
		$found['terms of departments'] = get_terms( array( 'taxonomy' => Type::NAME, 'hide_empty' => false, 'fields' => 'names' ) );
		$people                        = new WP_User_Query( array( 'has_published_posts' => array( $type ), 'fields' => 'ID', 'number' => 5 ) );
		$found['authors']              = array( $people->get_results(), $people->get_total() );
		foreach ( $this->visible as $kind => $ids ) {
			$found[ "neighbours, $kind" ] = array();
			foreach ( $ids as $id ) {
				$GLOBALS['post']                = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
				$found[ "neighbours, $kind" ][] = array( get_adjacent_post()->ID ?? 0, get_adjacent_post( previous: false )->ID ?? 0 );
			}
			unset( $GLOBALS['post'] );
			$found[ "archives, $kind" ] = wp_get_archives( array( 'post_type' => 'posts' === $kind ? 'post' : $type, 'show_post_count' => true, 'echo' => false ) );
		}
		// phpcs:enable

		return $found;
	}

	/**
	 * Returns the answers that differ.
	 *
	 * @param array<string, mixed> $first  Answers.
	 * @param array<string, mixed> $second Other ones.
	 * @return list<string> Their names.
	 */
	private static function differences( array $first, array $second ): array {
		return array_keys( array_filter( $first, static fn ( mixed $answer, string $name ): bool => wp_json_encode( $answer ) !== wp_json_encode( $second[ $name ] ), ARRAY_FILTER_USE_BOTH ) );
	}

	/**
	 * Returns the hooks, each before and after what IntraPress does there.
	 *
	 * @return array<string, array{string, string, int}>
	 */
	public function hooks(): array {
		$all = array();
		foreach ( array( ...Widening::CONDITIONS, ...Widening::TOTALS, ...Widening::STATEMENTS ) as $hook ) {
			foreach ( array( 'news' => Post_Type::NAME, 'notices' => Notices::TYPE ) as $kind => $type ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
				$all[ "$hook, $kind, before" ] = array( $hook, $type, 10 );
				$all[ "$hook, $kind, after" ]  = array( $hook, $type, PHP_INT_MAX );
			}
		}

		return $all;
	}

	/**
	 * AND binds more strongly than OR. What stands next to an OR without brackets around it holds for one half only.
	 *
	 * @dataProvider hooks
	 *
	 * @param string $hook     Hook the other plugin uses.
	 * @param string $type     Content type.
	 * @param int    $priority Its priority there.
	 */
	public function test_nobody_finds_more_if_another_plugin_widens_the_query( string $hook, string $type, int $priority ): void {
		$this->site( $type );
		$alone = $this->ask();
		Widening::add( $hook, $priority );
		wp_cache_flush();
		// WordPress keeps what it found. Whoever sees the content asks first.
		$reader = get_current_user_id();
		wp_set_current_user( $this->secret->author );
		$this->ask();
		wp_set_current_user( $reader );
		$with      = $this->ask();
		$wordpress = self::without_plugin( array( $this, 'ask' ) );
		$this->secret->remove();
		$without = $this->ask();

		$plain = self::without_plugin( array( $this, 'ask' ) );

		$this->assertNotSame( array(), self::differences( $wordpress, $plain ), 'Without IntraPress the hook finds the content, or this test holds nothing.' );
		$this->assertSame( array(), self::differences( $with, $without ), "What somebody adds on $hook finds a hidden content or counts it." );
		if ( in_array( $hook, array( 'posts_search', 'get_meta_sql' ), true ) ) {
			// WordPress adds the type and the status after this part, so they hold for one half only, and it finds pages and drafts as well.
			$with = array_diff_key( $with, array_flip( array( 'search', 'contents, by value', 'posts, by value', 'posts, search' ) ) );
		}
		$this->assertSame( array(), self::differences( $with, $alone ), 'Everything else is found as without the other plugin.' );
	}

	/**
	 * A query that asks for none of the contents finds none, not even one somebody sees. WordPress keeps the CSS of the site, its templates and menus for everybody.
	 */
	public function test_a_list_of_other_posts_has_no_contents(): void {
		$this->site( Post_Type::NAME );
		wp_set_current_user( $this->secret->author );
		$add = static fn ( string $sql ): string => str_replace( "post_type = 'post'", "post_type IN ( 'post', '" . Post_Type::NAME . "' )", $sql );
		foreach ( array( 'posts_where', 'posts_request' ) as $hook ) {
			$this->assertSame( array( array_reverse( $this->visible['posts'] ), 4 ), self::found_while( $hook, $add, array( 'post_type' => 'post' ) ), $hook ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			Widening::add( $hook, 10 );
			foreach ( array( 'custom_css', 'nav_menu_item', 'wp_template', 'wp_navigation', 'post' ) as $type ) {
				$this->assertSame( 'post' === $type ? 4 : 0, ( new WP_Query( array( 'post_type' => $type ) ) )->found_posts, "$type, $hook" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			}
			$this->assertSame( '', wp_get_custom_css() );
			Widening::remove();
		}
		$this->assertContains( Secret::CONTENT, wp_list_pluck( ( new WP_Query( array( 'post_type' => array( 'post', Post_Type::NAME ) ) ) )->posts, 'ID' ), 'Whoever wants both names both.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.

		$GLOBALS['post'] = get_post( $this->visible['posts'][1] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
		add_filter( 'get_next_post_where', $add );
		add_filter( 'getarchives_where', $add );
		$this->assertSame( $this->visible['posts'][2], get_adjacent_post( previous: false )->ID );
		$this->assertStringContainsString( '&nbsp;(2)', wp_get_archives( array( 'show_post_count' => true, 'echo' => false ) ), 'Two posts in March, and not the two items.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		unset( $GLOBALS['post'] );
	}

	/**
	 * Queries for other posts and for terms get one more join, but no statement more, and find the same.
	 */
	public function test_other_queries_cost_no_question(): void {
		$this->site( Post_Type::NAME );
		wp_set_current_user( $this->secret->author );
		$GLOBALS['post'] = get_post( $this->visible['posts'][1] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
		$sent            = static fn (): array => self::sent(
			static function (): void {
				// All of them come first, so that WordPress has kept none of the posts.
				foreach ( array( array( 'posts_per_page' => -1 ), array(), array( 'fields' => 'ids' ), array( 'fields' => 'ids', 'suppress_filters' => true, 'order' => 'ASC' ), array( 's' => 'Common words' ), array( 'meta_key' => 'mark' ), array( 'post_type' => 'page' ) ) as $arguments ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPress.DB.SlowDBQuery -- One line.
					new WP_Query( $arguments + array( 'post_type' => 'post' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
				}
				get_adjacent_post( previous: false );
				get_adjacent_post();
				wp_get_archives( array( 'echo' => false ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
				get_terms( array( 'taxonomy' => 'category', 'hide_empty' => false ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			}
		);
		$plain           = static fn ( array $statements ): array => array_map( static fn ( string $sql ): string => (string) preg_replace( array( '/ INNER JOIN \( SELECT 1 AS intrapress_1 \) AS intrapress_1 ON \( \S+ NOT IN \( [^)]* \) \) /', '/\s+/' ), array( '', ' ' ), $sql ), $statements );
		$this->assertSame( $plain( self::without_plugin( $sent ) ), $plain( $sent() ) );
		unset( $GLOBALS['post'] );
	}

	/**
	 * What a plugin takes away stays away. It does so with the parts of the statement: the finished one is that of WordPress.
	 */
	public function test_a_condition_of_another_plugin_holds(): void {
		$this->site( Post_Type::NAME );
		$first = $this->visible['contents'][0];
		$all   = array_reverse( $this->visible['contents'] );
		foreach ( array( 'posts_where', 'posts_where_paged', 'posts_where_request' ) as $hook ) {
			$this->assertSame( array( array_slice( $all, 0, 3 ), 3 ), self::found_while( $hook, static fn ( string $where ): string => "$where AND ID <> $first", array( 'post_type' => Post_Type::NAME ) ), $hook );
		}
		foreach ( Widening::STATEMENTS as $hook ) {
			$this->assertSame( array( $all, 4 ), self::found_while( $hook, static fn ( string $sql ): string => str_replace( 'WHERE 1=1', "WHERE ID <> $first", $sql ), array( 'post_type' => Post_Type::NAME ) ), $hook );
		}
	}

	/**
	 * Returns what plugins do that mean no harm. They find what WordPress finds with them.
	 *
	 * @return array<string, array{string, Closure}>
	 */
	public function harmless(): array {
		global $wpdb;

		return array(
			'a group behind the conditions'   => array( 'posts_where', static fn ( string $where ): string => "$where GROUP BY $wpdb->posts.ID" ),
			'a table behind a comma'          => array( 'posts_join', static fn ( string $join ): string => "$join, $wpdb->users AS person" ),
			'a table behind a comma, grouped' => array(
				'posts_clauses',
				static fn ( array $clauses ): array => array(
					'join'    => ", $wpdb->postmeta AS field {$clauses['join']}",
					'where'   => "{$clauses['where']} AND field.post_id = $wpdb->posts.ID",
					'groupby' => "$wpdb->posts.ID",
				) + $clauses,
			),
			'an index'                        => array( 'posts_join', static fn ( string $join ): string => " FORCE INDEX (type_status_date) $join" ),
			'two indexes'                     => array( 'posts_join', static fn ( string $join ): string => " use index ( type_status_date, `PRIMARY` ) IGNORE KEY FOR ORDER BY (post_name) $join" ),
			'an index and a table'            => array( 'posts_clauses', static fn ( array $clauses ): array => array( 'join' => " FORCE INDEX (type_status_date) , $wpdb->users AS person {$clauses['join']}", 'groupby' => "$wpdb->posts.ID" ) + $clauses ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'the columns by hand'             => array( 'posts_fields', static fn (): string => '*' ),
			'each only once'                  => array( 'posts_distinct', static fn (): string => 'DISTINCT' ),
		);
	}

	/**
	 * The condition comes between the table and what others write.
	 *
	 * @dataProvider harmless
	 *
	 * @param string  $hook   Hook.
	 * @param Closure $change What the plugin does there.
	 */
	public function test_a_harmless_plugin_finds_the_same( string $hook, Closure $change ): void {
		$this->site( Post_Type::NAME );
		foreach ( array( 'posts' => 'post', 'contents' => Post_Type::NAME ) as $kind => $type ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$ask   = static fn (): array => self::found_while( $hook, $change, array( 'post_type' => $type, 'post__not_in' => array( Secret::CONTENT ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- One line.
			$found = $ask();
			$this->assertSame( self::without_plugin( $ask ), $found, $kind );
			$this->assertNotSame( array(), $found[0], $kind );
		}
	}

	/**
	 * Returns what search services and other plugins do that answer or count by themselves, with the usual priority and with the highest.
	 *
	 * @return array<string, array{Closure, int}>
	 */
	public function services(): array {
		global $wpdb;
		$hits  = static fn (): array => array_map( 'get_post', Secret::posts() );
		$where = '';
		$cases = array();

		$services = array(
			'answers before the database, which it asks for nothing' => array(
				static function ( int $priority ) use ( $hits, $wpdb ): void {
					add_filter( 'posts_request', static fn (): string => "SELECT * FROM $wpdb->posts WHERE 1=2", $priority );
					add_filter(
						'posts_pre_query',
						static function ( mixed $posts, WP_Query $query ) use ( $hits ): array {
							$query->found_posts   = 17;
							$query->max_num_pages = 2;
							return $hits();
						},
						$priority,
						2
					);
				},
			),
			'answers before the database and names its total' => array(
				static function ( int $priority ) use ( $hits ): void {
					add_filter( 'posts_pre_query', $hits, $priority );
					add_filter( 'found_posts', static fn (): int => 17, $priority );
				},
			),
			'counts with the parts of the statement'     => array(
				static function ( int $priority ) use ( &$where, $wpdb ): void {
					add_filter(
						'posts_clauses',
						static function ( array $clauses ) use ( &$where ): array {
							$where = $clauses['where'];
							return $clauses;
						}
					);
					add_filter( 'posts_request', static fn ( string $sql ): string => str_replace( 'SQL_CALC_FOUND_ROWS', '', $sql ), $priority );
					add_filter(
						'found_posts_query',
						static function () use ( &$where, $wpdb ): string {
							return "SELECT COUNT(*) FROM $wpdb->posts WHERE 1=1 $where";
						},
						$priority
					);
				},
			),
			'answers after a question of its own'        => array( self::asking( 'posts_pre_query', $hits ) ),
			'names a total after a question of its own'  => array( self::asking( 'found_posts', static fn (): int => 17 ) ),
			'finds IDs after a question of its own'      => array( self::asking( 'posts_request_ids', static fn (): string => "SELECT ID FROM $wpdb->posts" ) ),
			'counts after a question of its own'         => array( self::asking( 'found_posts_query', static fn (): string => 'SELECT 17' ) ),
			'answers once, after another function'       => array( self::asking_once( 'posts_pre_query', $hits ) ),
			'finds IDs once, after another function'     => array( self::asking_once( 'posts_request_ids', static fn (): string => "SELECT ID FROM $wpdb->posts" ) ),
			'names a total once, after another function' => array( self::asking_once( 'found_posts', static fn (): int => 17 ) ),
			'writes a statement once, after another function' => array( self::asking_once( 'posts_request', static fn (): string => "SELECT * FROM $wpdb->posts WHERE 1=2" ) ),
			'puts its statement into the query'          => array( self::putting( 'posts_request', static fn ( string $sql ): string => "( $sql ) UNION ( SELECT $wpdb->posts.* FROM $wpdb->posts )" ) ),
			'puts its statement for IDs into the query'  => array( self::putting( 'posts_request_ids', static fn (): string => "SELECT SQL_CALC_FOUND_ROWS ID FROM $wpdb->posts" ) ),
			'comes while WordPress writes the statement' => array(
				static function ( int $priority ) use ( $hits ): void {
					add_filter(
						'posts_clauses',
						static function ( array $clauses ) use ( $hits ): array {
							add_filter( 'posts_pre_query', $hits, PHP_INT_MAX );
							return $clauses;
						},
						$priority
					);
				},
			),
			'asks for the statement again'               => array(
				static function ( int $priority ) use ( $wpdb ): void {
					add_filter(
						'posts_pre_query',
						static function ( mixed $posts, WP_Query $query ) use ( $wpdb ): mixed {
							$query->request = "SELECT SQL_CALC_FOUND_ROWS * FROM $wpdb->posts";
							apply_filters( 'posts_request', $query->request, $query ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
							return $posts;
						},
						$priority,
						2
					);
				},
			),
			'names another type with its statement'      => array(
				static function ( int $priority ) use ( $wpdb ): void {
					add_filter(
						'posts_request',
						static function ( string $sql, WP_Query $query ) use ( $wpdb ): string {
							$query->set( 'post_type', 'post' );
							return "SELECT SQL_CALC_FOUND_ROWS * FROM $wpdb->posts";
						},
						$priority,
						2
					);
				},
			),
			'puts its total into the query'              => array(
				static function ( int $priority ): void {
					add_filter(
						'found_posts',
						static function ( int $total, WP_Query $query ): int {
							$query->found_posts = 17;
							return 17;
						},
						$priority,
						2
					);
				},
			),
			'takes spaces from the parts'                => array( static fn ( int $priority ) => add_filter( 'posts_clauses_request', static fn ( array $clauses ): array => array_map( 'trim', $clauses ), $priority ) ),
			'has WordPress ask for the IDs, with a column in front' => array(
				static function ( int $priority ) use ( $wpdb ): void {
					add_filter( 'split_the_query', '__return_true', $priority );
					add_filter( 'posts_fields', static fn (): string => Secret::CONTENT . " AS first, $wpdb->posts.*", $priority );
				},
			),
			'counts with the question of WordPress'      => array(
				static function ( int $priority ) use ( $wpdb ): void {
					add_filter( 'found_posts_query', static fn ( string $sql ): string => 'SELECT ' . (int) $wpdb->get_var( $sql ), $priority ); // phpcs:ignore WordPress.DB -- As a plugin that keeps totals.
				},
			),
			'counts the rows of its own question'        => array(
				static function ( int $priority ) use ( $wpdb ): void {
					add_filter( 'found_posts_query', static fn (): string => 'SELECT ' . count( $wpdb->get_col( "SELECT ID FROM $wpdb->posts" ) ), $priority ); // phpcs:ignore WordPress.DB -- As a plugin that keeps totals.
				},
			),
		);
		foreach ( $services as $name => list( $install ) ) {
			$cases[ $name ]                     = array( $install, 10 );
			$cases[ "$name, with the highest" ] = array( $install, PHP_INT_MAX );
		}

		return $cases;
	}

	/**
	 * Returns a plugin that asks WordPress for something while a hook runs, and takes itself off the hook meanwhile, or it would ask without an end.
	 *
	 * @param string  $hook   Hook.
	 * @param Closure $answer Its answer on the hook.
	 * @return Closure
	 */
	private static function asking( string $hook, Closure $answer ): Closure {
		return static function ( int $priority ) use ( $hook, $answer ): void {
			$function = static function () use ( $hook, $answer, $priority, &$function ): mixed {
				remove_filter( $hook, $function, $priority );
				get_posts( array( 'post_type' => 'any' ) );
				add_filter( $hook, $function, $priority );
				return $answer();
			};
			add_filter( $hook, $function, $priority );
		};
	}

	/**
	 * Returns a plugin that answers a single time and takes itself off the hook. If another function stands before it, WordPress leaves out the next priority then.
	 *
	 * @param string  $hook   Hook.
	 * @param Closure $answer Its answer on the hook.
	 * @return Closure
	 */
	private static function asking_once( string $hook, Closure $answer ): Closure {
		return static function ( int $priority ) use ( $hook, $answer ): void {
			$function = static function () use ( $hook, $answer, $priority, &$function ): mixed {
				remove_filter( $hook, $function, $priority );
				return $answer();
			};
			add_filter( $hook, static fn ( mixed $value ): mixed => $value, 5 );
			// For each query again.
			add_action( 'pre_get_posts', static fn () => add_filter( $hook, $function, $priority ) );
		};
	}

	/**
	 * Returns a plugin that writes its statement into the query as well.
	 *
	 * @param string  $hook  Hook.
	 * @param Closure $write Gets the statement and returns another one.
	 * @return Closure
	 */
	private static function putting( string $hook, Closure $write ): Closure {
		return static function ( int $priority ) use ( $hook, $write ): void {
			add_filter(
				$hook,
				static function ( string $sql, WP_Query $query ) use ( $write ): string {
					$query->request = $write( $sql );
					return $query->request;
				},
				$priority,
				2
			);
		};
	}

	/**
	 * A service has a list of its own and knows no audience.
	 *
	 * @dataProvider services
	 *
	 * @param Closure $install  Adds what the service does, with a priority.
	 * @param int     $priority Priority.
	 */
	public function test_nobody_else_answers_for_contents( Closure $install, int $priority ): void {
		$this->site( Post_Type::NAME );
		$ask   = static fn (): array => array_map(
			static function ( array $arguments ): array {
				wp_cache_flush();
				$query = new WP_Query( $arguments + array( 'posts_per_page' => 3 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.

				return array( wp_list_pluck( $query->posts, 'ID' ), $query->found_posts, $query->max_num_pages );
			},
			array( array( 'post_type' => Post_Type::NAME ), array( 's' => 'Common words' ), array( 's' => 'Common words', 'paged' => 3 ), array( 'post_type' => Post_Type::NAME, 'posts_per_page' => -1 ) ) // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		);
		$alone = $ask();
		$this->assertSame( array( 4, 8, 8, 4 ), array_column( $alone, 1 ) );
		$install( $priority );
		$this->assertSame( $alone, $ask() );
	}

	/**
	 * The first query for contents runs while WordPress asks a hook for a list of posts, and a service has come after this plugin.
	 */
	public function test_nobody_else_answers_within_a_query_for_posts(): void {
		$this->site( Post_Type::NAME );
		$ask   = static function (): array {
			$query = new WP_Query( array( 'post_type' => Post_Type::NAME, 'posts_per_page' => 3 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			return array( wp_list_pluck( $query->posts, 'ID' ), $query->found_posts );
		};
		$alone = $ask();
		wp_cache_flush();
		$is_asking = false;
		$found     = array();
		add_filter(
			'posts_pre_query',
			static function ( mixed $posts ) use ( $ask, &$is_asking, &$found ): mixed {
				if ( ! $is_asking ) {
					$is_asking = true;
					$found     = $ask();
				}
				return $posts;
			}
		);
		add_filter( 'posts_pre_query', static fn (): array => array_map( 'get_post', Secret::posts() ), PHP_INT_MAX );
		new WP_Query( array( 'post_type' => 'post' ) );
		$this->assertSame( $alone, $found );
	}

	/**
	 * Some plugins take everything off a hook for a list of their own.
	 */
	public function test_nobody_else_answers_if_the_first_hook_is_empty(): void {
		$this->site( Post_Type::NAME );
		remove_all_filters( 'pre_get_posts' );
		remove_all_filters( 'posts_pre_query' );
		Queries::register();
		remove_all_filters( 'pre_get_posts' );
		add_filter( 'posts_pre_query', static fn (): array => array_map( 'get_post', Secret::posts() ) );
		$query = new WP_Query( array( 'post_type' => Post_Type::NAME ) );
		$this->assertSame( array_reverse( $this->visible['contents'] ), wp_list_pluck( $query->posts, 'ID' ) );
	}

	/**
	 * Many themes change a single query and take their function off the hook then. If another one stands before it, WordPress leaves out the next priority.
	 */
	public function test_a_list_has_its_contents_after_a_function_that_runs_once(): void {
		$this->site( Post_Type::NAME );
		$ask   = static fn (): array => wp_list_pluck( get_posts( array( 'post_type' => Post_Type::NAME ) ), 'ID' );
		$alone = $ask();
		wp_cache_flush();
		$function = static function () use ( &$function ): void {
			remove_action( 'pre_get_posts', $function, 11 );
		};
		add_action( 'pre_get_posts', '__return_null', 5 );
		add_action( 'pre_get_posts', $function, 11 );
		$this->assertSame( $alone, $ask() );
		$this->assertFalse( has_action( 'pre_get_posts', $function ) );
	}

	/**
	 * Other plugins ask the hooks of WordPress for queries of their own, with other values. Old themes ask for the next post as WordPress did before 4.4.
	 */
	public function test_hooks_take_other_values(): void {
		$this->site( Post_Type::NAME );
		// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- Hooks of WordPress.
		foreach ( array( 'posts_pre_query', 'posts_request', 'posts_request_ids', 'found_posts_query', 'found_posts' ) as $hook ) {
			$this->assertSame( array( '5', '5' ), array( apply_filters( $hook, '5' ), apply_filters( $hook, '5', new \stdClass() ) ), $hook );
		}
		global $wpdb;
		$posts = array( ...$this->visible['posts'], ...$this->visible['contents'] );
		$parts = array( 'join' => '', 'orderby' => '' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$joins = array(
			'posts'    => apply_filters( 'posts_clauses_request', apply_filters( 'posts_clauses', $parts ) )['join'],
			'a list'   => apply_filters( 'posts_clauses_request', array( 'join' => array( 5 ) ) + $parts )['join'],
			'nothing'  => apply_filters( 'posts_clauses_request', array() )['join'],
			'archives' => apply_filters( 'getarchives_join', '' ),
			'types'    => apply_filters( 'getarchives_join', '', array( 'post_type' => array( 'post' ) ) ),
		);
		foreach ( $joins as $case => $join ) {
			$this->assertSame( $posts, array_map( 'intval', $wpdb->get_col( "SELECT $wpdb->posts.ID FROM $wpdb->posts $join WHERE post_status = 'publish' ORDER BY FIELD( post_type, 'post' ) DESC, $wpdb->posts.ID" ) ), $case ); // phpcs:ignore WordPress.DB -- As a plugin does.
		}
		foreach ( array( 'get_next_post_join', 'get_previous_post_join' ) as $hook ) {
			$join = apply_filters( $hook, '', false, '' );
			$this->assertSame( $posts, array_map( 'intval', $wpdb->get_col( "SELECT p.ID FROM $wpdb->posts AS p $join WHERE p.post_status = 'publish' ORDER BY FIELD( p.post_type, 'post' ) DESC, p.ID" ) ), $hook ); // phpcs:ignore WordPress.DB -- As a theme does.
		}
		// phpcs:enable WordPress.NamingConventions.PrefixAllGlobals
	}

	/**
	 * The object of the main query is used again by some themes.
	 */
	public function test_a_query_that_asks_for_something_else_starts_anew(): void {
		$this->site( Post_Type::NAME );
		$query = new WP_Query( array( 'post_type' => Post_Type::NAME, 'posts_per_page' => 3 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		add_filter( 'found_posts', static fn (): int => 17 );
		$query->query( array( 'post_type' => 'post', 'posts_per_page' => 3 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( 17, $query->found_posts, 'The total of other posts belongs to whoever changes it.' );
	}

	/**
	 * Another plugin writes the table of the taxonomies in another way.
	 */
	public function test_the_condition_has_a_place_if_the_joins_are_others(): void {
		$this->site( Post_Type::NAME );
		$ask   = static fn (): array => get_terms( array( 'taxonomy' => array( 'category', ...Term_Store::names() ), 'hide_empty' => false, 'fields' => 'names' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$alone = $ask();
		add_filter( 'terms_clauses', static fn ( array $clauses ): array => array( 'join' => str_replace( 'INNER JOIN', 'JOIN', $clauses['join'] ) ) + $clauses );
		$this->assertSame( $alone, $ask() );
		$this->assertNotSame( array(), $alone );
	}

	/**
	 * With an `offset` WordPress counts what was skipped as well, and its handbook says how to take that off.
	 */
	public function test_a_total_can_be_lowered(): void {
		$this->site( Post_Type::NAME );
		add_filter( 'found_posts', static fn ( int $total ): int => $total - 1 );
		$query = new WP_Query( array( 'post_type' => Post_Type::NAME, 'posts_per_page' => 3 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( 3, 1 ), array( $query->found_posts, $query->max_num_pages ) );
	}
}
