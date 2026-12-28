<?php
/**
 * Screens of WordPress for terms.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use DOMDocument;
use DOMElement;
use DOMXPath;
use IntraPress\Organization\Term_Deletion;
use ReflectionProperty;
use RuntimeException;
use WP_Screen;
use WPDieException;

/**
 * Asks for `wp-admin/term.php` and `wp-admin/edit-tags.php` as a browser does.
 *
 * It runs the code of WordPress itself: the end of `wp-admin/admin.php`, where the hooks of a screen fire, and then the whole file with its checks. A test that fires
 * the hooks by itself does not see what these files refuse before and after them.
 *
 * What it leaves out: the beginning of `admin.php`, which loads WordPress, asks for the login and builds the menu; header and footer of the page; and the list.
 */
final class Term_Screen {

	/**
	 * Answer that stands for the page with the list and the form to add a term.
	 */
	public const LIST = 'The page with the list.';

	/**
	 * Variables of a request that a file of the admin changes.
	 */
	private const VARIABLES = array( 'pagenow', 'typenow', 'taxnow', 'hook_suffix', 'current_screen', 'post_type', 'taxonomy', 'tax', 'action' );

	/**
	 * Asks for a file.
	 *
	 * @param string               $file  `term.php` or `edit-tags.php`.
	 * @param array<string, mixed> $query Parameters of the address.
	 * @param array<string, mixed> $body  What a form sends. Without it, the request is one to read.
	 * @return string HTML of the form, `LIST`, `Location: ` with the address it leads to, or the status and the text of a refusal.
	 */
	public static function ask( string $file, array $query = array(), array $body = array() ): string {
		$before                    = array_intersect_key( $GLOBALS, array_flip( self::VARIABLES ) );
		$_GET                      = wp_slash( $query );
		$_POST                     = wp_slash( $body );
		$_REQUEST                  = array_merge( $_GET, $_POST ); // phpcs:ignore WordPress.Security.NonceVerification -- As WordPress does.
		$_SERVER['REQUEST_METHOD'] = array() === $body ? 'GET' : 'POST';
		$_SERVER['REQUEST_URI']    = add_query_arg( urlencode_deep( $query ), "/wp-admin/$file" );
		// phpcs:disable WordPress.WP.GlobalVariablesOverride.Prohibited, WordPress.Security -- As WordPress sets them.
		$GLOBALS['pagenow'] = $file;
		$GLOBALS['typenow'] = (string) ( $_REQUEST['post_type'] ?? '' );
		$GLOBALS['taxnow']  = (string) ( $_REQUEST['taxonomy'] ?? '' );
		// phpcs:enable
		unset( $GLOBALS['current_screen'] );
		// WordPress keeps every screen with its help, and the scripts for a page, until the request ends. So this one gets its own.
		$registry = new ReflectionProperty( WP_Screen::class, '_registry' );
		$screens  = $registry->getValue();
		$scripts  = wp_scripts();
		$registry->setValue( null, array() );
		$GLOBALS['wp_scripts'] = clone $scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Only for this request.
		add_filter( 'wp_redirect', array( self::class, 'stop' ), PHP_INT_MAX );
		$answer = '';
		ob_start();
		try {
			self::run( $file );
		} catch ( Stopped $stopped ) {
			$answer = $stopped->getMessage();
		} catch ( WPDieException $refusal ) {
			$answer = $refusal->getCode() . ' ' . trim( (string) preg_replace( '/\s+/', ' ', wp_strip_all_tags( str_replace( '<', ' <', $refusal->getMessage() ) ) ) );
		} finally {
			$html = (string) ob_get_clean();
			remove_filter( 'wp_redirect', array( self::class, 'stop' ), PHP_INT_MAX );
			foreach ( self::VARIABLES as $name ) {
				unset( $GLOBALS[ $name ] );
				if ( isset( $before[ $name ] ) ) {
					$GLOBALS[ $name ] = $before[ $name ];
				}
			}
			$_GET     = array();
			$_POST    = array();
			$_REQUEST = array();
			$registry->setValue( null, $screens );
			$GLOBALS['wp_scripts'] = $scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
			// What the list has looked up is kept as well until it was shown.
			Term_Deletion::forget();
		}

		return '' === $answer ? $html : $answer;
	}

	/**
	 * Returns what a browser sends for a form if nobody changes anything in it.
	 *
	 * @param string $html HTML of `term.php`.
	 * @return array<string, mixed> Empty if there is no form.
	 */
	public static function fields( string $html ): array {
		$document = new DOMDocument();
		$before   = libxml_use_internal_errors( true );
		$document->loadHTML( '<?xml encoding="UTF-8"?>' . $html );
		libxml_use_internal_errors( $before );
		$path  = new DOMXPath( $document );
		$pairs = array();
		foreach ( $path->query( '//form[@id="edittag"]//*[self::input or self::textarea or self::select][@name][not(@disabled)]' ) as $field ) {
			if ( ! $field instanceof DOMElement || ( 'checkbox' === $field->getAttribute( 'type' ) && ! $field->hasAttribute( 'checked' ) ) ) {
				continue;
			}
			$value = match ( $field->tagName ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Of PHP.
				'textarea' => $field->textContent, // phpcs:ignore WordPress.NamingConventions.ValidVariableName -- Of PHP.
				'select'   => $path->evaluate( 'string( ( .//option[@selected] | .//option[1] )[last()]/@value )', $field ),
				default    => $field->getAttribute( 'value' ),
			};
			$pairs[] = rawurlencode( $field->getAttribute( 'name' ) ) . '=' . rawurlencode( (string) $value );
		}
		wp_parse_str( implode( '&', $pairs ), $fields );

		return $fields;
	}

	/**
	 * Ends the request where WordPress would send the browser to another page.
	 *
	 * @param string $address Address.
	 * @throws Stopped Always.
	 */
	public static function stop( string $address ): void {
		throw new Stopped( "Location: $address" ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read by the test.
	}

	/**
	 * Runs the end of `admin.php` and then the file. Both are loaded once in a request, but a test asks several times.
	 *
	 * @param string $file File.
	 */
	private static function run( string $file ): void {
		// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Variables of a file of the admin are global.
		global $pagenow, $typenow, $taxnow, $hook_suffix, $post_type, $taxonomy, $tax, $action;
		$end = "\$hook_suffix = '';";
		eval( $end . explode( $end, self::source( 'admin.php', array( $end => $end ) ), 2 )[1] ); // phpcs:ignore Squiz.PHP.Eval -- The code of WordPress itself.
		$header = "require_once ABSPATH . 'wp-admin/admin-header.php';";
		$parts  = array( "require_once __DIR__ . '/admin.php';" => '' );
		if ( 'term.php' === $file ) {
			$parts += array(
				$header => '',
				"require_once ABSPATH . 'wp-admin/admin-footer.php';" => '',
				"require ABSPATH . 'wp-admin/edit-tag-form.php';" => self::source( 'edit-tag-form.php', array( 'require_once ABSPATH' => 'require ABSPATH' ) ),
			);
		} else {
			$parts[ $header ] = 'throw new \\' . Stopped::class . '( \\' . self::class . '::LIST );';
		}
		eval( self::source( $file, $parts ) ); // phpcs:ignore Squiz.PHP.Eval -- The code of WordPress itself.
	}

	/**
	 * Returns the code of a file of the admin.
	 *
	 * @param string                $file  File.
	 * @param array<string, string> $parts Lines to replace.
	 * @return string
	 * @throws RuntimeException If a line is not there once: a new version of WordPress is built in another way, and the test would not see what it should.
	 */
	private static function source( string $file, array $parts ): string {
		$source = (string) file_get_contents( ABSPATH . "wp-admin/$file" );
		foreach ( $parts as $line => $other ) {
			if ( 1 !== substr_count( $source, $line ) ) {
				throw new RuntimeException( "wp-admin/$file has not one line: $line" ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read by developers only.
			}
			$source = str_replace( $line, $other, $source );
		}

		return (string) preg_replace( '/^<\?php/', '', $source );
	}
}
