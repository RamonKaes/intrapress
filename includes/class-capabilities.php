<?php
/**
 * Rights.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

use Closure;
use IntraPress\Assignments\Assignment;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Content_Rights;
use IntraPress\Audience\Senders;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Departments;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Grant;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Publishing;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Scope;
use WP_Error;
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
	 * Right to see who works where in at least one area, or everywhere. It opens the list, which has what is in these areas, and says nothing about any
	 * assignment.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const READ_SOME_ASSIGNMENTS = 'intrapress_read_some_assignments';

	/**
	 * Right to see who has which role in the intranet. With the ID of a person, right to see all of theirs; with a `Grant`, right to see that one.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const READ_GRANTS = 'intrapress_read_grants';

	/**
	 * Right to see the roles in at least one area, or everywhere. It opens the screen and says nothing about any role.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const READ_SOME_GRANTS = 'intrapress_read_some_grants';

	/**
	 * Right to give roles. With a `Grant`, right to give exactly this one: the role, in its area, on its days, to that person.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const EDIT_GRANTS = 'intrapress_edit_grants';

	/**
	 * Right to take roles away. With a `Grant`, right to take this one away.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DELETE_GRANTS = 'intrapress_delete_grants';

	/**
	 * Right of an administrator of WordPress to take the role of the intranet administrator. It is no right in the intranet, but in WordPress.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const BECOME_ADMINISTRATOR = 'intrapress_become_administrator';

	/**
	 * Right to publish news. It needs the `Scope` of the sender and a list of those of the audiences, see `Publishing`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PUBLISH_NEWS = 'intrapress_publish_news';

	/**
	 * Right to publish in at least one area, or everywhere. It opens the choice of an audience and says nothing about any area.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PUBLISH_SOME_NEWS = 'intrapress_publish_some_news';

	/**
	 * Right to write news in at least one area, or everywhere.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const CREATE_SOME_NEWS = 'intrapress_create_some_news';

	/**
	 * Right to change news in at least one area, or everywhere. It opens the list, which has what somebody sees. Asked with an item, as `edit_post`, it is the right for this one.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const EDIT_SOME_NEWS = 'intrapress_edit_some_news';

	/**
	 * Right to delete news in at least one area, or everywhere. Asked with an item, as `delete_post`, it is the right for this one.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DELETE_SOME_NEWS = 'intrapress_delete_some_news';

	/**
	 * Right to approve the news of others, with sender and audiences as well.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const APPROVE_NEWS = 'intrapress_approve_news';

	/**
	 * Right to add, change and delete the channels of the news. Their names are read by everybody in the intranet.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const MANAGE_CHANNELS = 'intrapress_manage_channels';

	/**
	 * Right to publish info pages, with sender and audiences as for news.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PUBLISH_INFO_PAGES = 'intrapress_publish_info_pages';

	/**
	 * Right to publish info pages in at least one area, or everywhere.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PUBLISH_SOME_INFO_PAGES = 'intrapress_publish_some_info_pages';

	/**
	 * Right to write info pages in at least one area, or everywhere.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const CREATE_SOME_INFO_PAGES = 'intrapress_create_some_info_pages';

	/**
	 * Right to change info pages in at least one area, or everywhere. Asked with a page, as `edit_post`, it is the right for this one.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const EDIT_SOME_INFO_PAGES = 'intrapress_edit_some_info_pages';

	/**
	 * Right to delete info pages in at least one area, or everywhere. Asked with a page, as `delete_post`, it is the right for this one.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const DELETE_SOME_INFO_PAGES = 'intrapress_delete_some_info_pages';

	/**
	 * Right to approve the info pages of others, with sender and audiences as well.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const APPROVE_INFO_PAGES = 'intrapress_approve_info_pages';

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
		self::READ_GRANTS         => array( Module::Grants, Right::Read ),
		self::EDIT_GRANTS         => array( Module::Grants, Right::Edit ),
		self::DELETE_GRANTS       => array( Module::Grants, Right::Delete ),
		self::PUBLISH_NEWS        => array( Module::News, Right::Publish ),
		self::APPROVE_NEWS        => array( Module::News, Right::Approve ),
		self::MANAGE_CHANNELS     => array( Module::News, Right::Manage ),
		self::PUBLISH_INFO_PAGES  => array( Module::Info_Pages, Right::Publish ),
		self::APPROVE_INFO_PAGES  => array( Module::Info_Pages, Right::Approve ),
	);

	/**
	 * Capabilities that ask whether somebody has a right in any area at all.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, array{Module, Right}>
	 */
	private const SOMEWHERE = array(
		self::READ_SOME_ASSIGNMENTS   => array( Module::Assignments, Right::Read ),
		self::READ_SOME_GRANTS        => array( Module::Grants, Right::Read ),
		self::CREATE_SOME_NEWS        => array( Module::News, Right::Create ),
		self::EDIT_SOME_NEWS          => array( Module::News, Right::Edit ),
		self::PUBLISH_SOME_NEWS       => array( Module::News, Right::Publish ),
		self::DELETE_SOME_NEWS        => array( Module::News, Right::Delete ),
		self::CREATE_SOME_INFO_PAGES  => array( Module::Info_Pages, Right::Create ),
		self::EDIT_SOME_INFO_PAGES    => array( Module::Info_Pages, Right::Edit ),
		self::PUBLISH_SOME_INFO_PAGES => array( Module::Info_Pages, Right::Publish ),
		self::DELETE_SOME_INFO_PAGES  => array( Module::Info_Pages, Right::Delete ),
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
				if ( self::BECOME_ADMINISTRATOR === $needed ) {
					return 'manage_options';
				}
				if ( is_string( $needed ) && isset( self::SOMEWHERE[ $needed ] ) ) {
					return self::is_allowed_somewhere( $user_id, self::SOMEWHERE[ $needed ][0], self::SOMEWHERE[ $needed ][1], $cap, $args ) ? 'exist' : 'do_not_allow';
				}
				if ( ! is_string( $needed ) || ! isset( self::RIGHTS[ $needed ] ) ) {
					return $needed;
				}

				return self::is_allowed( $user_id, self::RIGHTS[ $needed ][0], self::RIGHTS[ $needed ][1], $cap, $args ) ? 'exist' : 'do_not_allow';
			},
			$caps
		);
	}

	/**
	 * Tells whether somebody has a right in any area, or for the content the question is about.
	 *
	 * WordPress asks for `edit_post` with the ID of a content and turns it into the capability of its type. Without this, whoever may write anywhere could change everything they see.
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
	private static function is_allowed_somewhere( int $user_id, Module $module, Right $right, string $cap, array $args ): bool {
		if ( in_array( $cap, self::ABOUT_POSTS, true ) ) {
			$about = $args[0] ?? null;
			$post  = self::post( $about instanceof WP_Post ? $about->ID : ( is_numeric( $about ) ? (int) $about : 0 ) );

			return null !== $post && Audiences::module( $post->post_type ) === $module && Content_Rights::may( $user_id, $right, $post );
		}
		$areas = Access::areas( $user_id, $module, $right );

		return is_array( $areas ) && array() !== $areas;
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
		if ( $module->is_content() && Right::Manage !== $right ) {
			$audiences = is_array( $args[1] ?? null ) ? $args[1] : array();
			$scopes    = array_values( array_filter( $audiences, static fn ( mixed $scope ): bool => $scope instanceof Scope ) );

			// One that is no area must not get lost: it would be an audience nobody has asked for.
			return ( $args[0] ?? null ) instanceof Scope && count( $scopes ) === count( $audiences ) && Publishing::may( $user_id, $module, $right, $args[0], $scopes );
		}
		$about = $args[0] ?? null;
		if ( $about instanceof Grant && Module::Grants === $module ) {
			return match ( $right ) {
				Right::Read   => Access::may_read( $user_id, $about ),
				Right::Delete => Access::may_withdraw( $user_id, $about ),
				default       => Access::may_give( $user_id, $about ),
			};
		}

		return Access::may( $user_id, $module, $right, self::targets( $module, $cap, $about ) );
	}

	/**
	 * Returns the question whether whoever is logged in has a right, for the editor of the assignments, which asks it again while nobody else can change
	 * anything.
	 *
	 * It gets an assignment, the ID of a person, or a role that would be confirmed by the change.
	 *
	 * @since 0.1.0
	 *
	 * @param string $right Right for assignments.
	 * @return Closure(Assignment|Grant|int): bool
	 */
	public static function may_assign( string $right ): Closure {
		return static fn ( Assignment|Grant|int $about ): bool => current_user_can( $about instanceof Grant ? self::EDIT_GRANTS : $right, $about );
	}

	/**
	 * Returns the question whether whoever is logged in may give a role or take it away, in the same way.
	 *
	 * @since 0.1.0
	 *
	 * @return Closure(Grant, Right): bool
	 */
	public static function may_grant(): Closure {
		return static fn ( Grant $grant, Right $right ): bool => current_user_can( Right::Delete === $right ? self::DELETE_GRANTS : self::EDIT_GRANTS, $grant );
	}

	/**
	 * Returns the capabilities of the content type of a module, for `register_post_type()`.
	 *
	 * Without a content each asks whether somebody has the right anywhere. For a content `map()` asks for the areas it names.
	 *
	 * @since 0.1.0
	 *
	 * @param Module $module Module.
	 * @return array<string, string> Capability of a post type to that of the plugin.
	 */
	public static function of_contents( Module $module ): array {
		$some = static fn ( Right $right ): string => (string) array_search( array( $module, $right ), self::SOMEWHERE, true );
		$edit = array( 'edit_posts', 'edit_others_posts', 'edit_private_posts', 'edit_published_posts', 'read_private_posts' );

		return array(
			'create_posts'  => $some( Right::Create ),
			'publish_posts' => $some( Right::Publish ),
		) + array_fill_keys( $edit, $some( Right::Edit ) ) + array_fill_keys( array( 'delete_posts', 'delete_others_posts', 'delete_private_posts', 'delete_published_posts' ), $some( Right::Delete ) );
	}

	/**
	 * Tells whether whoever is logged in may publish contents of any kind in at least one area.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public static function may_publish_somewhere(): bool {
		return array() !== array_filter( Module::with_contents(), static fn ( Module $module ): bool => current_user_can( self::of_contents( $module )['publish_posts'] ) );
	}

	/**
	 * Returns the question whether whoever is logged in may write to areas, for the editor of the audiences.
	 *
	 * With a sender it is the whole question, as for publishing. As long as a content has none, each area is asked for in its own name.
	 *
	 * @since 0.1.0
	 *
	 * @param Module|null $module Module of the content. In none, and in one that publishes nothing, nobody may.
	 * @param Scope|null  $sender Area in whose name the content is written, or null if none is chosen yet.
	 * @return Closure(list<Scope>): bool
	 */
	public static function may_address( ?Module $module, ?Scope $sender = null ): Closure {
		return static fn ( array $areas ): bool => self::may_write_to( $module, $sender, $areas );
	}

	/**
	 * Returns the same question for a content of any kind.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope|null $sender Area in whose name the content is written, or null if none is chosen yet.
	 * @return Closure(list<Scope>): bool
	 */
	public static function may_address_somehow( ?Scope $sender = null ): Closure {
		return static fn ( array $areas ): bool => array() !== array_filter( Module::with_contents(), static fn ( Module $module ): bool => self::may_write_to( $module, $sender, $areas ) );
	}

	/**
	 * Returns the same question for a content that exists, with the sender it has. Nobody may if that is not known.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return Closure(list<Scope>): bool
	 */
	public static function may_change_audience( int $post_id ): Closure {
		$sender = false;

		return static function ( array $areas ) use ( $post_id, &$sender ): bool {
			// Not read before somebody asks: the editor does so under the lock, and it can have changed until then.
			$sender = false === $sender ? Senders::of( $post_id, true ) : $sender;

			return ! $sender instanceof WP_Error && self::may_write_to( Audiences::module( (string) get_post_type( $post_id ) ), $sender, $areas );
		};
	}

	/**
	 * Returns the question whether whoever is logged in may write in the name of an area to everybody a content is meant for, for a change of its sender.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return Closure(Scope, list<Scope>): bool It gets no areas if nobody has been chosen yet. Then the sender alone counts.
	 */
	public static function may_send_as( int $post_id ): Closure {
		return self::may_write_as( Audiences::module( (string) get_post_type( $post_id ) ) );
	}

	/**
	 * Returns the same question for a content that is not stored yet.
	 *
	 * @since 0.1.0
	 *
	 * @param Module|null $module Module of the content.
	 * @return Closure(Scope, list<Scope>): bool
	 */
	public static function may_write_as( ?Module $module ): Closure {
		return static fn ( Scope $sender, array $areas ): bool => self::may_write_to( $module, $sender, array() === $areas ? array( $sender ) : $areas );
	}

	/**
	 * Tells whether whoever is logged in may write to areas.
	 *
	 * @since 0.1.0
	 *
	 * @param Module|null $module Module of the content.
	 * @param Scope|null  $sender Area in whose name it is written, or null if none is chosen yet.
	 * @param array       $areas  Areas.
	 * @return bool
	 *
	 * @phpstan-param array<mixed> $areas
	 */
	private static function may_write_to( ?Module $module, ?Scope $sender, array $areas ): bool {
		$right = null === $module ? false : array_search( array( $module, Right::Publish ), self::RIGHTS, true );
		if ( false === $right || array() === $areas ) {
			return false;
		}
		if ( null !== $sender ) {
			return current_user_can( $right, $sender, $areas );
		}
		foreach ( $areas as $area ) {
			if ( ! current_user_can( $right, $area, array( $area ) ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Returns the question whether whoever is logged in may take the role of the administrator of the intranet.
	 *
	 * @since 0.1.0
	 *
	 * @return Closure(): bool
	 */
	public static function may_take(): Closure {
		return static fn (): bool => current_user_can( self::BECOME_ADMINISTRATOR );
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
			Module::Assignments, Module::Grants => isset( self::RIGHTS[ $cap ] ),
			Module::Locations   => in_array( $cap, self::ABOUT_POSTS, true ),
			Module::Departments => get_term( $id, Departments::NAME ) instanceof WP_Term,
			default             => false,
		};
		$target = $id < 1 || ! $is_known ? null : match ( $module ) {
			Module::Assignments, Module::Grants => Scope::person( $id ),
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
		$post = self::post( $post_id );

		return null !== $post && Post_Type::NAME === $post->post_type ? Scope::location( $post->ID ) : null;
	}

	/**
	 * Returns a post, and for a revision the post it belongs to.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the post.
	 * @return WP_Post|null
	 */
	private static function post( int $post_id ): ?WP_Post {
		// WordPress takes 0 for the post of the loop.
		$post = $post_id > 0 ? get_post( $post_id ) : null;

		return null !== $post && 'revision' === $post->post_type ? get_post( $post->post_parent ) : $post;
	}
}
