<?php
/**
 * What the lists of roles have in common.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the roles in the areas of whoever is logged in, each area completely.
 *
 * @since 0.1.0
 */
abstract class Roles_List_Table extends People_List_Table {

	/**
	 * Areas in which the user may see roles.
	 *
	 * @since 0.1.0
	 *
	 * @var list<Scope>|WP_Error
	 */
	protected readonly array|WP_Error $areas;

	/**
	 * What the filters offer.
	 *
	 * @since 0.1.0
	 *
	 * @var Own_Areas|WP_Error
	 */
	private readonly Own_Areas|WP_Error $choice;

	/**
	 * Sets up the list.
	 *
	 * @since 0.1.0
	 *
	 * @param string $singular Name of a row in the address of the bulk actions.
	 * @param string $plural   Name of the rows, also the class of the table.
	 */
	public function __construct( string $singular, string $plural ) {
		parent::__construct(
			array(
				'singular' => $singular,
				'plural'   => $plural,
			)
		);
		$this->areas  = Access::areas( get_current_user_id(), Module::Grants, Right::Read );
		$this->choice = $this->areas instanceof WP_Error ? $this->areas : Own_Areas::of( $this->areas );
		$this->ask(
			array(
				'department' => 1,
				'location'   => 1,
			)
		);
		$this->ask_for_text( 'role', array_keys( $this->roles() ) );
	}

	/**
	 * Returns the roles that can be in the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, Role> By key.
	 */
	abstract protected function roles(): array;

	/**
	 * Returns the areas of the list if it does not have everything outside of the protected areas.
	 *
	 * @since 0.1.0
	 *
	 * @return list<Scope>
	 */
	private function limited_to(): array {
		return $this->areas instanceof WP_Error || in_array( Scope::organization()->type, array_column( $this->areas, 'type' ), true ) ? array() : $this->areas;
	}

	/**
	 * Tells whether the list has everybody.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	protected function has_everybody(): bool {
		return ! $this->areas instanceof WP_Error && array() === $this->limited_to();
	}

	/**
	 * Says which areas the list has if it does not have everything.
	 *
	 * @since 0.1.0
	 */
	public function say_areas(): void {
		People_Page::say_areas(
			$this->limited_to(),
			/* translators: %s: area, such as "Sales, All locations". */
			__( 'You see the roles in your area: %s. People can have other roles elsewhere.', 'intrapress' ),
			__( 'You see the roles in your areas. People can have other roles elsewhere.', 'intrapress' )
		);
	}

	/**
	 * Returns the filters above the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, array{string, string}>
	 */
	protected function filters(): array {
		$own     = $this->choice instanceof Own_Areas ? $this->choice : null;
		$options = '';
		foreach ( $this->roles() as $key => $role ) {
			$options .= Choices::option( $key, $role->label(), $this->asked_text( 'role' ) );
		}

		return array(
			'department' => array(
				__( 'Filter by department', 'intrapress' ),
				Choices::option( '', __( 'Any department', 'intrapress' ), null ) . Choices::departments( $this->asked_id( 'department' ), true, null === $own ? array() : $own->departments ),
			),
			'location'   => array(
				__( 'Filter by location', 'intrapress' ),
				Choices::option( '', __( 'Any location', 'intrapress' ), null ) . Choices::locations( $this->asked_id( 'location' ), true, null === $own ? array() : $own->locations ),
			),
			'role'       => array(
				__( 'Filter by role', 'intrapress' ),
				Choices::option( '', __( 'All roles', 'intrapress' ), null ) . $options,
			),
		);
	}

	/**
	 * Says of whom the list is.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the person.
	 * @return string
	 */
	protected function of_person( string $name ): string {
		/* translators: %s: name of a person. */
		return sprintf( __( 'Roles of: %s', 'intrapress' ), $name );
	}

	/**
	 * Returns the text of the link that ends all filters.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	protected function show_all_text(): string {
		return __( 'Show all roles', 'intrapress' );
	}

	/**
	 * Says that nothing was found.
	 *
	 * @since 0.1.0
	 */
	public function no_items(): void {
		echo esc_html( '' === $this->error() ? __( 'No roles found.', 'intrapress' ) : $this->error() );
	}

	/**
	 * Returns the roles that can be granted in an area that is not protected. The list has no other ones.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, Role> By key.
	 */
	protected static function grantable(): array {
		return array_filter( Roles::all(), static fn ( Role $role ): bool => array() !== array_filter( $role->scopes, static fn ( Scope_Type $type ): bool => ! $type->is_protected() ) );
	}
}
