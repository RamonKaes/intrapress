<?php
/**
 * Forms of the granted roles.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Days;
use IntraPress\Assignments\Labels;
use IntraPress\Assignments\Status;
use IntraPress\Capabilities;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Editor;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Grants;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Permission;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Role;
use IntraPress\Permissions\Roles;
use IntraPress\Permissions\Rules;
use IntraPress\Permissions\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Shows and saves the forms to grant a role, to change its days and to withdraw it.
 *
 * They offer only what the user may grant. That is a help: whether they may is asked by the editor when it writes.
 *
 * @since 0.1.0
 */
final class Grant_Form {

	use Form_Rows;

	/**
	 * Name of the fields.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const NAME = 'intrapress_grant';

	/**
	 * Sets up a form.
	 *
	 * @since 0.1.0
	 *
	 * @param string       $does        What it does: `add`, `edit` or `withdraw`.
	 * @param Grant|null   $grant       Grant it is about, or null for a new one.
	 * @param int          $user_id     ID of the person, or 0 if they have to be entered.
	 * @param Permission[] $permissions What lets the user grant roles, for a new one.
	 *
	 * @phpstan-param list<Permission> $permissions
	 */
	private function __construct( private string $does, private ?Grant $grant, private int $user_id, private array $permissions = array() ) {
		$this->values = array(
			'person'     => '',
			'role'       => '',
			'department' => '',
			'location'   => '',
			'first_day'  => $grant->first_day ?? Days::today( Days::zone( 0 ) ),
			'last_day'   => (string) $grant?->last_day,
		);
	}

	/**
	 * Returns the form the address asks for, if the user may use it.
	 *
	 * @since 0.1.0
	 *
	 * @return self|null Null if it asks for the list.
	 */
	public static function from_request(): ?self {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Only compared and read as numbers; save() checks the nonce.
		$does = $_GET['do'] ?? '';
		if ( ! in_array( $does, array( 'add', 'edit', 'withdraw' ), true ) ) {
			return null;
		}
		$id      = (int) filter_var( $_GET['id'] ?? 0, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$user_id = (int) filter_var( $_GET['user'] ?? 0, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		// phpcs:enable

		if ( 'add' === $does ) {
			$permissions = Access::with_right( get_current_user_id(), Module::Grants, Right::Edit );
			if ( $permissions instanceof WP_Error || array() === $permissions ) {
				self::stop( $permissions instanceof WP_Error ? $permissions->get_error_message() : self::refusal(), $permissions instanceof WP_Error ? 500 : 403 );
			}
			// The name of a person is told only to those who may see all of their roles. Others enter whom they know.
			$user_id = current_user_can( Capabilities::READ_GRANTS, $user_id ) ? $user_id : 0;
			if ( 0 !== $user_id && ! is_user_member_of_blog( $user_id ) ) {
				self::stop( __( 'There is no such person on this site.', 'intrapress' ), 404 );
			}

			return new self( $does, null, $user_id, $permissions );
		}

		$found = Grants::get( $id );
		if ( $found instanceof WP_Error ) {
			self::stop( $found->get_error_message(), 500 );
		}
		if ( null === $found || ! current_user_can( Capabilities::READ_GRANTS, $found ) ) {
			// Whether it exists is told only to those who may see all, and one in a protected area does not exist for them.
			$is_told = current_user_can( Capabilities::READ_GRANTS );
			self::stop( $is_told ? __( 'The person does not have this role any more.', 'intrapress' ) : self::refusal(), $is_told ? 404 : 403 );
		}
		if ( ! current_user_can( Capabilities::DELETE_GRANTS, $found ) ) {
			self::stop( self::refusal(), 403 );
		}

		return new self( $does, $found, $found->user_id );
	}

	/**
	 * Returns the reason for somebody without the right.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private static function refusal(): string {
		return __( 'Sorry, you are not allowed to do that.', 'intrapress' );
	}

	/**
	 * Returns the name of the nonce.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private function nonce(): string {
		return self::NAME . "_{$this->does}_" . ( $this->grant->id ?? 0 );
	}

	/**
	 * Saves the form if it was sent.
	 *
	 * @since 0.1.0
	 *
	 * @return string Address to go to, or an empty text if the form has to be shown.
	 */
	public function save(): string {
		$sent = self::sent( $this->nonce() );
		if ( null === $sent ) {
			return '';
		}
		$this->values = array_intersect_key( $sent, $this->values ) + $this->values;

		$result = $this->write( $sent['state'] ?? 'x' );
		if ( $result instanceof WP_Error ) {
			$this->error = self::at_fields( $result );
			if ( 'intrapress_grant_changed' === $result->get_error_code() ) {
				$this->reload();
			}

			return '';
		}

		// Whoever has given up their own role may not come back here.
		return ! current_user_can( Capabilities::READ_SOME_GRANTS ) ? admin_url() : Grants_Screen::url(
			array(
				'user'    => $result->user_id,
				'message' => $this->does,
			)
		);
	}

	/**
	 * Hands the values to the editor.
	 *
	 * @since 0.1.0
	 *
	 * @param string $state What the grant was when the form was opened.
	 * @return Grant|WP_Error
	 */
	private function write( string $state ): Grant|WP_Error {
		$id  = $this->grant->id ?? 0;
		$may = Capabilities::may_grant();
		if ( 'withdraw' === $this->does ) {
			return Editor::delete( $id, $state, $may );
		}
		if ( 'edit' === $this->does ) {
			return Editor::change( $id, $this->values['first_day'], $this->values['last_day'], $state, $may );
		}

		$user_id = 0 === $this->user_id ? self::find_person( $this->values['person'] ) : $this->user_id;
		if ( null === $user_id ) {
			return Rules::refuse( 'person', self::no_person() );
		}
		$department_id = $this->number( 'department' );
		$location_id   = $this->number( 'location' );
		if ( '' === $this->values['role'] || null === $department_id || null === $location_id ) {
			return match ( true ) {
				'' === $this->values['role'] => Rules::refuse( 'role', __( 'Choose a role.', 'intrapress' ) ),
				null === $department_id      => Rules::refuse( 'department', __( 'Choose a department, or all of them.', 'intrapress' ) ),
				default                      => Rules::refuse( 'location', __( 'Choose a location, or all of them.', 'intrapress' ) ),
			};
		}
		$scope = 0 === $department_id && 0 === $location_id ? Scope::organization() : Scope::of_place( $department_id, $location_id );

		return Editor::add( $user_id, $this->values['role'], $scope, $this->values['first_day'], $this->values['last_day'], $may );
	}

	/**
	 * Puts a reason to the field it is about in this form, which has no field for the area as a whole.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Error $error Error of the editor.
	 * @return WP_Error
	 */
	private static function at_fields( WP_Error $error ): WP_Error {
		$data   = $error->get_error_data();
		$params = is_array( $data ) && is_array( $data['params'] ?? null ) ? $data['params'] : array();
		foreach ( array(
			'scope' => 'department',
			'user'  => 'person',
		) as $name => $field ) {
			if ( isset( $params[ $name ] ) ) {
				$params[ $field ] = $params[ $name ];
			}
		}

		return new WP_Error( $error->get_error_code(), $error->get_error_message(), array( 'params' => $params ) );
	}

	/**
	 * Reads the grant again after somebody else has changed it, so that saving once more is a decision. Person, role and area are the ones for which
	 * the editor has just asked for the right: only the days can change.
	 *
	 * @since 0.1.0
	 */
	private function reload(): void {
		$current = Grants::get( $this->grant->id ?? 0 );
		if ( ! $current instanceof Grant ) {
			return;
		}
		$this->grant = $current;
		$this->error = new WP_Error(
			'intrapress_grant_changed',
			/* translators: %s: period, such as "since January 1, 2027". */
			sprintf( __( 'Somebody has changed this role in the meantime, so nothing was changed. It is now: %s. The form has what you entered; send it again if you still want that.', 'intrapress' ), $current->period() )
		);
	}

	/**
	 * Tells whether the grant is over.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	private function is_over(): bool {
		return Status::Ended === $this->grant?->status( time() );
	}

	/**
	 * Returns the heading.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function heading(): string {
		return $this->texts()[0];
	}

	/**
	 * Returns the heading, the button, and what the form is for.
	 *
	 * @since 0.1.0
	 *
	 * @return array{string, string, string}
	 */
	private function texts(): array {
		return match ( true ) {
			'edit' === $this->does => array( __( 'Change Days of a Role', 'intrapress' ), __( 'Save Days', 'intrapress' ), __( 'For another role or another area, withdraw this one and grant the other.', 'intrapress' ) ),
			'add' === $this->does  => array( __( 'Grant Role', 'intrapress' ), __( 'Grant Role', 'intrapress' ), __( 'The role holds in the area you choose, with its local teams and its sub-departments. It does not reach below a department whose inheritance is switched off.', 'intrapress' ) ),
			$this->is_over()       => array( __( 'Delete Role', 'intrapress' ), __( 'Delete Permanently', 'intrapress' ), __( 'This role is over already. Deleting it takes it out of the list. The audit log still says that the person had it.', 'intrapress' ) ),
			default                => array( __( 'Withdraw Role', 'intrapress' ), __( 'Withdraw Role', 'intrapress' ), __( 'The person loses the rights of this role at once. If they should have it for some more days, change the last day instead.', 'intrapress' ) ),
		};
	}

	/**
	 * Shows the form.
	 *
	 * @since 0.1.0
	 */
	public function render(): void {
		list( $title, $button, $explanation ) = $this->texts();
		echo '<div class="wrap"><h1>' . esc_html( $title ) . '</h1>';
		if ( null !== $this->error ) {
			wp_admin_notice( esc_html( $this->error->get_error_message() ), array( 'type' => 'error' ) );
		}
		echo '<p>' . esc_html( $explanation ) . '</p>';

		self::open( $this->nonce(), null === $this->grant ? '' : $this->grant->state() );
		$this->show_person( $this->user_id );
		if ( null === $this->grant ) {
			$this->show_role_and_area();
		} else {
			self::show_text( __( 'Role', 'intrapress' ), Roles::label( $this->grant->role ) );
			self::show_text( __( 'Area', 'intrapress' ), Labels::area( $this->grant->scope ) );
			if ( 'withdraw' === $this->does ) {
				self::show_text( __( 'Period', 'intrapress' ), $this->grant->period() );
			}
		}
		if ( 'withdraw' !== $this->does ) {
			$limit = $this->last_possible_day();
			$hint  = __( 'This day still counts. Leave it empty if the end is open.', 'intrapress' );
			if ( '' !== $limit ) {
				/* translators: %s: day. */
				$hint = sprintf( __( 'This day still counts. It can be %s at the latest, since your own role ends then.', 'intrapress' ), Days::text( $limit ) );
			}
			$this->show_field( 'first_day', __( 'First day', 'intrapress' ), $this->day( 'first_day' ), '', true );
			$this->show_field( 'last_day', __( 'Last day', 'intrapress' ), $this->day( 'last_day' ), $hint, '' !== $limit );
		}
		self::close( $button, Grants_Screen::url( 0 === $this->user_id ? array() : array( 'user' => $this->user_id ) ) );
		echo '</div>';
	}

	/**
	 * Returns the last day for which the user can grant anything.
	 *
	 * @since 0.1.0
	 *
	 * @return string Empty if there is none, or if the form is not to grant a role.
	 */
	private function last_possible_day(): string {
		$days = array_map( static fn ( Permission $permission ): string => (string) $permission->grant?->last_day, $this->permissions );

		return array() === $days || in_array( '', $days, true ) ? '' : max( $days );
	}

	/**
	 * Shows the fields for role, department and location, with what the user may grant.
	 *
	 * @since 0.1.0
	 */
	private function show_role_and_area(): void {
		$keys   = array_merge( array(), ...array_map( static fn ( Permission $permission ): array => $permission->role->grants, $this->permissions ) );
		$roles  = array_filter( Roles::all(), static fn ( Role $role ): bool => in_array( $role->key, $keys, true ) );
		$own    = Own_Areas::of( array_column( $this->permissions, 'scope' ) );
		$choose = Choices::option( '', __( '— Select —', 'intrapress' ), null );
		if ( $own instanceof WP_Error ) {
			wp_admin_notice( esc_html( $own->get_error_message() ), array( 'type' => 'error' ) );

			return;
		}
		$this->show_field( 'role', __( 'Role', 'intrapress' ), '<select>' . $choose . Choices::roles( $roles, $this->values['role'] ) . '</select>', '', true );
		$this->show_field(
			'department',
			__( 'Department', 'intrapress' ),
			'<select>' . $choose . ( $own->has_all_departments ? Choices::option( 0, __( 'All departments', 'intrapress' ), $this->number( 'department' ) ) : '' ) . Choices::departments( $this->number( 'department' ), false, $own->departments ) . '</select>',
			$own->has_all_departments ? __( 'All departments is for a role that holds for a whole location, or for the whole organization.', 'intrapress' ) : '',
			true
		);
		$this->show_field(
			'location',
			__( 'Location', 'intrapress' ),
			'<select>' . $choose . ( $own->has_all_locations ? Choices::option( 0, __( 'All locations', 'intrapress' ), $this->number( 'location' ) ) : '' ) . Choices::locations( $this->number( 'location' ), false, $own->locations ) . '</select>',
			$own->has_all_locations ? __( 'All locations is for a role that holds for the department wherever it is.', 'intrapress' ) : '',
			true
		);
	}
}
