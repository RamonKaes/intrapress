<?php
/**
 * Changes something while a request waits for its turn.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use RuntimeException;

/**
 * Lets somebody else come first: their change is done at the moment at which a request gets the lock of the organization. So the test sees whether the request
 * goes by what it has read before. `Parallel` does the same with real processes, but cannot say when each of them is where.
 */
final class Meanwhile {

	/**
	 * Runs a request, and a change right before it has the lock.
	 *
	 * @template T
	 *
	 * @param callable(): mixed $change  What somebody else does.
	 * @param callable(): T     $request Request that has to wait.
	 * @return T What the request returns.
	 * @throws RuntimeException If the request does not take the lock.
	 */
	public static function change( callable $change, callable $request ): mixed {
		$is_done   = false;
		$meanwhile = static function ( string $query ) use ( &$is_done, $change ): string {
			if ( ! $is_done && str_contains( $query, 'intrapress_organization.lock' ) && 1 === preg_match( '/^\s*(INSERT|REPLACE|UPDATE)/i', $query ) ) {
				$is_done = true;
				$change();
			}

			return $query;
		};
		add_filter( 'query', $meanwhile );
		$answer = $request();
		remove_filter( 'query', $meanwhile );
		if ( ! $is_done ) {
			throw new RuntimeException( 'The request took no lock.' );
		}

		return $answer;
	}
}
