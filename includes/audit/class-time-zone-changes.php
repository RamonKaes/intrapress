<?php
/**
 * Changes of time zones.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Locations\Field as Location_Field;
use IntraPress\Locations\Post_Type;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Records when a location or the site gets another time zone.
 *
 * Roles hold from the beginning of their first day to the end of their last one, there. So a time zone moves the
 * moments at which somebody gets a right and loses it, and the entries about the roles do not show that.
 *
 * @since 0.1.0
 */
final class Time_Zone_Changes {

	/**
	 * Options that decide about the time zone of the site.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private const OPTIONS = array( 'timezone_string', 'gmt_offset' );

	/**
	 * Time zones that are being changed, by the ID of the location, 0 for the site.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, string>
	 */
	private static array $before = array();

	/**
	 * Location that is being deleted or gets its fields from a revision, 0 for none. Its time zone goes on the way, which is no change of its own.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private static int $paused = 0;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'add_post_meta', array( self::class, 'field_will_be_added' ), 10, 2 );
		add_action( 'update_post_meta', array( self::class, 'field_will_change' ), 10, 3 );
		add_action( 'delete_post_meta', array( self::class, 'field_will_change' ), 10, 3 );
		foreach ( array( 'added', 'updated', 'deleted' ) as $done ) {
			add_action( "{$done}_post_meta", array( self::class, 'field_changed' ), 10, 3 );
		}
		add_action( 'before_delete_post', array( self::class, 'location_will_go' ), 10, 2 );
		add_action( 'deleted_post', array( self::class, 'location_deleted' ) );
		// WordPress copies the fields of the revision with 10.
		add_action( 'wp_restore_post_revision', array( self::class, 'revision_will_be_restored' ), 9 );
		add_action( 'wp_restore_post_revision', array( self::class, 'revision_restored' ), 11 );

		foreach ( array( 'add', 'update', 'delete' ) as $does ) {
			add_action( "{$does}_option", array( self::class, 'option_will_change' ) );
		}
		foreach ( array( 'added', 'updated', 'deleted' ) as $done ) {
			add_action( "{$done}_option", array( self::class, 'option_changed' ) );
		}
	}

	/**
	 * Remembers the time zone of a location.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the post.
	 */
	private static function remember( int $post_id ): void {
		if ( Post_Type::NAME === get_post_type( $post_id ) ) {
			self::$before[ $post_id ] = Location_Field::Time_Zone->of( $post_id );
		}
	}

	/**
	 * Records the difference to the time zone from before.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the post.
	 */
	private static function record( int $post_id ): void {
		$before = self::$before[ $post_id ] ?? null;
		unset( self::$before[ $post_id ] );
		if ( null !== $before ) {
			Log::record( Action::Location_Time_Zone_Changed, $post_id, array( Field::Time_Zone->value => $before ), array( Field::Time_Zone->value => Location_Field::Time_Zone->of( $post_id ) ) );
		}
	}

	/**
	 * Remembers that a location had no time zone of its own.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $post_id  ID of the post.
	 * @param string $meta_key Key of the meta.
	 */
	public static function field_will_be_added( int $post_id, string $meta_key ): void {
		self::field_will_change( 0, $post_id, $meta_key );
	}

	/**
	 * Remembers the time zone of a location before it is changed or deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_id  ID of the meta, or a list of them.
	 * @param int    $post_id  ID of the post.
	 * @param string $meta_key Key of the meta.
	 */
	public static function field_will_change( mixed $meta_id, int $post_id, string $meta_key ): void {
		if ( Location_Field::Time_Zone->key() === $meta_key && self::$paused !== $post_id ) {
			self::remember( $post_id );
		}
	}

	/**
	 * Records another time zone of a location.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $meta_id  ID of the meta, or a list of them.
	 * @param int    $post_id  ID of the post.
	 * @param string $meta_key Key of the meta.
	 */
	public static function field_changed( mixed $meta_id, int $post_id, string $meta_key ): void {
		if ( Location_Field::Time_Zone->key() === $meta_key && self::$paused !== $post_id ) {
			self::record( $post_id );
		}
	}

	/**
	 * Notes that a location is being deleted. The entry about that says enough.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id ID of the post.
	 * @param WP_Post $post    Post.
	 */
	public static function location_will_go( int $post_id, WP_Post $post ): void {
		// Its revisions are deleted in between.
		if ( Post_Type::NAME === $post->post_type ) {
			self::$paused = $post_id;
		}
	}

	/**
	 * Notes that a location is gone.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the post.
	 */
	public static function location_deleted( int $post_id ): void {
		if ( self::$paused === $post_id ) {
			self::$paused = 0;
		}
	}

	/**
	 * Remembers the time zone of a location before it gets that of a revision. WordPress deletes each field first and adds it again.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the post.
	 */
	public static function revision_will_be_restored( int $post_id ): void {
		self::remember( $post_id );
		self::$paused = $post_id;
	}

	/**
	 * Records the difference to the time zone of the revision.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the post.
	 */
	public static function revision_restored( int $post_id ): void {
		self::$paused = 0;
		self::record( $post_id );
	}

	/**
	 * Remembers the time zone of the site before one of its options is changed. Fires for every option.
	 *
	 * @since 0.1.0
	 *
	 * @param string $option Option.
	 */
	public static function option_will_change( string $option ): void {
		if ( in_array( $option, self::OPTIONS, true ) ) {
			self::$before[0] = wp_timezone_string();
		}
	}

	/**
	 * Records another time zone of the site. An offset has no effect while a city is chosen, and then has no entry.
	 *
	 * @since 0.1.0
	 *
	 * @param string $option Option.
	 */
	public static function option_changed( string $option ): void {
		if ( ! in_array( $option, self::OPTIONS, true ) ) {
			return;
		}
		$before = self::$before[0] ?? null;
		unset( self::$before[0] );
		if ( null !== $before ) {
			Log::record( Action::Setting_Changed, 0, array( Field::Time_Zone->value => $before ), array( Field::Time_Zone->value => wp_timezone_string() ) );
		}
	}
}
