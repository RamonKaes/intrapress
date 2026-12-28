<?php
/**
 * Tests for the way a form for a term takes through WordPress.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Capabilities;
use IntraPress\Locations\Post_Type;
use IntraPress\News\Channels;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments as Type;
use IntraPress\Organization\Positions;
use IntraPress\Permissions\Editor;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Locations;
use IntraPress\Tests\Support\Term_Screen;
use WP_UnitTestCase;

/**
 * WordPress shows the form of a term in `term.php` and saves it in `edit-tags.php`, the file of the list, and each of them checks the rights by itself.
 * So these tests run both files.
 *
 * @covers \IntraPress\Admin\Departments_Screen
 */
final class TermFormTest extends WP_UnitTestCase {

	/**
	 * What WordPress says at the top of `edit-tags.php` to somebody who may not manage a taxonomy.
	 */
	private const CLOSED = '403 You need a higher level of permission. Sorry, you are not allowed to manage terms in this taxonomy.';

	/**
	 * Location.
	 *
	 * @var int
	 */
	private int $hamburg;

	/**
	 * Department at the location, with one below it.
	 *
	 * @var int
	 */
	private int $sales;

	/**
	 * Head of the department.
	 *
	 * @var int
	 */
	private int $head;

	public function set_up(): void {
		parent::set_up();
		Departments::restore_fields();
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		$this->hamburg = Locations::add();
		$this->sales   = Departments::add( 'Sales', 0, array( 'locations' => array( $this->hamburg ) ) );
		$this->head    = Grants::person( 'head_of_department', Scope::department( $this->sales ) );
	}

	/**
	 * Returns what the form of a term sends. Whoever does not get the form sends that of an administrator, with nonces of their own, so that it is the right
	 * that is missing.
	 *
	 * @param int    $term_id  ID.
	 * @param string $taxonomy Taxonomy.
	 * @return array<string, mixed>
	 */
	private function form( int $term_id, string $taxonomy = Type::NAME ): array {
		$query  = array(
			'taxonomy'  => $taxonomy,
			'tag_ID'    => (string) $term_id,
			'post_type' => Post_Type::NAME,
		);
		$fields = Term_Screen::fields( Term_Screen::ask( 'term.php', $query ) );
		if ( array() !== $fields ) {
			return $fields;
		}
		$user_id = get_current_user_id();
		wp_set_current_user( Grants::administrator() );
		$fields = Term_Screen::fields( Term_Screen::ask( 'term.php', $query ) );
		wp_set_current_user( $user_id );
		$this->assertArrayHasKey( '_wpnonce', $fields );
		$fields['_wpnonce'] = wp_create_nonce( "update-tag_$term_id" );
		foreach ( array_keys( $fields ) as $name ) {
			if ( str_ends_with( $name, '_nonce' ) ) {
				$fields[ $name ] = wp_create_nonce( substr( $name, 0, -6 ) . "_$term_id" );
			}
		}

		return $fields;
	}

	/**
	 * Returns what is stored for a department.
	 *
	 * @param int $term_id ID.
	 * @return mixed[]
	 */
	private function stored( int $term_id ): array {
		$term = get_term( $term_id, Type::NAME );

		return array( $term->name, $term->description, $term->parent, (int) $term->term_group, Department_Field::Locations->of( $term_id ), Department_Field::Inheritance->of( $term_id ), Archive::has( $term_id ) );
	}

	public function test_a_head_saves_the_form_of_their_own_department(): void {
		$munich = Locations::add( array(), array( 'post_title' => 'Munich' ) );
		wp_set_current_user( $this->head );
		$form = $this->form( $this->sales );
		$this->assertSame( array( 'Sales', '-1', array( 'locations' => array( (string) $this->hamburg ) ) ), array( $form['name'], $form['parent'], $form[ Type::NAME ] ), 'The switch for the inheritance is locked, so a browser does not send it.' );

		$answer = Term_Screen::ask(
			'edit-tags.php',
			array(),
			array(
				'name'                => 'Sales & "Service"',
				'description'         => 'New',
				'intrapress_archived' => '1',
				Type::NAME            => array( 'locations' => array( (string) $munich ) ),
			) + $form
		);
		$this->assertStringStartsWith( 'Location: /wp-admin/term.php?', $answer );
		wp_parse_str( (string) wp_parse_url( $answer, PHP_URL_QUERY ), $query );
		$this->assertEquals(
			array(
				'taxonomy'  => Type::NAME,
				'tag_ID'    => $this->sales,
				'post_type' => Post_Type::NAME,
				'message'   => 3,
			),
			$query,
			'Back to the form, and nothing was refused.'
		);
		$this->assertSame( array( 'Sales &amp; "Service"', 'New', 0, 0, array( $munich ), true, true ), $this->stored( $this->sales ) );
		$this->assertStringContainsString( 'Department updated.', Term_Screen::ask( 'term.php', $query ) );
	}

	public function test_a_head_saves_a_department_that_is_theirs_by_inheritance(): void {
		$field = Departments::add( 'Field Sales', $this->sales );
		$north = Departments::add( 'North', $field );
		wp_set_current_user( $this->head );
		$this->assertStringContainsString( 'message=3', Term_Screen::ask( 'edit-tags.php', array(), array( 'description' => 'New' ) + $this->form( $north ) ) );
		$this->assertSame( 'New', get_term( $north )->description );

		update_term_meta( $field, Department_Field::Inheritance->key(), false );
		$this->assertSame( self::CLOSED, Term_Screen::ask( 'edit-tags.php', array(), array( 'description' => 'Newer' ) + $this->form( $north ) ) );
		$this->assertSame( 'New', get_term( $north )->description );
	}

	public function test_the_form_moves_no_department_and_switches_no_inheritance_for_a_head(): void {
		$other = Departments::add( 'Other' );
		wp_set_current_user( $this->head );
		$form = array(
			'description' => 'New',
			'parent'      => (string) $other,
			Type::NAME    => array( 'inheritance' => '' ),
		) + $this->form( $this->sales );
		$this->assertStringContainsString( 'intrapress_refused=right', Term_Screen::ask( 'edit-tags.php', array(), $form ) );
		$this->assertSame( array( 'Sales', 'New', 0, 0, array(), true, false ), $this->stored( $this->sales ) );
	}

	/**
	 * Takes the taxonomies and roles from the plugin. Who gets a form and is refused when saving it was the defect that this guard was made for.
	 */
	public function test_whoever_gets_the_form_of_a_term_can_save_it_and_nobody_else(): void {
		$terms = array(
			Post_Type::REGION => self::factory()->term->create( array( 'taxonomy' => Post_Type::REGION ) ),
			Type::NAME        => $this->sales,
			Positions::NAME   => Departments::add_position(),
			Channels::NAME    => self::factory()->term->create( array( 'taxonomy' => Channels::NAME ) ),
		);
		$this->assertSameSets( array_keys( $terms ), array_values( array_filter( get_taxonomies( array( 'show_ui' => true ) ), static fn ( string $name ): bool => str_starts_with( $name, 'intrapress_' ) ) ), 'Every taxonomy of the plugin with a screen.' );

		$forms  = array();
		$saved  = array();
		$lists  = array();
		$links  = array();
		$people = 0;
		foreach ( Roles::all() as $key => $role ) {
			foreach ( array( Scope::organization(), Scope::location( $this->hamburg ), Scope::department( $this->sales ), Scope::team( $this->sales, $this->hamburg ) ) as $area ) {
				if ( ! $role->fits( $area ) ) {
					continue;
				}
				++$people;
				wp_set_current_user( Grants::person( $key, $area ) );
				$who = "$key, {$area->type->value}";
				foreach ( $terms as $taxonomy => $term_id ) {
					$query = array( 'taxonomy' => $taxonomy );
					if ( str_contains( Term_Screen::ask( 'term.php', $query + array( 'tag_ID' => $term_id ) ), '<form name="edittag"' ) ) {
						$forms[ $who ][] = $taxonomy;
					}
					$text = "By $who";
					Term_Screen::ask( 'edit-tags.php', array(), array( 'description' => $text ) + $this->form( $term_id, $taxonomy ) );
					if ( get_term( $term_id, $taxonomy )->description === $text ) {
						$saved[ $who ][] = $taxonomy;
					}
					if ( Term_Screen::LIST === Term_Screen::ask( 'edit-tags.php', $query ) ) {
						$lists[ $who ][] = $taxonomy;
					}
					// The address of the form as it stands in the list, after saving.
					$address = array( 'tag_ID' => $term_id, 'message' => 3, 'wp_http_referer' => "/wp-admin/edit-tags.php?taxonomy=$taxonomy" ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
					if ( str_contains( Term_Screen::ask( 'term.php', $query + $address ), (string) get_taxonomy( $taxonomy )->labels->back_to_items ) ) {
						$links[ $who ][] = $taxonomy;
					}
				}
			}
		}
		$this->assertGreaterThan( 8, $people );
		$all = array( 'administrator, organization' => array_keys( $terms ) );
		$this->assertEquals( $all + array( 'head_of_department, department' => array( Type::NAME ) ), $forms );
		$this->assertEquals( $forms, $saved, 'Who gets the form saves it.' );
		$this->assertEquals( $all, $lists );
		$this->assertEquals( $lists, $links, 'Only who gets the list gets a link to it.' );
	}

	/**
	 * Returns requests to `edit-tags.php` with which a head could try to get more than the form of their department.
	 *
	 * `%own`, `%other` and `%slug` stand for the department, another one and its slug.
	 *
	 * @return array<string, array{array<string, mixed>, array<string, mixed>}> Address, and what is sent with the form or instead of its values.
	 */
	public function data_other_requests(): array {
		$own = array( 'tag_ID' => '%own' );

		return array(
			'the list'                           => array( array( 'taxonomy' => Type::NAME ), array() ),
			'the list, as if a form was saved'   => array( array( 'taxonomy' => Type::NAME, 'action' => 'editedtag' ) + $own, array() ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'the list instead of saving'         => array( array(), array( 'filter_action' => 'Filter' ) ),
			'the list instead, by the address'   => array( array( 'filter_action' => '1' ), array( '_wp_http_referer' => '' ) ),
			'another department'                 => array( array(), array( 'tag_ID' => '%other' ) ),
			'another one than in the address'    => array( $own, array( 'tag_ID' => '%other' ) ),
			'one that does not exist'            => array( array(), array( 'tag_ID' => '987654321' ) ),
			'none'                               => array( array(), array( 'tag_ID' => '' ) ),
			'a list of departments'              => array( array(), array( 'tag_ID' => array( '%own' ) ) ),
			'the taxonomy of the positions'      => array( array(), array( 'taxonomy' => Positions::NAME ) ),
			'another department in the group'    => array( array(), array( 'alias_of' => '%slug' ) ),
			'a new department'                   => array( array(), array( 'action' => 'add-tag', 'tag-name' => 'New' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'deleting it'                        => array( array(), array( 'action' => 'delete' ) ),
			'deleting several'                   => array( array(), array( 'action' => 'delete', 'delete_tags' => array( '%own' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'an action of a plugin for the list' => array( array(), array( 'action' => 'other', 'delete_tags' => array( '%own' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'another action in the address'      => array( array( 'action' => 'editedtag' ), array( 'action' => 'add-tag' ) ),
		);
	}

	/**
	 * Holds that nothing but the form of the own department is let through.
	 *
	 * @dataProvider data_other_requests
	 *
	 * @param array<string, mixed> $query  Address.
	 * @param array<string, mixed> $values What is sent.
	 */
	public function test_no_other_request_of_a_head_is_let_through( array $query, array $values ): void {
		$other  = Departments::add( 'Other' );
		$places = array(
			'%own'   => (string) $this->sales,
			'%other' => (string) $other,
			'%slug'  => get_term( $other )->slug,
		);
		$fill   = static fn ( array $values ): array => json_decode( strtr( (string) wp_json_encode( $values ), $places ), true );
		wp_set_current_user( $this->head );
		$form   = array( 'description' => 'New' ) + $this->form( $this->sales );
		$values = $fill( $values );
		if ( is_string( $values['tag_ID'] ?? null ) ) {
			$values['_wpnonce'] = wp_create_nonce( 'update-tag_' . (int) $values['tag_ID'] );
		}
		$before = array( $this->stored( $this->sales ), $this->stored( $other ), wp_count_terms( array( 'taxonomy' => Type::NAME, 'hide_empty' => false ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$body   = array() === $values ? array() : $values + $form;

		$this->assertSame( self::CLOSED, Term_Screen::ask( 'edit-tags.php', $fill( $query ), $body ) );
		$this->assertSame( $before, array( $this->stored( $this->sales ), $this->stored( $other ), wp_count_terms( array( 'taxonomy' => Type::NAME, 'hide_empty' => false ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertFalse( current_user_can( Capabilities::EDIT_DEPARTMENTS ) );
	}

	/**
	 * Somebody who writes in the blog may edit its categories, and could send the ID of one with the name of our taxonomy.
	 */
	public function test_a_term_of_another_taxonomy_opens_nothing(): void {
		$category = self::factory()->category->create();
		$editor   = self::factory()->user->create( array( 'role' => 'editor' ) );
		wp_set_current_user( $editor );
		$this->assertTrue( current_user_can( 'edit_term', $category ) );
		$form = array(
			'tag_ID'   => (string) $category,
			'_wpnonce' => wp_create_nonce( "update-tag_$category" ),
		) + $this->form( $this->sales );
		$this->assertSame( self::CLOSED, Term_Screen::ask( 'edit-tags.php', array(), $form ) );
		// WordPress itself is not touched.
		$this->assertStringContainsString( 'message=3', Term_Screen::ask( 'edit-tags.php', array(), array( 'taxonomy' => 'category' ) + $form ) );
	}

	public function test_a_form_of_another_site_or_a_role_that_has_ended_saves_nothing(): void {
		wp_set_current_user( $this->head );
		$form = array( 'description' => 'New' ) + $this->form( $this->sales );
		$this->assertStringStartsWith( '403 The link you followed has expired.', Term_Screen::ask( 'edit-tags.php', array(), array( '_wpnonce' => 'wrong' ) + $form ) );

		Editor::delete_all_of( $this->head );
		$this->assertSame( self::CLOSED, Term_Screen::ask( 'edit-tags.php', array(), $form ) );
		$this->assertSame( '', get_term( $this->sales )->description );
	}

	/**
	 * Code of others that asks in the same request, before or after the check of WordPress, gets the answer it always gets.
	 */
	public function test_only_the_check_of_wordpress_gets_the_other_answer(): void {
		$other = Departments::add( 'Other' );
		wp_set_current_user( $this->head );
		$form    = $this->form( $this->sales );
		$answers = array();
		$before  = static function () use ( &$answers, $other ): void {
			$answers['another department'] = current_user_can( Capabilities::EDIT_DEPARTMENTS, $other );
			$answers['the site']           = current_user_can( 'manage_options' );
		};
		$after   = static function () use ( &$answers ): void {
			$answers['all departments'] = current_user_can( Capabilities::EDIT_DEPARTMENTS );
			$answers['moving them']     = current_user_can( Capabilities::MANAGE_DEPARTMENTS );
		};
		add_action( 'admin_action_editedtag', $before, 20 );
		add_action( 'edited_' . Type::NAME, $after );
		$this->assertStringContainsString( 'message=3', Term_Screen::ask( 'edit-tags.php', array(), $form ) );
		remove_action( 'admin_action_editedtag', $before, 20 );
		remove_action( 'edited_' . Type::NAME, $after );
		$this->assertSame( array_fill_keys( array( 'another department', 'the site', 'all departments', 'moving them' ), false ), $answers );

		// The file that shows the form fires the same hook, and has no such check.
		$this->assertStringContainsString( '<form name="edittag"', Term_Screen::ask( 'term.php', array(), $form ) );
		$this->assertFalse( current_user_can( Capabilities::EDIT_DEPARTMENTS ) );
	}
}
