<?php
/**
 * Leak test for contents.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Numbered_Addresses;
use IntraPress\Audience\Term_Store;
use IntraPress\Info_Pages\Area_Page;
use IntraPress\Info_Pages\Post_Type as Info_Pages;
use IntraPress\News\Post_Type;
use IntraPress\Options;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Secret;
use IntraPress\Tests\Support\Ways;
use IntraPress\Tests\Support\Widening;
use IntraPress\Visibility\Addresses;
use IntraPress\Visibility\Tree_Queries;
use IntraPress\Visibility\Tree_Views;
use WP_UnitTestCase;

/**
 * Holds that nobody gets a content they do not see, its title, its number or a trace of it, on any way of WordPress.
 *
 * Every way is asked twice, once with the content and once on the same site without it. Both answers have to be the same, letter by letter: then they tell nothing, whatever somebody
 * knows or guesses about the content. Before, somebody who sees it asks on the same ways, so that anything WordPress keeps for the next one comes out as well.
 *
 * It runs for every content type that has an audience, and `Ways` finds new routes of the REST API and new actions of `admin-ajax.php` by itself. `Notices` stand for what the plugin's own types do not have: feeds and comments.
 *
 * It takes some minutes. While working, leave it out as README.md says.
 *
 * @group leak
 * @coversNothing
 */
final class LeakTest extends WP_UnitTestCase {

	/**
	 * Taxonomy that readers see, as a type of a later step could have one.
	 */
	private const TOPIC = 'test_topic';

	/**
	 * ID of the first content that everybody sees. The others follow. None of them begins like that of the hidden one.
	 */
	private const VISIBLE = 617263001;

	/**
	 * Content types by the name they have in the data sets.
	 */
	private const TYPES = array(
		'news'       => Post_Type::NAME,
		'info pages' => Info_Pages::NAME,
		'notices'    => Notices::TYPE,
	);

	/**
	 * Groups of ways, each a method of `Ways`.
	 */
	private const GROUPS = array( 'pages', 'pretty_pages', 'parts', 'admin', 'ajax', 'rest', 'rest_changes', 'xmlrpc' );

	/**
	 * Ways on which even somebody who sees everything does not get what WordPress alone would say, see docs/visibility.md.
	 */
	private const OTHER_ON_PURPOSE = array(
		'/feed| by other comments$/'              => 'A feed has no login, so no content is in it, nor the date of its last comment.',
		'/^(sitemaps|last changes)$/'             => 'They are made for everybody at once.',
		'/^calendar of the type$/'                => 'WordPress keeps one for everybody.',
		'/getTrackbackPings/'                     => 'It asks without a login.',
		'/dim-comment|comments\/\d+ with parent/' => 'The number of a post, but as that of a comment that does not exist.',
		'/^tree, parent.*, nothing/'              => 'A number of nothing is written as that of something hidden.',
		'/^change: tree, wp.* below nothing$/'    => 'Nobody can put a content below nothing, as with something hidden.',
		'/^change: (tree, .*(below_two below the one below two|above below the (one above|one below two|hidden one|hidden draft))|POST .*\/(\d+) with parent \4)$/' => 'Nothing can stand below itself. WordPress puts it at the top then, without a word.',
		'/^(change: )?tree, .*(by( number and)? parent|as asked|wp\.getPosts)/' => 'The number of a parent would be a sign, so nothing is in its order.',
	);

	/**
	 * Finds an ID of what is hidden, with some words around it.
	 */
	private const IDS = '/.{0,90}91827300[0-5].{0,60}/s';

	/**
	 * IDs of people by the name of their role in the test.
	 *
	 * @var array<string, int>
	 */
	private array $people = array();

	/**
	 * ID of a department.
	 *
	 * @var int
	 */
	private int $sales = 0;

	/**
	 * Whether one content can stand below another one.
	 *
	 * @var bool
	 */
	private bool $is_tree = false;

	public function set_up(): void {
		parent::set_up();
		Notices::register();
		register_taxonomy(
			self::TOPIC,
			array( ...array_values( self::TYPES ), 'post' ),
			array(
				'public'       => true,
				'show_in_rest' => true,
			)
		);
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$GLOBALS['wp_rest_server'] = null;
		self::allow_items_without_target();
	}

	public function tear_down(): void {
		Widening::remove();
		unregister_taxonomy( self::TOPIC );
		Notices::unregister();
		$GLOBALS['wp_rest_server'] = null;
		restore_error_handler();
		parent::tear_down();
		// WordPress keeps the schema of a type in the REST API as long as the type is registered, and there the taxonomy above would stand for all other tests.
		wp_cache_flush();
		Post_Type::register_type();
		Info_Pages::register_type();
		// A constant stays for the rest of the process, and with one of these WordPress behaves in another way in the tests that follow.
		foreach ( array( 'DOING_AUTOSAVE', 'DOING_AJAX', 'DOING_CRON', 'IFRAME_REQUEST', 'REST_REQUEST', 'XMLRPC_REQUEST', 'WP_ADMIN' ) as $constant ) {
			$this->assertFalse( defined( $constant ), "$constant is set for all other tests." );
		}
	}

	/**
	 * WordPress 6.7 warns in the admin about each item of a menu whose post was deleted. It is a fault of its own, and newer versions ask first whether the post is there.
	 */
	private static function allow_items_without_target(): void {
		$others = set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- All others stay errors.
			static function ( int $level, string $message, string $file = '', int $line = 0 ) use ( &$others ): bool {
				if ( str_ends_with( $file, '/wp-admin/includes/template.php' ) && preg_match( '/^Attempt to read property "(post_status|ID)" on null$/', $message ) ) {
					return true;
				}

				return null !== $others && (bool) $others( $level, $message, $file, $line );
			}
		);
	}

	/**
	 * Adds a person.
	 *
	 * @param string     $name       Name of the role in the test.
	 * @param string     $wp_role    Role in WordPress.
	 * @param int        $department Department they work in, or 0 for none.
	 * @param string     $role       Role in the intranet, or empty for none.
	 * @param Scope|null $scope      Area of it.
	 */
	private function person( string $name, string $wp_role, int $department = 0, string $role = '', ?Scope $scope = null ): void {
		$this->people[ $name ] = Grants::person(
			$role,
			$scope,
			array(
				'role'       => $wp_role,
				'user_login' => str_replace( ' ', '-', $name ),
				'user_pass'  => Ways::PASSWORD,
			)
		);
		if ( $department > 0 ) {
			Assignments::add( $this->people[ $name ], array( 'department' => $department ) );
		}
	}

	/**
	 * Sets up a site: people, contents everybody sees, and places that name the hidden one.
	 *
	 * @param string $type Content type.
	 * @param string $rule Rule of the hidden content, or empty for one department.
	 * @return array{Secret, Ways}
	 */
	private function site( string $type, string $rule = '' ): array {
		// One stands above and one below it.
		$this->is_tree = is_post_type_hierarchical( $type );
		$this->sales   = Departments::add( 'Sales' );
		$it            = Departments::add( 'IT' );
		$this->person( 'member', 'editor', $this->sales );
		// The contents of the plugin take a right in the intranet to work on them. Without one their author can only read them.
		$writes = Notices::TYPE !== $type;
		$this->person( 'author', 'editor', $it, $writes ? 'head_of_department' : '', $writes ? Scope::department( $this->sales ) : null );
		$this->person( 'other author', 'editor', $it );
		$this->person( 'employee', 'subscriber', $it );
		$this->person( 'editor of WordPress', 'editor', $it );
		$this->person( 'administrator of WordPress', 'administrator', $it );
		$this->person( 'head of another department', 'editor', $it, 'head_of_department', Scope::department( $it ) );
		$this->person( 'head', 'editor', 0, 'head_of_department', Scope::department( $this->sales ) );
		$this->person( 'administrator of the intranet', 'administrator', $it, Roles::ADMINISTRATOR );
		$this->person( 'somebody without an assignment', 'author' );
		$this->person( 'super admin', 'administrator' );
		if ( is_multisite() ) {
			grant_super_admin( $this->people['super admin'] );
		}
		$visible = array();
		foreach ( array( '2024-02-01', '2024-03-02', '2024-04-01', ...( $this->is_tree ? array( '2024-05-01', '2024-05-02' ) : array() ) ) as $day ) {
			$visible[] = wp_insert_post(
				array(
					// The address of a news item is its ID, and WordPress guesses one from its beginning. The next free ID can begin like that of the hidden one.
					'import_id'      => self::VISIBLE + count( $visible ),
					'post_type'      => $type,
					'post_status'    => 'publish',
					'post_title'     => "Visible $day",
					'post_content'   => 'For all',
					'post_date'      => "$day 12:00:00",
					'post_author'    => $this->people['other author'],
					'comment_status' => 'open',
				)
			);
			Notices::force( end( $visible ), 'organization' );
			wp_set_object_terms( end( $visible ), 'Common', self::TOPIC );
		}
		self::factory()->comment->create( array( 'comment_post_ID' => $visible[1] ) );
		$menu = wp_create_nav_menu( 'Ways' );
		foreach ( array( '', 'Own label' ) as $label ) {
			wp_update_nav_menu_item(
				$menu,
				0,
				array(
					'menu-item-type'      => 'post_type',
					'menu-item-object'    => $type,
					'menu-item-object-id' => Secret::CONTENT,
					'menu-item-title'     => $label,
					'menu-item-status'    => 'publish',
				)
			);
		}
		$page = self::factory()->post->create(
			array(
				'post_type'    => 'page',
				'post_title'   => 'With blocks',
				'post_date'    => '2024-04-02 12:00:00',
				'post_author'  => $this->people['other author'],
				'post_content' => home_url( '/?p=' . Secret::CONTENT ) . "\n\n" . '[gallery id="' . Secret::CONTENT . '"]',
			)
		);
		update_option( 'sticky_posts', array( Secret::CONTENT ) );
		// Otherwise the first request for it adds one.
		\WP_Theme_JSON_Resolver::get_user_global_styles_post_id();
		$secret = new Secret( $type, '' === $rule ? "departments-$this->sales" : $rule, $this->people['author'] );
		// Others name it as well: a picture of the hidden content stands above one that everybody sees, and that one can stand below it.
		update_post_meta( $visible[1], '_thumbnail_id', Secret::ATTACHMENT );
		$places = array();
		if ( $this->is_tree ) {
			$places = array_combine( array( 'above', 'below_two', 'below_one', 'deeper', 'below_top' ), $visible );
			$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $places['below_two'] ), array( 'ID' => $places['deeper'] ) );
			$secret->stand_among( $places['above'], $places['below_one'], $places['below_two'], $places['below_top'] );
			foreach ( $visible as $id ) {
				Notices::send_as( $id, "department-$this->sales" );
			}
		}

		return array( $secret, new Ways( $secret, $visible[1], $page, $places, "department-$this->sales", "department-$it" ) );
	}

	/**
	 * Switches pretty permalinks on or off, as a group of ways needs them. WordPress keeps them from one test to the next.
	 *
	 * @param string $group Group of ways.
	 */
	private function prepare( string $group ): void {
		$this->set_permalink_structure( 'pretty_pages' === $group ? '/%year%/%monthnum%/%day%/%postname%/' : '' );
		create_initial_taxonomies();
		Post_Type::register_type();
		Info_Pages::register_type();
		// The rules of a test with the module on would stay.
		$GLOBALS['wp_rewrite']->extra_rules_top = array_filter( $GLOBALS['wp_rewrite']->extra_rules_top, static fn ( string $query ): bool => ! str_contains( $query, Area_Page::VARIABLE ) );
		Area_Page::add_address();
		Notices::register();
		flush_rewrite_rules();
	}

	/**
	 * Has somebody ask on the ways of a group.
	 *
	 * @param Ways     $ways  Ways.
	 * @param string   $name  Name of the person, or `visitor`.
	 * @param string   $group Group of ways.
	 * @param string[] $only  Names of ways, or empty for all.
	 * @return array<string, string>
	 */
	private function ask( Ways $ways, string $name, string $group, array $only = array() ): array {
		wp_set_current_user( $this->people[ $name ] ?? 0 );
		$answers = $ways->ask( $group, $only );
		wp_set_current_user( 0 );

		return $answers;
	}

	/**
	 * Returns who must not see a content, with its type, the rule it has, for each group of ways, whether the module is switched off, and whether another plugin widens every query so that it would find the content.
	 *
	 * @return array<string, array{string, string, string, string, bool, bool}>
	 */
	public function outsiders(): array {
		// Whoever may do the most in WordPress and in the intranet, and whoever may do the least, ask on every way.
		$people = array(
			array( 'visitor', '', true ),
			array( 'employee', '', true ),
			array( 'administrator of WordPress', '', true ),
			array( 'administrator of the intranet', 'committee-4', true ),
			array( 'author', 'committee-4', true ),
			array( 'editor of WordPress', '', false ),
			array( 'head of another department', '', false ),
			array( 'somebody without an assignment', 'organization', false ),
		);
		if ( is_multisite() ) {
			$people[] = array( 'super admin', 'committee-4', true );
		}
		$all = array();
		foreach ( self::GROUPS as $group ) {
			foreach ( self::TYPES as $kind => $type ) {
				// Those who see it as long as the module is on.
				$all[ "$kind, $group: author, module off" ]                         = array( $type, 'author', '', $group, true, false );
				$all[ "$kind, $group: administrator of the intranet, module off" ]  = array( $type, 'administrator of the intranet', '', $group, true, false );
				$all[ "$kind, $group: administrator of WordPress, another plugin" ] = array( $type, 'administrator of WordPress', '', $group, false, true );
				if ( str_ends_with( $group, 'pages' ) || 'rest' === $group ) {
					$all[ "$kind, $group: visitor, another plugin" ] = array( $type, 'visitor', '', $group, false, true );
				}
				foreach ( $people as list( $name, $rule, $asks_everywhere ) ) {
					// Those in between take many minutes and are asked if somebody wants it, see README.md.
					if ( ! $asks_everywhere && in_array( $group, array( 'ajax', 'rest', 'rest_changes', 'xmlrpc' ), true ) && 'all' !== getenv( 'INTRAPRESS_LEAK_TEST' ) ) {
						continue;
					}
					if ( 'visitor' !== $name || ! in_array( $group, array( 'ajax', 'admin' ), true ) ) {
						$all[ "$kind, $group: $name" . ( str_starts_with( $rule, 'committee' ) ? ', committee' : '' ) ] = array( $type, $name, $rule, $group, false, false );
					}
				}
			}
		}

		return $all;
	}

	/**
	 * Holds that the ways take out the IDs of what they add and no others, also if a term of the site has the number the next post would get.
	 */
	public function test_an_answer_keeps_the_numbers_of_the_site(): void {
		global $wpdb;
		$this->prepare( 'rest_changes' );
		$ways  = $this->site( Post_Type::NAME )[1];
		$post  = self::factory()->post->create();
		$topic = get_term_by( 'slug', 'common', self::TOPIC )->term_id;
		foreach ( array( $wpdb->terms, $wpdb->term_taxonomy ) as $table ) {
			$wpdb->update( $table, array( 'term_id' => $post + 1 ), array( 'term_id' => $topic ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
		wp_cache_flush();
		$add    = 'change: POST /wp/v2/posts ';
		$change = 'change: POST /wp/v2/test_topic/' . ( $post + 1 ) . ' ';
		$found  = $this->ask( $ways, 'administrator of the intranet', 'rest_changes', array( $add, $change ) );
		$this->assertSame( array( $add, $change ), array_keys( $found ), 'The post is added first.' );
		$this->assertStringContainsString( '"id":NEW,', $found[ $add ] );
		$this->assertStringContainsString( '"id":' . ( $post + 1 ) . ',', $found[ $change ] );
		$this->assertStringNotContainsString( 'NEW', $found[ $change ] );
	}

	/**
	 * What differs would tell somebody that there is something, whether or not a word of it is in the answer.
	 *
	 * @dataProvider outsiders
	 *
	 * @param string $type    Content type.
	 * @param string $name    Name of the person.
	 * @param string $rule    Rule of the content, or empty for that of a department.
	 * @param string $group   Group of ways.
	 * @param bool   $is_off  Whether the module of the content is switched off.
	 * @param bool   $widens  Whether another plugin adds conditions with an OR that hold for the content.
	 */
	public function test_an_outsider_gets_the_same_answers_as_without_the_content( string $type, string $name, string $rule, string $group, bool $is_off, bool $widens ): void {
		update_option( (string) Audiences::module( $type )?->option(), $is_off ? '0' : '1' );
		$this->prepare( $group );
		list( $secret, $ways ) = $this->site( $type, $rule );
		if ( $widens ) {
			Widening::add_everywhere();
		}
		$this->ask( $ways, 'member', str_ends_with( $group, 'pages' ) ? $group : 'parts' );
		if ( 'admin' === $group ) {
			// The lists do some things only once in a request.
			$this->ask( $ways, $name, $group );
		}
		$with = $this->ask( $ways, $name, $group );
		$secret->remove();
		$without = $this->ask( $ways, $name, $group );
		$told    = array();
		foreach ( $with as $way => $answer ) {
			if ( ( $without[ $way ] ?? '' ) !== $answer ) {
				$told[ $way ] = self::difference( $answer, $without[ $way ] ?? '' );
			} elseif ( ! str_contains( $way, 'menu-items' ) && ! self::names_the_id( $type, $way ) && 1 === preg_match( self::IDS, self::without_known_ids( $answer ), $found ) ) {
				// WordPress takes the ID out of others when it deletes a content, so it would tell that there still is one.
				$told[ $way ] = $found[0];
			}
		}
		$this->assertGreaterThan( 5, count( $with ) );
		$this->assertSame( array(), $told, count( $told ) . ' of ' . count( $with ) . " ways tell the $name something about $type." );
	}

	/**
	 * Tells whether the question has the ID in it, so that an answer may repeat it. Some types have it as slug.
	 *
	 * @param string $type Content type.
	 * @param string $way  Name of the way.
	 * @return bool
	 */
	private static function names_the_id( string $type, string $way ): bool {
		return 1 === preg_match( self::IDS, $way ) || ( Numbered_Addresses::has( $type ) && ( str_ends_with( $way, ' with slug' ) || 'pretty, feed' === $way ) );
	}

	/**
	 * Returns who sees a content of each type, with the words they find on some of the ways.
	 *
	 * @return array<string, array{string, string, string, array<string, string[]>}>
	 */
	public function insiders(): array {
		$list = array( 'tree, list, 2 on a page, page 1' => array( 'title', 'draft_title' ), 'change: tree, form of below_one' => array( 'title' ), 'change: tree, form of below_one without a sender' => array( 'title' ), 'change: tree, Suggested Info Pages, by the mark' => array( 'title', 'draft_title' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$rest = array( 'tree, parent, the one above' => array( 'title' ), 'tree, parent, the top' => array( 'top_title' ), 'tree, parent_exclude, the top' => array( 'title' ), 'change: tree, pages of an area with most of them' => array( 'title' ), 'change: tree, pages of an area with one page' => array( 'top_title' ), 'change: tree, pages of an area with one page in the editor' => array( 'top_title' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$all  = array(
			'info pages in a tree, parts: member'        => array( Info_Pages::NAME, 'member', 'parts', array_fill_keys( array( 'tree, all', 'tree, under the one above', 'tree, query below the one above', 'tree, children of the one above', 'tree, block below the one above', ...( is_wp_version_compatible( '7.0' ) ? array( 'tree, breadcrumbs of below_one' ) : array() ), 'change: tree, navigation of an area with most of them', 'change: tree, navigation of below_one, divided' ), array( 'title' ) ) + array( 'tree, navigation of above' => array( 'title', 'top_title' ), 'change: tree, navigation of an area with one page' => array( 'top_title' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'info pages in a tree, parts: administrator of the intranet' => array( Info_Pages::NAME, 'administrator of the intranet', 'parts', array_fill_keys( array( 'change: tree, navigation of above, at home', 'change: tree, navigation of deeper, one area' ), array( 'title', 'top_title' ) ) ),
			'info pages in a tree, pages: member'        => array( Info_Pages::NAME, 'member', 'pages', array( 'tree, next to below_one' => array( 'title', 'top_title' ), 'change: tree, area with most of them' => array( 'title' ), 'change: tree, area with one page' => array( 'top_title' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'info pages in a tree, pretty pages: member' => array( Info_Pages::NAME, 'member', 'pretty_pages', array( 'change: tree, area with most of them, pretty' => array( 'title' ), 'change: tree, area with one page, pretty' => array( 'top_title' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'info pages in a tree, rest: author'         => array( Info_Pages::NAME, 'author', 'rest', $rest ),
			// The editor shows a block for a page only to those who may edit that one.
			'info pages in a tree, rest: administrator of the intranet' => array( Info_Pages::NAME, 'administrator of the intranet', 'rest', array( 'tree, info-pages of above in the editor' => array( 'title', 'top_title' ), 'tree, breadcrumbs of below_one in the editor' => array( 'title' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'info pages in a tree, admin: administrator of the intranet' => array( Info_Pages::NAME, 'administrator of the intranet', 'admin', $list ),
		);
		foreach ( self::TYPES as $kind => $type ) {
			foreach ( $this->finds( $type ) as $name => $case ) {
				$all[ "$kind, $name" ] = array( $type, ...$case );
			}
		}

		return $all;
	}

	/**
	 * Returns who finds which words on some of the ways. These are examples of each kind: the others are asked in the same manner.
	 *
	 * @param string $type Content type.
	 * @return array<string, array{string, string, array<string, string[]>}>
	 */
	private function finds( string $type ): array {
		$is_news = Post_Type::NAME === $type;
		$route   = (string) match ( $type ) {
			Post_Type::NAME  => '/intrapress/v1/news',
			Info_Pages::NAME => '/intrapress/v1/info-pages',
			default          => '/wp/v2/notices',
		};
		$content = Secret::CONTENT;
		$draft   = Secret::DRAFT;
		$file    = Secret::ATTACHMENT;
		$comment = Secret::COMMENT;
		$pages   = array(
			'archive'              => array( 'title', 'text' ),
			'search'               => array( 'title', 'text' ),
			'search for the start' => array( 'title' ),
			'search for the file'  => array( 'file_title' ),
			'year'                 => array( 'title' ),
			'author with type'     => array( 'title' ),
			'term of test_topic'   => array( 'title' ),
			'by slug'              => array( 'title', 'text', 'comment' ),
			'by the start of it'   => array( 'slug' ),
			'by old slug'          => array( 'slug' ),
			"$content by ID"       => array( 'slug' ),
			"$content by embed"    => array( 'title' ),
		);
		$parts   = array(
			'latest comments'      => array( 'title', 'comment' ),
			'query'                => array( 'title', 'text' ),
			'archives of the type' => array( 'title' ),
			'menu'                 => array( 'title' ),
			'link by name'         => array( 'title' ),
			'queries'              => array( 'title', 'text', 'file_title' ),
			'title and link'       => array( 'title', 'excerpt', 'slug', 'file_name' ),
		);
		$pretty  = array(
			'pretty'             => array( 'title', 'text' ),
			'pretty, start'      => array( 'slug' ),
			'pretty, no type'    => array( 'slug' ),
			'pretty, old slug'   => array( 'slug' ),
			'pretty, with a day' => array( 'slug' ),
			'pretty, month'      => array(),
		);
		if ( Info_Pages::NAME === $type ) {
			// WordPress keeps no old addresses for a type whose contents stand below each other, and takes what is behind the name of the type for a path, without a guess.
			unset( $pages['by old slug'], $pretty['pretty, old slug'], $pretty['pretty, start'] );
			// The ID of the one at the top begins in the same way and comes first. And more contents are visible, so this one is not among the first three of a block.
			unset( $pages['by the start of it'], $parts['query'] );
		}
		// Urgent, in a channel, and for the department of the member. The others see it for another reason.
		$own     = $is_news ? array_fill_keys( array( 'section urgent', 'section own_area', 'section channel', 'shortcode urgent', 'shortcode own_area', 'shortcode channel' ), array( 'title' ) ) : array();
		$section = $is_news ? array_fill_keys( array( "GET $route of the section channel", "GET $route of the section area" ), array( 'title', 'text' ) ) : array();
		// The list of an area has what somebody sees for any reason, on a page they see. The one here is for the whole organization, and the head has no assignment.
		$of_area = $is_news ? array_fill_keys( array( 'change: section area', 'change: shortcode area' ), array( 'title' ) ) : array();
		$drafts  = array( 'queries' => array( 'draft_title', 'draft_text' ) );
		// WordPress offers a type to other programs only if it says so, and those of the plugin do not.
		$ability = Notices::TYPE === $type && is_wp_version_compatible( '7.2' ) ? array( 'ability: the newest' => array( 'title', 'text', 'slug' ) ) : array();

		return array(
			'pages: member'                        => array( 'member', 'pages', $pages ),
			'pages: author'                        => array( 'author', 'pages', $pages + array( "$draft by preview" => array( 'draft_title' ) ) ),
			'pages: head'                          => array( 'head', 'pages', $pages + array( "$draft by preview" => array( 'draft_title' ) ) ),
			'pages: administrator of the intranet' => array( 'administrator of the intranet', 'pages', $pages ),
			'pretty pages: member'                 => array(
				'member',
				'pretty_pages',
				$pretty,
			),
			'parts: member'                        => array( 'member', 'parts', $parts + $own + $of_area ),
			'parts: author'                        => array( 'author', 'parts', array_merge_recursive( $parts, $drafts ) + $of_area ),
			'parts: head'                          => array( 'head', 'parts', array_merge_recursive( $parts, $drafts ) ),
			'parts: administrator of the intranet' => array( 'administrator of the intranet', 'parts', array_merge_recursive( $parts, $drafts ) + $of_area ),
			'rest: author'                         => array(
				'author',
				'rest',
				$ability + $section + array(
					"GET $route "                    => array( 'title', 'text' ),
					"GET $route with search"         => array( 'title', 'text' ),
					"GET $route/$content "           => array( 'title', 'text' ),
					"GET $route/$draft in the context edit" => array( 'draft_title', 'draft_text' ),
					"GET $route/$content/revisions " => array( 'revision_title', 'revision_text' ),
					'GET /wp/v2/search with search'  => array( 'title' ),
					'GET /wp/v2/comments '           => array( 'title', 'comment' ),
					"GET /wp/v2/comments/$comment "  => array( 'title', 'comment' ),
					'GET /wp/v2/media '              => array( 'file_title', 'file_name' ),
					"GET /wp/v2/media/$file "        => array( 'file_title', 'file_name' ),
					'GET /wp/v2/menu-items '         => array( 'title' ),
					"GET /wp/v2/block-renderer/core/post-content with post_id $content" => array( 'text' ),
					"GET /wp/v2/block-renderer/core/navigation-link with post_id $content" => array( 'title' ),
				),
			),
			'rest changes: author'                 => array(
				'author',
				'rest_changes',
				array(
					"change: POST $route/$content "   => array( 'slug' ),
					"change: DELETE $route/$draft "   => array( 'draft_text' ),
					"change: batch, normal, $content" => array( 'text' ),
				),
			),
			'ajax: administrator of the intranet'  => array(
				'administrator of the intranet',
				'ajax',
				array(
					"change: ajax wp-link-ajax $content"  => array( 'title', 'slug' ),
					"change: ajax find_posts $content"    => array( 'title' ),
					"change: ajax menu-quick-search $content" => array( 'title' ),
					"change: ajax menu-quick-search $draft, get-post-item" => array( 'draft_title' ),
					"change: ajax add-menu-item $content" => array( 'title' ),
					"change: ajax query-attachments $content" => array( 'file_title' ),
					"change: ajax get-attachment $file"   => array( 'file_title' ),
					"change: ajax send-attachment-to-editor $file" => array( 'file_name' ),
					"change: ajax get-comments $content"  => array( 'comment' ),
					"change: ajax get-revision-diffs $content" => array( 'title' ),
					"change: ajax get-permalink $content" => array( 'slug' ),
				),
			),
			'xmlrpc: author'                       => array(
				'author',
				'xmlrpc',
				array(
					"change: wp.getPost $content as the last one" => array( 'title', 'text' ),
					"change: wp.getPosts $content as a filter" => array( 'title', 'text' ),
					"change: wp.getRevisions $content with all fields" => array( 'revision_title' ),
					"change: wp.getMediaItem $file as the last one" => array( 'file_title' ),
					"change: wp.getMediaLibrary $content as a filter" => array( 'file_title' ),
					"change: wp.getComments $content as a public filter" => array( 'comment' ),
					"change: wp.getComment $comment as the last one" => array( 'comment' ),
					"change: blogger.getPost $content before the login" => array( 'text' ),
					"change: metaWeblog.getPost $content at the start" => array( 'title', 'text' ),
					'change: several at once' => array( 'title', 'text' ),
				),
			),
			'admin: administrator of the intranet' => array(
				'administrator of the intranet',
				'admin',
				array(
					'list of contents'     => array( 'title', 'draft_title' ),
					'list of drafts'       => array( 'draft_title' ),
					'list of the media'    => array( 'file_title', 'left_title' ),
					'list of the comments' => array( 'title', 'comment', 'held_comment' ),
					"comments of $content" => array( 'title', 'comment', 'held_comment' ),
					'dashboard'            => array( 'title', 'comment' ),
					'box of the menus'     => array( 'title' ),
					'menu as it is edited' => array( 'title' ),
					'custom fields'        => array( 'key' ),
					'links'                => array( 'title' ),
					'export of all'        => array( 'title', 'text', 'comment', 'file_title', 'key', 'value' ),
					'export of attachment' => array( 'file_title', 'left_title' ),
				),
			),
		);
	}

	/**
	 * Without this test the other one could be green because its questions are refused before WordPress looks for a post.
	 *
	 * @dataProvider insiders
	 *
	 * @param string                  $type    Content type.
	 * @param string                  $name  Name of the person.
	 * @param string                  $group Group of ways.
	 * @param array<string, string[]> $ways  Way to the places of the words that have to be in the answer.
	 */
	public function test_somebody_who_sees_the_content_finds_it_there( string $type, string $name, string $group, array $ways ): void {
		$this->prepare( $group );
		list( $secret, $all ) = $this->site( $type );
		$answers              = $this->ask( $all, $name, $group, array_keys( $ways ) );
		$missing              = array();
		foreach ( $ways as $way => $places ) {
			$found = isset( $answers[ $way ] ) ? $secret->found_in( $answers[ $way ] ) : array( 'No such way.' );
			if ( array() !== array_diff( $places, $found ) ) {
				$missing[ $way ] = $found;
			}
		}
		$this->assertSame( array(), $missing, "Too little on these ways to $type." );
	}

	/**
	 * Returns the groups of ways for each content type.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function groups(): array {
		$all = array();
		foreach ( self::TYPES as $kind => $type ) {
			foreach ( self::GROUPS as $group ) {
				$all[ "$kind, $group" ] = array( $type, $group );
			}
		}

		return $all;
	}

	/**
	 * Numbers, dates, neighbours and addresses are worked out again for what somebody sees. If that is everything, WordPress alone would say the same.
	 *
	 * @dataProvider groups
	 *
	 * @param string $type    Content type.
	 * @param string $group   Group of ways.
	 */
	public function test_somebody_who_sees_everything_gets_what_wordpress_says( string $type, string $group ): void {
		$this->prepare( $group );
		list( , $ways ) = $this->site( $type );
		// The file of a deleted content is seen by whoever uploaded it.
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_author' => $this->people['author'] ), array( 'ID' => Secret::LEFT ) );
		clean_post_cache( Secret::LEFT );
		// WordPress does some things only once in a request, such as printing a style.
		$this->ask( $ways, 'author', $group );
		$here = array_map( array( self::class, 'without_counters' ), $this->ask( $ways, 'author', $group ) );
		$this->leave_it_to_wordpress();
		wp_cache_flush();
		$there = array_map( array( self::class, 'without_counters' ), $this->ask( $ways, 'author', $group ) );
		$other = array();
		foreach ( $here as $way => $answer ) {
			$is_on_purpose = array() !== array_filter( array_keys( self::OTHER_ON_PURPOSE ), static fn ( string $pattern ): bool => 1 === preg_match( $pattern, $way ) );
			if ( ! $is_on_purpose && ( $there[ $way ] ?? '' ) !== $answer ) {
				$other[ $way ] = self::difference( $answer, $there[ $way ] ?? '' );
			}
		}
		$this->assertGreaterThan( 5, count( $here ) );
		$this->assertSame( array(), $other, count( $other ) . ' of ' . count( $here ) . ' ways say something else.' );
	}

	/**
	 * Takes out of an answer what is another one each time somebody asks: minutes, numbers WordPress counts up, and the way it writes an e-mail address. Also the links to an embed, which contents do not have, and
	 * the rules, the sender and the departments in an export: the first two belong to this site, the last ones need a right of their own. And the note of what a content was shown below, see `Tree_Queries::SHOWN`.
	 *
	 * @param string $answer Answer.
	 * @return string
	 */
	private static function without_counters( string $answer ): string {
		// WordPress asks for the authors in an export without an order.
		$author = '~<wp:author>.*?</wp:author>~s';
		preg_match_all( $author, $answer, $found );
		$authors = $found[0];
		sort( $authors );
		$answer = (string) preg_replace_callback(
			$author,
			static function () use ( &$authors ): string {
				return (string) array_shift( $authors );
			},
			$answer
		);

		return (string) preg_replace(
			array( '/,\\\\*"' . Tree_Queries::SHOWN . '\\\\*":\d+|<input type="hidden" name="' . Tree_Queries::SHOWN . '" value="\d+">/', '/\b\d\d:\d\d\b/', '/("(?:mn|ss|hh)\W{1,2}|"cur_(?:mn|hh)" value=")\d+/', '/("modified":)\d+/', '/(rand|_ajax_nonce)=\w+/', '/(meta[-_\[])\d+/', "/ id='\d+'/", '/(aria-label=\\\\?"[^"\\\\]*?) \d+(?=\\\\?")/', '/(menu-ways)-\d+/', '/<link rel=\W+alternate\W+title=\W+oEmbed[^>]*>(\\\\n)?/', '~\s*<category domain="(' . implode( '|', Term_Store::names() ) . ')".*?</category>~', '~\s*<wp:term>(?:(?!</wp:term>).)*<!\[CDATA\[intrapress_.*?</wp:term>~s' ),
			array( '', 'TIME', '$1N', '$1N', '$1=N', '$1N', ' id=N', '$1', '$1', '', '', '' ),
			html_entity_decode( $answer, ENT_QUOTES )
		);
	}

	/**
	 * Takes away every hook that limits what somebody sees. Contents have no embed for anybody, so the hook for that one stays. WordPress keeps the note that there is none with the page, which hid the difference as long as nothing took the note away.
	 *
	 * The navigation of an area passes over a draft, also for somebody who sees it. WordPress marks the one above as it is stored, which is not in the list then. So for that list, and no other, the hook that marks the one it shows stays.
	 */
	private function leave_it_to_wordpress(): void {
		$count = 0;
		foreach ( $GLOBALS['wp_filter'] as $name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					if ( array( Addresses::class, 'refuse_embed' ) === $callback['function'] ) {
						continue;
					}
					$class = is_array( $callback['function'] ) ? $callback['function'][0] : '';
					if ( str_starts_with( is_object( $class ) ? $class::class : $class, 'IntraPress\\Visibility\\' ) ) {
						remove_filter( $name, $callback['function'], $priority );
						++$count;
					}
				}
			}
		}
		$this->assertGreaterThan( 50, $count );
		add_filter( 'page_css_class', static fn ( array $classes, mixed $page, mixed $depth, array $arguments, mixed $current_id ): mixed => isset( $arguments[ Tree_Views::ABOVE ] ) ? Tree_Views::mark_parent( $classes, $page, $depth, $arguments, $current_id ) : $classes, 10, 5 );
	}

	/**
	 * A new route of WordPress or of the plugin with a place nobody filled yet would not be asked at all.
	 */
	public function test_every_route_is_asked(): void {
		list( , $ways ) = $this->site( Post_Type::NAME );
		wp_set_current_user( $this->people['administrator of the intranet'] );

		$this->assertSame( array(), $ways->unknown_routes(), 'Say in REST_Ways::places() what to put into these routes.' );
	}

	/**
	 * A type with other names in the REST API or without an archive has other ways. Whoever adds one has to look at them.
	 */
	public function test_every_content_type_is_known(): void {
		Notices::unregister();

		$this->assertEqualsCanonicalizing( array( Post_Type::NAME, Info_Pages::NAME ), Audiences::types(), 'Add the new type to `TYPES`, and its own ways to `Ways`.' );
	}

	/**
	 * Takes out of an answer where the ID stands because somebody has written it down there, in a text and in the label of a menu item, see docs/visibility.md.
	 *
	 * @param string $answer Answer.
	 * @return string
	 */
	private static function without_known_ids( string $answer ): string {
		return (string) preg_replace( '~/\?p=\d+(?=\\\\*n|\s|<|")|gallery id=\\\\*"\d+|#\d+ \(no title\)~', '', $answer );
	}

	/**
	 * Returns where two answers part.
	 *
	 * @param string $first  Answer.
	 * @param string $second Other one.
	 * @return string
	 */
	private static function difference( string $first, string $second ): string {
		$start = strspn( $first ^ $second, "\0" );

		return (string) preg_replace( '/\s+/', ' ', '…' . substr( $first, max( 0, $start - 90 ), 300 ) . ' ≠ …' . substr( $second, max( 0, $start - 90 ), 300 ) );
	}
}
