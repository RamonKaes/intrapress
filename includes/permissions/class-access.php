<?php
/**
 * Core of the permissions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Assignments\Assignments;
use IntraPress\Database\Lookup;
use IntraPress\Database\Term_Map;
use IntraPress\Organization\Inheritance;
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
		$time  = $time ?? time();
		$found = self::by_position( $user_id, $time );
		if ( $found instanceof WP_Error ) {
			return $found;
		}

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
		foreach ( $found as $permission ) {
			if ( null !== $permission->role->name ) {
				$found[] = $permission->in( $permission->role->name );
			}
		}

		return $found;
	}

	/**
	 * Returns the permissions that come with the positions of a person, as far as somebody has confirmed them.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @param int $time    Unix time.
	 * @return list<Permission>|WP_Error
	 */
	private static function by_position( int $user_id, int $time ): array|WP_Error {
		$assignments = Assignments::current( $user_id, $time );
		if ( $assignments instanceof WP_Error ) {
			return $assignments;
		}
		$found = array();
		foreach ( $assignments as $assignment ) {
			$role = Role_By_Position::of( $assignment );
			if ( $role instanceof WP_Error ) {
				return $role;
			}
			$grant = $role?->confirmed();
			if ( null !== $role && null !== $grant && $grant->holds_at( $time ) ) {
				$found[] = new Permission( $role->role, $role->scope, Source::Position, $grant, $assignment );
			}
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

		$found        = array();
		$is_tree_read = true;
		foreach ( $all as $permission ) {
			if ( ! self::allows( $permission, $module, $right ) ) {
				continue;
			}
			$path = self::path( $permission->scope, $targets );
			if ( is_array( $path ) ) {
				$found[] = $permission->with_path( $path );
			}
			$is_tree_read = $is_tree_read && false !== $path;
		}

		// Without the tree nobody knows whether something comes from above. What holds without it holds.
		return array() === $found && ! $is_tree_read ? Inheritance::unreadable() : $found;
	}

	/**
	 * Tells whether a permission gives a right, wherever it holds. In a module that is switched off nobody has any.
	 *
	 * @since 0.1.0
	 *
	 * @param Permission $permission Permission.
	 * @param Module     $module     Module.
	 * @param Right      $right      Right.
	 * @return bool
	 */
	private static function allows( Permission $permission, Module $module, Right $right ): bool {
		return $module->is_on() && $permission->role->allows( $module, $right, $permission->scope );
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
	 * Returns the permissions that give somebody a right now, wherever that is, for a query that has to find what they may see or do. What belongs to them
	 * as a person is not among them.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id ID of the person.
	 * @param Module $module  Module.
	 * @param Right  $right   Right.
	 * @return list<Permission>|WP_Error
	 */
	public static function with_right( int $user_id, Module $module, Right $right ): array|WP_Error {
		$all = self::permissions( $user_id );

		return $all instanceof WP_Error ? $all : array_values( array_filter( $all, static fn ( Permission $permission ): bool => self::allows( $permission, $module, $right ) && Scope_Type::Person !== $permission->scope->type ) );
	}

	/**
	 * Returns the areas in which somebody has a right now.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id ID of the person.
	 * @param Module $module  Module.
	 * @param Right  $right   Right.
	 * @return list<Scope>|WP_Error
	 */
	public static function areas( int $user_id, Module $module, Right $right ): array|WP_Error {
		$found = self::with_right( $user_id, $module, $right );

		return $found instanceof WP_Error ? $found : array_column( $found, 'scope' );
	}

	/**
	 * Returns every right somebody has in a module now, each with its areas. It is one question for all of them.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id ID of the person.
	 * @param Module $module  Module.
	 * @return array<string, list<Scope>>|WP_Error Value of the `Right` to the areas. What belongs to them as a person is not among them.
	 */
	public static function rights( int $user_id, Module $module ): array|WP_Error {
		$all = self::permissions( $user_id );
		if ( $all instanceof WP_Error ) {
			return $all;
		}
		$found = array();
		foreach ( $all as $permission ) {
			foreach ( Scope_Type::Person === $permission->scope->type ? array() : Right::cases() as $right ) {
				if ( self::allows( $permission, $module, $right ) ) {
					$found[ $right->value ][] = $permission->scope;
				}
			}
		}

		return $found;
	}

	/**
	 * Tells whether one of some areas reaches a target, also from a department above it.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $areas  Areas.
	 * @param Scope   $target Target.
	 * @return bool|null Null if the tree of the departments could not be read. That is no yes.
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	public static function reach( array $areas, Scope $target ): ?bool {
		$paths = array_map( static fn ( Scope $area ): array|false|null => self::path( $area, array( $target ) ), $areas );

		return array() !== array_filter( $paths, 'is_array' ) ? true : ( in_array( false, $paths, true ) ? null : false );
	}

	/**
	 * Tells whether somebody may see a role somebody has: in the area it is for, or because it is their own.
	 *
	 * Unlike with an assignment the right for the person is not enough. It would tell of a role in a protected area, or in one this version does not know.
	 *
	 * @since 0.1.0
	 *
	 * @param int   $user_id ID of whoever wants to see it.
	 * @param Grant $grant   Grant, also one that describes a role by position.
	 * @return bool
	 */
	public static function may_read( int $user_id, Grant $grant ): bool {
		$target = $user_id === $grant->user_id ? Scope::person( $user_id ) : $grant->scope;

		return null !== $target && self::may( $user_id, Module::Grants, Right::Read, array( $target ) );
	}

	/**
	 * Tells whether somebody may give a role to somebody else, or give it for more days.
	 *
	 * One permission has to be enough for all of it: the role, the area and the time. Nobody gives themselves anything.
	 *
	 * @since 0.1.0
	 *
	 * @param int   $user_id ID of whoever wants to give it.
	 * @param Grant $grant   Grant as it will be, also one that describes a role by position.
	 * @return bool
	 */
	public static function may_give( int $user_id, Grant $grant ): bool {
		return $user_id !== $grant->user_id && array() !== array_filter( self::granting( $user_id, Right::Edit, $grant ), static fn ( Permission $permission ): bool => $permission->outlasts( $grant ) );
	}

	/**
	 * Tells whether somebody may take a role away. For how long it was given and by whom does not matter, and they may give up their own.
	 *
	 * @since 0.1.0
	 *
	 * @param int   $user_id ID of whoever wants to take it away.
	 * @param Grant $grant   Grant as it is, also one that describes a role by position.
	 * @return bool
	 */
	public static function may_withdraw( int $user_id, Grant $grant ): bool {
		return array() !== self::granting( $user_id, Right::Delete, $grant );
	}

	/**
	 * Returns the permissions that let somebody decide about a role in an area.
	 *
	 * @since 0.1.0
	 *
	 * @param int   $user_id ID of the person.
	 * @param Right $right   Right to give or to take away.
	 * @param Grant $grant   Grant.
	 * @return list<Permission> None as well if the database did not answer.
	 */
	private static function granting( int $user_id, Right $right, Grant $grant ): array {
		$reasons = null === $grant->scope ? array() : self::reasons( $user_id, Module::Grants, $right, array( $grant->scope ) );

		return $reasons instanceof WP_Error ? array() : array_values( array_filter( $reasons, static fn ( Permission $permission ): bool => in_array( $grant->role, $permission->role->grants, true ) ) );
	}

	/**
	 * Says so if the rights of a person cannot be read, for whoever has to give a reason for a refusal.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return WP_Error|null Null if the database answers.
	 */
	public static function unreadable( int $user_id ): ?WP_Error {
		$all = self::permissions( $user_id );

		return $all instanceof WP_Error ? $all : ( null === Inheritance::above( 0 ) ? Inheritance::unreadable() : null );
	}

	/**
	 * Makes the next question read everything again on which rights depend. A change that waited for the lock asks this way: what WordPress has read
	 * before can be out of date.
	 *
	 * @since 0.1.0
	 */
	public static function forget(): void {
		Grants::forget();
		Assignments::forget();
		Term_Map::forget();
	}

	/**
	 * Returns the way from an area to the first target it reaches.
	 *
	 * What a department hands down to its sub-departments has its place here: a target in a department is then also one in the departments
	 * above it, as far as their inheritance goes.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope   $scope   Area of a permission.
	 * @param Scope[] $targets Targets.
	 * @return list<int>|false|null IDs of the departments on the way down, empty if the area reaches the target by itself. Null if it reaches
	 *                              none, and false if the tree could not be read.
	 *
	 * @phpstan-param list<Scope> $targets
	 */
	private static function path( Scope $scope, array $targets ): array|false|null {
		foreach ( $targets as $target ) {
			if ( $scope->covers( $target ) ) {
				return array();
			}
		}
		foreach ( $scope->is_in_department() ? $targets : array() as $target ) {
			if ( ! $target->is_in_department() ) {
				continue;
			}
			$above = Inheritance::above( $target->id );
			if ( null === $above ) {
				return false;
			}
			foreach ( $above as $index => $department_id ) {
				if ( $scope->covers( $target->in_department( $department_id ) ) ) {
					return array( ...array_reverse( array_slice( $above, 0, $index + 1 ) ), $target->id );
				}
			}
		}

		return null;
	}
}
