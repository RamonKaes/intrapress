<?php
/**
 * Core of the permissions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Database\Lookup;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Answers every question about rights: may this person do this, in this area, at this time, and why.
 *
 * Nothing is allowed without a permission, permissions add up, and there are no prohibitions. The rules stand in docs/permissions.md.
 * `Capabilities` hands the answers on to `current_user_can()`.
 *
 * If the database does not answer, there is a `WP_Error`. Whoever gets one has to refuse.
 *
 * @since 0.1.0
 */
final class Access {

	/**
	 * Returns all permissions a person has.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id ID of the person.
	 * @param int|null $time    Another time than now, as Unix time.
	 * @return list<Permission>|WP_Error
	 */
	public static function permissions( int $user_id, ?int $time = null ): array|WP_Error {
		if ( $user_id < 1 || ! Grants::exist() ) {
			return array();
		}
		// They are read first, so that the answer is no for a super admin as well if the database does not answer.
		$grants = Grants::of( $user_id );
		if ( $grants instanceof WP_Error ) {
			return $grants;
		}

		$found = array();
		$time  = $time ?? time();
		foreach ( $grants as $grant ) {
			$role = Roles::get( $grant->role );
			if ( null !== $role && null !== $grant->scope && $role->fits( $grant->scope ) && $grant->holds_at( $time ) ) {
				$found[] = new Permission( $role, $grant->scope, Source::Grant, $grant );
			}
		}
		if ( ! self::is_active( $user_id ) ) {
			// Without a role in WordPress nobody has rights here either, unless nobody could give any back. Who has left the site has none.
			return true === Administrators::is_last( $user_id ) && true === Lookup::has_person( $user_id ) ? array_values( array_filter( $found, static fn ( Permission $permission ): bool => Roles::ADMINISTRATOR === $permission->role->key ) ) : array();
		}

		$own = Roles::get( Roles::EMPLOYEE );
		if ( null !== $own ) {
			$found[] = new Permission( $own, Scope::person( $user_id ), Source::Own_Data );
		}
		$all = Roles::get( Roles::ADMINISTRATOR );
		if ( null !== $all && is_multisite() && is_super_admin( $user_id ) ) {
			$found[] = new Permission( $all, Scope::organization(), Source::Super_Admin );
		}

		return $found;
	}

	/**
	 * Tells whether somebody has an account that can be used on this site: one with a role in WordPress that lets them read.
	 *
	 * The account is looked for first. On a network `user_can()` answers for whoever is logged in if there is none.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return bool
	 */
	public static function is_active( int $user_id ): bool {
		return false !== get_userdata( $user_id ) && user_can( $user_id, 'read' );
	}

	/**
	 * Returns the permissions that allow something. None means no.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id ID of the person.
	 * @param Module   $module  Module.
	 * @param Right    $right   Right.
	 * @param Scope[]  $targets What it is about. If it can be described in several ways, one of them is enough, such as the place of an
	 *                          assignment and its person.
	 * @param int|null $time    Another time than now, as Unix time.
	 * @return list<Permission>|WP_Error
	 *
	 * @phpstan-param list<Scope> $targets
	 */
	public static function reasons( int $user_id, Module $module, Right $right, array $targets, ?int $time = null ): array|WP_Error {
		$all = self::permissions( $user_id, $time );
		if ( $all instanceof WP_Error ) {
			return $all;
		}

		return array_values( array_filter( $all, static fn ( Permission $permission ): bool => $permission->role->allows( $module, $right ) && self::reaches( $permission->scope, $targets ) ) );
	}

	/**
	 * Tells whether a person may do something. If the database does not answer, they may not.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id ID of the person.
	 * @param Module   $module  Module.
	 * @param Right    $right   Right.
	 * @param Scope[]  $targets What it is about, see `reasons()`.
	 * @param int|null $time    Another time than now, as Unix time.
	 * @return bool
	 *
	 * @phpstan-param list<Scope> $targets
	 */
	public static function may( int $user_id, Module $module, Right $right, array $targets, ?int $time = null ): bool {
		$reasons = self::reasons( $user_id, $module, $right, $targets, $time );

		return ! $reasons instanceof WP_Error && array() !== $reasons;
	}

	/**
	 * Tells whether an area reaches one of the targets.
	 *
	 * What a department hands down to its sub-departments has its place here: a target in a department is then also one in the departments
	 * above it, as far as their inheritance goes.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope   $scope   Area of a permission.
	 * @param Scope[] $targets Targets.
	 * @return bool
	 *
	 * @phpstan-param list<Scope> $targets
	 */
	private static function reaches( Scope $scope, array $targets ): bool {
		foreach ( $targets as $target ) {
			if ( $scope->covers( $target ) ) {
				return true;
			}
		}

		return false;
	}
}
