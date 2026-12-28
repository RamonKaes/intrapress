<?php
/**
 * Guard for the translations.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Unit;

use IntraPress\Tests\Support\Source_Audit;
use PHPUnit\Framework\TestCase;

/**
 * Compares the texts in the source with the translations in `languages`. If it is red, run
 * `npm run i18n` and translate what is new in the PO file, then run it again.
 *
 * Not seen: whether a translation is right.
 *
 * @coversNothing
 */
final class TranslationGuardTest extends TestCase {

	/**
	 * Returns the translations by file.
	 *
	 * @return array<string, array<string, string>>
	 */
	private function translations(): array {
		$files = array();
		foreach ( glob( dirname( __DIR__, 2 ) . '/languages/*.l10n.php' ) as $file ) {
			$files[ basename( $file ) ] = ( include $file )['messages'];
		}
		$this->assertArrayHasKey( 'intrapress-de_DE.l10n.php', $files );

		return $files;
	}

	/**
	 * Returns the texts of the source, without those of the plugin header.
	 *
	 * @return string[]
	 */
	private function texts(): array {
		$texts = array_merge(
			...array_values( array_map( array( Source_Audit::class, 'texts' ), Source_Audit::sources() ) ),
			...array_values( array_map( array( Source_Audit::class, 'script_texts' ), Source_Audit::scripts() ) ),
			...array( Source_Audit::block_texts() )
		);
		$this->assertContains( "block title\4Sender", $texts );
		$this->assertContains( 'Audit Log', $texts );
		$this->assertContains( 'Remove: %s', $texts, 'A text that only a script has.' );

		return array_values( array_unique( $texts ) );
	}

	/**
	 * Returns the placeholders of a text, in an order that does not depend on the sentence.
	 *
	 * @param string $text Text.
	 * @return string[]
	 */
	private function placeholders( string $text ): array {
		preg_match_all( '/%(?:\d+\$)?[a-z]/', $text, $found );
		sort( $found[0] );

		return $found[0];
	}

	/**
	 * Returns the key of a text in a translation file, which has no plural.
	 *
	 * @param string $text Text of the source.
	 * @return string
	 */
	private function key( string $text ): string {
		return explode( "\0", $text )[0];
	}

	/**
	 * Finds what is wrong between texts and their translations.
	 *
	 * @param string[]              $texts        Texts of the source.
	 * @param array<string, string> $translations Text without its plural to translation; the forms are separated by a zero byte.
	 * @return string[]
	 */
	private function problems( array $texts, array $translations ): array {
		$problems = array();
		foreach ( $texts as $original ) {
			$translation = $translations[ $this->key( $original ) ] ?? '';
			$text        = str_replace( array( "\4", "\0" ), ' | ', $original );
			if ( '' === $translation ) {
				$problems[] = "not translated: $text";
				continue;
			}
			$originals = explode( "\0", substr( $original, (int) strrpos( "\4$original", "\4" ) ) );
			$forms     = explode( "\0", $translation );
			if ( count( $originals ) > count( $forms ) ) {
				$problems[] = "plural missing: $text";
			}
			foreach ( $forms as $form ) {
				if ( $this->placeholders( $form ) !== $this->placeholders( end( $originals ) ) ) {
					$problems[] = "other placeholders: $text";
				}
			}
		}

		return $problems;
	}

	public function test_every_text_is_translated(): void {
		foreach ( $this->translations() as $file => $translations ) {
			$this->assertSame( array(), $this->problems( $this->texts(), $translations ), $file );
		}
	}

	/**
	 * WordPress reads the texts of a script from a file of its own, whose name has the hash of its path.
	 */
	public function test_every_script_has_its_translations(): void {
		$expected = array();
		foreach ( array_keys( $this->translations() ) as $file ) {
			foreach ( Source_Audit::scripts() as $path => $source ) {
				$name       = substr( $file, 0, -strlen( '.l10n.php' ) ) . '-' . md5( $path ) . '.json';
				$expected[] = $name;
				$json       = dirname( __DIR__, 2 ) . "/languages/$name";
				$this->assertFileExists( $json, $path );
				$messages = json_decode( (string) file_get_contents( $json ), true )['locale_data']['messages'];
				unset( $messages[''] );
				$texts = array_values( array_unique( Source_Audit::script_texts( $source ) ) );
				$this->assertSame( array(), $this->problems( $texts, array_map( static fn ( array $forms ): string => implode( "\0", $forms ), $messages ) ), $path );
				$this->assertSame( array(), array_values( array_diff( array_keys( $messages ), array_map( array( $this, 'key' ), $texts ) ) ), $path );
			}
		}
		$this->assertSame( array(), array_values( array_diff( array_map( 'basename', glob( dirname( __DIR__, 2 ) . '/languages/*.json' ) ), $expected ) ), 'Files of scripts that are gone.' );
	}

	public function test_no_translation_is_left_over(): void {
		$source = Source_Audit::sources()['intrapress.php'];
		foreach ( $this->translations() as $file => $translations ) {
			$left = array_filter( array_diff( array_keys( $translations ), array_map( array( $this, 'key' ), $this->texts() ) ), static fn ( string $text ): bool => ! str_contains( $source, $text ) );
			$this->assertSame( array(), array_values( $left ), $file );
		}
	}

	public function test_the_guard_sees_missing_and_wrong_translations(): void {
		$texts = Source_Audit::texts( "<?php __( 'It\\'s %s', 'intrapress' ); _x( 'Open', 'verb', 'intrapress' ); _n( '%d day', '%d days', 2, 'intrapress' ); __( 'Save' ); esc_html_e( \$b, 'intrapress' );" );
		$this->assertSame( array( "It's %s", "verb\4Open", "%d day\0%d days", 'line 1: not written out' ), $texts );

		// The same in a script, where comments and conditions look alike.
		$script = "( function ( wp ) { const text = `a \${ wp }`; /* It's */ return a ? sprintf( __( 'It\\'s %s', 'intrapress' ), a ) : _x( 'Open', 'verb', 'intrapress' ) + _n( '%d day', '%d days', 2, 'intrapress' ) + __( text, 'intrapress' ); // Don't\n}( window.wp ) );";
		$this->assertSame( $texts, Source_Audit::script_texts( $script ) );

		array_pop( $texts );
		$right = array(
			"It's %s"    => 'Es ist %s',
			"verb\4Open" => 'Öffnen',
			'%d day'     => "%d Tag\0%d Tage",
		);
		$this->assertSame( array(), $this->problems( $texts, $right ) );
		$this->assertSame( array( 'not translated: verb | Open' ), $this->problems( $texts, array( "verb\4Open" => '' ) + $right ) );
		$this->assertSame( array( "other placeholders: It's %s" ), $this->problems( $texts, array( "It's %s" => 'Es ist %d' ) + $right ) );
		$this->assertSame( array( 'plural missing: %d day | %d days' ), $this->problems( $texts, array( '%d day' => '%d Tag' ) + $right ) );
	}
}
