<?php
/**
 * Revisions of locations.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Locations;

use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the fields of a location on the screen that compares revisions. WordPress stores them with each
 * revision and restores them, but shows only title, text and excerpt.
 *
 * @since 0.1.0
 */
final class Revisions {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'wp_get_revision_ui_diff', array( self::class, 'add_fields' ), 10, 3 );
	}

	/**
	 * Adds the fields that differ.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed         $diffs        List of differences; another plugin may have made something else of it.
	 * @param WP_Post|false $compare_from Older revision, false for none.
	 * @param WP_Post       $compare_to   Newer revision.
	 * @return mixed
	 */
	public static function add_fields( mixed $diffs, WP_Post|false $compare_from, WP_Post $compare_to ): mixed {
		$post_id = 'revision' === $compare_to->post_type ? $compare_to->post_parent : $compare_to->ID;
		if ( ! is_array( $diffs ) || Post_Type::NAME !== get_post_type( $post_id ) ) {
			return $diffs;
		}
		foreach ( Field::cases() as $field ) {
			$diff = wp_text_diff( false === $compare_from ? '' : $field->text( $compare_from->ID ), $field->text( $compare_to->ID ), array( 'show_split_view' => true ) );
			if ( '' !== $diff ) {
				$diffs[] = array(
					'id'   => $field->key(),
					'name' => $field->label(),
					'diff' => $diff,
				);
			}
		}

		return $diffs;
	}
}
