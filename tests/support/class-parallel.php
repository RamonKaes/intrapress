<?php
/**
 * Runs requests at the same time.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Editor as Audience_Editor;
use IntraPress\Capabilities;
use IntraPress\Database\Lock;
use IntraPress\Info_Pages\Creation;
use IntraPress\Permissions\Editor;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_REST_Request;

/**
 * Starts several PHP processes, each with its own WordPress and its own connection to the database, and lets all of
 * them begin at the same moment.
 *
 * Before each statement that changes something, a process waits for a moment. So whoever checks and writes without a lock is
 * overtaken nearly always, and not only once in a thousand runs.
 *
 * The processes see only what is committed, and nothing they do is rolled back: a test has to remove it.
 */
final class Parallel {

	/**
	 * Option that `count_up()` counts in.
	 */
	public const COUNTER = 'intrapress_test_counter';

	/**
	 * What stands before the answer of a process.
	 */
	private const MARK = 'ANSWER ';

	/**
	 * Runs functions at the same time.
	 *
	 * @param array<int, array{0: callable-string|array{string, string}, 1: mixed[], 2?: int}> $calls Functions with their arguments,
	 *                                                                                            and the milliseconds to wait before
	 *                                                                                            each change, 30 if there are none.
	 * @return string[] Answer of each: `ok`, the code of an error, or the text with which it ended.
	 */
	public static function run( array $calls ): array {
		$processes = array();
		$pipes     = array();
		foreach ( $calls as $key => $call ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Another process is the point.
			$processes[ $key ] = proc_open(
				array( PHP_BINARY, __DIR__ . '/parallel-process.php', is_multisite() ? '1' : '0', (string) wp_json_encode( $call ) ),
				array( array( 'pipe', 'r' ), array( 'pipe', 'w' ), array( 'redirect', 1 ) ),
				$pipes[ $key ]
			);
		}
		foreach ( $pipes as $pipe ) {
			do {
				$line = fgets( $pipe[1] );
			} while ( false !== $line && "ready\n" !== $line );
		}
		foreach ( $pipes as $pipe ) {
			fwrite( $pipe[0], "go\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A pipe.
		}
		$answers = array();
		foreach ( $pipes as $key => $pipe ) {
			$output = (string) stream_get_contents( $pipe[1] );
			$at     = strrpos( $output, self::MARK );
			// What WordPress says when it ends a request stands there without the mark.
			$answers[ $key ] = false === $at ? trim( $output ) : trim( substr( $output, $at + strlen( self::MARK ) ) );
			array_map( 'fclose', $pipe );
			proc_close( $processes[ $key ] );
		}

		return $answers;
	}

	/**
	 * Does the work of one process, after WordPress is loaded there.
	 *
	 * @param string $json Function with its arguments.
	 */
	public static function work( string $json ): void {
		$call                         = json_decode( $json, true );
		list( $callback, $arguments ) = $call;
		$wait                         = 1000 * ( $call[2] ?? 30 );
		add_filter(
			'query',
			static function ( string $query ) use ( $wait ): string {
				if ( 1 === preg_match( '/^\s*(INSERT INTO|UPDATE|DELETE FROM)\s+`?\w*(intrapress_assignments|intrapress_grants|term_taxonomy|term_relationships|posts|users|usermeta)\b/i', $query ) ) {
					usleep( $wait );
				}

				return $query;
			}
		);
		echo "ready\n";
		fgets( STDIN );
		$result = $callback( ...$arguments );
		$answer = match ( true ) {
			$result instanceof WP_Error => $result->get_error_code(),
			false === $result, null === $result => 'refused',
			default => 'ok',
		};
		echo self::MARK . $answer . "\n"; // phpcs:ignore WordPress.Security.EscapeOutput -- For the test.
	}

	/**
	 * Asks the REST API as an administrator.
	 *
	 * @param string               $method Method.
	 * @param string               $route  Route.
	 * @param array<string, mixed> $body   Parameters.
	 * @return mixed Data, or the error.
	 */
	public static function request( string $method, string $route, array $body ): mixed {
		wp_set_current_user( 1 );
		$request = new WP_REST_Request( $method, $route );
		$request->set_body_params( $body );
		$response = rest_do_request( $request );

		return $response->as_error() ?? $response->get_data();
	}

	/**
	 * Grants a role, in a department or in the whole organization.
	 *
	 * @param int    $user_id       ID of the person.
	 * @param string $role          Key of the role.
	 * @param int    $department_id ID of the department, or 0.
	 * @return mixed Grant, or the error.
	 */
	public static function grant( int $user_id, string $role, int $department_id = 0 ): mixed {
		return Editor::add( $user_id, $role, $department_id > 0 ? Scope::department( $department_id ) : Scope::organization(), '2020-01-01' );
	}

	/**
	 * Chooses the audience of a content.
	 *
	 * @param int      $post_id ID of the content, of the type `Notices::TYPE`.
	 * @param string[] $keys    Keys of the rules.
	 * @param int      $user_id ID of whoever does it and needs the right, or 0 for the system.
	 * @return mixed Rules, or the error.
	 */
	public static function choose_audience( int $post_id, array $keys, int $user_id = 0 ): mixed {
		Notices::register();
		wp_set_current_user( $user_id );

		return Audience_Editor::set( $post_id, Audiences::rules( $keys ), $user_id > 0 ? Capabilities::may_change_audience( $post_id ) : null );
	}

	/**
	 * Chooses the sender of a content.
	 *
	 * @param int    $post_id ID of the content, of the type `Notices::TYPE`.
	 * @param string $key     Key of the sender.
	 * @param int    $user_id ID of whoever does it and needs the right, or 0 for the system.
	 * @return mixed Sender, or the error.
	 */
	public static function choose_sender( int $post_id, string $key, int $user_id = 0 ): mixed {
		Notices::register();
		wp_set_current_user( $user_id );

		return Audience_Editor::send_as( $post_id, Senders::from_key( $key ), $user_id > 0 ? Capabilities::may_send_as( $post_id ) : null );
	}

	/**
	 * Puts a content below another one.
	 *
	 * @param int  $post_id ID of the content, of the type `Notices::TYPE`.
	 * @param int  $above   ID of the other one.
	 * @param bool $by_rest Whether an administrator does it in the REST API, or a task in the background.
	 * @return mixed What comes back.
	 */
	public static function move( int $post_id, int $above, bool $by_rest ): mixed {
		Notices::register( true );

		return $by_rest ? self::request( 'POST', "/wp/v2/notices/$post_id", array( 'parent' => $above ) ) : wp_update_post( array( 'ID' => $post_id, 'post_parent' => $above ), true ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
	}

	/**
	 * Adds a content below another one, as an import does.
	 *
	 * @param int $above   ID of the other one.
	 * @param int $user_id Who runs the import.
	 * @return mixed ID of the new one.
	 */
	public static function import( int $above, int $user_id ): mixed {
		define( 'WP_IMPORTING', true );
		Notices::register( true );
		wp_set_current_user( $user_id );

		return wp_insert_post( array( 'post_type' => Notices::TYPE, 'post_title' => 'Imported', 'post_parent' => $above ), true ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
	}

	/**
	 * Makes the first pages of the organization, as somebody does who has the form without any page in it.
	 *
	 * @param string[] $keys Keys of the suggestions.
	 * @return mixed What comes back, or the error.
	 */
	public static function create_pages( array $keys ): mixed {
		wp_set_current_user( 1 );
		$creation = Creation::run( Scope::organization(), $keys, array() );

		return $creation->error ?? $creation;
	}

	/**
	 * Adds one to a number while it has the lock, in two steps that others could get between.
	 *
	 * @return bool Whether it got the lock.
	 */
	public static function count_up(): bool {
		global $wpdb;
		if ( ! Lock::take() ) {
			return false;
		}
		$number = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, self::COUNTER ) );
		usleep( 20000 );
		$wpdb->update( $wpdb->options, array( 'option_value' => (string) ( $number + 1 ) ), array( 'option_name' => self::COUNTER ) );
		Lock::release();

		return true;
	}
}
