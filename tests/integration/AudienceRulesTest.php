<?php
/**
 * Tests for the rules of an audience and how they are stored.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Areas;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Audience\Rule_Type;
use IntraPress\Capabilities;
use IntraPress\Database\Schema;
use IntraPress\Info_Pages\Post_Type as Info_Pages;
use IntraPress\Locations\Post_Type;
use IntraPress\News\Post_Type as News;
use IntraPress\Options;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Department_Field;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\Meanwhile;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Query_Count;
use IXR_Error;
use WP_Error;
use wp_xmlrpc_server;
use WP_UnitTestCase;

/**
 * Covers what a rule can say, who may choose it, and that only the editor writes it.
 *
 * @covers \IntraPress\Audience\Rule
 * @covers \IntraPress\Audience\Rules
 * @covers \IntraPress\Audience\Areas
 * @covers \IntraPress\Audience\Audiences
 * @covers \IntraPress\Audience\Editor
 * @covers \IntraPress\Audit\Audience_Changes
 */
final class AudienceRulesTest extends WP_UnitTestCase {

	public function set_up(): void {
		parent::set_up();
		Notices::register();
	}

	public function tear_down(): void {
		Notices::unregister();
		parent::tear_down();
	}

	/**
	 * Returns keys and whether this version knows them.
	 *
	 * @return array<string, array{string, bool}>
	 */
	public function data_keys(): array {
		$known   = array( 'organization', 'department-12', 'departments-12', 'location-3', 'region-5', 'position-7', 'committee-9', 'departments-12-location-3', 'department-12-region-5', 'departments-12-location-3-position-7', 'department-12-position-7', 'location-3-position-7', 'region-5-position-7' );
		$unknown = array(
			'',
			'everybody',
			'project-group-4',
			'organization-1',
			'organization-location-3',
			'department',
			'department-',
			'department-0',
			'department-012',
			'department--12',
			'department-12-',
			'department-12-project-group-4',
			'project-group-4-department-12',
			'department-12-department-13',
			'department-12-departments-12',
			'location-3-department-12',
			'location-3-region-5',
			'location-3-location-3',
			'committee-9-location-3',
			'committees-9',
			'Department-12',
			"department-12\n",
			'department-99999999999999999999',
			'departments-12-location-3-position-7-2',
		);
		$data    = array();
		foreach ( $known as $key ) {
			$data[ $key ] = array( $key, true );
		}
		foreach ( $unknown as $key ) {
			$data[ "unknown: $key" ] = array( $key, false );
		}

		return $data;
	}

	/**
	 * A part that is not understood must not get lost, since the rule would reach more people without it.
	 *
	 * @dataProvider data_keys
	 *
	 * @param string $key      Key.
	 * @param bool   $is_known Whether it is a rule.
	 */
	public function test_a_key_is_read_as_a_whole_or_not_at_all( string $key, bool $is_known ): void {
		$this->assertSame( $is_known ? $key : null, Rule::from_key( $key )?->key(), 'A part that got lost would open a content to more people.' );
		$this->assertSame( ! $is_known || str_starts_with( $key, 'committee' ), Rule::is_closed( $key ) );
	}

	/**
	 * Of thousands of keys a pattern says whether they are closed. Where it says "open", the rule must be known, or a content for a committee would open to others.
	 */
	public function test_no_key_is_open_that_is_not_known(): void {
		$parts = array( 'organization', 'department-', 'departments-', 'location-', 'region-', 'position-', 'committee-', '-location-', '-region-', '-position-', '-', '0', '1', '12', '999999999999999999', '9999999999999999999', "\n", ' ', 'D' );
		$open  = 0;
		for ( $i = 0; $i < 20000; $i++ ) {
			$key  = implode( '', array_map( static fn (): string => $parts[ wp_rand( 0, count( $parts ) - 1 ) ], range( 1, wp_rand( 1, 5 ) ) ) );
			$rule = Rule::from_key( $key );
			$this->assertSame( null === $rule || Rule_Type::Committee === $rule->type, Rule::is_closed( $key ), (string) wp_json_encode( $key ) );
			$open += Rule::is_closed( $key ) ? 0 : 1;
		}
		$this->assertGreaterThan( 100, $open );
	}

	public function test_a_rule_that_says_nothing_cannot_be_made(): void {
		$this->assertNull( Rule::place() );
		$this->assertNull( Rule::place( with_sub_departments: true ) );
		$this->assertNull( Rule::place( -1, 3 ) );
		$this->assertNull( Rule::place( 0, 3, 5 ), 'A location is in a region or not, so both are no rule.' );
		$this->assertNull( Rule::committee( 0 ) );
	}

	public function test_a_rule_is_named_for_people(): void {
		$company = Departments::add( 'Company' );
		$sales   = Departments::add( 'Sales', $company );
		$lead    = Departments::add_position( 'Lead' );
		$hamburg = Locations::add( array(), array( 'post_title' => 'Hamburg' ) );
		$north   = self::factory()->term->create(
			array(
				'taxonomy' => Post_Type::REGION,
				'name'     => 'North',
			)
		);
		$this->assertSame( 'The whole organization', Rule::organization()->label() );
		$this->assertSame( 'Sales (Company) with sub-departments, Hamburg, Lead', Rule::place( $sales, $hamburg, 0, $lead )->label() );
		$this->assertSame( 'Sales (Company) without sub-departments, North', Rule::place( $sales, 0, $north, 0, false )->label() );
		$this->assertSame( 'Committee (ID 9)', Rule::committee( 9 )->label() );
		$this->assertSame( 'Deleted region (ID 999999)', Rule::place( 0, 0, 999999 )->label() );

		// For readers, who see several rules in one line.
		$texts = array(
			'The whole organization'               => Rule::organization(),
			'Committee (ID 9)'                     => Rule::committee( 9 ),
			'Sales (Company)'                      => Rule::place( $sales, with_sub_departments: false ),
			'Sales (Company) with sub-departments' => Rule::place( $sales ),
			'Lead'                                 => Rule::place( position_id: $lead ),
			'everybody at Hamburg'                 => Rule::place( 0, $hamburg ),
			'everybody in the region North'        => Rule::place( 0, 0, $north ),
			'Sales (Company) in the region North'  => Rule::place( $sales, 0, $north, 0, false ),
			'Lead at Hamburg'                      => Rule::place( 0, $hamburg, 0, $lead ),
			'Lead in Sales (Company) with sub-departments at Hamburg' => Rule::place( $sales, $hamburg, 0, $lead ),
		);
		$this->assertSame( array_keys( $texts ), array_values( array_map( static fn ( Rule $rule ): string => $rule->text(), $texts ) ) );
	}

	public function test_the_editor_replaces_the_rules_and_records_it(): void {
		$sales   = Departments::add( 'Sales' );
		$hamburg = Locations::add();
		$id      = Notices::add();
		$this->assertSame( array(), Audiences::of( $id ) );
		Log_Data::clear();

		$first = array( Rule::place( $sales, $hamburg ), Rule::place( $sales, $hamburg ), Rule::organization() );
		$this->assertSame( array( "departments-$sales-location-$hamburg", 'organization' ), array_map( static fn ( Rule $rule ): string => $rule->key(), Editor::set( $id, $first ) ) );
		$this->assertSame( array( "departments-$sales-location-$hamburg", 'organization' ), Notices::keys( $id ) );
		Editor::set( $id, $first );
		Editor::set( $id, array( Rule::place( $sales, 0, 0, 0, false ) ) );
		$this->assertSame( array( "department-$sales" ), Notices::keys( $id ) );
		$this->assertSame( array( "department-$sales" ), array_map( static fn ( Rule $rule ): string => $rule->key(), Audiences::of( $id ) ), 'The cache of WordPress is told.' );
		Editor::set( $id, array() );
		$this->assertSame( array(), Notices::keys( $id ) );

		$this->assertSame(
			array(
				'audience_changed 0 {"audience":""}>{"audience":"departments-' . $sales . '-location-' . $hamburg . ', organization"}',
				'audience_changed 0 {"audience":"departments-' . $sales . '-location-' . $hamburg . ', organization"}>{"audience":"department-' . $sales . '"}',
				'audience_changed 0 {"audience":"department-' . $sales . '"}>{"audience":""}',
			),
			Log_Data::lines(),
			'One entry for each change, and none for the same again.'
		);
		$this->assertSame( array( 'content', (string) $id ), array( Log_Data::rows()[0]['object_type'], Log_Data::rows()[0]['object_id'] ) );
	}

	public function test_what_a_content_has_is_never_refused_and_what_is_new_has_to_be_offered(): void {
		$sales   = Departments::add( 'Sales' );
		$closed  = Departments::add( 'Closed' );
		$lead    = Departments::add_position();
		$draft   = Locations::add( array(), array( 'post_status' => 'draft' ) );
		$hamburg = Locations::add();
		$clerk   = Departments::add_position( 'Clerk' );
		update_term_meta( $closed, Archive::KEY, true );
		update_term_meta( $clerk, Archive::KEY, true );
		$id = Notices::add( array( Rule::place( $sales, 0, 0, $lead ), Rule::place( 0, $hamburg ) ) );

		foreach ( array(
			'department is archived' => Rule::place( $closed ),
			'position is archived'   => Rule::place( $sales, 0, 0, $clerk ),
			'is a draft'             => Rule::place( $sales, $draft ),
			'does not exist'         => Rule::place( 0, 0, 0, 999999 ),
			'department does'        => Rule::place( 999999 ),
			'location does'          => Rule::place( 0, 999999 ),
			'not used'               => Rule::place( 0, 0, 5 ),
			'no committees'          => Rule::committee( 5 ),
		) as $reason => $rule ) {
			$error = Editor::set( $id, array( Rule::place( 0, $hamburg ), $rule ) );
			$this->assertInstanceOf( WP_Error::class, $error, $reason );
			$this->assertSame( array( 400, array( 'audience[1]' ) ), array( $error->get_error_data()['status'], array_keys( $error->get_error_data()['params'] ) ), $reason );
			$this->assertStringContainsString( $reason, $error->get_error_message() );
			$this->assertStringStartsWith( 'Rule 2 of the audience: ', $error->get_error_message() );
		}
		$this->assertSame( array( "departments-$sales-position-$lead", "location-$hamburg" ), Notices::keys( $id ), 'Nothing of a refused change is stored.' );

		update_term_meta( $sales, Archive::KEY, true );
		update_term_meta( $lead, Archive::KEY, true );
		wp_trash_post( $hamburg );
		$kept = array( Rule::place( $sales, 0, 0, $lead ), Rule::place( 0, $hamburg ), Rule::organization() );
		$this->assertCount( 3, Editor::set( $id, $kept ), 'Whoever adds a rule may keep those that could not be chosen any more.' );
		Editor::set( $id, array( Rule::organization() ) );
		$this->assertInstanceOf( WP_Error::class, Editor::set( $id, $kept ), 'But not bring one back.' );
	}

	public function test_a_content_has_a_limit_of_rules(): void {
		$rules = array_map( static fn ( int $number ): Rule => Rule::place( 0, 0, 0, Departments::add_position( "Position $number" ) ), range( 1, Audiences::LIMIT + 1 ) );
		$id    = Notices::add( array_slice( $rules, 1 ) );
		$error = Editor::set( $id, $rules );
		$this->assertSame( 'An audience can have 50 rules at most.', $error->get_error_message() );
		$this->assertCount( Audiences::LIMIT, Notices::keys( $id ) );
		$this->assertCount( Audiences::LIMIT, Editor::set( $id, array( ...array_slice( $rules, 1 ), $rules[1] ) ), 'The same rule twice counts once.' );
	}

	public function test_only_contents_with_an_audience_get_one(): void {
		$post     = self::factory()->post->create();
		$revision = wp_save_post_revision( Notices::add( array(), array( 'post_content' => 'Text' ) ) );
		foreach ( array( $post, 0, 999999, (int) $revision ) as $id ) {
			$this->assertSame( 'intrapress_audience_unknown', Editor::set( $id, array( Rule::organization() ) )->get_error_code() );
		}
		$this->assertEqualsCanonicalizing( array( News::NAME, Info_Pages::NAME, Notices::TYPE ), Audiences::types(), 'The order is that of registering, and another test may have done it again.' );
	}

	public function test_nothing_in_wordpress_writes_an_audience_or_a_sender(): void {
		wp_set_current_user( Grants::administrator() );
		if ( is_multisite() ) {
			grant_super_admin( get_current_user_id() );
		}
		foreach ( Term_Store::names() as $name ) {
			$taxonomy = get_taxonomy( $name );
			foreach ( array( 'manage_terms', 'edit_terms', 'delete_terms', 'assign_terms' ) as $right ) {
				$this->assertFalse( current_user_can( $taxonomy->cap->$right ), $right );
			}
			$id = Notices::add();
			wp_update_post(
				array(
					'ID'        => $id,
					'tax_input' => array( $name => array( 'organization' ) ),
				)
			);
			$this->assertSame( array(), Term_Store::stored( $id, $name ) );
			$this->assertFalse( $taxonomy->show_in_rest || $taxonomy->publicly_queryable || $taxonomy->show_ui );
		}
	}

	/**
	 * XML-RPC, bulk edit and the form of the classic editor write terms as well. The Trash and the revisions of WordPress change nothing.
	 */
	public function test_no_other_way_of_wordpress_changes_an_audience_or_a_sender(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		$login   = array( 'role' => 'administrator' );
		$user_id = Grants::administrator( $login );
		if ( is_multisite() ) {
			grant_super_admin( $user_id );
		}
		wp_set_password( 'test only', $user_id );
		wp_set_current_user( $user_id );
		$sales = Departments::add( 'Sales' );
		$id    = Notices::send_as( Notices::add( array( Rule::place( $sales ) ) ), "department-$sales" );
		$has   = static fn (): array => array_map( static fn ( string $name ): array => Term_Store::stored( $id, $name ), Term_Store::names() );
		$keys  = $has();
		$this->assertSame( array( array( "departments-$sales" ), array( "department-$sales" ) ), $keys );
		$whole = array_map( static fn ( string $name ): int => Term_Store::term( 'organization', $name ), Term_Store::names() );
		$sent  = array();
		foreach ( Term_Store::names() as $index => $name ) {
			$sent[] = array( 'terms' => array( $name => array( $whole[ $index ] ) ) );
			$sent[] = array( 'terms_names' => array( $name => array( 'organization' ) ) );
		}

		add_filter( 'xmlrpc_enabled', '__return_true' );
		$server = new wp_xmlrpc_server();
		$name   = get_userdata( $user_id )->user_login;
		foreach ( $sent as $terms ) {
			$this->assertInstanceOf( IXR_Error::class, $server->wp_editPost( array( 1, $name, 'test only', $id, $terms ) ) );
			$this->assertInstanceOf( IXR_Error::class, $server->wp_newPost( array( 1, $name, 'test only', $terms + array( 'post_type' => Notices::TYPE ) ) ) );
		}
		$this->assertTrue( $server->wp_editPost( array( 1, $name, 'test only', $id, array( 'post_title' => 'By XML-RPC' ) ) ) );
		$this->assertSame( $keys, $has() );

		$sent = array(
			'post_type' => Notices::TYPE,
			'tax_input' => array_fill_keys( Term_Store::names(), 'organization' ),
		);
		$done = bulk_edit_posts(
			$sent + array(
				'post'    => array( $id ),
				'_status' => -1,
			)
		);
		$this->assertSame( array( $id ), $done['updated'] );
		$this->assertSame( $keys, $has() );
		edit_post( $sent + array( 'post_ID' => $id ) );
		$this->assertSame( $keys, $has() );

		wp_update_post(
			array(
				'ID'           => $id,
				'post_content' => 'Changed',
			)
		);
		$revisions = wp_get_post_revisions( $id );
		$this->assertNotSame( array(), $revisions );
		$this->assertSame( $id, wp_restore_post_revision( end( $revisions ) ) );
		wp_trash_post( $id );
		wp_untrash_post( $id );
		$this->assertSame( $keys, $has() );
	}

	public function test_an_unknown_rule_stays_whatever_somebody_saves(): void {
		$id = Notices::add( array( Rule::organization() ) );
		Notices::force( $id, 'project-group-4' );
		$this->assertSame( array( 'organization' ), array_map( static fn ( Rule $rule ): string => $rule->key(), Audiences::of( $id ) ) );
		$this->assertSame( array( 'organization', 'project-group-4' ), Notices::keys( $id ) );
		Log_Data::clear();
		$sales = Rule::place( Departments::add( 'Sales' ) );
		$may   = static fn (): bool => true;
		$this->assertEquals( array( $sales ), Editor::set( $id, array( $sales ), $may ), 'Without it the content would be open to those with a right for the whole organization.' );
		$this->assertSame( array( $sales->key(), 'project-group-4' ), Notices::keys( $id ) );
		Editor::change( $id, array( Rule::organization() ), array( $sales->key() ), $may );
		$this->assertSame( array( 'organization', 'project-group-4' ), Notices::keys( $id ) );
		Editor::change( $id, array(), array( 'organization', 'project-group-4' ), $may );
		$this->assertSame( array( 'project-group-4' ), Notices::keys( $id ) );
		Editor::set( $id, array( Rule::organization() ) );
		$this->assertSame( array( 'organization' ), Notices::keys( $id ), 'The plugin itself can.' );
		$this->assertSame( array_fill( 0, 4, 'audience_changed 0 >' ), array_values( array_filter( Log_Data::lines(), static fn ( string $line ): bool => str_starts_with( $line, 'audience' ) ) ), 'It could be about a protected area, so the log does not name it.' );
	}

	/**
	 * A content for Sales and a committee is closed to those with a right for the whole organization. Without the committee it is not.
	 */
	public function test_a_committee_is_taken_away_only_with_a_right_there(): void {
		$sales = Rule::place( Departments::add( 'Sales' ) );
		$id    = Notices::add( array( $sales ) );
		Notices::force( $id, 'committee-4' );
		$asked = array();
		$may   = static function ( array $areas ) use ( &$asked ): bool {
			$asked[] = wp_json_encode( $areas );
			return false;
		};
		foreach ( array( Editor::set( $id, array( $sales ), $may ), Editor::change( $id, array(), array( 'committee-4' ), $may ) ) as $result ) {
			$this->assertSame( 'You are not allowed to take away a committee from the audience.', $result->get_error_message() );
			$this->assertSame( rest_authorization_required_code(), $result->get_error_data()['status'] );
		}
		$this->assertSame( array_fill( 0, 2, wp_json_encode( array( Scope::committee( 4 ) ) ) ), $asked );
		$this->assertSame( array( 'committee-4', $sales->key() ), Notices::keys( $id ) );
		Editor::change( $id, array(), array( $sales->key() ), $may );
		$this->assertSame( array( 'committee-4' ), Notices::keys( $id ), 'Any other rule goes without a question.' );
		Editor::change( $id, array( $sales ), array( 'committee-4' ), static fn (): bool => true );
		$this->assertSame( array( $sales->key() ), Notices::keys( $id ) );
	}

	/**
	 * WordPress keeps that a post has no terms if the database gives no answer. The editor would show "Nobody yet", and replace what is there.
	 */
	public function test_an_empty_list_of_wordpress_is_not_believed(): void {
		$wpdb = $GLOBALS['wpdb'];
		$id   = Notices::send_as( Notices::add( array( Rule::organization() ) ), 'organization' );
		$none = Notices::add();
		foreach ( array( $id, $none ) as $post_id ) {
			foreach ( Term_Store::names() as $taxonomy ) {
				wp_cache_set( $post_id, array(), $taxonomy . '_relationships' );
			}
		}
		$this->assertEquals( array( Rule::organization() ), Audiences::of( $id ) );
		$this->assertEquals( Scope::organization(), Senders::of( $id ) );
		$this->assertSame( array( array(), null ), array( Audiences::of( $none ), Senders::of( $none ) ) );
		$before = $wpdb->num_queries;
		$this->assertSame( array(), Audiences::of( $none ) );
		$this->assertSame( $before, $wpdb->num_queries, 'It is checked once.' );
		$break = static fn ( string $query ): string => str_contains( $query, 'relation.object_id' ) ? 'SELECT NOTHING FROM' : $query;
		wp_cache_flush();
		wp_cache_set( $id, array(), Audiences::TAXONOMY . '_relationships' );
		$suppress = $wpdb->suppress_errors();
		add_filter( 'query', $break );
		$this->assertInstanceOf( WP_Error::class, Audiences::of( $id ) );
		remove_filter( 'query', $break );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * Something was changed then, and nobody can say what the content has now. An entry with a guess would be worse than none.
	 */
	public function test_a_change_whose_result_cannot_be_read_counts_as_a_missing_entry(): void {
		$wpdb = $GLOBALS['wpdb'];
		$id   = Notices::add();
		foreach ( array( Audiences::TAXONOMY, Senders::TAXONOMY ) as $taxonomy ) {
			delete_option( Options::AUDIT_LOG_FAILED );
			Log_Data::clear();
			$break = static fn ( string $query ): string => str_contains( $query, 'SELECT term.slug' ) ? 'SELECT NOTHING FROM' : $query;
			$start = static function () use ( $break ): void {
				add_filter( 'query', $break );
			};
			add_action( 'set_object_terms', $start );
			$suppress = $wpdb->suppress_errors();
			$answer   = Audiences::TAXONOMY === $taxonomy ? Editor::set( $id, array( Rule::organization() ) ) : Editor::send_as( $id, Scope::organization() );
			$wpdb->suppress_errors( $suppress );
			remove_action( 'set_object_terms', $start );
			remove_filter( 'query', $break );
			$this->assertInstanceOf( WP_Error::class, $answer, $taxonomy );
			$this->assertSame( array( 'organization' ), Term_Store::stored( $id, $taxonomy ) );
			$this->assertSame( array(), Log_Data::lines() );
			$this->assertNotFalse( get_option( Options::AUDIT_LOG_FAILED ), $taxonomy );
		}
	}

	public function test_a_rule_whose_key_another_plugin_changes_is_not_stored(): void {
		$sales  = Departments::add( 'Sales' );
		$id     = Notices::add( array( Rule::organization() ) );
		$change = static fn ( string $slug, object $term ): string => Audiences::TAXONOMY === $term->taxonomy ? 'location-1' : $slug;
		add_filter( 'wp_unique_term_slug', $change, 10, 2 );
		$error  = Editor::set( $id, array( Rule::place( $sales ) ) );
		remove_filter( 'wp_unique_term_slug', $change );

		$this->assertSame( 'intrapress_audience_unwritten', $error->get_error_code() );
		$this->assertSame( array(), Notices::keys( $id ), 'Rather nobody than somebody else.' );
	}

	/**
	 * Between two steps of a change the content has too small an audience, never too large a one, and what comes out is what the log says.
	 */
	public function test_a_change_first_takes_away_and_the_log_says_what_is_true(): void {
		$old     = Rule::place( Departments::add( 'Sales' ) );
		$new     = Rule::place( Departments::add( 'IT' ) );
		$id      = Notices::add( array( $old ) );
		$between = null;
		$look    = static function ( int $post_id ) use ( &$between ): void {
			$between = Notices::keys( $post_id );
		};
		add_action( 'add_term_relationship', $look );
		$this->assertCount( 1, Editor::set( $id, array( $new ) ) );
		remove_action( 'add_term_relationship', $look );
		$this->assertSame( array(), $between );

		// Another plugin brings back what was taken away.
		$back = static function ( int $post_id ) use ( $new, &$back ): void {
			remove_action( 'deleted_term_relationships', $back );
			Notices::force( $post_id, $new->key() );
		};
		Log_Data::clear();
		add_action( 'deleted_term_relationships', $back );
		$this->assertSame( 'intrapress_audience_unwritten', Editor::set( $id, array( $old ) )->get_error_code() );
		$keys = Notices::keys( $id );
		$this->assertCount( 2, $keys );
		$this->assertSame( implode( ', ', $keys ), json_decode( (string) Log_Data::rows()[0]['new_values'], true )['audience'] );
	}

	/**
	 * What is not known is no reason to allow something, nor to say that it does not exist.
	 */
	public function test_nothing_is_stored_while_the_database_does_not_answer(): void {
		global $wpdb;
		$sales   = Departments::add( 'Sales' );
		$hamburg = Locations::add();
		$id      = Notices::add( array( Rule::place( $sales ) ) );
		wp_set_current_user( Grants::person( 'editor' ) );
		$may      = Capabilities::may_address( Module::News );
		$suppress = $wpdb->suppress_errors();
		$answer   = static function ( string $part, callable $ask, int $times = 0 ): string {
			$seen  = 0;
			$break = static function ( string $query ) use ( $part, $times, &$seen ): string {
				return str_contains( $query, $part ) && ( 0 === $times || ++$seen === $times ) ? 'SELECT NOTHING FROM' : $query;
			};
			Access::forget();
			add_filter( 'query', $break );
			$result = $ask();
			remove_filter( 'query', $break );

			return $result instanceof WP_Error ? $result->get_error_data()['status'] . ' ' . $result->get_error_code() : 'no error';
		};
		$both     = array( Rule::place( $sales ), Rule::place( 0, $hamburg ) );
		$whole    = array( Rule::place( $sales, 0, 0, 0, false ) );
		$inside   = array( Rule::place( Departments::add( 'IT' ) ) );
		$audience = '500 intrapress_audience_unreadable';
		$tree     = '500 intrapress_departments_unreadable';
		Log_Data::clear();
		$this->assertSame( $audience, $answer( 'SELECT term.slug FROM', static fn (): array|WP_Error => Editor::set( $id, $both, $may ), 1 ), 'What the content has.' );
		$this->assertSame( $audience, $answer( 'SELECT post_status FROM', static fn (): array|WP_Error => Editor::set( $id, $both, $may ) ), 'The location.' );
		$this->assertSame( $audience, $answer( 'SELECT COUNT(*) FROM', static fn (): array|WP_Error => Editor::set( $id, $whole, $may ) ), 'The department.' );
		$this->assertSame( $tree, $answer( 'field.meta_value AS value', static fn (): array|WP_Error => Editor::set( $id, $inside, $may ) ), 'What is inherited.' );
		$this->assertSame( $tree, $answer( 'parent AS value', static fn (): array|WP_Error => Editor::set( $id, $inside, $may ) ), 'What is below it.' );
		$this->assertSame( $tree, $answer( 'field.meta_value AS value', static fn (): array|WP_Error => Areas::of( $inside ) ) );
		$this->assertSame( $tree, $answer( 'parent AS value', static fn (): array|WP_Error => Areas::of( $inside ) ) );
		$this->assertSame( array( "departments-$sales" ), Notices::keys( $id ) );
		$this->assertSame( array(), Log_Data::lines() );
		$this->assertSame( $audience, $answer( 'SELECT term.slug FROM', static fn (): array|WP_Error => Editor::set( $id, $both, $may ), 2 ), 'What it has afterwards.' );
		$wpdb->suppress_errors( $suppress );
	}

	/**
	 * With the usual way of WordPress to count, each change would look at every content for the whole organization, see docs/data-model.md.
	 */
	public function test_a_change_does_not_look_at_the_other_contents(): void {
		$one     = Rule::place( Departments::add( 'Sales' ) );
		$two     = Rule::place( Departments::add( 'IT' ) );
		$id      = Notices::add( array( $two ) );
		$queries = array_keys( Query_Count::of( static fn (): array|WP_Error => Editor::set( $id, array( Rule::organization(), $one ) ) ) );
		$this->assertSame( array(), array_values( preg_grep( '/COUNT\(\*\).*' . $GLOBALS['wpdb']->posts . '/', $queries ) ) );

		// The order is that of the numbers and not of the database, so that the same audience always reads the same.
		Log_Data::clear();
		Editor::set( $id, array( $two, $one ) );
		$this->assertStringEndsWith( ">{\"audience\":\"{$one->key()}, {$two->key()}\"}", Log_Data::lines()[0] );
		Editor::set( $id, array( $two ) );
		Editor::set( $id, array( $two, $one ) );
		$this->assertStringEndsWith( ">{\"audience\":\"{$one->key()}, {$two->key()}\"}", Log_Data::lines()[2] );
	}

	public function test_nobody_may_write_to_no_area(): void {
		wp_set_current_user( Grants::administrator() );
		$this->assertFalse( Capabilities::may_address( Module::News )( array() ) );
	}

	public function test_a_content_for_a_committee_is_recorded_without_saying_what(): void {
		$id = Notices::add();
		Notices::force( $id, 'committee-9' );
		Log_Data::clear();
		Editor::set( $id, array( Rule::organization() ) );
		$this->assertSame( array( 'audience_changed 0 >' ), Log_Data::lines() );
	}

	public function test_an_import_brings_no_audience_and_no_sender(): void {
		$terms = array(
			array(
				'domain' => 'category',
				'slug'   => 'news',
			),
			...array_map(
				static fn ( string $name ): array => array(
					'domain' => $name,
					'slug'   => 'organization',
				),
				Term_Store::names()
			),
		);
		$this->assertSame( array( $terms[0] ), apply_filters( 'wp_import_post_terms', $terms, 1, array() ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of the importer.
	}

	/**
	 * Returns the areas of a rule in short.
	 *
	 * @param Rule $rule Rule.
	 * @return string[]
	 */
	private function areas( Rule $rule ): array {
		return array_map( static fn ( Scope $scope ): string => trim( "{$scope->type->value} $scope->id $scope->location_id" ), Areas::of( array( $rule ) ) );
	}

	public function test_the_areas_of_a_rule_cover_all_it_can_reach(): void {
		$company = Departments::add( 'Company' );
		$sales   = Departments::add( 'Sales', $company );
		$field   = Departments::add( 'Field', $sales );
		$north   = Departments::add( 'North', $field );
		$this->assertSame( array( 'organization 0 0' ), $this->areas( Rule::organization() ) );
		$this->assertSame( array( 'organization 0 0' ), $this->areas( Rule::place( 0, 0, 0, 7 ) ), 'A position is everywhere.' );
		$this->assertSame( array( 'organization 0 0' ), $this->areas( Rule::place( 0, 0, 5 ) ), 'Any location can join a region.' );
		$this->assertSame( array( 'location 0 3' ), $this->areas( Rule::place( 0, 3, 0, 7 ) ) );
		$this->assertSame( array( "department $company 0" ), $this->areas( Rule::place( $company, 0, 5 ) ) );
		$this->assertSame( array( "department $company 0" ), $this->areas( Rule::place( $company ) ) );
		$this->assertSame( array( "team $company 3" ), $this->areas( Rule::place( $company, 3, 0, 7 ) ) );
		$this->assertSame( array( 'committee 9 0' ), $this->areas( Rule::committee( 9 ) ) );

		update_term_meta( $sales, Department_Field::Inheritance->key(), false );
		$this->assertSame( array( "department $company 0", "department $field 0", "department $north 0" ), $this->areas( Rule::place( $company ) ), 'The rule reaches Field, but a right for Company does not.' );
		$this->assertSame( array( "team $company 3", "team $field 3", "team $north 3" ), $this->areas( Rule::place( $company, 3 ) ) );
		$this->assertSame( array( "department $company 0" ), $this->areas( Rule::place( $company, 0, 0, 0, false ) ) );
	}

	public function test_somebody_writes_only_to_areas_for_which_they_may_publish(): void {
		update_option( Options::AUDIENCE_REGIONS, '1' );
		$sales   = Departments::add( 'Sales' );
		$field   = Departments::add( 'Field', $sales );
		$north   = Departments::add( 'North', $field );
		$it      = Departments::add( 'IT' );
		$lead    = Departments::add_position();
		$hamburg = Locations::add();
		$munich  = Locations::add();
		$region  = self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) );
		$rules   = array(
			'all'           => Rule::organization(),
			'sales'         => Rule::place( $sales ),
			'sales lead'    => Rule::place( $sales, 0, 0, $lead ),
			'sales region'  => Rule::place( $sales, 0, $region ),
			'sales hamburg' => Rule::place( $sales, $hamburg ),
			'sales munich'  => Rule::place( $sales, $munich ),
			'field'         => Rule::place( $field ),
			'it'            => Rule::place( $it ),
			'it hamburg'    => Rule::place( $it, $hamburg ),
			'hamburg'       => Rule::place( 0, $hamburg ),
			'hamburg lead'  => Rule::place( 0, $hamburg, 0, $lead ),
			'munich'        => Rule::place( 0, $munich ),
			'region'        => Rule::place( 0, 0, $region ),
			'lead'          => Rule::place( 0, 0, 0, $lead ),
		);
		$allowed = static function ( int $user_id ) use ( $rules ): array {
			wp_set_current_user( $user_id );
			$found = array();
			foreach ( $rules as $name => $rule ) {
				$result = Editor::set( Notices::add(), array( $rule ), Capabilities::may_address( Module::News ) );
				if ( ! $result instanceof WP_Error ) {
					$found[] = $name;
				} elseif ( 403 !== $result->get_error_data()['status'] ) {
					$found[] = $result->get_error_message();
				}
			}

			return $found;
		};
		$head    = Grants::person( 'head_of_department', Scope::department( $sales ) );
		$this->assertSame( array_keys( $rules ), $allowed( Grants::person( 'editor' ) ) );
		$this->assertSame( array( 'sales', 'sales lead', 'sales region', 'sales hamburg', 'sales munich', 'field' ), $allowed( $head ) );
		$this->assertSame( array( 'sales hamburg' ), $allowed( Grants::person( 'team_lead', Scope::team( $sales, $hamburg ) ) ) );
		$this->assertSame( array( 'sales hamburg', 'it hamburg', 'hamburg', 'hamburg lead' ), $allowed( Grants::person( 'head_of_location', Scope::location( $hamburg ) ) ) );
		$this->assertSame( array(), $allowed( Grants::person() ) );
		$this->assertSame( array(), $allowed( Grants::person( 'auditor' ) ) );
		$this->assertSame( array(), $allowed( Grants::person( '', null, array( 'role' => 'administrator' ) ) ), 'An administrator of WordPress is no author of the intranet.' );

		update_term_meta( $field, Department_Field::Inheritance->key(), false );
		$this->assertSame( array(), $allowed( $head ), 'The rules with sub-departments reach North, for which the head has no right.' );
		wp_set_current_user( $head );
		$this->assertCount( 1, Editor::set( Notices::add(), array( Rule::place( $field, 0, 0, 0, false ) ), Capabilities::may_address( Module::News ) ) );
		Grants::add( $head, 'head_of_department', Scope::department( $north ) );
		$this->assertSame( array( 'sales', 'sales lead', 'sales region', 'sales hamburg', 'sales munich', 'field' ), $allowed( $head ) );
	}

	/**
	 * The right is asked for after the lock was taken and everything was read again, as for assignments and roles. Here somebody else withdraws the role, or
	 * puts a department where the right does not reach it but the rule does, at the moment at which this request has the lock, and past the caches of WordPress.
	 */
	public function test_a_right_that_ended_while_the_request_waited_does_not_count(): void {
		$sales  = Departments::add( 'Sales' );
		$field  = Departments::add( 'Field Sales', $sales );
		$secret = Departments::add( 'Secret' );
		update_term_meta( $field, Department_Field::Inheritance->key(), false );
		$head = Grants::person( 'head_of_department', Scope::department( $sales ) );
		wp_set_current_user( $head );
		$wpdb = $GLOBALS['wpdb'];
		foreach ( array(
			'withdrawn' => array(
				static fn () => $wpdb->update( Schema::table( 'grants' ), array( 'ends_at' => '2020-01-02 00:00:00' ), array( 'user_id' => $head ) ),
				static fn () => $wpdb->update( Schema::table( 'grants' ), array( 'ends_at' => null ), array( 'user_id' => $head ) ),
			),
			'moved'     => array(
				static fn () => $wpdb->update( $wpdb->term_taxonomy, array( 'parent' => $field ), array( 'term_id' => $secret ) ),
				static fn () => $wpdb->update( $wpdb->term_taxonomy, array( 'parent' => 0 ), array( 'term_id' => $secret ) ),
			),
		) as $what => list( $change, $back ) ) {
			$set    = static fn (): array|WP_Error => Editor::set( Notices::add(), array( Rule::place( $sales ) ), Capabilities::may_address( Module::News ) );
			$this->assertCount( 1, $set(), 'Before it, they may.' );
			$answer = Meanwhile::change( $change, $set );
			$this->assertInstanceOf( WP_Error::class, $answer, $what );
			$this->assertSame( 403, $answer->get_error_data()['status'] );
			$back();
			Access::forget();
		}
	}

	public function test_a_refusal_does_not_tell_what_exists(): void {
		wp_set_current_user( Grants::person( 'head_of_department', Scope::department( Departments::add( 'Sales' ) ) ) );
		$id      = Notices::add();
		$answer  = static fn ( Rule $rule ): array => array( Editor::set( $id, array( $rule ), Capabilities::may_address( Module::News ) )->get_error_message(), Editor::set( $id, array( $rule ), Capabilities::may_address( Module::News ) )->get_error_data() );
		$there   = array( Rule::place( Departments::add( 'Secret plans' ) ), Rule::place( 0, Locations::add() ), Rule::place( 0, 0, 0, Departments::add_position() ), Rule::place( 0, 0, 5 ) );
		$gone    = array( Rule::place( 999999 ), Rule::place( 0, 999999 ), Rule::place( 0, 0, 0, 999999 ), Rule::committee( 5 ) );
		$answers = array_map( $answer, array( ...$there, ...$gone ) );
		$this->assertCount( 1, array_unique( array_map( 'serialize', $answers ) ) );
		$this->assertSame( 'Rule 1 of the audience: You are not allowed to write to everybody this rule reaches.', $answers[0][0] );
	}

	public function test_a_rule_of_somebody_else_stays_and_can_be_removed_but_not_added(): void {
		$sales = Departments::add( 'Sales' );
		$it    = Departments::add( 'IT' );
		$id    = Notices::add( array( Rule::organization(), Rule::place( $it ) ) );
		wp_set_current_user( Grants::person( 'head_of_department', Scope::department( $sales ) ) );
		$may = Capabilities::may_address( Module::News );
		$this->assertCount( 3, Editor::set( $id, array( Rule::organization(), Rule::place( $it ), Rule::place( $sales ) ), $may ) );
		$this->assertCount( 2, Editor::set( $id, array( Rule::place( $it ), Rule::place( $sales ) ), $may ) );
		$this->assertSame( 403, Editor::set( $id, array( Rule::organization(), Rule::place( $sales ) ), $may )->get_error_data()['status'] );
		$this->assertSame( array( "departments-$sales", "departments-$it" ), Notices::keys( $id ) );
	}
}
