<?php
/**
 * Guards for rules of the source.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Unit;

use IntraPress\Tests\Support\Source_Audit;
use PHPUnit\Framework\TestCase;

/**
 * Reads every PHP file of the plugin. What the audit does not see stands at `Source_Audit`.
 *
 * Each guard has a second test that shows it a breach: while the plugin is small, a guard that
 * finds nothing could just as well be blind.
 *
 * @coversNothing
 */
final class SourceGuardTest extends TestCase {

	/**
	 * Collects what a check finds in all files.
	 *
	 * @param callable(string, string): array<int, int|string> $check Takes source and path, returns breaches.
	 * @return string[]
	 */
	private function breaches( callable $check ): array {
		$sources = Source_Audit::sources();
		$this->assertArrayHasKey( 'intrapress.php', $sources );
		$this->assertArrayHasKey( 'includes/class-plugin.php', $sources );

		$found = array();
		foreach ( $sources as $path => $source ) {
			foreach ( $check( $source, $path ) as $breach ) {
				$found[] = "$path: $breach";
			}
		}

		return $found;
	}

	public function test_every_file_stops_when_requested_directly(): void {
		$this->assertSame(
			array(),
			$this->breaches(
				static fn ( string $source, string $path ): array => Source_Audit::runs_directly( $source, 'uninstall.php' === $path ? 'WP_UNINSTALL_PLUGIN' : 'ABSPATH' ) ? array( 'runs directly' ) : array()
			)
		);
	}

	public function test_the_guard_sees_a_file_that_runs_directly(): void {
		$check = "defined( 'ABSPATH' ) || exit;";

		$this->assertFalse( Source_Audit::runs_directly( "<?php\n/** File. */\nnamespace A;\n\nuse B\\C;\n\n$check\nrun();" ) );
		$this->assertTrue( Source_Audit::runs_directly( '<?php run();' ) );
		$this->assertTrue( Source_Audit::runs_directly( "<?php run(); $check" ) );
		$this->assertTrue( Source_Audit::runs_directly( "<?php // $check\nrun();" ) );
		$this->assertTrue( Source_Audit::runs_directly( "<?php $check", 'WP_UNINSTALL_PLUGIN' ) );
	}

	public function test_others_can_remove_every_hook(): void {
		$this->assertSame( array(), $this->breaches( static fn ( string $source ): array => Source_Audit::unnamed_callbacks( $source ) ) );
	}

	public function test_the_guard_sees_callbacks_without_a_name(): void {
		$this->assertSame( array( 1 ), Source_Audit::unnamed_callbacks( "<?php add_action( 'init', function () {} );" ) );
		$this->assertSame( array( 2 ), Source_Audit::unnamed_callbacks( "<?php\n\\Add_Filter(\n'a' . \$b,\nstatic fn ( \$x ) => \$x );" ) );
		$this->assertSame( array( 1 ), Source_Audit::unnamed_callbacks( "<?php add_action( 'init', \$this->load( ... ) );" ) );
		$this->assertSame( array(), Source_Audit::unnamed_callbacks( "<?php add_action( 'init', array( \$this, 'load' ) ); \$a = fn () => 1;" ) );
	}

	public function test_the_plugin_contacts_no_other_server(): void {
		$this->assertSame( array(), $this->breaches( static fn ( string $source ): array => Source_Audit::outgoing_requests( $source ) ) );
	}

	public function test_the_guard_sees_requests_to_other_servers(): void {
		$this->assertSame(
			array( 'wp_remote_get, line 1', 'wp_safe_remote_post, line 2', 'wp_http, line 3', 'curl_init, line 4', 'fetch_feed, line 4' ),
			Source_Audit::outgoing_requests( "<?php wp_remote_get( \$url );\n\\WP_Safe_Remote_Post( \$url );\nnew \\WP_Http();\ncurl_init(); fetch_feed( \$url );\n// wp_remote_get( \$url );\n\$a->wp_remote_get();" )
		);
	}

	public function test_every_option_is_named_in_the_list_the_uninstall_uses(): void {
		$this->assertSame( array(), $this->breaches( static fn ( string $source ): array => Source_Audit::unnamed_options( $source ) ) );
	}

	public function test_the_guard_sees_options_outside_of_the_list(): void {
		$this->assertSame(
			array( 'update_option, line 1', 'set_transient, line 2', 'update_network_option, line 3', 'add_option, line 4' ),
			Source_Audit::unnamed_options( "<?php update_option( 'intrapress_a', 1 );\nset_transient( \"intrapress_\$a\", 1 );\nupdate_network_option( 1, \$b, 1 );\nadd_option( \$name );\nget_option( 'active_plugins' );\nadd_option( Options::A, 1 );\nadd_network_option( 1, Options::A . \$id, 1 );\ndelete_option( \$name );" )
		);
	}

	/**
	 * Until step 12 the conditions of the plugin stood in the `WHERE` of WordPress, where an `OR` of another plugin let hidden contents past them.
	 */
	public function test_no_condition_stands_beside_those_of_others(): void {
		$this->assertSame( array(), $this->breaches( static fn ( string $source ): array => Source_Audit::loose_conditions( $source ) ) );
	}

	public function test_the_guard_sees_a_condition_beside_those_of_others(): void {
		$this->assertSame(
			array( 'posts_where, line 1', 'where, line 2', 'query_where, line 3', 'getarchives_where, line 4', 'posts_search, line 4' ),
			Source_Audit::loose_conditions( "<?php add_filter( 'posts_where', 'a' );\n\$clauses['where'] .= ' AND 1';\n\$query->query_where .= ' AND 1';\nadd_filter( \"getarchives_where\", 'a' ); add_filter( 'posts_search', 'a' );\n\$reader->where( 'p' ); \$clauses['join'] = DB::limit( \$join, 'WHERE 1' );" )
		);
	}

	/**
	 * That the new place of an assignment was not asked for was a gap of step 6. The same holds for roles: whoever grants without the question
	 * gives rights to anybody.
	 */
	public function test_everybody_but_the_system_has_the_editors_ask_for_the_right(): void {
		$seen  = array();
		$found = $this->breaches(
			static function ( string $source, string $path ) use ( &$seen ): array {
				if ( 1 === preg_match( '#^includes/(admin|rest)/#', $path ) ) {
					$seen = array_merge( $seen, array_filter( Source_Audit::editors( $source ), static fn ( string $name ): bool => '\\' !== $name[0], ARRAY_FILTER_USE_KEY ) );
				}
				return array_map( static fn ( string $breach ): string => (string) preg_replace( '/, line \d+$/', '', $breach ), Source_Audit::changes_without_right( $source ) );
			}
		);
		$this->assertSame(
			array(
				// Only makes the refusal.
				'includes/assignments/class-editor.php: Permissions_Editor::forbidden',
				// WordPress asks for the right to erase personal data.
				'includes/assignments/class-privacy.php: Editor::delete',
				// The account is gone.
				'includes/assignments/class-upkeep.php: Permissions_Editor::delete_all_of',
				'includes/assignments/class-upkeep.php: Editor::delete_all_of',
				// Gives back what the content had before, if its new audience was not stored.
				'includes/audience/class-exchange.php: Editor::address',
				'includes/audience/class-exchange.php: Editor::forget_sender',
				// An intranet without an administrator gets one.
				'includes/permissions/class-administrators.php: Editor::appoint',
				'includes/permissions/class-privacy.php: Editor::delete',
			),
			$found,
			'What is new here is for the system only, or a gap.'
		);
		$this->assertNotEmpty( $seen );
	}

	public function test_the_guard_sees_a_change_without_the_right(): void {
		$use = "<?php\nuse IntraPress\\Assignments\\Editor;\n";
		$this->assertSame(
			array( 'Editor::add, line 3', 'Editor::change, line 4', 'Editor::transfer, line 5', 'Editor::delete, line 6', 'Editor::delete_all_of, line 7', 'Editor::confirm, line 8' ),
			Source_Audit::changes_without_right( $use . "Editor::add( \$values );\nEditor::change( 1, array( 'a' => f( 1, 2 ), 'b' => 2 ), '' );\nEditor::transfer( 1, \$values, '', null );\nEditor::delete( 1, '' );\nEditor::delete_all_of( 1 );\nEditor::confirm( 1, '' );" )
		);
		$this->assertSame( array(), Source_Audit::changes_without_right( $use . "Editor::add( \$values, \$may );\nEditor::delete( 1, '', self::may( 'x' ) );\nOther::add( 1 );\nadd( 1 );" ) );

		$grants = "Editor::add( 1, 'editor', \$scope, '2027-01-01', '' );\nEditor::change( 1, '', '', '', null );\nEditor::appoint( 1, '' );\nEditor::delete( 1, '', \$may );";
		$first  = array( 'Editor::add, line 3', 'Editor::change, line 4', 'Editor::appoint, line 5' );
		$this->assertSame( $first, Source_Audit::changes_without_right( "<?php\nuse IntraPress\\Permissions\\Editor;\n$grants" ) );
		$this->assertSame( $first, Source_Audit::changes_without_right( "<?php\nnamespace IntraPress\\Permissions;\n$grants" ), 'Without a use.' );
		$this->assertSame( array( 'Granting::delete, line 3' ), Source_Audit::changes_without_right( "<?php\nuse IntraPress\\Permissions\\Editor as Granting;\nGranting::delete( 1 );" ) );
		$this->assertSame( array( '\\IntraPress\\Permissions\\Editor::delete, line 2' ), Source_Audit::changes_without_right( "<?php\n\\IntraPress\\Permissions\\Editor::delete( 1 );" ) );
		$this->assertSame( array(), Source_Audit::changes_without_right( "<?php\nuse IntraPress\\Admin\\Editor;\nEditor::delete( 1 );" ) );
	}

	public function test_every_declaration_says_since_when(): void {
		$this->assertSame( array(), $this->breaches( static fn ( string $source ): array => Source_Audit::without_since( $source ) ) );
	}

	public function test_the_guard_sees_declarations_without_since(): void {
		$since  = '/** @since 0.1.0 */';
		$source = "<?php\n$since final class A {\n$since public const B = 1;\nconst C = 2;\n$since private static ?int \$d = null;\nprotected int|string \$e = 1;\n$since public function f( int \$x ): void { \$y = static function () {}; }\n/** @since 1.0 */ private function g(): void {}\n}\nclass H {}\n$since enum I: string {\n$since case J = 'j';\ncase K = 'k';\n$since function l() { switch ( 1 ) { case M: } }\n}";

		$this->assertSame( array( 'C, line 4', '$e, line 6', 'g, line 8', 'H, line 10', 'K, line 13' ), Source_Audit::without_since( $source ) );
	}

	public function test_every_hook_is_documented_where_it_fires_and_in_the_reference(): void {
		$fired = array();
		$this->assertSame(
			array(),
			$this->breaches(
				static function ( string $source ) use ( &$fired ): array {
					$found = array();
					foreach ( Source_Audit::hooks( $source ) as $hook ) {
						$fired[] = (string) $hook['name'];
						if ( '' !== $hook['problem'] ) {
							$found[] = "{$hook['name']}, line {$hook['line']}: {$hook['problem']}";
						}
					}
					return $found;
				}
			)
		);

		preg_match_all( '/^\| `(intrapress_\w+)` \|/m', (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/hooks.md' ), $documented );
		$own = array_unique( array_filter( $fired, static fn ( string $name ): bool => str_starts_with( $name, 'intrapress_' ) ) );
		sort( $own );
		sort( $documented[1] );
		$this->assertContains( 'intrapress_loaded', $own );
		$this->assertSame( $own, $documented[1], 'Hooks of the plugin and docs/hooks.md.' );
	}

	/**
	 * Finds tests a document names that do not exist.
	 *
	 * @param string $document Text of the document.
	 * @return string[]
	 */
	private function missing_tests( string $document ): array {
		preg_match_all( '/`(\w+Test)`/', $document, $named );
		$tests = array_map( static fn ( string $file ): string => basename( $file, '.php' ), glob( dirname( __DIR__ ) . '/{unit,integration}/*Test.php', GLOB_BRACE ) );

		return array_values( array_unique( array_diff( $named[1], $tests ) ) );
	}

	public function test_the_review_matrix_names_only_tests_that_exist(): void {
		$document = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/review.md' );

		$this->assertStringContainsString( '`SourceGuardTest`', $document );
		$this->assertSame( array(), $this->missing_tests( $document ) );
		$this->assertSame( array( 'InventedTest' ), $this->missing_tests( 'Held by `InventedTest` and `PluginTest`.' ) );
	}

	public function test_the_guard_sees_hooks_without_documentation(): void {
		$problems = static fn ( string $source ): array => array_column( Source_Audit::hooks( "<?php\n$source" ), 'problem' );

		$this->assertSame( array( '' ), $problems( "/**\n * Text.\n *\n * @since 0.1.0\n *\n * @param int \$a A.\n */\n\$b = (int) apply_filters( 'intrapress_a', f( 1, 2 ) );" ) );
		$this->assertSame( array( 'no @since' ), $problems( "/** @since 0.1.0 */\nf();\ndo_action( 'intrapress_a' );" ) );
		$this->assertSame( array( '0 @param for 1 values' ), $problems( "/** @since 0.1.0 */\ndo_action( 'intrapress_a', \$b );" ) );
		$this->assertSame( array( 'the name is not written out' ), $problems( "/** @since 0.1.0 */\ndo_action( \"intrapress_\$a\" );" ) );
		$this->assertSame( array( 'not ours, and no note where WordPress documents it' ), $problems( "apply_filters( 'the_content', \$a );" ) );
		$this->assertSame( array( '' ), $problems( "/** This filter is documented in wp-includes/post-template.php */\napply_filters( 'the_content', \$a );" ) );
	}
}
