<?php
/**
 * Reads the source of the plugin for the guards.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use FilesystemIterator;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * Finds breaches of rules that neither PHPCS nor PHPStan knows. It reads tokens, not text, so
 * comments, strings, line breaks and upper or lower case do not hide anything from it.
 *
 * Not seen: functions called through a variable or `call_user_func()`, callbacks without a name that
 * come from a variable, and `file_get_contents()` with an address, which `composer lint` refuses.
 */
final class Source_Audit {

	/**
	 * Functions that fire a hook.
	 */
	private const FIRING = array( 'do_action', 'do_action_ref_array', 'do_action_deprecated', 'apply_filters', 'apply_filters_ref_array', 'apply_filters_deprecated' );

	/**
	 * Functions and classes that talk to another server.
	 */
	private const OUTGOING = '/^(wp_(safe_)?remote_(get|post|head|request)|download_url|curl_(multi_)?init|fsockopen|pfsockopen|stream_socket_client|wp_remote_fopen|wp_http|wp_oembed_get|fetch_feed)$/';

	/**
	 * Classes that change assignments, roles, audiences and senders, with the place of the question whether somebody has the right among the arguments of their
	 * methods. A method that is not here has none, and is only for the system.
	 */
	private const EDITORS = array(
		'IntraPress\\Assignments\\Editor' => array(
			'add'      => 1,
			'change'   => 3,
			'transfer' => 3,
			'delete'   => 2,
			'confirm'  => 2,
			'decline'  => 2,
			'withdraw' => 2,
		),
		'IntraPress\\Permissions\\Editor' => array(
			'add'    => 5,
			'take'   => 0,
			'change' => 4,
			'delete' => 2,
		),
		'IntraPress\\Audience\\Editor'    => array(
			'set'      => 2,
			'change'   => 3,
			'send_as'  => 2,
			'address'  => 3,
			'refusal'  => 3,
			'withhold' => 2,
		),
	);

	/**
	 * Returns the PHP files that are part of the plugin.
	 *
	 * @return array<string, string> Path from the root of the plugin to the source.
	 */
	public static function sources(): array {
		$root  = dirname( __DIR__, 2 );
		$files = glob( $root . '/*.php' );
		foreach ( new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/includes', FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			if ( 'php' === $file->getExtension() ) {
				$files[] = $file->getPathname();
			}
		}
		sort( $files );

		$sources = array();
		foreach ( $files as $file ) {
			$sources[ substr( $file, strlen( $root ) + 1 ) ] = (string) file_get_contents( $file );
		}

		return $sources;
	}

	/**
	 * Returns the tokens that mean something, without white space and comments.
	 *
	 * @param string $source PHP source.
	 * @return PhpToken[]
	 */
	private static function tokens( string $source ): array {
		return array_values( array_filter( PhpToken::tokenize( $source ), static fn ( PhpToken $token ): bool => ! $token->isIgnorable() ) );
	}

	/**
	 * Finds the calls of functions, and `new` with a class, or the calls of the static methods of one class.
	 *
	 * @param string $source  PHP source.
	 * @param string $of_class Name of the class as it stands in the source, or empty for functions.
	 * @return array<int, array{name: string, line: int, position: int, arguments: array<int, PhpToken[]>}>
	 */
	private static function calls( string $source, string $of_class = '' ): array {
		$tokens = self::tokens( $source );
		$calls  = array();
		foreach ( $tokens as $index => $token ) {
			$previous = $tokens[ $index - 1 ] ?? null;
			if ( ! $token->is( array( T_STRING, T_NAME_FULLY_QUALIFIED ) ) || '(' !== ( $tokens[ $index + 1 ]->text ?? '' ) ) {
				continue;
			}
			$is_method = null !== $previous && $previous->is( array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION ) );
			if ( '' === $of_class ? $is_method : ! $is_method || ! $previous->is( T_DOUBLE_COLON ) || ( $tokens[ $index - 2 ]->text ?? '' ) !== $of_class ) {
				continue;
			}

			$arguments = array( array() );
			$depth     = 0;
			$count     = count( $tokens );
			for ( $at = $index + 2; $at < $count; $at++ ) {
				$text = $tokens[ $at ]->text;
				if ( 0 === $depth && ')' === $text ) {
					break;
				}
				if ( 0 === $depth && ',' === $text ) {
					$arguments[] = array();
					continue;
				}
				if ( in_array( $text, array( '(', '[', '{', '#[', '{$', '${' ), true ) ) {
					++$depth;
				} elseif ( in_array( $text, array( ')', ']', '}' ), true ) ) {
					--$depth;
				}
				$arguments[ count( $arguments ) - 1 ][] = $tokens[ $at ];
			}

			$calls[] = array(
				'name'      => strtolower( ltrim( $token->text, '\\' ) ),
				'line'      => $token->line,
				'position'  => $token->pos,
				'arguments' => array_values( array_filter( $arguments ) ),
			);
		}

		return $calls;
	}

	/**
	 * Finds the texts for people in the text domain of the plugin. `composer lint` finds texts without it.
	 *
	 * @param string $source PHP source.
	 * @return string[] Texts as in an MO file: context, "\4", text, "\0", plural. Or `line n: not written out` for a text that no tool can find.
	 */
	public static function texts( string $source ): array {
		// Position of the plural and of the context among the arguments.
		$functions = array();
		foreach ( array( '__', '_e', 'esc_html__', 'esc_html_e', 'esc_attr__', 'esc_attr_e' ) as $name ) {
			$functions[ $name ] = array( null, null );
		}
		foreach ( array( '_x', '_ex', 'esc_html_x', 'esc_attr_x' ) as $name ) {
			$functions[ $name ] = array( null, 1 );
		}
		$functions['_n']       = array( 1, null );
		$functions['_n_noop']  = array( 1, null );
		$functions['_nx']      = array( 1, 3 );
		$functions['_nx_noop'] = array( 1, 2 );

		$texts = array();
		foreach ( self::calls( $source ) as $call ) {
			if ( ! isset( $functions[ $call['name'] ] ) || "'intrapress'" !== ( end( $call['arguments'] )[0]->text ?? '' ) ) {
				continue;
			}
			list( $plural, $context ) = $functions[ $call['name'] ];

			$parts = array();
			foreach ( array_filter( array( $context, 0, $plural ), 'is_int' ) as $at ) {
				$tokens  = $call['arguments'][ $at ] ?? array();
				$parts[] = 1 === count( $tokens ) && $tokens[0]->is( T_CONSTANT_ENCAPSED_STRING ) ? self::text_of( $tokens[0]->text ) : null;
			}
			if ( in_array( null, $parts, true ) ) {
				$texts[] = "line {$call['line']}: not written out";
				continue;
			}
			$before  = null === $context ? '' : array_shift( $parts ) . "\4";
			$texts[] = $before . implode( "\0", $parts );
		}

		return $texts;
	}

	/**
	 * Returns the scripts for the browser that are part of the plugin.
	 *
	 * @return array<string, string> Path from the root of the plugin to the source.
	 */
	public static function scripts(): array {
		$root    = dirname( __DIR__, 2 );
		$scripts = array();
		foreach ( glob( $root . '/assets/js/*.js' ) as $file ) {
			$scripts[ substr( $file, strlen( $root ) + 1 ) ] = (string) file_get_contents( $file );
		}

		return $scripts;
	}

	/**
	 * Returns the texts of the blocks. WordPress translates them when it reads `block.json`, each with a context.
	 *
	 * @return string[] As `texts()`.
	 */
	public static function block_texts(): array {
		$texts = array();
		foreach ( glob( dirname( __DIR__, 2 ) . '/blocks/*/block.json' ) as $file ) {
			$block = json_decode( (string) file_get_contents( $file ), true );
			foreach ( array( 'title', 'description' ) as $name ) {
				$texts[] = "block $name\4$block[$name]";
			}
			foreach ( $block['keywords'] ?? array() as $keyword ) {
				$texts[] = "block keyword\4$keyword";
			}
		}

		return $texts;
	}

	/**
	 * Finds the texts of a script. Calls, literals and comments look the same in JavaScript and PHP. Not seen: a text between backticks.
	 *
	 * @param string $source JavaScript source.
	 * @return string[] As `texts()`.
	 */
	public static function script_texts( string $source ): array {
		return self::texts( "<?php $source" );
	}

	/**
	 * Returns the text of a literal.
	 *
	 * @param string $literal Literal with its quotes.
	 * @return string
	 */
	private static function text_of( string $literal ): string {
		$text = substr( $literal, 1, -1 );

		return "'" === $literal[0] ? strtr(
			$text,
			array(
				"\\'"  => "'",
				'\\\\' => '\\',
			)
		) : stripcslashes( $text );
	}

	/**
	 * Tells whether a file does something before it checks that WordPress runs.
	 *
	 * @param string $source PHP source.
	 * @param string $guard  Constant the file has to ask for.
	 * @return bool
	 */
	public static function runs_directly( string $source, string $guard = 'ABSPATH' ): bool {
		$tokens = self::tokens( $source );
		$count  = count( $tokens );
		for ( $at = 0; $at < $count; $at++ ) {
			// Only the namespace and imports may stand before the check.
			if ( $tokens[ $at ]->is( array( T_NAMESPACE, T_USE ) ) ) {
				while ( $at < $count && ';' !== $tokens[ $at ]->text ) {
					++$at;
				}
				continue;
			}
			$start = implode( '', array_map( static fn ( PhpToken $token ): string => $token->text, array_slice( $tokens, $at, 7 ) ) );

			return "defined('$guard')||exit;" !== $start;
		}

		return true;
	}

	/**
	 * Finds hooks with a callback that others cannot remove, because it has no name.
	 *
	 * @param string $source PHP source.
	 * @return int[] Lines.
	 */
	public static function unnamed_callbacks( string $source ): array {
		$lines = array();
		foreach ( self::calls( $source ) as $call ) {
			if ( ! in_array( $call['name'], array( 'add_action', 'add_filter' ), true ) ) {
				continue;
			}
			foreach ( $call['arguments'][1] ?? array() as $token ) {
				if ( $token->is( array( T_FUNCTION, T_FN, T_ELLIPSIS ) ) ) {
					$lines[] = $call['line'];
					break;
				}
			}
		}

		return $lines;
	}

	/**
	 * Finds requests to other servers.
	 *
	 * @param string $source PHP source.
	 * @return string[] Name and line.
	 */
	public static function outgoing_requests( string $source ): array {
		$found = array();
		foreach ( self::calls( $source ) as $call ) {
			if ( 1 === preg_match( self::OUTGOING, $call['name'] ) ) {
				$found[] = $call['name'] . ', line ' . $call['line'];
			}
		}

		return $found;
	}

	/**
	 * Finds options that are not named by a constant of `Options`, so that the uninstall does not
	 * know them. Options of WordPress are written out and do not start with our prefix.
	 *
	 * @param string $source PHP source.
	 * @return string[] Function and line.
	 */
	public static function unnamed_options( string $source ): array {
		$found = array();
		foreach ( self::calls( $source ) as $call ) {
			if ( 1 !== preg_match( '/^(add|update|delete|get|set)_(network_|site_|blog_)?(option|transient)$/', $call['name'] ) ) {
				continue;
			}
			// The name follows the ID of the network or the site where there is one.
			$place = preg_match( '/_(network|blog)_/', $call['name'] );
			$name  = $call['arguments'][ $place ] ?? array();
			$text  = implode( '', array_map( static fn ( PhpToken $token ): string => $token->text, $name ) );
			$ours  = 1 === preg_match( '/^Options::[A-Z_]+(\.\$\w+)?$/', $text );
			$wp    = 1 === preg_match( '/^([\'"])(?!intrapress)\w+\1$/', $text );
			// Removing the options of a list cannot leave one behind that the list does not have.
			$loops = 'delete_option' === $call['name'] && in_array( $text, array( '$name' ), true );
			if ( ! $ours && ! $wp && ! $loops ) {
				$found[] = $call['name'] . ', line ' . $call['line'];
			}
		}

		return $found;
	}

	/**
	 * Finds conditions added to the `WHERE` of a statement others change as well. Only as a join with `DB::limit()` do they hold beside an `OR`.
	 *
	 * @param string $source PHP source.
	 * @return string[]
	 */
	public static function loose_conditions( string $source ): array {
		$found = array();
		foreach ( self::tokens( $source ) as $token ) {
			$text = $token->is( T_CONSTANT_ENCAPSED_STRING ) ? substr( $token->text, 1, -1 ) : '';
			if ( 1 === preg_match( '/^(\w+_)?where(_\w+)?$|^posts_search$|^get_(meta|date)_sql$/', $text ) || ( $token->is( T_STRING ) && 'query_where' === $token->text ) ) {
				$found[] = trim( $token->text, '\'"' ) . ', line ' . $token->line;
			}
		}

		return $found;
	}

	/**
	 * Returns the editors a source uses.
	 *
	 * @param string $source PHP source.
	 * @return array<string, string> Name in the source to the name of the class.
	 */
	public static function editors( string $source ): array {
		preg_match_all( '/^use (IntraPress\\\\\w+\\\\Editor)(?: as (\w+))?;/m', $source, $uses, PREG_SET_ORDER );
		$editors = array();
		foreach ( array_keys( self::EDITORS ) as $class ) {
			$editors[ "\\$class" ] = $class;
		}
		foreach ( $uses as $use ) {
			$editors[ $use[2] ?? 'Editor' ] = $use[1];
		}
		// A class of the same namespace needs no `use`.
		if ( ! isset( $editors['Editor'] ) && 1 === preg_match( '/^namespace (IntraPress\\\\\w+);/m', $source, $namespace ) && isset( self::EDITORS[ "$namespace[1]\\Editor" ] ) ) {
			$editors['Editor'] = "$namespace[1]\\Editor";
		}

		// Others have an editor as well.
		return array_intersect( $editors, array_keys( self::EDITORS ) );
	}

	/**
	 * Finds changes of assignments, roles, audiences and senders that do not hand on the question whether whoever is logged in has the right. The editor asks it
	 * for the old and the new state while nobody else can change them; a check before that is about a state that can be another one by then.
	 *
	 * It does not see whether the question that is handed on is the right one, nor a class in braces after `use`.
	 *
	 * @param string $source PHP source.
	 * @return string[]
	 */
	public static function changes_without_right( string $source ): array {
		$found = array();
		foreach ( self::editors( $source ) as $name => $editor ) {
			foreach ( self::calls( $source, $name ) as $call ) {
				$at       = self::EDITORS[ $editor ][ $call['name'] ] ?? null;
				$question = null === $at ? array() : $call['arguments'][ $at ] ?? array();
				if ( array() === $question || 'null' === strtolower( $question[0]->text ) ) {
					$found[] = "$name::{$call['name']}, line {$call['line']}";
				}
			}
		}

		return $found;
	}

	/**
	 * Finds the hooks a source fires.
	 *
	 * @param string $source PHP source.
	 * @return array<int, array{name: ?string, line: int, problem: string}> The name is null if it is not written out.
	 */
	public static function hooks( string $source ): array {
		$hooks = array();
		foreach ( self::calls( $source ) as $call ) {
			if ( ! in_array( $call['name'], self::FIRING, true ) ) {
				continue;
			}
			$first = $call['arguments'][0] ?? array();
			$name  = 1 === count( $first ) && $first[0]->is( T_CONSTANT_ENCAPSED_STRING ) ? substr( $first[0]->text, 1, -1 ) : null;

			$hooks[] = array(
				'name'    => $name,
				'line'    => $call['line'],
				'problem' => self::hook_problem( $name, self::comment_before( $source, $call['position'] ), count( $call['arguments'] ) - 1 ),
			);
		}

		return $hooks;
	}

	/**
	 * Returns the docblock above the statement at a position.
	 *
	 * @param string $source   PHP source.
	 * @param int    $position Position in the statement.
	 * @return string Empty if there is none.
	 */
	private static function comment_before( string $source, int $position ): string {
		$comment = '';
		foreach ( PhpToken::tokenize( $source ) as $token ) {
			if ( $token->pos >= $position ) {
				break;
			}
			if ( $token->is( T_DOC_COMMENT ) ) {
				$comment = $token->text;
			} elseif ( in_array( $token->text, array( ';', '{', '}' ), true ) ) {
				$comment = '';
			}
		}

		return $comment;
	}

	/**
	 * Says what is wrong with a fired hook.
	 *
	 * @param ?string $name      Name, or null if it is not written out.
	 * @param string  $comment   Docblock above the statement.
	 * @param int     $arguments Number of values handed to the callbacks.
	 * @return string Empty if all is well.
	 */
	private static function hook_problem( ?string $name, string $comment, int $arguments ): string {
		if ( null === $name ) {
			return 'the name is not written out';
		}
		if ( ! str_starts_with( $name, 'intrapress_' ) ) {
			return 1 === preg_match( '/This (action|filter) is documented in wp-/', $comment ) ? '' : 'not ours, and no note where WordPress documents it';
		}
		if ( 1 !== preg_match( '/@since\s+\d+\.\d+\.\d+/', $comment ) ) {
			return 'no @since';
		}
		$described = preg_match_all( '/^\s*\*\s*@param\s/m', $comment );

		return $described === $arguments ? '' : "$described @param for $arguments values";
	}

	/**
	 * Finds classes, functions, methods, properties, constants and cases of enums that do not say since when they exist.
	 *
	 * @param string $source PHP source.
	 * @return string[] Kind, name and line.
	 */
	public static function without_since( string $source ): array {
		$found   = array();
		$comment = '';
		$braces  = 0;
		$parens  = 0;
		// A `case` in a function belongs to a switch and stands deeper.
		$tokens = array_values( array_filter( PhpToken::tokenize( $source ), static fn ( PhpToken $token ): bool => ! $token->is( array( T_WHITESPACE, T_COMMENT ) ) ) );
		foreach ( $tokens as $index => $token ) {
			$next = $tokens[ $index + 1 ] ?? null;
			$name = null;
			if ( $token->is( T_DOC_COMMENT ) ) {
				$comment = $token->text;
				continue;
			}

			if ( $token->is( array( T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ) ) && null !== $next && $next->is( T_STRING ) ) {
				$name = $next->text;
			} elseif ( $braces <= 1 && $token->is( array( T_FUNCTION, T_CONST, T_CASE ) ) && null !== $next && ! in_array( $next->text, array( '(', '&' ), true ) ) {
				$name = $next->text;
			} elseif ( 1 === $braces && 0 === $parens && $token->is( T_VARIABLE ) ) {
				$name = $token->text;
			}
			if ( null !== $name && 1 !== preg_match( '/@since\s+\d+\.\d+\.\d+/', $comment ) ) {
				$found[] = "$name, line {$token->line}";
			}

			// A statement ends the reach of a docblock.
			if ( null !== $name || in_array( $token->text, array( ';', '{', '}' ), true ) ) {
				$comment = '';
			}
			$braces += in_array( $token->text, array( '{', '{$', '${' ), true ) ? 1 : ( '}' === $token->text ? -1 : 0 );
			$parens += '(' === $token->text ? 1 : ( ')' === $token->text ? -1 : 0 );
		}

		return $found;
	}

	/**
	 * Finds the functions and classes a source of WordPress marks with `@access private`. They are for WordPress alone and may change with any version. Not seen: a private method of a class that is not marked itself.
	 *
	 * @param string $source PHP source.
	 * @return string[] Names in lower case.
	 */
	public static function private_names( string $source ): array {
		if ( ! str_contains( $source, '@access' ) ) {
			return array();
		}
		$names      = array();
		$tokens     = PhpToken::tokenize( $source );
		$is_private = false;
		$attribute  = 0;
		$depth      = 0;
		// Depth of the class the place is in, or null, and whether its brace is still to come.
		$in_class = null;
		$is_head  = false;
		foreach ( $tokens as $index => $token ) {
			if ( $attribute > 0 || $token->is( T_ATTRIBUTE ) ) {
				// Stands between the comment and what it is about.
				$attribute += $token->is( T_ATTRIBUTE ) || '[' === $token->text ? 1 : 0;
				$attribute -= ']' === $token->text ? 1 : 0;
				continue;
			}
			if ( $token->is( T_DOC_COMMENT ) ) {
				$is_private = 1 === preg_match( '/@access\s+private\b/', $token->text );
				continue;
			}
			if ( $token->isIgnorable() || $token->is( array( T_FINAL, T_ABSTRACT, T_READONLY ) ) ) {
				continue;
			}
			if ( in_array( $token->text, array( '{', '{$', '${' ), true ) ) {
				++$depth;
				if ( $is_head ) {
					$in_class = $depth;
					$is_head  = false;
				}
			} elseif ( '}' === $token->text ) {
				$in_class = $in_class === $depth ? null : $in_class;
				--$depth;
			} elseif ( null === $in_class && $token->is( array( T_FUNCTION, T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM ) ) ) {
				$name    = current( array_filter( array_slice( $tokens, $index + 1, 4 ), static fn ( PhpToken $next ): bool => ! $next->isIgnorable() && '&' !== $next->text ) );
				$is_name = false !== $name && $name->is( T_STRING );
				$is_head = $is_head || ( $is_name && ! $token->is( T_FUNCTION ) );
				if ( $is_private && $is_name ) {
					$names[] = strtolower( $name->text );
				}
			}
			$is_private = false;
		}

		return $names;
	}

	/**
	 * Finds where a source uses functions and classes, also with their name as a text, as for a callback.
	 *
	 * @param string              $source PHP source.
	 * @param array<string, true> $names  Names in lower case, as keys.
	 * @return string[] Name and line.
	 */
	public static function uses_of( string $source, array $names ): array {
		$found  = array();
		$tokens = self::tokens( $source );
		foreach ( $tokens as $index => $token ) {
			$is_text = $token->is( T_CONSTANT_ENCAPSED_STRING );
			if ( ! $is_text && ! $token->is( array( T_STRING, T_NAME_FULLY_QUALIFIED ) ) ) {
				continue;
			}
			// A method, a property or a constant may have the same name.
			$before = $tokens[ $index - 1 ] ?? null;
			if ( null !== $before && $before->is( array( T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_CONST ) ) ) {
				continue;
			}
			$name = strtolower( ltrim( $is_text ? (string) strtok( self::text_of( $token->text ), ':' ) : $token->text, '\\' ) );
			if ( isset( $names[ $name ] ) ) {
				$found[] = "$name, line {$token->line}";
			}
		}

		return $found;
	}
}
