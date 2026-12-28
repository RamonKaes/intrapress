<?php
/**
 * Changes of regions in the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Locations\Post_Type;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Records which locations a region has, and which regions are below another one. Both decide who sees a content that is meant for a region.
 *
 * It does so as well while the site does not use regions as audience: once it does, the log has to say who belonged to one. Names are free text.
 *
 * @since 0.1.0
 */
final class Region_Changes {

	/**
	 * Parents of the regions that are being changed or deleted.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, int>
	 */
	private static array $before = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		$name = Post_Type::REGION;
		add_action( 'added_term_relationship', array( self::class, 'location_added' ), 10, 3 );
		add_action( 'deleted_term_relationships', array( self::class, 'locations_removed' ), 10, 3 );
		add_action( "created_$name", array( self::class, 'added' ) );
		add_action( 'edit_terms', array( self::class, 'will_change' ), 10, 2 );
		add_action( "edited_$name", array( self::class, 'changed' ) );
		// After the deletion could be refused.
		add_action( 'pre_delete_term', array( self::class, 'will_change' ), 20, 2 );
		add_action( "delete_$name", array( self::class, 'deleted' ) );
	}

	/**
	 * Records that a location came into a region.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $post_id  ID of the location.
	 * @param int    $tt_id    ID of the region in its taxonomy.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function location_added( int $post_id, int $tt_id, string $taxonomy ): void {
		$region = Post_Type::REGION === $taxonomy ? self::region( $tt_id ) : 0;
		if ( $region > 0 ) {
			Log::record( Action::Location_Region_Added, $post_id, array(), array( Field::Region->value => $region ) );
		}
	}

	/**
	 * Records that a location left regions.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $post_id  ID of the location.
	 * @param mixed  $tt_ids   IDs of the regions in their taxonomy.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function locations_removed( int $post_id, mixed $tt_ids, string $taxonomy ): void {
		if ( Post_Type::REGION !== $taxonomy ) {
			return;
		}
		foreach ( (array) $tt_ids as $tt_id ) {
			$region = is_numeric( $tt_id ) ? self::region( (int) $tt_id ) : 0;
			if ( $region > 0 ) {
				Log::record( Action::Location_Region_Removed, $post_id, array( Field::Region->value => $region ), array() );
			}
		}
	}

	/**
	 * Returns the ID of a region.
	 *
	 * @since 0.1.0
	 *
	 * @param int $tt_id ID in the taxonomy.
	 * @return int 0 if there is none.
	 */
	private static function region( int $tt_id ): int {
		$term = get_term_by( 'term_taxonomy_id', $tt_id, Post_Type::REGION );

		return $term instanceof WP_Term ? $term->term_id : 0;
	}

	/**
	 * Returns the values of a region that the log keeps.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the term.
	 * @return array<string, int>|null Null if there is none.
	 */
	private static function values( int $term_id ): ?array {
		$term = get_term( $term_id, Post_Type::REGION );

		return $term instanceof WP_Term ? array( Field::Parent_Region->value => $term->parent ) : null;
	}

	/**
	 * Records a new region.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the term.
	 */
	public static function added( int $term_id ): void {
		$after = self::values( $term_id );
		if ( null !== $after ) {
			Log::record( Action::Region_Added, $term_id, array(), $after );
		}
	}

	/**
	 * Remembers a region before it is changed or deleted.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id  ID of the term.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function will_change( int $term_id, string $taxonomy ): void {
		$before = Post_Type::REGION === $taxonomy ? self::values( $term_id ) : null;
		if ( null !== $before ) {
			self::$before[ $term_id ] = $before[ Field::Parent_Region->value ];
		}
	}

	/**
	 * Records that a region got another parent. Its name can have changed as well, which is not recorded.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the term.
	 */
	public static function changed( int $term_id ): void {
		$after = self::values( $term_id );
		if ( isset( self::$before[ $term_id ] ) && null !== $after ) {
			Log::record( Action::Region_Moved, $term_id, array( Field::Parent_Region->value => self::$before[ $term_id ] ), $after );
		}
		unset( self::$before[ $term_id ] );
	}

	/**
	 * Records a region that is gone, with the one those below it moved up to.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the term.
	 */
	public static function deleted( int $term_id ): void {
		Log::record( Action::Region_Deleted, $term_id, array( Field::Parent_Region->value => self::$before[ $term_id ] ?? 0 ), array() );
		unset( self::$before[ $term_id ] );
	}
}
