<?php
/**
 * People with roles in the intranet for tests.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Permissions\Editor;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use RuntimeException;
use WP_Error;
use WP_UnitTest_Factory;

/**
 * Grants roles the way the plugin does.
 */
final class Grants {

	/**
	 * Grants a role and stops the test if it is refused.
	 *
	 * @param int        $user_id   ID of the person.
	 * @param string     $role      Key of the role.
	 * @param Scope|null $scope     Area, or null for the whole organization.
	 * @param string     $first_day First day.
	 * @param string     $last_day  Last day, or empty for open.
	 * @return Grant
	 * @throws RuntimeException If it is refused.
	 */
	public static function add( int $user_id, string $role = Roles::ADMINISTRATOR, ?Scope $scope = null, string $first_day = '2020-01-01', string $last_day = '' ): Grant {
		$added = Editor::add( $user_id, $role, $scope ?? Scope::organization(), $first_day, $last_day );
		if ( $added instanceof WP_Error ) {
			throw new RuntimeException( $added->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read by developers only.
		}

		return $added;
	}

	/**
	 * Adds a person with a role in the intranet, who is a subscriber in WordPress.
	 *
	 * @param string               $role  Key of the role, or empty for none.
	 * @param Scope|null           $scope Area, or null for the whole organization.
	 * @param array<string, mixed> $user  Values of the account.
	 * @return int ID.
	 */
	public static function person( string $role = '', ?Scope $scope = null, array $user = array() ): int {
		$user_id = ( new WP_UnitTest_Factory() )->user->create( $user + array( 'role' => 'subscriber' ) );
		if ( '' !== $role ) {
			self::add( $user_id, $role, $scope );
		}

		return $user_id;
	}

	/**
	 * Adds somebody who is administrator of WordPress and of the intranet.
	 *
	 * @param array<string, mixed> $user Values of the account.
	 * @return int ID.
	 */
	public static function administrator( array $user = array() ): int {
		return self::person( Roles::ADMINISTRATOR, null, $user + array( 'role' => 'administrator' ) );
	}
}
