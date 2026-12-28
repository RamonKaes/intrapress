<?php
/**
 * Deletion of departments and positions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Organization;

use IntraPress\Database\DB;
use IntraPress\Database\Lock;
use IntraPress\Database\Schema;
use IntraPress\Permissions\Grants;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps a department or position that something refers to from being deleted.
 *
 * WordPress deletes a term at once, without a Trash, and moves its children up to its parent. Rights could then
 * reach sub-departments that a switched off inheritance had kept them from, and assignments would point to
 * nothing. So a department goes only without sub-departments and if nobody has or had a role for it, and both only if nobody is or was assigned.
 *
 * WordPress keeps its default category in the same way: nobody has the right `delete_term` for it, so the
 * screens offer no deletion. Code that does not ask for rights, such as WP-CLI, is stopped with the reason
 * before anything changes; `wp_delete_term()` has no filter that could make it refuse.
 *
 * @since 0.1.0
 */
final class Term_Deletion {

	/**
	 * Column of the assignments that refers to a taxonomy.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, string>
	 */
	private const COLUMNS = array(
		Departments::NAME => 'department_id',
		Positions::NAME   => 'position_id',
	);

	/**
	 * What a list has looked up, while it is shown: taxonomy to the terms that have to stay.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, array<int, Obstacle>>
	 */
	private static array $known = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'refuse' ), 10, 4 );
		add_action( 'pre_delete_term', array( self::class, 'stop' ), 10, 2 );
		add_action( 'delete_term', array( self::class, 'unlock' ), 10, 3 );
	}

	/**
	 * Lets others change the organization again after a department or position is gone.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID of the term.
	 * @param int    $tt_id    ID of the term in its taxonomy.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function unlock( int $term_id, int $tt_id, string $taxonomy ): void {
		if ( isset( self::COLUMNS[ $taxonomy ] ) ) {
			Lock::release();
		}
	}

	/**
	 * Takes the right to delete a term that has to stay from everybody.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $caps    Capabilities needed so far; another plugin may have made something else of them.
	 * @param string $cap     Capability that was asked for.
	 * @param int    $user_id User ID.
	 * @param mixed  $args    ID of the term first.
	 * @return mixed
	 */
	public static function refuse( mixed $caps, string $cap, int $user_id, mixed $args ): mixed {
		if ( 'delete_term' !== $cap || ! is_array( $caps ) || ! is_array( $args ) || ! is_numeric( $args[0] ?? null ) ) {
			return $caps;
		}
		$term = get_term( (int) $args[0] );

		return $term instanceof WP_Term && null !== self::obstacle( $term->term_id, $term->taxonomy ) ? array( 'do_not_allow' ) : $caps;
	}

	/**
	 * Stops the deletion of a term that has to stay.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID of the term.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function stop( int $term_id, string $taxonomy ): void {
		if ( ! isset( self::COLUMNS[ $taxonomy ] ) ) {
			return;
		}
		self::forget();
		// Nobody can be assigned to it, and no department put below it, between this look and the deletion.
		$has_lock = Lock::take();
		$obstacle = $has_lock ? self::obstacle( $term_id, $taxonomy ) : Obstacle::Locked;
		if ( null === $obstacle ) {
			return;
		}
		if ( $has_lock ) {
			Lock::release();
		}
		$term = get_term( $term_id, $taxonomy );
		wp_die(
			/* translators: 1: name of the department or position, 2: reason, a whole sentence. */
			esc_html( sprintf( __( '%1$s: %2$s', 'intrapress' ), $term instanceof WP_Term ? $term->name : $term_id, $obstacle->refusal( $taxonomy ) ) ),
			'',
			array(
				'response'  => 409,
				'back_link' => true,
			)
		);
	}

	/**
	 * Returns why a term cannot be deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID of the term.
	 * @param string $taxonomy Taxonomy.
	 * @return ?Obstacle Null if it can.
	 */
	public static function obstacle( int $term_id, string $taxonomy ): ?Obstacle {
		if ( ! isset( self::COLUMNS[ $taxonomy ] ) ) {
			return null;
		}
		if ( isset( self::$known[ $taxonomy ] ) ) {
			return self::$known[ $taxonomy ][ $term_id ] ?? null;
		}

		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The answer has to be current.
		$children = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE parent = %d AND taxonomy = %s', $wpdb->term_taxonomy, $term_id, $taxonomy ) );
		if ( null !== $children && '0' !== $children ) {
			return Obstacle::Children;
		}
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin, and the answer has to be current.
		$used = $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ( SELECT 1 FROM %i WHERE %i = %d LIMIT 1 ) AS found', Schema::table( 'assignments' ), self::COLUMNS[ $taxonomy ], $term_id ) );
		if ( null === $children || null === $used ) {
			return Obstacle::Unknown;
		}

		if ( '0' !== $used ) {
			return Obstacle::Assignments;
		}

		return match ( Departments::NAME === $taxonomy ? Grants::have_department( $term_id ) : false ) {
			null  => Obstacle::Unknown,
			true  => Obstacle::Grants,
			false => null,
		};
	}

	/**
	 * Looks up at once which terms have to stay, for a list that asks for each of them. The deletion itself asks
	 * again.
	 *
	 * @since 0.1.0
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return bool Whether the database answered. If not, each term is looked up by itself.
	 */
	public static function prime( string $taxonomy ): bool {
		self::forget();
		if ( ! isset( self::COLUMNS[ $taxonomy ] ) ) {
			return true;
		}
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- A table of the plugin, and the answer has to be current.
		$used    = $wpdb->get_col( (string) $wpdb->prepare( 'SELECT DISTINCT %i FROM %i', self::COLUMNS[ $taxonomy ], Schema::table( 'assignments' ) ) );
		$error   = $wpdb->last_error;
		$granted = Departments::NAME === $taxonomy ? Grants::departments() : array();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- The answer has to be current.
		$parents = $wpdb->get_col( (string) $wpdb->prepare( 'SELECT DISTINCT parent FROM %i WHERE taxonomy = %s', $wpdb->term_taxonomy, $taxonomy ) );
		if ( null === $granted || '' !== $error . $wpdb->last_error ) {
			return false;
		}
		$known                    = array_fill_keys( array_map( 'intval', $parents ), Obstacle::Children ) + array_fill_keys( array_map( 'intval', $used ), Obstacle::Assignments ) + array_fill_keys( $granted, Obstacle::Grants );
		self::$known[ $taxonomy ] = $known;

		return true;
	}

	/**
	 * Forgets what a list has looked up.
	 *
	 * @since 0.1.0
	 */
	public static function forget(): void {
		self::$known = array();
	}
}
