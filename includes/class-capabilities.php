<?php
/**
 * Rights.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

use IntraPress\Assignments\Assignment;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Departments;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Publishing;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Scope;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Hands the answers of `Access` on to `current_user_can()`.
 *
 * No right of the plugin is stored in a role. Each is a meta capability, as `edit_post` is in
 * WordPress, and `current_user_can()` gives the same answer everywhere. Here stands which right in which module it is, and what it is
 * about; who has it is decided by `Access` alone.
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
	 * Right to rename departments and to change their fields. For the whole organization it is also the right to add one.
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
	 * Right to move departments within the tree and to switch their inheritance. Both change who gets the rights of others, so the
	 * right to edit a single department is not enough.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const MANAGE_DEPARTMENTS = 'intrapress_manage_departments';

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
	 * Right to see who works where. With the ID of a person, right to see all of theirs; with an `Assignment`, right to see that one.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const READ_ASSIGNMENTS = 'intrapress_read_assignments';

	/**
	 * Right to assign people: add, correct, transfer and end. With the ID of a person, right to do so for them everywhere; with an
	 * `Assignment`, right to do so at its place.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const EDIT_ASSIGNMENTS = 'intrapress_edit_assignments';

	/**
	 * Right to delete an assignment, which takes it out of the history. A person or an `Assignment` as above.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DELETE_ASSIGNMENTS = 'intrapress_delete_assignments';

	/**
	 * Right to publish news. It needs the `Scope` of the sender and a list of those of the audiences, see `Publishing`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PUBLISH_NEWS = 'intrapress_publish_news';

	/**
	 * Right to approve the news of others, with sender and audiences as well.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const APPROVE_NEWS = 'intrapress_approve_news';

	/**
	 * Every capability of the plugin with its module and right.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, array{Module, Right}>
	 */
	private const RIGHTS = array(
		self::READ_AUDIT_LOG      => array( Module::Audit_Log, Right::Read ),
		self::READ_LOCATIONS      => array( Module::Locations, Right::Read ),
		self::CREATE_LOCATIONS    => array( Module::Locations, Right::Create ),
		self::EDIT_LOCATIONS      => array( Module::Locations, Right::Edit ),
		self::DELETE_LOCATIONS    => array( Module::Locations, Right::Delete ),
		self::CHOOSE_HEADQUARTERS => array( Module::Locations, Right::Manage ),
		self::MANAGE_REGIONS      => array( Module::Locations, Right::Manage ),
		self::READ_DEPARTMENTS    => array( Module::Departments, Right::Read ),
		self::EDIT_DEPARTMENTS    => array( Module::Departments, Right::Edit ),
		self::DELETE_DEPARTMENTS  => array( Module::Departments, Right::Delete ),
		self::MANAGE_DEPARTMENTS  => array( Module::Departments, Right::Manage ),
		self::READ_POSITIONS      => array( Module::Positions, Right::Read ),
		self::MANAGE_POSITIONS    => array( Module::Positions, Right::Manage ),
		self::READ_ASSIGNMENTS    => array( Module::Assignments, Right::Read ),
		self::EDIT_ASSIGNMENTS    => array( Module::Assignments, Right::Edit ),
		self::DELETE_ASSIGNMENTS  => array( Module::Assignments, Right::Delete ),
		self::PUBLISH_NEWS        => array( Module::News, Right::Publish ),
		self::APPROVE_NEWS        => array( Module::News, Right::Approve ),
	);

	/**
	 * Capabilities of WordPress that are asked with the ID of a post.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private const ABOUT_POSTS = array( 'read_post', 'edit_post', 'publish_post', 'delete_post', 'read_page', 'edit_page', 'delete_page' );

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'map' ), 10, 4 );
	}

	/**
	 * Answers for the capabilities of the plugin: `exist`, which everybody has, or `do_not_allow`, which nobody has, not even a super admin.
	 *
	 * Asked for `edit_post` and a location, WordPress answers with the capability of the post type. So the
	 * capabilities are looked for in its answer, not only in the question.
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
		$args = is_array( $args ) ? array_values( $args ) : array();

		return array_map(
			static function ( mixed $needed ) use ( $cap, $user_id, $args ): mixed {
				if ( ! is_string( $needed ) || ! isset( self::RIGHTS[ $needed ] ) ) {
					return $needed;
				}

				return self::is_allowed( $user_id, self::RIGHTS[ $needed ][0], self::RIGHTS[ $needed ][1], $cap, $args ) ? 'exist' : 'do_not_allow';
			},
			$caps
		);
	}

	/**
	 * Asks the core of the permissions.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id ID of the user.
	 * @param Module $module  Module.
	 * @param Right  $right   Right.
	 * @param string $cap     Capability that was asked for.
	 * @param array  $args    What was given along with it.
	 * @return bool
	 *
	 * @phpstan-param list<mixed> $args
	 */
	private static function is_allowed( int $user_id, Module $module, Right $right, string $cap, array $args ): bool {
		if ( Module::News === $module ) {
			$audiences = is_array( $args[1] ?? null ) ? $args[1] : array();
			$scopes    = array_values( array_filter( $audiences, static fn ( mixed $scope ): bool => $scope instanceof Scope ) );

			// One that is no area must not get lost: it would be an audience nobody has asked for.
			return ( $args[0] ?? null ) instanceof Scope && count( $scopes ) === count( $audiences ) && Publishing::may( $user_id, $right, $args[0], $scopes );
		}

		return Access::may( $user_id, $module, $right, self::targets( $module, $cap, $args[0] ?? null ) );
	}

	/**
	 * Returns what a question is about. Whatever is not known is about the whole organization, so that nobody has too many rights.
	 *
	 * An ID alone does not say of what it is: WordPress asks `assign_term` for a region with the right to edit locations, and there can be
	 * a location with the same ID. So a location is only recognized in a question about a post.
	 *
	 * @since 0.1.0
	 *
	 * @param Module $module Module.
	 * @param string $cap    Capability that was asked for.
	 * @param mixed  $about  First value that was given along with it.
	 * @return list<Scope>
	 */
	private static function targets( Module $module, string $cap, mixed $about ): array {
		if ( $about instanceof Scope ) {
			return array( $about );
		}
		if ( $about instanceof Assignment ) {
			return array( Scope::of_place( $about->department_id, $about->location_id ), Scope::person( $about->user_id ) );
		}
		$id = match ( true ) {
			// A number stands for what the right is about, but an object says itself what it is.
			$about instanceof WP_Post => Module::Locations === $module ? $about->ID : 0,
			$about instanceof WP_Term => Module::Departments === $module ? $about->term_id : 0,
			is_numeric( $about )      => (int) $about,
			default                   => 0,
		};
		$is_known = match ( $module ) {
			Module::Assignments => isset( self::RIGHTS[ $cap ] ),
			Module::Locations   => in_array( $cap, self::ABOUT_POSTS, true ),
			Module::Departments => get_term( $id, Departments::NAME ) instanceof WP_Term,
			default             => false,
		};
		$target = $id < 1 || ! $is_known ? null : match ( $module ) {
			Module::Assignments => Scope::person( $id ),
			Module::Locations   => self::location( $id ),
			default             => Scope::department( $id ),
		};

		return array( $target ?? Scope::organization() );
	}

	/**
	 * Returns the area of a location, also for one of its revisions.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the post.
	 * @return Scope|null Null if it is something else, such as a region.
	 */
	private static function location( int $post_id ): ?Scope {
		$post = get_post( $post_id );
		if ( null !== $post && 'revision' === $post->post_type ) {
			$post = get_post( $post->post_parent );
		}

		return null !== $post && Post_Type::NAME === $post->post_type ? Scope::location( $post->ID ) : null;
	}
}
