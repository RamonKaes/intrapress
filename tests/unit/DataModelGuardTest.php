<?php
/**
 * Guards for the data model.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Unit;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Senders;
use IntraPress\Database\Schema;
use IntraPress\Info_Pages\Field as Page_Field;
use IntraPress\Info_Pages\Post_Type as Info_Pages;
use IntraPress\Info_Pages\Suggestions;
use IntraPress\Locations\Field;
use IntraPress\Locations\Post_Type;
use IntraPress\News\Channels;
use IntraPress\News\Field as News_Field;
use IntraPress\News\Post_Type as News;
use IntraPress\Options;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Position_Role;
use IntraPress\Organization\Positions;
use IntraPress\User_Options;
use IntraPress\Visibility\Files;
use PHPUnit\Framework\TestCase;

/**
 * Holds that docs/data-model.md names every table with its columns, every option, user meta, field, post type and
 * taxonomy, and nothing that does not exist, and that no definition changes without a new version.
 *
 * Types and fields stand here by hand; `ContentTypeGuardTest` takes them from WordPress. Not seen: whether the
 * descriptions are right.
 *
 * @coversNothing
 */
final class DataModelGuardTest extends TestCase {

	/**
	 * Finds columns and options a document does not have, and those it has too many.
	 *
	 * @param string                $document Text of the document.
	 * @param array<string, string> $tables   Name of the table with `intrapress_` to its statement.
	 * @param string[]              $options  Names.
	 * @return string[]
	 */
	private function differences( string $document, array $tables, array $options ): array {
		$expected = $options;
		foreach ( $tables as $table => $statement ) {
			preg_match_all( '/^(?!CREATE|PRIMARY|UNIQUE|KEY|\))(\w+) /m', $statement, $columns );
			foreach ( $columns[1] as $column ) {
				$expected[] = "$table.$column";
			}
		}

		// A heading names a table, and the first cells of the rows below it name its columns.
		$found = array();
		$table = '';
		foreach ( explode( "\n", $document ) as $line ) {
			if ( str_starts_with( $line, '#' ) ) {
				$table = 1 === preg_match( '/^### `(intrapress_\w+)`$/', $line, $heading ) ? $heading[1] . '.' : '';
			} elseif ( 1 === preg_match( '/^\| `([\w.-]+)` \|/', $line, $cell ) && ( '' !== $table || str_contains( $cell[1], 'intrapress' ) ) ) {
				$found[] = $table . $cell[1];
			}
		}

		return array_merge(
			array_values( array_map( static fn ( string $name ): string => "$name is not documented", array_diff( $expected, $found ) ) ),
			array_values( array_map( static fn ( string $name ): string => "$name does not exist", array_diff( $found, $expected ) ) )
		);
	}

	public function test_every_table_and_option_is_documented(): void {
		$document = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/data-model.md' );

		$this->assertSame( array(), $this->differences( $document, Schema::definitions( '', '' ), array_merge( Options::names(), array( Options::SITE_PREFIX, Archive::KEY, Position_Role::KEY, Files::MARK, Suggestions::MARK ), User_Options::names(), array( Post_Type::NAME, News::NAME, Info_Pages::NAME, Post_Type::REGION, Departments::NAME, Positions::NAME, Channels::NAME, Audiences::TAXONOMY, Senders::TAXONOMY ), array_map( static fn ( Field|Department_Field|News_Field|Page_Field $field ): string => $field->key(), array( ...Field::cases(), ...Department_Field::cases(), ...News_Field::cases(), ...Page_Field::cases() ) ) ) ) );
	}

	public function test_the_guard_sees_what_the_document_lacks(): void {
		$this->assertSame(
			array( 'intrapress_c is not documented', 'intrapress_a.name is not documented', 'intrapress_b.id is not documented', 'intrapress_a.old does not exist' ),
			$this->differences(
				"### `intrapress_a`\n\n| `id` | ID |\n| `old` | Gone |\n\n## Options\n\n| `intrapress_d` | Option |",
				array(
					'intrapress_a' => "CREATE TABLE intrapress_a (\nid int(1),\nname text,\nPRIMARY KEY  (id)\n) ;",
					'intrapress_b' => "CREATE TABLE intrapress_b (\nid int(1)\n) ;",
				),
				array( 'intrapress_c', 'intrapress_d' )
			)
		);
	}

	public function test_every_option_is_in_the_list(): void {
		$constants = ( new \ReflectionClass( Options::class ) )->getConstants();
		unset( $constants['SITE_PREFIX'] );

		$this->assertSame( array_values( $constants ), Options::names() );
		$this->assertSame( array(), array_diff( ( new \ReflectionClass( User_Options::class ) )->getConstants(), User_Options::names() ) );
	}

	/**
	 * Finds what is wrong with the record of the versions.
	 *
	 * @param array<int, array<string, string>> $record  Version to its tables and their columns.
	 * @param int                               $version Version of the code.
	 * @param array<string, string>             $tables  Statements of the code.
	 * @return string[]
	 */
	private function record_problems( array $record, int $version, array $tables ): array {
		$found = array_keys( $record ) === range( 1, $version ) ? array() : array( 'the versions are not 1 to ' . $version );
		$last  = array();
		foreach ( end( $record ) as $name => $columns ) {
			$last[ "intrapress_$name" ] = "CREATE TABLE intrapress_$name (\n$columns\n) ;";
		}
		if ( $last !== $tables ) {
			$found[] = 'the tables have changed, but not their version';
		}

		return $found;
	}

	public function test_a_change_of_the_tables_has_a_new_version(): void {
		$this->assertSame( array(), $this->record_problems( require dirname( __DIR__ ) . '/fixtures/schema.php', Schema::VERSION, Schema::definitions( '', '' ) ) );
	}

	public function test_the_guard_sees_a_change_without_a_new_version(): void {
		$record = array( 1 => array( 'a' => 'id int(1)' ) );
		$tables = array( 'intrapress_a' => "CREATE TABLE intrapress_a (\nid int(1)\n) ;" );

		$this->assertSame( array(), $this->record_problems( $record, 1, $tables ) );
		$this->assertSame( array( 'the versions are not 1 to 2' ), $this->record_problems( $record, 2, $tables ) );
		$this->assertSame( array( 'the tables have changed, but not their version' ), $this->record_problems( $record, 1, array( 'intrapress_a' => "CREATE TABLE intrapress_a (\nid int(2)\n) ;" ) ) );
	}
}
