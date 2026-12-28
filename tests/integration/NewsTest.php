<?php
/**
 * Tests for the news.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Content_Rights;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Publication;
use IntraPress\Capabilities;
use IntraPress\Database\Installer;
use IntraPress\News\Details;
use IntraPress\News\Field;
use IntraPress\News\Post_Type;
use IntraPress\Options;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use IntraPress\Rewrite_Rules;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\News;
use IntraPress\Tests\Support\Notices;
use WP_Error;
use WP_Post;
use WP_UnitTestCase;
use const IntraPress\PLUGIN_FILE;

/**
 * Holds what a news item is, who may change it, and what it needs before it goes live, for everything that saves with the functions of WordPress. The forms and the REST API have tests of their own.
 *
 * @covers \IntraPress\Audience\Content_Rights
 * @covers \IntraPress\Audience\Publication
 * @covers \IntraPress\Capabilities
 * @covers \IntraPress\News\Details
 * @covers \IntraPress\News\Field
 * @covers \IntraPress\News\Post_Type
 * @covers \IntraPress\Rewrite_Rules
 */
final class NewsTest extends WP_UnitTestCase {

	/**
	 * Department of most items, and another one.
	 *
	 * @var int[]
	 */
	private array $departments;

	/**
	 * People by a name.
	 *
	 * @var array<string, int>
	 */
	private array $people;

	public function set_up(): void {
		parent::set_up();
		Departments::restore_fields();
		Field::register_all();
		$this->departments = array( Departments::add(), Departments::add( 'IT' ) );
		$this->people      = array(
			'author'               => Grants::person( 'editor', Scope::department( $this->departments[0] ) ),
			'colleague'            => Grants::person( 'editor', Scope::department( $this->departments[0] ) ),
			'head'                 => Grants::person( 'head_of_department', Scope::department( $this->departments[0] ) ),
			'other department'     => Grants::person( 'editor', Scope::department( $this->departments[1] ) ),
			'human resources'      => Grants::person( 'human_resources' ),
			'administrator'        => Grants::administrator(),
			'editor of everything' => Grants::person( 'editor' ),
			'WordPress'            => Grants::person( '', null, array( 'role' => 'administrator' ) ),
			'employee'             => Grants::person(),
		);
	}

	public function tear_down(): void {
		delete_option( Options::MODULE_NEWS );
		Post_Type::register_type();
		$this->set_permalink_structure( '' );
		parent::tear_down();
	}

	/**
	 * Returns a sender or rule for a department.
	 *
	 * @param int    $index Index of the department.
	 * @param string $kind  `department` for a sender, `departments` for a rule with the departments below.
	 * @return string
	 */
	private function key( int $index = 0, string $kind = 'departments' ): string {
		return "$kind-{$this->departments[ $index ]}";
	}

	/**
	 * Switches on addresses with names, as at the beginning of a request.
	 */
	private function use_addresses(): void {
		$this->set_permalink_structure( '/%postname%/' );
		Post_Type::register_type();
		Rewrite_Rules::renew();
	}

	/**
	 * Returns the names of those who have a right for an item.
	 *
	 * @param string $cap     Capability.
	 * @param int    $post_id ID of the item.
	 * @return string[]
	 */
	private function who( string $cap, int $post_id ): array {
		return array_keys( array_filter( $this->people, static fn ( int $user_id ): bool => user_can( $user_id, $cap, $post_id ) ) );
	}

	public function test_the_switch_takes_away_what_leads_to_it_but_not_the_type(): void {
		$type = get_post_type_object( Post_Type::NAME );
		$this->assertSame( array( true, true, true, true ), array( $type->public, $type->show_ui, $type->show_in_rest, $type->has_archive ) );

		update_option( Options::MODULE_NEWS, '0' );
		Post_Type::register_type();
		$type = get_post_type_object( Post_Type::NAME );
		$this->assertSame( array( false, false, false, false, false, false, false ), array( $type->public, $type->show_ui, $type->show_in_rest, $type->has_archive, $type->rewrite, $type->query_var, $type->show_in_nav_menus ) );
		$this->assertContains( Post_Type::NAME, \IntraPress\Audience\Audiences::types() );
		foreach ( $this->people as $user_id ) {
			$this->assertFalse( user_can( $user_id, Capabilities::EDIT_SOME_NEWS ) );
		}
	}

	public function test_the_address_has_the_id_and_no_title(): void {
		$this->use_addresses();
		$first  = News::add( post: array( 'post_title' => 'Closing of Munich' ) );
		$second = News::add( post: array( 'post_title' => 'Closing of Munich', 'post_name' => 'closing-of-munich' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		wp_set_current_user( $this->people['administrator'] );
		foreach ( array( $first, $second ) as $post_id ) {
			$this->assertSame( home_url( "/news/$post_id/" ), get_permalink( $post_id ) );
			foreach ( array( 'draft', 'pending', 'private', 'trash', 'publish' ) as $status ) {
				wp_update_post( array( 'ID' => $post_id, 'post_status' => $status, 'post_name' => 'secret' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
				$this->assertSame( (string) $post_id, get_post( $post_id )->post_name, $status );
			}
			$this->go_to( get_permalink( $post_id ) );
			$this->assertTrue( is_singular( Post_Type::NAME ) );
			$this->assertSame( $post_id, get_queried_object_id() );
		}
		$page = self::factory()->post->create( array( 'post_type' => 'page', 'post_title' => 'About us' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( 'about-us', get_post( $page )->post_name, 'Everything else keeps its title.' );
	}

	public function test_no_editor_offers_to_change_the_address(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->use_addresses();
		wp_set_current_user( $this->people['administrator'] );
		foreach ( array( 'draft', 'publish' ) as $status ) {
			$post_id = News::add( post: array( 'post_status' => $status ) );
			$this->assertSame( array( home_url( "/news/$post_id/" ), (string) $post_id ), get_sample_permalink( $post_id, 'Secret' ) );
			$this->assertStringNotContainsString( 'edit-slug', get_sample_permalink_html( $post_id ) );
		}
		$page = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$this->assertStringContainsString( 'edit-slug', get_sample_permalink_html( $page ) );
	}

	public function test_the_list_of_addresses_is_made_again_when_they_change(): void {
		$rules = static function (): bool {
			wp_cache_delete( 'alloptions', 'options' );
			return false !== get_option( 'rewrite_rules' );
		};
		$steps = array(
			'off'         => static fn (): bool => update_option( Options::MODULE_NEWS, '0' ),
			'on'          => static fn (): bool => update_option( Options::MODULE_NEWS, '1' ),
			'no choice'   => static fn (): bool => delete_option( Options::MODULE_NEWS ),
			'update'      => static function (): void {
				update_option( Options::DB_VERSION, 5 );
				Installer::maybe_upgrade();
			},
			'activated'   => static fn () => do_action( 'activate_' . plugin_basename( PLUGIN_FILE ), false ),
			'deactivated' => static fn () => do_action( 'deactivate_' . plugin_basename( PLUGIN_FILE ), false ),
		);
		foreach ( $steps as $name => $step ) {
			update_option( 'rewrite_rules', array( 'about/?$' => 'index.php' ) );
			$this->assertTrue( $rules(), $name );
			$step();
			$this->assertFalse( $rules(), $name );
		}
		update_option( 'rewrite_rules', array( 'about/?$' => 'index.php' ) );
		Installer::maybe_upgrade();
		$this->assertTrue( $rules(), 'A site that is current keeps it.' );
	}

	public function test_an_archive_and_no_feeds(): void {
		$this->use_addresses();
		$rules = array_filter( $GLOBALS['wp_rewrite']->wp_rewrite_rules(), static fn ( string $query ): bool => str_contains( $query, Post_Type::NAME ) );
		$this->assertArrayHasKey( 'news/?$', $rules );
		$this->assertSame( array(), array_filter( $rules, static fn ( string $query, string $rule ): bool => str_starts_with( $rule, 'news/' ) && str_contains( $query, 'post_type=' ) && str_contains( $query, 'feed=' ), ARRAY_FILTER_USE_BOTH ) );
	}

	/**
	 * What is changed reaches the same people as something new, so the rights are those for the sender and everybody it is meant for.
	 */
	public function test_who_may_change_an_item(): void {
		$sales  = $this->key( 0, 'department' );
		$own    = array( 'author', 'colleague', 'head', 'administrator', 'editor of everything' );
		$whole  = array( 'administrator', 'editor of everything' );
		$add    = fn ( string $sender, array $rules, string $status ): int => News::add( $sender, $rules, array( 'post_status' => $status, 'post_author' => $this->people['author'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$expect = function ( array $edit, array $publish, array $delete, int $post_id, string $what ): void {
			$this->assertSame( array( $edit, $publish, $delete ), array( $this->who( 'edit_post', $post_id ), $this->who( 'publish_post', $post_id ), $this->who( 'delete_post', $post_id ) ), $what );
		};
		foreach ( array( 'draft', 'pending', 'publish', 'private', 'trash' ) as $status ) {
			$expect( $own, $own, $own, $add( $sales, array( $this->key() ), $status ), "In their department, $status." );
			// Nobody else sees it before it is meant for somebody.
			$begun = array( 'author', 'administrator', 'editor of everything' );
			$expect( $begun, $begun, $begun, $add( $sales, array(), $status ), "For nobody yet, $status." );
			$expect( $whole, $whole, $whole, $add( $sales, array( $this->key(), $this->key( 1 ) ), $status ), "For another department as well, $status." );
			$expect( $whole, $whole, $whole, $add( 'organization', array( $this->key() ), $status ), "In the name of the organization, $status." );
			$human = array( 'human resources', 'administrator', 'editor of everything' );
			$expect( $human, $human, $human, $add( 'human_resources', array( 'organization' ), $status ), "Human resources to everybody, $status." );
		}
		// Whoever has begun has not chosen a sender yet.
		foreach ( array( 'draft', 'pending' ) as $status ) {
			$expect( array( 'author', ...$whole ), $whole, array( 'author', ...$whole ), $add( '', array(), $status ), "Without a sender, $status." );
		}
		$expect( $whole, $whole, $whole, $add( '', array(), 'publish' ), 'Without a sender it cannot be out, and other code has done it.' );

		$this->assertFalse( Content_Rights::may( $this->people['colleague'], Right::Edit, get_post( $add( '', array(), 'draft' ) ) ), 'Not even if they see it.' );

		// Whoever has lost the right to write has begun for nothing.
		$this->people['author'] = $this->people['employee'];
		$expect( $whole, $whole, $whole, $add( '', array(), 'draft' ), 'Nobody writes without a role.' );
	}

	/**
	 * No role of ours is without the right to publish, but an own role can be.
	 */
	public function test_who_may_not_publish_changes_only_what_is_not_out(): void {
		$roles = new \ReflectionProperty( Roles::class, 'roles' );
		$roles->setValue( null, array( 'writer' => new Role( 'writer', array( Scope_Type::Department ), array( Module::News->value => array( Right::Create, Right::Edit, Right::Delete ) ) ) ) + Roles::all() );
		$this->people = array( 'writer' => Grants::person( 'writer', Scope::department( $this->departments[0] ) ) );
		$can          = array();
		foreach ( array( 'draft', 'pending', 'publish', 'private' ) as $status ) {
			$post_id        = News::add( $this->key( 0, 'department' ), array( $this->key() ), array( 'post_status' => $status ) );
			$can[ $status ] = $this->who( 'edit_post', $post_id );
			wp_trash_post( $post_id );
			$this->assertSame( $can[ $status ], $this->who( 'edit_post', $post_id ), "From the Trash it comes back as it was, $status." );
			$this->assertSame( array( 'writer' ), $this->who( 'delete_post', $post_id ) );
		}
		$roles->setValue( null, null );
		$this->assertSame( array( 'draft' => array( 'writer' ), 'pending' => array( 'writer' ), 'publish' => array(), 'private' => array() ), $can ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
	}

	/**
	 * Whoever takes the last rule away has taken it back without the right to withdraw it, and nobody sees why it is gone.
	 */
	public function test_what_is_out_keeps_an_audience(): void {
		wp_set_current_user( $this->people['author'] );
		foreach ( array( 'publish', 'private', 'draft' ) as $status ) {
			$post_id = News::add( $this->key( 0, 'department' ), array( $this->key() ), array( 'post_status' => $status ) );
			$may     = Capabilities::may_send_as( $post_id );
			$errors  = array( Editor::refusal( $post_id, null, array(), $may ), Editor::address( $post_id, null, array(), $may ) );
			$this->assertSame( 'draft' === $status ? array( null, null ) : array_fill( 0, 2, 'intrapress_cannot_publish' ), array_map( static fn ( ?\WP_Error $error ): ?string => $error?->get_error_code(), $errors ), $status );
			$this->assertSame( 'draft' === $status ? array() : array( $this->key() ), News::stored( $post_id )[2] );
		}
	}

	/**
	 * Fewer readers need no right, but a committee stays: somebody would open what was only for its members.
	 */
	public function test_a_committee_is_not_taken_away_before_the_text_is_stored(): void {
		$post_id = News::add( $this->key( 0, 'department' ), array( $this->key(), $this->key( 1 ) ) );
		Notices::force( $post_id, 'committee-4' );
		wp_set_current_user( $this->people['administrator'] );
		$may = Capabilities::may_send_as( $post_id );
		$this->assertInstanceOf( \WP_Error::class, Editor::withhold( $post_id, array( 'committee-4', $this->key( 1 ) ), $may ) );
		$this->assertSame( array( 'committee-4', $this->key(), $this->key( 1 ) ), News::stored( $post_id )[2] );
		$this->assertNull( Editor::withhold( $post_id, array( $this->key( 1 ) ), $may ) );
		$this->assertSame( array( 'committee-4', $this->key() ), News::stored( $post_id )[2] );
	}

	public function test_an_unknown_sender_or_rule_closes_an_item_to_everybody(): void {
		foreach ( array( \IntraPress\Audience\Senders::TAXONOMY, \IntraPress\Audience\Audiences::TAXONOMY ) as $taxonomy ) {
			$post_id = News::add();
			wp_set_object_terms( $post_id, 'planet-1', $taxonomy, true );
			foreach ( array( 'edit_post', 'publish_post', 'delete_post' ) as $cap ) {
				$this->assertSame( array(), $this->who( $cap, $post_id ), "$taxonomy, $cap" );
			}
		}
	}

	public function test_a_revision_follows_its_item(): void {
		$post_id  = News::add( $this->key( 0, 'department' ), array( $this->key() ), array( 'post_status' => 'draft' ) );
		$revision = wp_save_post_revision( $post_id );
		$this->assertIsInt( $revision );
		$this->assertSame( $this->who( 'edit_post', $post_id ), $this->who( 'edit_post', $revision ) );
		$this->assertNotContains( 'other department', $this->who( 'edit_post', $revision ) );
	}

	/**
	 * Without an item the question is whether somebody may do it anywhere. It opens the screens.
	 */
	public function test_who_finds_the_screens(): void {
		$type = get_post_type_object( Post_Type::NAME )->cap;
		$all  = array( 'author', 'colleague', 'head', 'other department', 'human resources', 'administrator', 'editor of everything' );
		foreach ( array( $type->create_posts, $type->edit_posts, $type->publish_posts, $type->delete_posts ) as $cap ) {
			$this->assertSame( $all, array_keys( array_filter( $this->people, static fn ( int $user_id ): bool => user_can( $user_id, $cap ) ) ), $cap );
		}
	}

	/**
	 * Tries to give an item a status and says what became of it.
	 *
	 * @param int                  $post_id ID of the item.
	 * @param string               $status  Status.
	 * @param array<string, mixed> $more    More data.
	 * @return array{string, string|null} Status, and what is missing or why it was refused.
	 */
	private function change( int $post_id, string $status, array $more = array() ): array {
		$saved = wp_update_post( array( 'ID' => $post_id, 'post_status' => $status ) + $more, true ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( $post_id, $saved );
		$data = Publication::refusal_of( $post_id )?->get_error_data();

		return array( get_post( $post_id )->post_status, null === $data ? null : ( isset( $data['params'] ) ? (string) array_key_first( $data['params'] ) : (string) $data['status'] ) );
	}

	public function test_nothing_goes_live_without_title_sender_and_audience(): void {
		wp_set_current_user( $this->people['administrator'] );
		$organization = array( 'organization' );
		$draft        = array( 'post_status' => 'draft' );
		foreach ( array( 'publish', 'private', 'future' ) as $status ) {
			$more = 'future' === $status ? array( 'post_date' => '2199-01-01 08:00:00', 'edit_date' => true ) : array(); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			foreach ( array( '', ' ', '&nbsp;', '<b></b>', "\u{200B}" ) as $title ) {
				$this->assertSame( array( 'draft', 'title' ), $this->change( News::add( 'organization', $organization, array( 'post_title' => $title ) + $draft ), $status, $more ), "$status, '$title'" );
			}
			$this->assertSame( array( 'draft', 'sender' ), $this->change( News::add( '', $organization, $draft ), $status, $more ), $status );
			$this->assertSame( array( 'draft', 'audience' ), $this->change( News::add( 'organization', array(), $draft ), $status, $more ), $status );
			$this->assertSame( array( $status, null ), $this->change( News::add( 'organization', $organization, $draft ), $status, $more ), $status );
			$this->assertSame( array( $status, null ), $this->change( News::add( 'organization', $organization, array( 'post_title' => '0' ) + $draft ), $status, $more ), $status );
		}
	}

	public function test_a_new_item_becomes_a_draft_instead(): void {
		wp_set_current_user( $this->people['administrator'] );
		$post_id = wp_insert_post( array( 'post_type' => Post_Type::NAME, 'post_title' => 'New', 'post_status' => 'publish' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$post    = get_post( $post_id );
		$this->assertSame( array( 'draft', '0000-00-00 00:00:00' ), array( $post->post_status, $post->post_date_gmt ), 'A draft has no date until it is published.' );
		$this->assertSame( 0, did_action( 'publish_' . Post_Type::NAME ) );
		$this->assertInstanceOf( WP_Post::class, $post );

		// The screen for a new item stores an empty one first.
		$empty = wp_insert_post( array( 'post_type' => Post_Type::NAME, 'post_title' => 'Auto Draft', 'post_status' => 'auto-draft' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One item.
		$this->assertSame( array( 'draft', 'sender' ), $this->change( $empty, 'publish' ) );
	}

	public function test_only_whoever_may_write_to_all_of_them_publishes(): void {
		$both  = array( $this->key(), $this->key( 1 ) );
		$sales = $this->key( 0, 'department' );
		foreach ( array_diff_key( $this->people, array( 'WordPress' => 0, 'employee' => 0 ) ) as $who => $user_id ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$is_whole = in_array( $who, array( 'administrator', 'editor of everything' ), true );
			$is_sales = $is_whole || in_array( $who, array( 'author', 'colleague', 'head' ), true );
			$items    = array(
				array( $is_sales, News::add( $sales, array( $this->key() ), array( 'post_status' => 'draft' ) ) ),
				array( $is_whole, News::add( $sales, $both, array( 'post_status' => 'draft' ) ) ),
				array( $is_whole, News::add( 'organization', array( $this->key() ), array( 'post_status' => 'draft' ) ) ),
				array( $is_whole || 'human resources' === $who, News::add( 'human_resources', array( 'organization' ), array( 'post_status' => 'draft' ) ) ),
			);
			wp_set_current_user( $user_id );
			foreach ( $items as $index => list( $may, $post_id ) ) {
				$this->assertSame( $may ? array( 'publish', null ) : array( 'draft', '403' ), $this->change( $post_id, 'publish' ), "$who, $index" );
			}
		}
	}

	/**
	 * WordPress asks nobody for a right to withdraw something or to write the Trash into a form.
	 */
	public function test_withdrawing_and_the_trash_need_a_right(): void {
		foreach ( array( 'draft', 'pending', 'trash' ) as $status ) {
			$post_id = News::add( $this->key( 0, 'department' ), array( $this->key() ) );
			wp_set_current_user( $this->people['other department'] );
			$this->assertSame( array( 'publish', '403' ), $this->change( $post_id, $status ), $status );
			wp_set_current_user( $this->people['colleague'] );
			$this->assertSame( array( $status, null ), $this->change( $post_id, $status ), $status );
		}
		wp_set_current_user( $this->people['other department'] );
		$this->assertSame( array( 'trash', '403' ), $this->change( $post_id, 'draft' ) );
		wp_set_current_user( $this->people['colleague'] );
		$this->assertSame( array( 'draft', null ), $this->change( $post_id, 'draft' ) );
	}

	/**
	 * What a refusal leaves behind must not go live at another time than before.
	 */
	public function test_a_refusal_keeps_the_date(): void {
		$date    = array( 'post_date' => '2199-01-01 08:00:00', 'post_date_gmt' => '2199-01-01 08:00:00' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$post_id = News::add( $this->key( 0, 'department' ), array( $this->key() ), array( 'post_status' => 'future' ) + $date );
		$this->assertSame( 'future', get_post( $post_id )->post_status );
		wp_set_current_user( $this->people['other department'] );
		$this->assertSame( array( 'future', '403' ), $this->change( $post_id, 'publish', array( 'post_date' => '2026-01-01 08:00:00', 'post_date_gmt' => '2026-01-01 08:00:00', 'edit_date' => true ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( array_values( $date ), array( get_post( $post_id )->post_date, get_post( $post_id )->post_date_gmt ) );

		wp_set_current_user( $this->people['administrator'] );
		$draft = News::add( '', array(), array( 'post_status' => 'draft' ) );
		$this->assertSame( array( 'draft', 'sender' ), $this->change( $draft, 'publish' ) );
		$this->assertSame( '0000-00-00 00:00:00', get_post( $draft )->post_date_gmt );
	}

	public function test_what_is_out_keeps_its_title(): void {
		wp_set_current_user( $this->people['administrator'] );
		$post_id = News::add( post: array( 'post_title' => 'It\'s "here" \\ there' ) );
		wp_update_post( array( 'ID' => $post_id, 'post_title' => '', 'post_content' => 'New' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( array( 'It\'s "here" \\ there', 'New' ), array( get_post( $post_id )->post_title, get_post( $post_id )->post_content ) );
		$draft = News::add( post: array( 'post_status' => 'draft' ) );
		wp_update_post( array( 'ID' => $draft, 'post_title' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( '', get_post( $draft )->post_title, 'A draft may be incomplete.' );
	}

	public function test_an_urgent_item_needs_an_end_and_no_item_goes_live_after_its_end(): void {
		wp_set_current_user( $this->people['administrator'] );
		$later = Details::moment( time() + HOUR_IN_SECONDS );
		$past  = Details::moment( time() - HOUR_IN_SECONDS );
		$cases = array(
			'urgent without an end' => array( new Details( is_urgent: true ), 'end' ),
			'urgent with an end'    => array( new Details( is_urgent: true, end: $later ), null ),
			'pinned without an end' => array( new Details( is_pinned: true ), null ),
			'over'                  => array( new Details( end: $past ), 'end' ),
			'urgent and over'       => array( new Details( is_urgent: true, end: $past ), 'end' ),
			'pinned with an end'    => array( new Details( is_pinned: true, end: $later ), null ),
		);
		foreach ( $cases as $name => list( $details, $missing ) ) {
			$post_id = News::add( post: array( 'post_status' => 'draft' ), details: $details );
			$this->assertSame( array( null === $missing ? 'publish' : 'draft', $missing ), $this->change( $post_id, 'publish' ), $name );
		}
		$post_id = News::add( post: array( 'post_status' => 'draft' ), details: new Details( end: $later ) );
		$this->assertSame( array( 'draft', 'end' ), $this->change( $post_id, 'future', array( 'post_date' => '2199-01-01 08:00:00', 'post_date_gmt' => '2199-01-01 08:00:00', 'edit_date' => true ) ), 'It would be over before it begins.' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
	}

	/**
	 * Cron would let it out all the same, into no list.
	 */
	public function test_no_item_is_scheduled_for_a_moment_after_its_end(): void {
		wp_set_current_user( $this->people['administrator'] );
		$day     = static fn ( int $days ): array => array( 'post_date' => Details::moment( time() + $days * DAY_IN_SECONDS ), 'post_date_gmt' => Details::moment( time() + $days * DAY_IN_SECONDS ), 'edit_date' => true ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One date.
		$details = new Details( end: Details::moment( time() + 5 * DAY_IN_SECONDS ) );
		$post_id = News::add( post: array( 'post_status' => 'future' ) + $day( 1 ), details: $details );
		$this->assertSame( array( 'future', null ), $this->change( $post_id, 'future', $day( 3 ) ) );
		$this->assertSame( array( 'future', 'end' ), $this->change( $post_id, 'future', $day( 7 ) ) );
		$this->assertSame( $day( 3 )['post_date_gmt'], get_post( $post_id )->post_date_gmt );
		$this->assertSame( array( 'publish', null ), $this->change( $post_id, 'publish', $day( 0 ) ) );
		$this->assertSame( array( 'publish', 'end' ), $this->change( $post_id, 'future', $day( 7 ) ), 'What is out as well.' );
		$this->assertSame( array( 'future', null ), $this->change( $post_id, 'future', $day( 3 ) ) );
	}

	/**
	 * A post has no audience: what was meant for a few would be open to everybody.
	 */
	public function test_an_item_keeps_its_type_and_nothing_else_becomes_one(): void {
		wp_set_current_user( $this->people['administrator'] );
		$item = News::add();
		$post = self::factory()->post->create( array( 'post_title' => 'About us' ) );
		foreach ( array( $item => 'post', $post => Post_Type::NAME ) as $post_id => $type ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$before = get_post( $post_id )->to_array();
			foreach ( array( $type, 'attachment' ) as $new ) {
				if ( 'attachment' === $new && 'post' === $before['post_type'] ) {
					continue;
				}
				$change = array( 'post_type' => $new, 'post_author' => $this->people['WordPress'], 'post_content' => 'It\\\'s new', 'comment_status' => 'closed' === $before['comment_status'] ? 'open' : 'closed' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One change.
				$this->assertInstanceOf( WP_Error::class, wp_update_post( array( 'ID' => $post_id ) + $change, true ) );
				$this->assertSame( $before, get_post( $post_id )->to_array() );

				// Another plugin can also do it at the last moment.
				$switch = static fn ( array $data ): array => $change + $data;
				add_filter( 'wp_insert_post_data', $switch, 1000 );
				wp_update_post( array( 'ID' => $post_id, 'post_content' => 'New' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
				remove_filter( 'wp_insert_post_data', $switch, 1000 );
				$this->assertSame( $before, get_post( $post_id )->to_array() );
				$this->assertSame( 'It\'s new', wp_unslash( Publication::text_with_other_type( $post_id )['post_content'] ) );
			}
		}
		wp_update_post( array( 'ID' => $post, 'post_type' => 'page' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( 'page', get_post( $post )->post_type );
	}

	public function test_nobody_opens_comments(): void {
		$post_id = News::add( post: array( 'comment_status' => 'open', 'ping_status' => 'open' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		wp_update_post( array( 'ID' => $post_id, 'comment_status' => 'open' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
		$this->assertSame( array( 'closed', 'closed' ), array( get_post( $post_id )->comment_status, get_post( $post_id )->ping_status ) );
	}

	public function test_an_item_that_is_out_keeps_its_title_also_if_its_new_status_is_refused(): void {
		wp_set_current_user( $this->people['administrator'] );
		$post_id = News::add();
		$this->assertSame( array( 'publish', 'title' ), $this->change( $post_id, 'private', array( 'post_title' => '' ) ) );
		$this->assertSame( 'News item', get_post( $post_id )->post_title );
		wp_set_current_user( $this->people['WordPress'] );
		$this->assertSame( array( 'publish', '403' ), $this->change( $post_id, 'draft', array( 'post_title' => '' ) ) );
		$this->assertSame( 'News item', get_post( $post_id )->post_title );

		wp_set_current_user( $this->people['administrator'] );
		$draft = News::add( post: array( 'post_status' => 'draft' ) );
		$this->assertSame( array( 'draft', 'title' ), $this->change( $draft, 'publish', array( 'post_title' => '' ) ) );
		$this->assertSame( '', get_post( $draft )->post_title, 'A draft may be without one.' );
	}

	public function test_only_what_is_set_is_stored(): void {
		$post_id = News::add();
		$rows    = static fn (): array => array_filter( array_keys( get_post_meta( $post_id ) ), static fn ( string $key ): bool => str_contains( $key, 'intrapress' ) );
		$this->assertSame( array(), $rows() );
		$full    = new Details( true, true, '2199-12-31 22:59:00' );
		$this->assertTrue( $full->store( $post_id ) );
		$this->assertEquals( $full, Details::of( $post_id ) );
		$this->assertEqualsCanonicalizing( array( '_intrapress_urgent', '_intrapress_pinned', '_intrapress_end' ), $rows() );
		$this->assertTrue( ( new Details() )->store( $post_id ) );
		$this->assertSame( array(), $rows() );
	}

	public function test_urgent_counts_only_until_its_end(): void {
		$end     = '2026-12-31 22:59:00';
		$moment  = (int) strtotime( "$end UTC" );
		$details = new Details( is_urgent: true, end: $end );
		$this->assertSame( array( true, false ), array( $details->is_urgent_at( $moment - 1 ), $details->is_over_at( $moment - 1 ) ) );
		$this->assertSame( array( false, true ), array( $details->is_urgent_at( $moment ), $details->is_over_at( $moment ) ) );
		$this->assertFalse( ( new Details( is_urgent: true ) )->is_urgent_at( $moment ), 'Without an end it never counts.' );
		$this->assertFalse( ( new Details() )->is_over_at( PHP_INT_MAX >> 20 ) );
		$this->assertSame( $end, Details::moment( $moment + 59 ) );

		// Other code can write what is none.
		$post_id = News::add();
		update_post_meta( $post_id, Field::End->key(), 'tomorrow' );
		$this->assertTrue( Details::of( $post_id )->is_over_at( 0 ), 'It leaves the lists.' );
	}

	/**
	 * A right for the item is not enough there, since none of these ways knows that an urgent item needs an end.
	 */
	public function test_wordpress_writes_none_of_the_fields(): void {
		$post_id = News::add();
		foreach ( Field::cases() as $field ) {
			foreach ( array( 'add_post_meta', 'edit_post_meta', 'delete_post_meta' ) as $cap ) {
				$this->assertFalse( user_can( $this->people['administrator'], $cap, $post_id, $field->key() ), "$cap, $field->value" );
			}
		}
	}

	public function test_cron_and_wp_cli_are_not_asked(): void {
		wp_set_current_user( 0 );
		$post_id = News::add( '', array(), array( 'post_status' => 'draft' ) );
		$this->assertSame( array( 'publish', null ), $this->change( $post_id, 'publish' ) );
		wp_set_current_user( $this->people['administrator'] );
		$post = self::factory()->post->create( array( 'post_status' => 'draft', 'post_title' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One post.
		$this->assertSame( array( 'publish', null ), $this->change( $post, 'publish' ), 'Posts of WordPress are none of the business of the plugin.' );
	}
}
