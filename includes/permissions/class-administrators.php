<?php
/**
 * Administrators of the intranet.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use DateTimeZone;
use IntraPress\Assignments\Days;
use IntraPress\Capabilities;
use IntraPress\Database\Lookup;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Knows who is administrator of the intranet, and who is the last one.
 *
 * Only a grant that holds now and has an open end counts: from one that ends, nobody can say on that day who takes over.
 *
 * @since 0.1.0
 */
final class Administrators {

	/**
	 * Returns the administrators.
	 *
	 * @since 0.1.0
	 *
	 * @param bool $is_fresh Whether to ask the database itself, for a change that holds the lock.
	 * @return list<int>|null IDs, or null if the database does not answer.
	 */
	public static function ids( bool $is_fresh = false ): ?array {
		$grants = Grants::of_administrators( $is_fresh );

		return $grants instanceof WP_Error ? null : array_values( array_unique( array_column( array_filter( $grants, static fn ( Grant $grant ): bool => $grant->is_lasting_administrator() ), 'user_id' ) ) );
	}

	/**
	 * Tells whether somebody is administrator and no other one can work, because the others have no role in WordPress.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $user_id  ID of the person.
	 * @param bool $is_fresh Whether to ask the database itself, for a change that holds the lock.
	 * @return bool|null Null if the database does not answer. Whoever wants to take the role away has to refuse then.
	 */
	public static function is_last( int $user_id, bool $is_fresh = false ): ?bool {
		if ( ! Grants::exist() ) {
			return false;
		}
		$ids = self::ids( $is_fresh );
		if ( null === $ids || ! in_array( $user_id, $ids, true ) ) {
			return null === $ids ? null : false;
		}
		foreach ( array_diff( $ids, array( $user_id ) ) as $other ) {
			if ( Access::is_active( $other ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Says why the last administrator stays.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function refusal(): string {
		return __( 'This is the last intranet administrator. Without one nobody could grant a role any more. Make somebody else intranet administrator first, without a last day.', 'intrapress' );
	}

	/**
	 * Makes everybody who manages the site administrator of the intranet, if there is no administrator with an account.
	 *
	 * That is the case when the table of the grants is new, and when the last one was deleted while the plugin was off.
	 *
	 * The day is one that has begun everywhere on earth: the time zone is among the first settings of a new site, and a day that begins
	 * later there would leave it without an administrator until then.
	 *
	 * @since 0.1.0
	 *
	 * @param bool $is_unfinished Whether an upgrade stopped before all of them were appointed. The others follow then, although there is one.
	 * @return bool False if the database did not answer or a grant could not be stored.
	 */
	public static function appoint( bool $is_unfinished = false ): bool {
		$ids = self::ids( true );
		if ( null === $ids ) {
			return false;
		}
		foreach ( $is_unfinished ? array() : $ids as $id ) {
			if ( false !== Lookup::has_person( $id ) ) {
				return true;
			}
		}

		$is_done = true;
		$today   = Days::today( new DateTimeZone( '-12:00' ) );
		$users   = get_users(
			array(
				'capability' => 'manage_options',
				'fields'     => 'ID',
			)
		);
		foreach ( array_diff( array_map( 'intval', array_filter( $users, 'is_numeric' ) ), $ids ) as $id ) {
			$is_done = ! Editor::appoint( $id, $today ) instanceof WP_Error && $is_done;
		}

		return $is_done;
	}

	/**
	 * Tells whether whoever is logged in can take the role: they manage the site in WordPress, are a member of it, and are not administrator
	 * of the intranet yet. A super admin of a network can manage a site without being a member.
	 *
	 * @since 0.1.0
	 *
	 * @return bool False also if the database does not answer.
	 */
	public static function can_take(): bool {
		if ( ! current_user_can( Capabilities::BECOME_ADMINISTRATOR ) || ! is_user_member_of_blog() || ! Grants::exist() ) {
			return false;
		}
		$own = Grants::of( get_current_user_id() );

		return ! $own instanceof WP_Error && array() === array_filter( $own, static fn ( Grant $grant ): bool => $grant->is_lasting_administrator() );
	}
}
