<?php
/**
 * Roles in the intranet.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Defines the roles that come with the plugin. This is the only place that knows what a role may do.
 *
 * They are no roles of WordPress: those hold for the whole site and always, without an area and without days. See
 * docs/permissions.md.
 *
 * @since 0.1.0
 */
final class Roles {

	/**
	 * Role of whoever may do everything outside of the protected areas.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ADMINISTRATOR = 'administrator';

	/**
	 * Role everybody has for what belongs to themselves. It cannot be granted.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const EMPLOYEE = 'employee';

	/**
	 * The roles, once somebody has asked for one. Rights are asked for many times in a request.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, Role>|null
	 */
	private static ?array $roles = null;

	/**
	 * Returns all roles.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, Role> Key of the role to the role.
	 */
	public static function all(): array {
		self::$roles ??= self::define();

		return self::$roles;
	}

	/**
	 * Defines the roles.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, Role>
	 */
	private static function define(): array {
		$write = array( Right::Create, Right::Edit, Right::Publish, Right::Delete );
		$read  = array( Right::Read );
		$give  = array( Right::Read, Right::Edit, Right::Delete );
		$lead  = array( ...$write, Right::Approve );
		$list  = array(
			new Role(
				'editor',
				array( Scope_Type::Organization, Scope_Type::Location, Scope_Type::Department, Scope_Type::Team, Scope_Type::Committee ),
				self::for_contents( $write )
			),
			new Role(
				'team_lead',
				array( Scope_Type::Department, Scope_Type::Team ),
				array( Module::Assignments->value => array( Right::Read, Right::Edit ) ) + self::for_contents( $write )
			),
			new Role(
				'head_of_department',
				array( Scope_Type::Department, Scope_Type::Team ),
				array(
					Module::Assignments->value => array( Right::Read, Right::Edit ),
					Module::Departments->value => array( Right::Read, Right::Edit ),
					Module::Grants->value      => $give,
				) + self::for_contents( $lead ),
				array( 'editor', 'team_lead' )
			),
			new Role(
				'head_of_location',
				array( Scope_Type::Location ),
				array(
					Module::Locations->value => array( Right::Read, Right::Edit ),
					Module::Grants->value    => $give,
				) + self::for_contents( $lead ),
				array( 'editor' )
			),
			new Role(
				'human_resources',
				array( Scope_Type::Organization ),
				array(
					Module::Assignments->value => array( Right::Read, Right::Edit, Right::Delete ),
					Module::Locations->value   => $read,
					Module::Departments->value => $read,
					Module::Positions->value   => $read,
				),
				// A right for contents in the whole organization would open what all others write.
				name: Scope::human_resources(),
				name_rights: self::for_contents( $lead )
			),
			new Role(
				'committee_chair',
				array( Scope_Type::Committee ),
				self::for_contents( $lead )
			),
			new Role(
				'auditor',
				array( Scope_Type::Organization ),
				array(
					Module::Audit_Log->value   => $read,
					// Without these the log would show IDs instead of names.
					Module::Locations->value   => $read,
					Module::Departments->value => $read,
					Module::Positions->value   => $read,
				)
			),
			new Role(
				self::EMPLOYEE,
				array(),
				array(
					Module::Assignments->value => $read,
					Module::Grants->value      => $read,
				)
			),
		);
		// Everything but what is only for committees and what cannot be granted.
		$open   = array_filter( $list, static fn ( Role $role ): bool => array() !== array_filter( $role->scopes, static fn ( Scope_Type $type ): bool => ! $type->is_protected() ) );
		$list[] = new Role(
			self::ADMINISTRATOR,
			array( Scope_Type::Organization ),
			array_fill_keys( array_column( Module::cases(), 'value' ), Right::cases() ),
			array( ...array_values( array_column( $open, 'key' ) ), self::ADMINISTRATOR )
		);

		return array_combine( array_column( $list, 'key' ), $list );
	}

	/**
	 * Returns the same rights for each module with contents. Whoever writes the news of an area writes its info pages as well.
	 *
	 * @since 0.1.0
	 *
	 * @param Right[] $rights Rights.
	 * @return array<string, list<Right>> Module to the rights.
	 *
	 * @phpstan-param list<Right> $rights
	 */
	private static function for_contents( array $rights ): array {
		return array_fill_keys( array_column( Module::with_contents(), 'value' ), $rights );
	}

	/**
	 * Returns a role.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key Key.
	 * @return Role|null Null if there is none, for example because a newer version had it.
	 */
	public static function get( string $key ): ?Role {
		return self::all()[ $key ] ?? null;
	}

	/**
	 * Returns the name of a role for people. The key stands for one that no longer exists.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key Key.
	 * @return string
	 */
	public static function label( string $key ): string {
		return match ( $key ) {
			'editor'             => _x( 'Editor', 'intranet role', 'intrapress' ),
			'team_lead'          => _x( 'Team Lead', 'intranet role', 'intrapress' ),
			'head_of_department' => _x( 'Head of Department', 'intranet role', 'intrapress' ),
			'head_of_location'   => _x( 'Head of Location', 'intranet role', 'intrapress' ),
			'human_resources'    => _x( 'Human Resources', 'intranet role', 'intrapress' ),
			'committee_chair'    => _x( 'Committee Chair', 'intranet role', 'intrapress' ),
			'auditor'            => _x( 'Auditor', 'intranet role', 'intrapress' ),
			self::ADMINISTRATOR  => _x( 'Intranet Administrator', 'intranet role', 'intrapress' ),
			self::EMPLOYEE       => _x( 'Employee', 'intranet role', 'intrapress' ),
			default              => $key,
		};
	}
}
