<?php
/**
 * People in the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use WP_User;
use WP_User_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the people behind the IDs in the audit log.
 *
 * The log keeps the ID only. The name comes from the account, so it is gone from all entries as soon
 * as the account is deleted, while the entries of the same person still belong together.
 *
 * @since 0.1.0
 */
final class People {

	/**
	 * Most people a search may find.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const SEARCH_LIMIT = 100;

	/**
	 * Returns the account an entry means.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id    User ID.
	 * @param string $created_at Time of the entry in UTC.
	 * @return ?WP_User Null if the account is gone. An account that is younger than the entry is that of
	 *                  somebody else: some databases give the ID of the last deleted user again.
	 */
	public static function find( int $user_id, string $created_at ): ?WP_User {
		$user = get_userdata( $user_id );

		return $user instanceof WP_User && $user->user_registered <= $created_at ? $user : null;
	}

	/**
	 * Returns the name for an ID in an entry.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id    User ID.
	 * @param string $created_at Time of the entry in UTC.
	 * @return string
	 */
	public static function name( int $user_id, string $created_at ): string {
		$user = self::find( $user_id, $created_at );

		/* translators: %d: user ID. */
		return null === $user ? sprintf( __( 'Deleted user (ID %d)', 'intrapress' ), $user_id ) : $user->display_name;
	}

	/**
	 * Loads the accounts of entries at once.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry[] $entries Entries.
	 */
	public static function prime( array $entries ): void {
		cache_users( array_values( array_unique( array_filter( array_merge( array_column( $entries, 'actor_id' ), array_column( $entries, 'user_id' ) ) ) ) ) );
	}

	/**
	 * Finds people by a part of their name, username or email address, or by their ID, which is all
	 * that is left of a deleted account.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text Text.
	 * @return ?int[] IDs, or null if there are more than SEARCH_LIMIT.
	 */
	public static function search( string $text ): ?array {
		$query = new WP_User_Query(
			array(
				// On a network also those who are no longer a member of this site.
				'blog_id'        => 0,
				'search'         => '*' . $text . '*',
				'search_columns' => array( 'user_login', 'user_email', 'user_nicename', 'display_name' ),
				'fields'         => 'ID',
				'number'         => self::SEARCH_LIMIT + 1,
				'count_total'    => false,
				'orderby'        => 'ID',
			)
		);
		$ids   = array_map( 'intval', array_filter( $query->get_results(), 'is_numeric' ) );
		if ( count( $ids ) > self::SEARCH_LIMIT ) {
			return null;
		}
		if ( ctype_digit( $text ) && (int) $text > 0 ) {
			$ids[] = (int) $text;
		}

		return array_values( array_unique( $ids ) );
	}
}
