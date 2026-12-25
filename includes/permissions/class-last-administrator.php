<?php
/**
 * Protection of the last administrator.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Database\Lock;
use IntraPress\Database\Network;
use WP_Site;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps WordPress from deleting the account of the last administrator, or from removing it from the site.
 *
 * It works as the protection of departments that are in use: nobody has the right to delete the account, so the screens and the REST
 * API offer nothing. Code that does not ask for rights, such as WP-CLI, is stopped with the reason before anything changes, since
 * `wp_delete_user()` has no filter that could make it refuse.
 *
 * A role in WordPress that is taken away needs no protection, see `Access::permissions()`.
 *
 * @since 0.1.0
 */
final class Last_Administrator {

	/**
	 * Sites on which a deletion that is not finished holds the lock, by their ID.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, true>
	 */
	private static array $locked = array();

	/**
	 * Sites that are being deleted, by their ID. No other site gets the same one later.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, true>
	 */
	private static array $leaving = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'refuse' ), 10, 4 );
		add_filter( 'user_row_actions', array( self::class, 'explain' ), 10, 2 );
		add_filter( 'ms_user_row_actions', array( self::class, 'explain' ), 10, 2 );
		// After other plugins had their say, and before WordPress deletes anything.
		add_action( 'delete_user', array( self::class, 'stop' ), 100 );
		add_action( 'remove_user_from_blog', array( self::class, 'stop' ), 100 );
		add_action( 'wpmu_delete_user', array( self::class, 'stop_on_network' ), 100 );
		// After the grants of the account are gone, see `Assignments\Upkeep`.
		add_action( 'deleted_user', array( self::class, 'unlock' ), 100, 0 );
		add_action( 'deleted_user_meta', array( self::class, 'membership_deleted' ), 100, 3 );
		add_filter( 'delete_user_metadata', array( self::class, 'keep_membership' ), PHP_INT_MAX, 3 );
		// WordPress removes the members of a deleted site at 10.
		add_action( 'wp_uninitialize_site', array( self::class, 'let_go' ), 1 );
	}

	/**
	 * Lets everybody leave a site that is being deleted: WordPress removes all of its members first, and an intranet that is gone
	 * needs no administrator.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Site $site Site.
	 */
	public static function let_go( WP_Site $site ): void {
		self::$leaving[ (int) $site->blog_id ] = true;
	}

	/**
	 * Takes the right to delete or remove the last administrator from everybody.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $caps    Capabilities needed so far; another plugin may have made something else of them.
	 * @param string $cap     Capability that was asked for.
	 * @param int    $user_id User ID.
	 * @param mixed  $args    ID of the account first.
	 * @return mixed
	 */
	public static function refuse( mixed $caps, string $cap, int $user_id, mixed $args ): mixed {
		if ( ! in_array( $cap, array( 'delete_user', 'remove_user' ), true ) || ! is_array( $args ) || ! is_numeric( $args[0] ?? null ) ) {
			return $caps;
		}

		return array() === self::obstacle( (int) $args[0], 'delete_user' === $cap ) ? $caps : array( 'do_not_allow' );
	}

	/**
	 * Returns why an account has to stay.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $user_id       ID of the account.
	 * @param bool $on_every_site Whether it leaves all sites of a network and not only the current one.
	 * @return array{}|array{string, int} Reason and status of the answer, or nothing if it may go.
	 */
	private static function obstacle( int $user_id, bool $on_every_site ): array {
		if ( ! $on_every_site || ! is_multisite() ) {
			return self::answer( Administrators::is_last( $user_id ) );
		}
		// Archived sites as well.
		$member_of = array_keys( get_blogs_of_user( $user_id, true ) );
		$obstacle  = array();
		foreach ( array_intersect( Network::sites(), $member_of ) as $site_id ) {
			switch_to_blog( $site_id );
			$obstacle = self::answer( Administrators::is_last( $user_id ) );
			restore_current_blog();
			if ( array() !== $obstacle ) {
				break;
			}
		}

		return $obstacle;
	}

	/**
	 * Returns what to say about somebody who may be the last administrator.
	 *
	 * @since 0.1.0
	 *
	 * @param bool|null $is_last Whether they are, or null if the database did not answer. That is no proof that there is another one.
	 * @return array{}|array{string, int} Reason and status of the answer, or nothing if they are not.
	 */
	private static function answer( ?bool $is_last ): array {
		return match ( $is_last ) {
			false => array(),
			true  => array( Administrators::refusal(), 409 ),
			null  => array( Grants::unreadable()->get_error_message(), 500 ),
		};
	}

	/**
	 * Says in the list of users why there is no link to delete the last administrator.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $actions Links; another plugin may have made something else of them.
	 * @param WP_User $user    User of the row.
	 * @return mixed
	 */
	public static function explain( mixed $actions, WP_User $user ): mixed {
		if ( is_array( $actions ) && current_user_can( is_multisite() ? 'remove_users' : 'delete_users' ) && true === Administrators::is_last( $user->ID ) ) {
			$actions['intrapress_last_administrator'] = esc_html__( 'Last intranet administrator', 'intrapress' );
		}

		return $actions;
	}

	/**
	 * Stops the deletion of the last administrator, or keeps everybody else from becoming the last one until it is done.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the account.
	 */
	public static function stop( int $user_id ): void {
		$obstacle = self::hold( $user_id );
		if ( array() !== $obstacle ) {
			self::end( ...$obstacle );
		}
	}

	/**
	 * Takes the lock until an account has left the current site, if it is that of an administrator.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the account.
	 * @return array{}|array{string, int} Reason and status of the answer if it has to stay, and then there is no lock.
	 */
	private static function hold( int $user_id ): array {
		if ( isset( self::$leaving[ get_current_blog_id() ] ) ) {
			return array();
		}
		// Without this look nobody else could be deleted while the lock is taken.
		$ids = Grants::exist() ? Administrators::ids() : array();
		if ( null !== $ids && ! in_array( $user_id, $ids, true ) ) {
			return array();
		}
		if ( ! Lock::take() ) {
			return array( Lock::refusal()->get_error_message(), 503 );
		}
		$obstacle = self::answer( Administrators::is_last( $user_id, true ) );
		$site_id  = get_current_blog_id();
		// On a network `delete_user` is followed by `remove_user_from_blog`, and that by the deletion of the membership.
		if ( array() !== $obstacle || isset( self::$locked[ $site_id ] ) ) {
			Lock::release();
		} else {
			self::$locked[ $site_id ] = true;
		}

		return $obstacle;
	}

	/**
	 * Stops a deletion from the network before WordPress has removed the account from the first of its sites.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the account.
	 */
	public static function stop_on_network( int $user_id ): void {
		$obstacle = self::obstacle( $user_id, true );
		if ( array() !== $obstacle ) {
			self::end( ...$obstacle );
		}
	}

	/**
	 * Refuses to delete the membership of the last administrator on a network, as `WP_User::remove_all_caps()` does without a word.
	 *
	 * WordPress asks here before it deletes. The other ways have been stopped before.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $check    Null to go on, anything else to keep the meta.
	 * @param int   $user_id  ID of the user.
	 * @param mixed $meta_key Key of the meta.
	 * @return mixed
	 */
	public static function keep_membership( mixed $check, int $user_id, mixed $meta_key ): mixed {
		$site_id = null === $check && is_multisite() && is_string( $meta_key ) ? Network::site_of_roles( $meta_key ) : null;
		if ( null === $site_id ) {
			return $check;
		}
		switch_to_blog( $site_id );
		$obstacle = self::hold( $user_id );
		restore_current_blog();

		return array() === $obstacle ? $check : false;
	}

	/**
	 * Ends the request with a reason.
	 *
	 * @since 0.1.0
	 *
	 * @param string $reason Reason, a whole sentence.
	 * @param int    $status Status of the answer.
	 */
	private static function end( string $reason, int $status ): never {
		wp_die(
			esc_html( $reason ),
			'',
			array(
				'response'  => (int) $status,
				'back_link' => true,
			)
		);
	}

	/**
	 * Lets others change the organization again after an account has left a site of the network.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_ids IDs of the metas.
	 * @param int    $user_id  ID of the user.
	 * @param string $meta_key Key of the meta. The one with the capabilities says who is a member.
	 */
	public static function membership_deleted( mixed $meta_ids, int $user_id, string $meta_key ): void {
		$site_id = is_multisite() ? Network::site_of_roles( $meta_key ) : null;
		if ( null !== $site_id ) {
			switch_to_blog( $site_id );
			self::unlock();
			restore_current_blog();
		}
	}

	/**
	 * Lets others change the organization again.
	 *
	 * @since 0.1.0
	 */
	public static function unlock(): void {
		$site_id = get_current_blog_id();
		if ( isset( self::$locked[ $site_id ] ) ) {
			unset( self::$locked[ $site_id ] );
			Lock::release();
		}
	}
}
