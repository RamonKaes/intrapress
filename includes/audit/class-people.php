<?php
/**
 * People in the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Database\DB;
use IntraPress\Database\Schema;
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
	 * Returns the name for an ID somebody asks for without an entry. On a network any ID can be asked
	 * for, and the name of somebody from another site is not for everybody.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $user_id   User ID.
	 * @param bool $is_in_log Whether the log of the site shows the name anyway.
	 * @return string
	 */
	public static function name_of_id( int $user_id, bool $is_in_log ): string {
		if ( $is_in_log || ! is_multisite() || current_user_can( 'manage_network_users' ) || is_user_member_of_blog( $user_id ) ) {
			return self::name( $user_id, current_time( 'mysql', true ) );
		}

		/* translators: %d: user ID. */
		return sprintf( __( 'User (ID %d)', 'intrapress' ), $user_id );
	}

	/**
	 * Finds people in the log by a part of their name, or by their ID, which is all that is left of a
	 * deleted account.
	 *
	 * Whoever may list users also finds them by a part of the username or email address. On a network
	 * that holds for the users of the site. Others in its log, such as a super admin or somebody who
	 * has left, are found by the name the log shows: a search by address would tell the address letter
	 * by letter.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text Text.
	 * @return ?int[] IDs, or null if there are more than SEARCH_LIMIT.
	 */
	public static function search( string $text ): ?array {
		$columns  = current_user_can( 'list_users' ) ? array( 'user_login', 'user_email', 'user_nicename', 'display_name' ) : array( 'display_name' );
		$searches = array( 0 => $columns );
		if ( is_multisite() && ! current_user_can( 'manage_network_users' ) ) {
			$searches = array(
				0                     => array( 'display_name' ),
				get_current_blog_id() => $columns,
			);
		}

		$ids = array();
		if ( Log::exists() ) {
			add_action( 'pre_user_query', array( self::class, 'limit_to_log' ) );
			foreach ( $searches as $site_id => $search_columns ) {
				$query = new WP_User_Query(
					array(
						'blog_id'           => $site_id,
						'search'            => '*' . $text . '*',
						'search_columns'    => $search_columns,
						'fields'            => 'ID',
						'number'            => self::SEARCH_LIMIT + 1,
						'count_total'       => false,
						'orderby'           => 'ID',
						// WordPress would keep the result until a user changes, but new entries change it as well.
						'cache_results'     => false,
						'intrapress_in_log' => true,
					)
				);
				$ids   = array_merge( $ids, array_map( 'intval', array_filter( $query->get_results(), 'is_numeric' ) ) );
			}
			remove_action( 'pre_user_query', array( self::class, 'limit_to_log' ) );
		}

		$ids = array_values( array_unique( $ids ) );
		if ( count( $ids ) > self::SEARCH_LIMIT ) {
			return null;
		}
		if ( ctype_digit( $text ) && (int) $text > 0 ) {
			$ids[] = (int) $text;
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Limits the query of search() to people in the log, so that the users of other sites do not count.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_User_Query $query Query.
	 */
	public static function limit_to_log( WP_User_Query $query ): void {
		if ( true !== $query->get( 'intrapress_in_log' ) ) {
			return;
		}

		$wpdb  = DB::wpdb();
		$table = Schema::table( 'audit_log' );

		// Not EXISTS: MariaDB turns that into a list of everybody in the log, which it reads all of for it.
		$condition = (string) $wpdb->prepare( '( ( SELECT 1 FROM %i WHERE actor_id = %i.ID LIMIT 1 ) IS NOT NULL OR ( SELECT 1 FROM %i WHERE user_id = %i.ID LIMIT 1 ) IS NOT NULL )', $table, $wpdb->users, $table, $wpdb->users );

		$query->query_from = DB::limit( $query->query_from, $condition, "FROM $wpdb->users" );
	}
}
