<?php
/**
 * Lists to choose from in the forms of the assignments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Labels;
use IntraPress\Locations\Headquarters;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Returns departments, locations and positions as options of a list, escaped.
 *
 * For a new assignment only what is active can be chosen, and what is chosen already. The filters of the list offer everything,
 * since the history is searched as well.
 *
 * @since 0.1.0
 */
final class Assignment_Choices {

	/**
	 * Returns an option.
	 *
	 * @since 0.1.0
	 *
	 * @param int|string      $value       Value.
	 * @param string          $text        Text.
	 * @param int|string|null $chosen      Chosen value.
	 * @param bool            $is_disabled Whether it can only be read.
	 * @return string
	 */
	public static function option( int|string $value, string $text, int|string|null $chosen, bool $is_disabled = false ): string {
		return sprintf( '<option value="%1$s"%2$s%3$s>%4$s</option>', esc_attr( (string) $value ), selected( $chosen, $value, false ), $is_disabled ? ' disabled' : '', esc_html( $text ) );
	}

	/**
	 * Returns the departments as a tree.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null $chosen Chosen department.
	 * @param bool     $is_all Whether archived ones can be chosen as well.
	 * @return string
	 */
	public static function departments( ?int $chosen, bool $is_all ): string {
		$children = array();
		foreach ( self::terms( Departments::NAME ) as $term ) {
			$children[ $term->parent ][] = $term;
		}

		return self::branch( $children, 0, 0, $chosen, $is_all );
	}

	/**
	 * Returns the departments below one.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, list<WP_Term>> $children Departments by the ID of their parent.
	 * @param int                       $parent_id ID of the parent.
	 * @param int                       $depth    Levels above.
	 * @param int|null                  $chosen   Chosen department.
	 * @param bool                      $is_all   Whether archived ones can be chosen as well.
	 * @return string
	 */
	private static function branch( array $children, int $parent_id, int $depth, ?int $chosen, bool $is_all ): string {
		$html = '';
		foreach ( $children[ $parent_id ] ?? array() as $term ) {
			$below       = self::branch( $children, $term->term_id, $depth + 1, $chosen, $is_all );
			$is_archived = Archive::has( $term->term_id );
			$is_disabled = $is_archived && ! $is_all && $chosen !== $term->term_id;
			// An archived one is only a heading for those below it.
			if ( ! $is_disabled || '' !== $below ) {
				$html .= self::option( $term->term_id, str_repeat( "\u{00A0}", 3 * $depth ) . self::with_state( $term->name, $is_archived ), $chosen, $is_disabled );
			}
			$html .= $below;
		}

		return $html;
	}

	/**
	 * Returns the positions.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null $chosen Chosen position.
	 * @param bool     $is_all Whether archived ones can be chosen as well.
	 * @return string
	 */
	public static function positions( ?int $chosen, bool $is_all ): string {
		$html = '';
		foreach ( self::terms( Positions::NAME ) as $term ) {
			$is_archived = Archive::has( $term->term_id );
			if ( $is_all || ! $is_archived || $chosen === $term->term_id ) {
				$html .= self::option( $term->term_id, self::with_state( $term->name, $is_archived ), $chosen );
			}
		}

		return $html;
	}

	/**
	 * Returns the locations.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null $chosen Chosen location.
	 * @param bool     $is_all Whether drafts and those in the Trash can be chosen as well.
	 * @return string
	 */
	public static function locations( ?int $chosen, bool $is_all ): string {
		$locations = get_posts(
			array(
				'post_type'              => Post_Type::NAME,
				'post_status'            => array( 'publish', 'draft', 'trash' ),
				'posts_per_page'         => -1,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
		$html      = '';
		foreach ( Headquarters::first( $locations ) as $location ) {
			if ( $is_all || 'publish' === $location->post_status || $chosen === $location->ID ) {
				$html .= self::option( $location->ID, self::location( $location ), $chosen );
			}
		}

		return $html;
	}

	/**
	 * Returns the name of a location with its status.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $location Location.
	 * @return string
	 */
	private static function location( WP_Post $location ): string {
		$name = Labels::location( $location->ID );

		return match ( $location->post_status ) {
			/* translators: %s: name of a location. */
			'draft' => sprintf( __( '%s (Draft)', 'intrapress' ), $name ),
			/* translators: %s: name of a location. */
			'trash' => sprintf( __( '%s (Trash)', 'intrapress' ), $name ),
			default => Headquarters::with_mark( $location->ID, $name ),
		};
	}

	/**
	 * Returns the name of a department or position with its status.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name        Name.
	 * @param bool   $is_archived Whether it is archived.
	 * @return string
	 */
	private static function with_state( string $name, bool $is_archived ): string {
		/* translators: %s: name of a department or position. */
		return $is_archived ? sprintf( __( '%s (Archived)', 'intrapress' ), $name ) : $name;
	}

	/**
	 * Returns all terms of a taxonomy by name.
	 *
	 * @since 0.1.0
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return list<WP_Term>
	 */
	private static function terms( string $taxonomy ): array {
		$terms = get_terms(
			array(
				'taxonomy'   => $taxonomy,
				'hide_empty' => false,
			)
		);

		return array_values( array_filter( is_array( $terms ) ? $terms : array(), static fn ( mixed $term ): bool => $term instanceof WP_Term ) );
	}
}
