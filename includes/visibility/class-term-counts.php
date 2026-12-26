<?php
/**
 * Numbers of posts in terms.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Audiences;
use IntraPress\Database\DB;
use WP_Taxonomy;

defined( 'ABSPATH' ) || exit;

/**
 * Leaves contents out of the number WordPress stores with each term.
 *
 * There is one number for everybody, and it is in tag clouds, lists of categories, the REST API and XML-RPC. With contents in it, it would tell how many there are.
 *
 * It holds for taxonomies that WordPress counts itself. One with a function of its own for that is left alone.
 *
 * @since 0.1.0
 */
final class Term_Counts {

	/**
	 * Functions of WordPress that count. An empty name stands for the choice between the two.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private const OF_WORDPRESS = array( '', '_update_post_term_count' );

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'registered_post_type', array( self::class, 'take_over' ), PHP_INT_MAX, 0 );
		add_action( 'registered_taxonomy', array( self::class, 'take_over' ), PHP_INT_MAX, 0 );
		add_action( 'registered_taxonomy_for_object_type', array( self::class, 'take_over' ), PHP_INT_MAX, 0 );
		add_filter( 'get_terms_args', array( self::class, 'leave_out_children' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Counts for every taxonomy that contents have.
	 *
	 * @since 0.1.0
	 */
	public static function take_over(): void {
		foreach ( self::taxonomies() as $taxonomy ) {
			if ( in_array( $taxonomy->update_count_callback, self::OF_WORDPRESS, true ) ) {
				$taxonomy->update_count_callback = array( self::class, 'count' );
			}
		}
	}

	/**
	 * Returns the taxonomies that contents have, without that of the audience.
	 *
	 * @since 0.1.0
	 *
	 * @return list<WP_Taxonomy>
	 */
	private static function taxonomies(): array {
		$types = Audiences::types();

		return array() === $types ? array() : array_values( array_filter( get_taxonomies( array(), 'objects' ), static fn ( WP_Taxonomy $taxonomy ): bool => Audiences::TAXONOMY !== $taxonomy->name && array() !== array_intersect( $types, $taxonomy->object_type ) ) );
	}

	/**
	 * Counts as `_update_post_term_count()` does, without contents and their files.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $tt_ids   IDs of the terms in their taxonomy.
	 * @param mixed $taxonomy Taxonomy.
	 */
	public static function count( mixed $tt_ids, mixed $taxonomy ): void {
		if ( ! $taxonomy instanceof WP_Taxonomy ) {
			return;
		}
		$wpdb     = DB::wpdb();
		$contents = Audiences::types();
		$types    = array_map( static fn ( string $type ): string => explode( ':', $type )[0], $taxonomy->object_type );
		$types    = array_values( array_filter( array_diff( array_unique( $types ), $contents ), 'post_type_exists' ) );
		/** This filter is documented in wp-includes/taxonomy.php */
		$statuses = apply_filters( 'update_post_term_count_statuses', array( 'publish' ), $taxonomy ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- A hook of WordPress.
		$statuses = array_values( array_filter( (array) $statuses, 'is_string' ) );
		$count    = 0;
		foreach ( array_map( 'intval', array_filter( (array) $tt_ids, 'is_numeric' ) ) as $tt_id ) {
			if ( array() !== $types && array() !== $statuses ) {
				$in = static fn ( array $values ): string => 'IN ( ' . implode( ', ', array_fill( 0, count( $values ), '%s' ) ) . ' )';
				// phpcs:disable WordPress.DB.PreparedSQL, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each type and status.
				$rows = DB::rows(
					(string) $wpdb->prepare(
						"SELECT COUNT(*) AS total FROM %i AS relation INNER JOIN %i AS post ON post.ID = relation.object_id LEFT JOIN %i AS above ON above.ID = post.post_parent
						WHERE relation.term_taxonomy_id = %d AND post.post_type {$in( $types )}
						AND ( post.post_type != 'attachment' OR above.ID IS NULL OR above.post_type NOT {$in( $contents )} )
						AND ( post.post_status {$in( $statuses )} OR ( post.post_type = 'attachment' AND post.post_status = 'inherit' AND above.post_status {$in( $statuses )} ) )",
						$wpdb->term_relationships,
						$wpdb->posts,
						$wpdb->posts,
						$tt_id,
						...$types,
						...$contents,
						...$statuses,
						...$statuses
					)
				);
				// phpcs:enable
				if ( null === $rows ) {
					continue;
				}
				$count = is_numeric( $rows[0]['total'] ?? null ) ? (int) $rows[0]['total'] : 0;
			}
			// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals -- The hooks of WordPress around its own count.
			/** This action is documented in wp-includes/taxonomy.php */
			do_action( 'update_term_count', $tt_id, $taxonomy->name, $count );
			/** This action is documented in wp-includes/taxonomy.php */
			do_action( 'edit_term_taxonomy', $tt_id, $taxonomy->name, array() );
			$wpdb->update( $wpdb->term_taxonomy, array( 'count' => $count ), array( 'term_taxonomy_id' => $tt_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- As WordPress does. It empties the cache of the terms afterwards.
			/** This action is documented in wp-includes/taxonomy.php */
			do_action( 'edited_term_taxonomy', $tt_id, $taxonomy->name, array() );
			// phpcs:enable
		}
	}

	/**
	 * Has WordPress show the number of a term without those below it. It counts them with a statement of its own, which knows no audience.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $arguments  Arguments of the query.
	 * @param mixed $taxonomies Taxonomies.
	 * @return mixed
	 */
	public static function leave_out_children( mixed $arguments, mixed $taxonomies = null ): mixed {
		if ( is_array( $arguments ) && ! empty( $arguments['pad_counts'] ) && array() !== array_intersect( array_filter( (array) $taxonomies, 'is_string' ), array_column( self::taxonomies(), 'name' ) ) ) {
			$arguments['pad_counts'] = false;
		}

		return $arguments;
	}
}
