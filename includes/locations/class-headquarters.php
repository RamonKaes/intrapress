<?php
/**
 * The headquarters of the organization.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Locations;

use IntraPress\Capabilities;
use IntraPress\Options;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Knows which location is the headquarters.
 *
 * It is an option with the ID of the location, as `page_on_front` is for the front page. So there is never more than
 * one, whatever happens at once, and no location has to lose a mark when another one gets it. It only says something
 * about the location and gives nobody rights.
 *
 * @since 0.1.0
 */
final class Headquarters {

	/**
	 * Name in the form and the REST API.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NAME = 'headquarters';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_rest_field' ) );
		add_action( 'deleted_post', array( self::class, 'forget' ) );
	}

	/**
	 * Returns the headquarters.
	 *
	 * @since 0.1.0
	 *
	 * @return int ID of the location, 0 if there is none. One in the Trash is none.
	 */
	public static function id(): int {
		$id = self::to_id( get_option( Options::HEADQUARTERS ) );

		return in_array( get_post_status( $id ), array( false, 'trash', 'auto-draft' ), true ) ? 0 : $id;
	}

	/**
	 * Returns the location a stored value stands for.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value of the option.
	 * @return int ID, 0 if it is no location.
	 */
	public static function to_id( mixed $value ): int {
		$id = is_numeric( $value ) ? (int) $value : 0;

		return $id > 0 && Post_Type::NAME === get_post_type( $id ) ? $id : 0;
	}

	/**
	 * Tells whether a location is the headquarters.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the location.
	 * @return bool
	 */
	public static function is( int $post_id ): bool {
		return $post_id > 0 && self::id() === $post_id;
	}

	/**
	 * Makes a location the headquarters, or no longer. Whether the user may do so has to be asked before.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $post_id ID of the location.
	 * @param bool $is      Whether it is the headquarters. A no changes nothing if another one is.
	 */
	public static function set( int $post_id, bool $is ): void {
		if ( self::is( $post_id ) === $is ) {
			return;
		}
		if ( $is ) {
			update_option( Options::HEADQUARTERS, $post_id );
		} else {
			delete_option( Options::HEADQUARTERS );
		}
	}

	/**
	 * Forgets a location that is gone.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the post.
	 */
	public static function forget( int $post_id ): void {
		$id = get_option( Options::HEADQUARTERS );
		if ( is_numeric( $id ) && (int) $id === $post_id ) {
			delete_option( Options::HEADQUARTERS );
		}
	}

	/**
	 * Puts the headquarters at the start of a list of locations.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post[] $locations Locations.
	 * @return list<WP_Post>
	 */
	public static function first( array $locations ): array {
		$id = self::id();
		// Sorting is stable: the others keep their order.
		usort( $locations, static fn ( WP_Post $a, WP_Post $b ): int => ( $b->ID === $id ) <=> ( $a->ID === $id ) );

		return $locations;
	}

	/**
	 * Adds to the name of a location that it is the headquarters.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $post_id ID of the location.
	 * @param string $name    Name.
	 * @return string
	 */
	public static function with_mark( int $post_id, string $name ): string {
		/* translators: %s: name of a location. */
		return self::is( $post_id ) ? sprintf( __( '%s (Headquarters)', 'intrapress' ), $name ) : $name;
	}

	/**
	 * Says why the headquarters cannot go.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function refusal(): string {
		return __( 'The headquarters cannot be moved to the Trash or deleted. Choose another location as the headquarters first, or remove the mark.', 'intrapress' );
	}

	/**
	 * Registers the field of the REST API.
	 *
	 * @since 0.1.0
	 */
	public static function register_rest_field(): void {
		register_rest_field(
			Post_Type::NAME,
			self::NAME,
			array(
				'get_callback'    => static fn ( array $location ): bool => is_numeric( $location['id'] ?? null ) && self::is( (int) $location['id'] ),
				'update_callback' => static function ( bool $is, WP_Post $post ): void {
					// The controller has refused before what the user may not change.
					if ( current_user_can( Capabilities::CHOOSE_HEADQUARTERS ) ) {
						self::set( $post->ID, $is );
					}
				},
				'schema'          => array(
					'description' => __( 'Whether the location is the headquarters. There is at most one: the location that was it before no longer is.', 'intrapress' ),
					'type'        => 'boolean',
					'context'     => array( 'view', 'edit', 'embed' ),
				),
			)
		);
	}
}
