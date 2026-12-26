<?php
/**
 * Numbers and dates of contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use IntraPress\Database\DB;
use stdClass;
use WP_User_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Has every number and date count only what somebody sees.
 *
 * WordPress works them out with statements of its own, past `WP_Query`, and mostly keeps one answer for everybody. So they are worked out again with the condition of the `Reader` and kept by the
 * statement, which is another one for each person who sees something else.
 *
 * What is made for everybody at once, such as the dates in the head of a feed, leaves contents out altogether.
 *
 * @since 0.1.0
 */
final class Counts {

	/**
	 * Group of the object cache.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const GROUP = 'intrapress_visibility';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'wp_count_posts', array( self::class, 'count_posts' ), PHP_INT_MAX, 3 );
		add_action( 'load-edit.php', array( self::class, 'watch_list' ) );
		add_filter( 'wp_count_attachments', array( self::class, 'count_attachments' ), PHP_INT_MAX, 2 );
		add_filter( 'wp_count_comments', array( self::class, 'count_comments' ), PHP_INT_MAX, 2 );
		add_filter( 'get_usernumposts', array( self::class, 'count_of_author' ), PHP_INT_MAX, 4 );
		add_filter( 'pre_count_many_users_posts', array( self::class, 'count_of_authors' ), PHP_INT_MAX, 4 );
		add_action( 'pre_user_query', array( self::class, 'limit_authors' ), PHP_INT_MAX );
		add_filter( 'pre_months_dropdown_query', array( self::class, 'months' ), PHP_INT_MAX, 2 );
		add_filter( 'media_library_months_with_files', array( self::class, 'months_of_files' ), PHP_INT_MAX );
		add_filter( 'pre_get_available_post_mime_types', array( self::class, 'mime_types' ), PHP_INT_MAX, 2 );
		add_filter( 'postmeta_form_keys', array( self::class, 'keys_of_fields' ), PHP_INT_MAX );
		add_filter( 'get_calendar', array( self::class, 'leave_out_calendar' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_get_lastpostmodified', array( self::class, 'last_modified' ), PHP_INT_MAX, 3 );
		add_filter( 'get_lastpostdate', array( self::class, 'last_date' ), PHP_INT_MAX, 3 );
		add_action( 'parse_request', array( self::class, 'prepare_comment_feed' ) );
		add_filter( 'wp_sitemaps_post_types', array( self::class, 'leave_out_of_sitemaps' ), PHP_INT_MAX );
		add_filter( 'wp_sitemaps_users_query_args', array( self::class, 'limit_authors_of_sitemaps' ), PHP_INT_MAX );
	}

	/**
	 * Reads rows and keeps them until a post or an audience changes.
	 *
	 * @since 0.1.0
	 *
	 * @param string $sql Prepared SQL.
	 * @return list<array<mixed>> None if the database did not answer.
	 */
	private static function rows( string $sql ): array {
		$key   = md5( $sql ) . ':' . wp_cache_get_last_changed( 'posts' );
		$known = wp_cache_get( $key, self::GROUP );
		if ( is_array( $known ) ) {
			return array_values( array_filter( $known, 'is_array' ) );
		}
		$rows = DB::rows( $sql );
		if ( null !== $rows ) {
			wp_cache_set( $key, $rows, self::GROUP, DAY_IN_SECONDS );
		}

		return $rows ?? array();
	}

	/**
	 * Returns the condition for posts whoever is logged in sees, or a visitor.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $types Post types the statement is limited to.
	 * @return string Prepared SQL.
	 */
	private static function visible( array $types = array() ): string {
		return Reader::of( get_current_user_id() )->where( DB::wpdb()->posts, $types );
	}

	/**
	 * Counts posts by status.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $counts Numbers of WordPress by status.
	 * @param mixed $type   Post type.
	 * @param mixed $perm   `readable` to count private posts only for those who may read them.
	 * @return mixed
	 */
	public static function count_posts( mixed $counts, mixed $type = '', mixed $perm = '' ): mixed {
		if ( ! $counts instanceof stdClass || ! is_string( $type ) || ! Reader::concerns( array( $type ) ) ) {
			return $counts;
		}
		$wpdb = DB::wpdb();
		$sql  = $wpdb->prepare( 'SELECT post_status, COUNT(*) AS total FROM %i WHERE post_type = %s AND ', $wpdb->posts, $type ) . self::visible( array( $type ) );
		$may  = get_object_vars( get_post_type_object( $type )->cap ?? new stdClass() )['read_private_posts'] ?? 'do_not_allow';
		if ( 'readable' === $perm && is_user_logged_in() && ! current_user_can( is_string( $may ) ? $may : 'do_not_allow' ) ) {
			$sql .= $wpdb->prepare( " AND ( post_status != 'private' OR post_author = %d )", get_current_user_id() );
		}
		$found = array_column( self::rows( "$sql GROUP BY post_status" ), 'total', 'post_status' );
		$new   = new stdClass();
		foreach ( array_keys( get_object_vars( $counts ) + $found ) as $status ) {
			$new->{$status} = $found[ $status ] ?? 0;
		}

		return $new;
	}

	/**
	 * Has the list of a content type count one's own contents with the condition. Whoever wrote a content for a committee need not belong to it.
	 *
	 * That number also decides whether the list begins with one's own contents. WordPress asks for it with a statement of its own, without a hook but the one for every statement.
	 *
	 * @since 0.1.0
	 */
	public static function watch_list(): void {
		if ( Reader::concerns( array( get_current_screen()->post_type ?? '' ) ) ) {
			add_filter( 'query', array( self::class, 'limit_own' ), PHP_INT_MAX );
		}
	}

	/**
	 * Adds the condition to the statement with which `WP_Posts_List_Table` counts one's own posts.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $sql Statement.
	 * @return mixed
	 */
	public static function limit_own( mixed $sql ): mixed {
		$posts = preg_quote( DB::wpdb()->posts, '/' );
		if ( ! is_string( $sql ) || 1 !== preg_match( "/^\s*SELECT COUNT\( 1 \)\s+FROM $posts\s+WHERE post_type = '([^']+)'\s.*\sAND post_author = \d+\s*$/s", $sql, $found ) ) {
			return $sql;
		}
		// Building the condition asks the database as well.
		remove_filter( 'query', array( self::class, 'limit_own' ), PHP_INT_MAX );

		return $sql . ' AND ' . self::visible( array( $found[1] ) );
	}

	/**
	 * Counts files by MIME type.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $counts Numbers of WordPress by type.
	 * @param mixed $mime   MIME type or a list of them, empty for all.
	 * @return mixed
	 */
	public static function count_attachments( mixed $counts, mixed $mime = '' ): mixed {
		if ( ! $counts instanceof stdClass || array() === Audiences::types() ) {
			return $counts;
		}
		$wpdb = DB::wpdb();
		$mime = is_array( $mime ) ? array_values( array_filter( $mime, 'is_string' ) ) : ( is_string( $mime ) ? $mime : '' );
		$from = $wpdb->prepare( "FROM %i WHERE post_type = 'attachment'", $wpdb->posts ) . wp_post_mime_type_where( $mime ) . ' AND ' . self::visible();
		$new  = new stdClass();
		foreach ( self::rows( "SELECT post_mime_type, COUNT(*) AS total $from AND post_status != 'trash' GROUP BY post_mime_type" ) as $row ) {
			if ( is_string( $row['post_mime_type'] ?? null ) && '' !== $row['post_mime_type'] ) {
				$new->{$row['post_mime_type']} = $row['total'] ?? 0;
			}
		}
		$new->trash = self::rows( "SELECT COUNT(*) AS total $from AND post_status = 'trash'" )[0]['total'] ?? 0;

		return $new;
	}

	/**
	 * Counts comments. WordPress keeps the numbers for everybody, so they are counted by a query with the condition instead.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $counts  Numbers of somebody else, or an empty list.
	 * @param mixed $post_id ID of a post, or 0 for all.
	 * @return mixed
	 */
	public static function count_comments( mixed $counts, mixed $post_id = 0 ): mixed {
		if ( array() === Audiences::types() ) {
			return $counts;
		}
		$stats              = get_comment_count( is_numeric( $post_id ) ? (int) $post_id : 0 );
		$stats['moderated'] = $stats['awaiting_moderation'];
		unset( $stats['awaiting_moderation'] );

		return (object) $stats;
	}

	/**
	 * Counts the posts of one author.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $count       Number of WordPress.
	 * @param mixed $user_id     ID of the author.
	 * @param mixed $types       Post types.
	 * @param mixed $public_only Whether to leave out private posts.
	 * @return mixed
	 */
	public static function count_of_author( mixed $count, mixed $user_id = 0, mixed $types = 'post', mixed $public_only = false ): mixed {
		$types = array_values( array_filter( (array) $types, 'is_string' ) );
		if ( ! is_numeric( $user_id ) || ! Reader::concerns( $types ) ) {
			return $count;
		}
		$where = get_posts_by_author_sql( $types, true, (int) $user_id, (bool) $public_only );
		$total = self::rows( 'SELECT COUNT(*) AS total FROM ' . DB::wpdb()->posts . " $where AND " . self::visible( $types ) )[0]['total'] ?? '0';

		// WordPress gives a text.
		return is_scalar( $total ) ? (string) $total : '0';
	}

	/**
	 * Counts the posts of several authors. WordPress 6.7 has no hook for it, see docs/visibility.md.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $counts      Numbers of somebody else, or null.
	 * @param mixed $user_ids    IDs of the authors.
	 * @param mixed $types       Post types.
	 * @param mixed $public_only Whether to leave out private posts.
	 * @return mixed
	 */
	public static function count_of_authors( mixed $counts, mixed $user_ids = array(), mixed $types = 'post', mixed $public_only = false ): mixed {
		$types = array_values( array_filter( (array) $types, 'is_string' ) );
		$ids   = array_unique( array_map( 'intval', array_filter( (array) $user_ids, 'is_numeric' ) ) );
		if ( array() === $ids || ! Reader::concerns( $types ) ) {
			return $counts;
		}
		$where = get_posts_by_author_sql( $types, true, null, (bool) $public_only );
		$found = array_column( self::rows( 'SELECT post_author, COUNT(*) AS total FROM ' . DB::wpdb()->posts . " $where AND post_author IN ( " . DB::numbers( $ids ) . ' ) AND ' . self::visible( $types ) . ' GROUP BY post_author' ), 'total', 'post_author' );
		$new   = array_fill_keys( $ids, 0 );
		foreach ( $found as $id => $total ) {
			$new[ $id ] = $total;
		}

		return $new;
	}

	/**
	 * Finds people who published something only if whoever asks sees some of it.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_User_Query $query Query.
	 */
	public static function limit_authors( WP_User_Query $query ): void {
		$types = $query->get( 'has_published_posts' );
		$types = true === $types ? array_values( get_post_types( array( 'public' => true ) ) ) : array_values( array_filter( (array) $types, 'is_string' ) );
		$blog  = $query->get( 'blog_id' );
		if ( array() === $types || ! Reader::concerns( $types ) || ( is_numeric( $blog ) && (int) $blog > 0 && get_current_blog_id() !== (int) $blog ) ) {
			return;
		}
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each type.
		$where = $wpdb->prepare( " AND %i.ID IN ( SELECT post_author FROM %i WHERE post_status = 'publish' AND post_type IN ( " . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) AND ', $wpdb->users, $wpdb->posts, ...$types ) . self::visible( $types ) . ' )';

		$query->query_where = ( is_string( $query->query_where ) ? $query->query_where : 'WHERE 1=1' ) . $where;
	}

	/**
	 * Returns the months for the filter of a list.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $months Months of somebody else, or false.
	 * @param mixed $type   Post type.
	 * @return mixed
	 */
	public static function months( mixed $months, mixed $type = '' ): mixed {
		if ( ! is_string( $type ) || ! Reader::concerns( array( $type ) ) ) {
			return $months;
		}
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.Security -- As WordPress asks, and only one of the known statuses gets into the statement.
		$asked  = is_string( $_GET['post_status'] ?? null ) ? sanitize_key( $_GET['post_status'] ) : '';
		$status = 'trash' === $asked ? '' : " AND post_status != 'trash'";
		// WordPress takes any other status for that of the list.
		$status .= '' === $asked || 'all' === $asked || null === get_post_status_object( $asked ) ? '' : $wpdb->prepare( ' AND post_status = %s', $asked );

		return self::months_of( $wpdb->prepare( "post_type = %s AND post_status != 'auto-draft'", $type ) . ( 'attachment' === $type ? '' : $status ), $type );
	}

	/**
	 * Returns the months for the filter of the media library.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $months Months of somebody else, or null.
	 * @return mixed
	 */
	public static function months_of_files( mixed $months ): mixed {
		return array() === Audiences::types() ? $months : self::months_of( "post_type = 'attachment'", 'attachment' );
	}

	/**
	 * Returns the MIME types for the filter of the media library.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $mime Types of somebody else, or null.
	 * @param mixed $type Post type.
	 * @return mixed
	 */
	public static function mime_types( mixed $mime, mixed $type = 'attachment' ): mixed {
		if ( ! is_string( $type ) || ! Reader::concerns( array( $type ) ) ) {
			return $mime;
		}
		$wpdb = DB::wpdb();

		return array_column( self::rows( $wpdb->prepare( "SELECT DISTINCT post_mime_type FROM %i WHERE post_type = %s AND post_mime_type != '' AND ", $wpdb->posts, $type ) . self::visible( array( $type ) ) ), 'post_mime_type' );
	}

	/**
	 * Reads months.
	 *
	 * @since 0.1.0
	 *
	 * @param string $condition Prepared SQL.
	 * @param string $type      Post type the condition is about.
	 * @return list<object> Objects with `year` and `month`, the latest first.
	 */
	private static function months_of( string $condition, string $type ): array {
		$rows = self::rows( 'SELECT YEAR( post_date ) AS year, MONTH( post_date ) AS month FROM ' . DB::wpdb()->posts . " WHERE $condition AND " . self::visible( array( $type ) ) . ' GROUP BY YEAR( post_date ), MONTH( post_date ) ORDER BY year DESC, month DESC' );

		return array_map( static fn ( array $row ): object => (object) $row, $rows );
	}

	/**
	 * Returns the names for the choice of custom fields. Each could be the word somebody made up for a content.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $keys Names of somebody else, or null.
	 * @return mixed
	 */
	public static function keys_of_fields( mixed $keys ): mixed {
		if ( null !== $keys || array() === Audiences::types() ) {
			return $keys;
		}
		$wpdb = DB::wpdb();
		/** This filter is documented in wp-admin/includes/template.php */
		$limit = apply_filters( 'postmeta_form_limit', 30 ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$rows  = self::rows( $wpdb->prepare( "SELECT DISTINCT meta_key FROM %i AS field INNER JOIN %i ON %i.ID = field.post_id WHERE meta_key NOT BETWEEN '_' AND '_z' AND meta_key NOT LIKE %s AND ", $wpdb->postmeta, $wpdb->posts, $wpdb->posts, $wpdb->esc_like( '_' ) . '%' ) . self::visible() . $wpdb->prepare( ' ORDER BY meta_key LIMIT %d', is_numeric( $limit ) ? $limit : 30 ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- The names are what is asked for.

		return array_column( $rows, 'meta_key' );
	}

	/**
	 * Shows no calendar of contents. WordPress reads its days from the database for everybody at once, without a hook on the way.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html      Calendar.
	 * @param mixed $arguments Arguments, with the post type since WordPress 6.8.
	 * @return mixed
	 */
	public static function leave_out_calendar( mixed $html, mixed $arguments = array() ): mixed {
		return is_array( $arguments ) && in_array( $arguments['post_type'] ?? 'post', Audiences::types(), true ) ? '' : $html;
	}

	/**
	 * Returns when the last post was changed.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $date     Date of somebody else, or false.
	 * @param mixed $timezone `gmt`, `blog` or `server`.
	 * @param mixed $type     Post type, or `any` for all public ones.
	 * @return mixed
	 */
	public static function last_modified( mixed $date, mixed $timezone = 'server', mixed $type = 'any' ): mixed {
		if ( ! is_string( $timezone ) || ! is_string( $type ) || ! self::is_about_contents( $type ) ) {
			return $date;
		}

		return max( self::last( 'modified', $timezone, $type ), self::last( 'date', $timezone, $type ) );
	}

	/**
	 * Returns when the last post was published.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $date     Date WordPress found.
	 * @param mixed $timezone `gmt`, `blog` or `server`.
	 * @param mixed $type     Post type, or `any` for all public ones.
	 * @return mixed
	 */
	public static function last_date( mixed $date, mixed $timezone = 'server', mixed $type = 'any' ): mixed {
		return is_string( $timezone ) && is_string( $type ) && self::is_about_contents( $type ) ? self::last( 'date', $timezone, $type ) : $date;
	}

	/**
	 * Tells whether WordPress looks at contents for a date.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Post type, or `any`.
	 * @return bool
	 */
	private static function is_about_contents( string $type ): bool {
		return array() !== Audiences::types() && ( 'any' === $type || in_array( $type, Audiences::types(), true ) );
	}

	/**
	 * Reads a date of the posts that everybody sees.
	 *
	 * @since 0.1.0
	 *
	 * @param string $field    `date` or `modified`.
	 * @param string $timezone `gmt`, `blog` or `server`.
	 * @param string $type     Post type, or `any` for all public ones.
	 * @return string Empty if there is none, as for a type with an audience.
	 *
	 * @phpstan-param 'date'|'modified' $field
	 */
	private static function last( string $field, string $timezone, string $type ): string {
		$types = array_values( array_diff( 'any' === $type ? get_post_types( array( 'public' => true ) ) : array( $type ), Audiences::types(), Reader::PARTS ) );
		if ( array() === $types ) {
			return '';
		}
		$wpdb   = DB::wpdb();
		$column = 'blog' === strtolower( $timezone ) ? "post_$field" : "post_{$field}_gmt";
		// phpcs:ignore WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each type.
		$rows = self::rows( (string) $wpdb->prepare( "SELECT %i AS moment FROM %i WHERE post_status = 'publish' AND post_type IN ( " . implode( ', ', array_fill( 0, count( $types ), '%s' ) ) . ' ) ORDER BY %i DESC LIMIT 1', $column, $wpdb->posts, ...$types, ...array( "post_{$field}_gmt" ) ) );

		// WordPress sets the time zone of PHP to UTC, so the time of the server is the same.
		return is_string( $rows[0]['moment'] ?? null ) ? $rows[0]['moment'] : '';
	}

	/**
	 * Puts the date of the last comment on a post without an audience where WordPress keeps it. It has no hook for it, and sends it along with every feed of comments.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $wp Request.
	 */
	public static function prepare_comment_feed( mixed $wp ): void {
		if ( ! $wp instanceof \WP || ! isset( $wp->query_vars['feed'] ) || array() === Audiences::types() ) {
			return;
		}
		$wpdb = DB::wpdb();
		$rows = DB::rows( $wpdb->prepare( "SELECT comment_date_gmt, comment_date FROM %i AS comment WHERE comment_approved = '1' AND comment_type NOT IN ( 'note', 'reaction' ) AND ", $wpdb->comments ) . Reader::nobody()->where_comment( 'comment' ) . ' ORDER BY comment_date_gmt DESC LIMIT 1' );
		foreach ( array(
			'gmt'    => 'comment_date_gmt',
			'server' => 'comment_date_gmt',
			'blog'   => 'comment_date',
		) as $timezone => $column ) {
			wp_cache_set( "lastcommentmodified:$timezone", $rows[0][ $column ] ?? '', 'timeinfo' );
		}
	}

	/**
	 * Leaves contents out of the sitemaps.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $types Post types by name.
	 * @return mixed
	 */
	public static function leave_out_of_sitemaps( mixed $types ): mixed {
		return is_array( $types ) ? array_diff_key( $types, array_flip( Audiences::types() ) ) : $types;
	}

	/**
	 * Leaves people out of the sitemaps who published nothing but contents, whoever asks.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $arguments Arguments of the query for people.
	 * @return mixed
	 */
	public static function limit_authors_of_sitemaps( mixed $arguments ): mixed {
		if ( is_array( $arguments ) && is_array( $arguments['has_published_posts'] ?? null ) ) {
			$types = array_diff( array_filter( $arguments['has_published_posts'], 'is_string' ), Audiences::types() );
			// An empty list would mean everybody.
			$arguments['has_published_posts'] = array() === $types ? array( 'intrapress_none' ) : $types;
		}

		return $arguments;
	}
}
