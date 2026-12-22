<?php
/**
 * Rights.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

defined( 'ABSPATH' ) || exit;

/**
 * Translates the rights of the plugin into those a role has.
 *
 * No right of the plugin is stored in a role. Each is a meta capability, as `edit_post` is in
 * WordPress, and `current_user_can()` gives the same answer everywhere. Who has it changes here only.
 *
 * @since 0.1.0
 */
final class Capabilities {

	/**
	 * Right to read the audit log.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const READ_AUDIT_LOG = 'intrapress_read_audit_log';

	/**
	 * Right to see locations and regions in the admin and the REST API.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const READ_LOCATIONS = 'intrapress_read_locations';

	/**
	 * Right to add a location.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const CREATE_LOCATIONS = 'intrapress_create_locations';

	/**
	 * Right to edit locations, make them active and put them into regions.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const EDIT_LOCATIONS = 'intrapress_edit_locations';

	/**
	 * Right to move locations to the Trash, restore and delete them.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DELETE_LOCATIONS = 'intrapress_delete_locations';

	/**
	 * Right to say which location is the headquarters. It takes the mark from another one, so the right to edit a
	 * single location is not enough.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const CHOOSE_HEADQUARTERS = 'intrapress_choose_headquarters';

	/**
	 * Right to add, rename and delete regions.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const MANAGE_REGIONS = 'intrapress_manage_regions';

	/**
	 * Right to see departments in the REST API and the audit log.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const READ_DEPARTMENTS = 'intrapress_read_departments';

	/**
	 * Right to add, rename and move departments and to change their fields.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const EDIT_DEPARTMENTS = 'intrapress_edit_departments';

	/**
	 * Right to delete departments.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DELETE_DEPARTMENTS = 'intrapress_delete_departments';

	/**
	 * Right to see positions in the REST API and the audit log.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const READ_POSITIONS = 'intrapress_read_positions';

	/**
	 * Right to add, rename and delete positions.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const MANAGE_POSITIONS = 'intrapress_manage_positions';

	/**
	 * Right to see who works where. With the ID of a person, right to see theirs.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const READ_ASSIGNMENTS = 'intrapress_read_assignments';

	/**
	 * Right to assign people: add, correct, transfer and end. With the ID of a person, right to do so for them.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const EDIT_ASSIGNMENTS = 'intrapress_edit_assignments';

	/**
	 * Right to delete an assignment, which takes it out of the history. With the ID of a person, right to do so for them.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DELETE_ASSIGNMENTS = 'intrapress_delete_assignments';

	/**
	 * Every right of the plugin with the capability of WordPress it needs.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, string>
	 */
	private const NEEDS = array(
		self::READ_AUDIT_LOG      => 'manage_options',
		self::READ_LOCATIONS      => 'manage_options',
		self::CREATE_LOCATIONS    => 'manage_options',
		self::EDIT_LOCATIONS      => 'manage_options',
		self::DELETE_LOCATIONS    => 'manage_options',
		self::CHOOSE_HEADQUARTERS => 'manage_options',
		self::MANAGE_REGIONS      => 'manage_options',
		self::READ_DEPARTMENTS    => 'manage_options',
		self::EDIT_DEPARTMENTS    => 'manage_options',
		self::DELETE_DEPARTMENTS  => 'manage_options',
		self::READ_POSITIONS      => 'manage_options',
		self::MANAGE_POSITIONS    => 'manage_options',
		self::READ_ASSIGNMENTS    => 'manage_options',
		self::EDIT_ASSIGNMENTS    => 'manage_options',
		self::DELETE_ASSIGNMENTS  => 'manage_options',
	);

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'map' ), 10, 4 );
	}

	/**
	 * Says which capabilities of WordPress a right of the plugin needs.
	 *
	 * Asked for `edit_post` and a location, WordPress answers with the right of the post type. So the
	 * rights are looked for in its answer, not only in the question.
	 *
	 * Everybody may read their own assignments, as everybody may edit their own profile.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $caps    Capabilities needed so far; another plugin may have made something else of them.
	 * @param string $cap     Capability that was asked for.
	 * @param int    $user_id ID of the user it is about.
	 * @param mixed  $args    What was given along with it, such as the ID of a person.
	 * @return mixed
	 */
	public static function map( mixed $caps, string $cap = '', int $user_id = 0, mixed $args = array() ): mixed {
		if ( ! is_array( $caps ) ) {
			return $caps;
		}
		if ( self::READ_ASSIGNMENTS === $cap && $user_id > 0 && is_array( $args ) && ( $args[0] ?? null ) === $user_id ) {
			return array();
		}

		return array_map( static fn ( mixed $cap ): mixed => is_string( $cap ) ? self::NEEDS[ $cap ] ?? $cap : $cap, $caps );
	}
}
