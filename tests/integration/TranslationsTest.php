<?php
/**
 * Tests for loading the translations.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Admin\Audience_Panel;
use IntraPress\Tests\Support\Notices;
use WP_Textdomain_Registry;
use WP_Translation_Controller;
use WP_UnitTestCase;

/**
 * Covers which language the plugin speaks. Whether every text is translated is held by
 * `TranslationGuardTest`.
 *
 * @covers \IntraPress\Translations
 */
final class TranslationsTest extends WP_UnitTestCase {

	/**
	 * Registry of WordPress before the test.
	 *
	 * @var WP_Textdomain_Registry
	 */
	private WP_Textdomain_Registry $registry;

	public function set_up(): void {
		parent::set_up();
		$this->registry = $GLOBALS['wp_textdomain_registry'];
		$this->forget();
	}

	public function tear_down(): void {
		$this->forget();
		$GLOBALS['wp_textdomain_registry'] = $this->registry;
		WP_Translation_Controller::get_instance()->set_locale( get_locale() );
		set_current_screen( 'front' );
		parent::tear_down();
	}

	/**
	 * Makes WordPress look for the translations again. The new registry does not know `Domain Path`,
	 * as in WordPress before 6.8.
	 */
	private function forget(): void {
		unload_textdomain( 'intrapress' );
		unset( $GLOBALS['l10n_unloaded']['intrapress'] );
		$GLOBALS['wp_textdomain_registry'] = new WP_Textdomain_Registry();
	}

	/**
	 * Languages of a user with the text they see.
	 *
	 * @return array<string, array{string, string}>
	 */
	public function languages(): array {
		return array(
			'German'          => array( 'de_DE', 'Abteilungen' ),
			'formal German'   => array( 'de_DE_formal', 'Abteilungen' ),
			'Austrian German' => array( 'de_AT', 'Abteilungen' ),
			'Swiss German'    => array( 'de_CH', 'Abteilungen' ),
			'English'         => array( 'en_US', 'Departments' ),
			'French'          => array( 'fr_FR', 'Departments' ),
		);
	}

	/**
	 * The language comes from the profile.
	 *
	 * @dataProvider languages
	 *
	 * @param string $locale Language in the profile.
	 * @param string $text   Expected text.
	 */
	public function test_the_admin_speaks_the_language_of_the_user( string $locale, string $text ): void {
		wp_set_current_user( self::factory()->user->create( array( 'locale' => $locale ) ) );
		set_current_screen( 'dashboard' );

		$this->assertSame( $locale, determine_locale() );
		$this->assertSame( $text, __( 'Departments', 'intrapress' ) );
	}

	/**
	 * The texts of a script come from a file of their own, which WordPress looks for by another way.
	 *
	 * @dataProvider languages
	 *
	 * @param string $locale Language in the profile.
	 * @param string $text   Expected text in the admin.
	 */
	public function test_a_script_speaks_the_language_of_the_user( string $locale, string $text ): void {
		wp_set_current_user( self::factory()->user->create( array( 'locale' => $locale ) ) );
		set_current_screen( 'dashboard' );
		$screen            = get_current_screen();
		$screen->base      = 'post';
		$screen->post_type = Notices::TYPE;
		Notices::register();
		Audience_Panel::enqueue();

		// As WordPress asks when it prints the script.
		$script = wp_scripts()->registered[ Audience_Panel::SCRIPT ];
		$json   = load_script_textdomain( $script->handle, (string) $script->textdomain, (string) $script->translations_path );
		if ( 'Abteilungen' === $text ) {
			$this->assertSame( array( 'Zielgruppe' ), json_decode( (string) $json, true )['locale_data']['messages']['Audience'] ?? null );
		} else {
			$this->assertFalse( $json );
		}
		wp_dequeue_script( Audience_Panel::SCRIPT );
		wp_deregister_script( Audience_Panel::SCRIPT );
		Notices::unregister();
	}

	public function test_the_site_keeps_its_language_outside_of_the_admin(): void {
		wp_set_current_user( self::factory()->user->create( array( 'locale' => 'de_DE' ) ) );

		$this->assertSame( 'Departments', __( 'Departments', 'intrapress' ) );
	}

	public function test_domain_path_leads_to_the_translations(): void {
		$header = get_file_data( \IntraPress\PLUGIN_FILE, array( 'path' => 'Domain Path' ) );

		$this->assertFileExists( \IntraPress\PLUGIN_DIR . $header['path'] . '/intrapress-de_DE.l10n.php' );
	}

	public function test_other_domains_are_left_alone(): void {
		$this->assertFalse( apply_filters( 'lang_dir_for_domain', false, 'other', 'de_DE' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of WordPress.
		$this->assertSame( '/other-de_AT.mo', apply_filters( 'load_textdomain_mofile', '/other-de_AT.mo', 'other' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of WordPress.
		$this->assertSame( '/other-de_AT-1.json', apply_filters( 'load_script_translation_file', '/other-de_AT-1.json', 'script', 'other' ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of WordPress.
	}

	/**
	 * A translation for Austria is better than ours, whether it lies beside the script or came as a language pack.
	 */
	public function test_a_script_keeps_a_translation_of_its_own(): void {
		$name = 'intrapress-de_AT-0123456789abcdef.json';
		$ask  = static fn ( string $file, string $domain = 'intrapress' ): mixed => apply_filters( 'load_script_translation_file', $file, 'script', $domain ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Hook of WordPress.
		$ours = \IntraPress\PLUGIN_DIR . '/languages/intrapress-de_DE-0123456789abcdef.json';
		$this->assertSame( $ours, $ask( "/nowhere/$name" ) );
		$this->assertSame( "/nowhere/$name", $ask( "/nowhere/$name", 'other' ) );

		$beside = get_temp_dir() . $name;
		$pack   = WP_LANG_DIR . "/plugins/$name";
		wp_mkdir_p( dirname( $pack ) );
		foreach ( array(
			$beside => $beside,
			$pack   => "/nowhere/$name",
		) as $file => $path ) {
			$this->assertNotFalse( file_put_contents( $file, '{}' ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A file of the test.
			$found = $ask( $path );
			wp_delete_file( $file );
			$this->assertSame( $path, $found, 'WordPress goes on to the language pack by itself.' );
		}
		$this->assertSame( $ours, $ask( "/nowhere/$name" ) );
	}
}
