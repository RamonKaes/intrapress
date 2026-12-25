<?php
/**
 * Upkeep of assignments and granted roles.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use IntraPress\Database\DB;
use IntraPress\Database\Lock;
use IntraPress\Database\Network;
use IntraPress\Database\Person_Table;
use IntraPress\Database\Schema;
use IntraPress\Locations\Field;
use IntraPress\Options;
use IntraPress\Permissions\Editor as Permissions_Editor;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the tables of the assignments and the granted roles right when something else changes: an account goes, or a time zone.
 *
 * - Both go with the account, or on a network with the membership of the site. They are no content, so whoever inherits the
 *   content of a deleted account does not inherit them.
 * - If a location or the site gets another time zone, the days stay and the moments are worked out again.
 *
 * Both happen at once, and once a day whatever was missed is made up for: an account deleted while the plugin was
 * off, a request that died, or a country that changed its clocks.
 *
 * @since 0.1.0
 */
final class Upkeep {

	/**
	 * Name of the daily event.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const CRON_HOOK = 'intrapress_check_assignments';

	/**
	 * People whose missing accounts are cleaned up in one run.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const BATCH = 100;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'schedule' ) );
		add_action( self::CRON_HOOK, array( self::class, 'run' ) );
		add_action( 'deleted_user', array( self::class, 'account_deleted' ) );
		add_action( 'deleted_user_meta', array( self::class, 'membership_deleted' ), 10, 3 );
		foreach ( array( 'added_post_meta', 'updated_post_meta', 'deleted_post_meta' ) as $hook ) {
			add_action( $hook, array( self::class, 'location_changed' ), 10, 3 );
		}
		foreach ( array( 'timezone_string', 'gmt_offset' ) as $option ) {
			add_action( "add_option_$option", array( self::class, 'refresh_moments' ), 10, 0 );
			add_action( "update_option_$option", array( self::class, 'refresh_moments' ), 10, 0 );
		}
	}

	/**
	 * Schedules the daily event.
	 *
	 * @since 0.1.0
	 */
	public static function schedule(): void {
		if ( ! wp_installing() && false === wp_next_scheduled( self::CRON_HOOK ) ) {
			wp_schedule_event( time(), 'daily', self::CRON_HOOK );
		}
	}

	/**
	 * Ends the daily event.
	 *
	 * @since 0.1.0
	 */
	public static function unschedule(): void {
		wp_clear_scheduled_hook( self::CRON_HOOK );
	}

	/**
	 * Makes up for what was missed.
	 *
	 * @since 0.1.0
	 */
	public static function run(): void {
		self::delete_left_behind();
		self::refresh_moments();
	}

	/**
	 * Returns the tables that the current site has with all their columns. Each has rows of people, with days and a location.
	 *
	 * @since 0.1.0
	 *
	 * @return list<'assignments'|'grants'>
	 */
	private static function tables(): array {
		$version = get_option( Options::DB_VERSION );
		$version = is_numeric( $version ) ? (int) $version : 0;

		return array_keys(
			array_filter(
				array(
					'assignments' => $version >= Schema::SINCE_DAYS,
					'grants'      => $version >= Schema::SINCE_GRANTS,
				)
			)
		);
	}

	/**
	 * Deletes everything of a person in one of the tables.
	 *
	 * @since 0.1.0
	 *
	 * @param 'assignments'|'grants' $table   Table.
	 * @param int                    $user_id ID of the person.
	 */
	private static function delete_all_of( string $table, int $user_id ): void {
		match ( $table ) {
			'assignments' => Editor::delete_all_of( $user_id ),
			'grants'      => Permissions_Editor::delete_all_of( $user_id ),
		};
	}

	/**
	 * Deletes the assignments and granted roles of a deleted account. On a network the site is left first, see `membership_deleted()`.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the user.
	 */
	public static function account_deleted( int $user_id ): void {
		if ( is_multisite() ) {
			return;
		}
		foreach ( self::tables() as $table ) {
			self::delete_all_of( $table, $user_id );
		}
	}

	/**
	 * Deletes the assignments and granted roles of somebody who is no longer a member of a site of the network.
	 *
	 * The action `remove_user_from_blog` comes too early: somebody else could still assign the person.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_ids IDs of the metas.
	 * @param int    $user_id  ID of the user.
	 * @param string $meta_key Key of the meta. The one with the capabilities says who is a member.
	 */
	public static function membership_deleted( mixed $meta_ids, int $user_id, string $meta_key ): void {
		$site_id = is_multisite() ? Network::site_of_roles( $meta_key ) : null;
		if ( null === $site_id ) {
			return;
		}
		// `remove_user_from_blog()` has switched to the site, but a `WP_User` can belong to another one.
		switch_to_blog( $site_id );
		foreach ( self::tables() as $table ) {
			self::delete_all_of( $table, $user_id );
		}
		restore_current_blog();
	}

	/**
	 * Deletes assignments and granted roles of people who have no account on this site any more.
	 *
	 * On a network, a site without a single member is more likely one whose tables were renamed than one that everybody
	 * left. Nothing is deleted there.
	 *
	 * @since 0.1.0
	 */
	private static function delete_left_behind(): void {
		$wpdb = DB::wpdb();
		$key  = $wpdb->get_blog_prefix() . 'capabilities';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The answer has to be current.
		if ( is_multisite() && null === $wpdb->get_var( $wpdb->prepare( 'SELECT user_id FROM %i WHERE meta_key = %s LIMIT 1', $wpdb->usermeta, $key ) ) ) {
			return;
		}
		$is_done = true;
		foreach ( self::tables() as $table ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery -- A table of the plugin, and the answer has to be current.
			$ids = is_multisite()
				? $wpdb->get_col( (string) $wpdb->prepare( 'SELECT DISTINCT item.user_id FROM %i AS item LEFT JOIN %i AS member ON member.user_id = item.user_id AND member.meta_key = %s WHERE member.user_id IS NULL LIMIT %d', Schema::table( $table ), $wpdb->usermeta, $key, self::BATCH ) )
				: $wpdb->get_col( (string) $wpdb->prepare( 'SELECT DISTINCT item.user_id FROM %i AS item LEFT JOIN %i AS person ON person.ID = item.user_id WHERE person.ID IS NULL LIMIT %d', Schema::table( $table ), $wpdb->users, self::BATCH ) );
			// phpcs:enable
			foreach ( $ids as $id ) {
				self::delete_all_of( $table, (int) $id );
			}
			$is_done = $is_done && count( $ids ) < self::BATCH;
		}
		if ( ! $is_done ) {
			wp_schedule_single_event( time() + MINUTE_IN_SECONDS, self::CRON_HOOK );
		}
	}

	/**
	 * Works out the moments again if the time zone of a location may have changed.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_ids ID or IDs of the meta.
	 * @param int    $post_id  ID of the post.
	 * @param string $meta_key Key of the meta.
	 */
	public static function location_changed( mixed $meta_ids, int $post_id, string $meta_key ): void {
		if ( Field::Time_Zone->key() === $meta_key ) {
			self::refresh_moments();
		}
	}

	/**
	 * Works out the moments of all assignments and granted roles from their days, and writes those that are different.
	 *
	 * It can be repeated at any time.
	 *
	 * @since 0.1.0
	 */
	public static function refresh_moments(): void {
		$tables = self::tables();
		if ( wp_installing() || array() === $tables || ! Lock::take() ) {
			return;
		}
		foreach ( $tables as $table ) {
			if ( self::refresh_table( $table ) ) {
				( new Person_Table( $table ) )->forget();
			}
		}
		Lock::release();
	}

	/**
	 * Writes the moments of one table that are wrong.
	 *
	 * @since 0.1.0
	 *
	 * @param string $table Table, without prefixes.
	 * @return bool Whether there were any.
	 */
	private static function refresh_table( string $table ): bool {
		$wpdb    = DB::wpdb();
		$changed = false;
		foreach ( array(
			'first_day' => 'starts_at',
			'last_day'  => 'ends_at',
		) as $day => $moment ) {
			list( $later, $earlier ) = self::wrong_periods( $table, $day, $moment );
			// The last day first if moments get later: the new one of a day can be the old one of the next, and the key
			// allows it only once.
			foreach ( array(
				'DESC' => array_reverse( $later ),
				'ASC'  => $earlier,
			) as $way => $periods ) {
				foreach ( $periods as $period ) {
					$changed = true;
					// phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- A table of the plugin, and one of two fixed words.
					$wpdb->query( (string) $wpdb->prepare( "UPDATE %i SET %i = %i - INTERVAL %d SECOND WHERE location_id = %d AND %i BETWEEN %s AND %s ORDER BY %i $way", Schema::table( $table ), $moment, $day, $period['seconds'], $period['location'], $day, $period['from'], $period['to'], $day ) );
				}
			}
		}

		return $changed;
	}

	/**
	 * Finds the days whose moment is wrong.
	 *
	 * Days that follow each other and are wrong by the same rule become one period: all of a summer, for example. So a new time zone
	 * takes a few statements per location and year, not one per day.
	 *
	 * @since 0.1.0
	 *
	 * @param string $table  Table, without prefixes.
	 * @param string $day    Column of the day, `first_day` or `last_day`.
	 * @param string $moment Column of its moment.
	 * @return array{list<array{location: int, seconds: int, from: string, to: string}>, list<array{location: int, seconds: int, from: string, to: string}>}
	 *               Periods whose moments get later and those whose moments get earlier, by location and day. `seconds` lie between the
	 *               moment and midnight of the day in UTC.
	 */
	private static function wrong_periods( string $table, string $day, string $moment ): array {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin.
		$rows  = $wpdb->get_results( $wpdb->prepare( 'SELECT DISTINCT location_id, %i AS day, %i AS moment FROM %i WHERE %i IS NOT NULL ORDER BY location_id, %i', $day, $moment, Schema::table( $table ), $day, $day ), ARRAY_A );
		$found = array( array(), array() );
		$last  = '';
		foreach ( is_array( $rows ) ? $rows : array() as $row ) {
			$row = is_array( $row ) ? array_filter( $row, 'is_string' ) : array();
			if ( ! Days::is_valid( $row['day'] ?? '' ) ) {
				continue;
			}
			$location = (int) $row['location_id'];
			$zone     = Days::zone( $location );
			$right    = 'first_day' === $day ? Days::start( $row['day'], $zone ) : Days::end( $row['day'], $zone );
			$old      = $row['moment'] ?? '';
			if ( $right === $old ) {
				$last = '';
				continue;
			}
			$list    = $right > $old ? 0 : 1;
			$seconds = (int) strtotime( $row['day'] . ' UTC' ) - (int) strtotime( $right . ' UTC' );
			$rule    = "$list $location $seconds";
			$same    = $rule === $last ? array_pop( $found[ $list ] ) : null;

			$found[ $list ][] = array(
				'location' => $location,
				'seconds'  => $seconds,
				'from'     => $same['from'] ?? $row['day'],
				'to'       => $row['day'],
			);
			$last             = $rule;
		}

		return $found;
	}
}
