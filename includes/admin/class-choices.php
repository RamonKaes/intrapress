<?php
/**
 * Lists to choose from in forms and filters.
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
use IntraPress\Organization\Position_Role;
use IntraPress\Organization\Positions;
use IntraPress\Permissions\Role;
use IntraPress\Permissions\Scope_Type;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Returns departments, locations and positions as options of a list, escaped.
 *
 * For a new assignment only what is active can be chosen, and what is chosen already. The filters of the list offer everything,
 * since the history is searched as well. Whoever may only do something in some areas chooses from what these have, see `Own_Areas`.
 *
 * @since 0.1.0
 *
 * @phpstan-type Choice array{value: int, label: string, name: string, disabled: bool}
 */
final class Choices {

	/**
	 * Returns an option.
	 *
	 * @since 0.1.0
	 *
	 * @param int|string      $value       Value.
	 * @param string          $text        Text.
	 * @param int|string|null $chosen      Chosen value, or null for none: then the first option is the one a browser shows.
	 * @param bool            $is_disabled Whether it can only be read.
	 * @return string
	 */
	public static function option( int|string $value, string $text, int|string|null $chosen, bool $is_disabled = false ): string {
		return sprintf( '<option value="%1$s"%2$s%3$s>%4$s</option>', esc_attr( (string) $value ), selected( $chosen, $value, false ), $is_disabled ? ' disabled' : '', esc_html( $text ) );
	}

	/**
	 * Returns choices as options.
	 *
	 * @since 0.1.0
	 *
	 * @param array[]         $choices Choices.
	 * @param int|string|null $chosen  Chosen value.
	 * @param string          $prefix  What stands before each value, so that locations and regions, for example, can be in one list.
	 * @return string
	 *
	 * @phpstan-param list<Choice> $choices
	 */
	public static function options( array $choices, int|string|null $chosen = null, string $prefix = '' ): string {
		return implode( '', array_map( static fn ( array $choice ): string => self::option( $prefix . $choice['value'], $choice['label'], $chosen, $choice['disabled'] ), $choices ) );
	}

	/**
	 * Returns options with a title above them.
	 *
	 * @since 0.1.0
	 *
	 * @param string $title   Title.
	 * @param string $options Options, escaped.
	 * @return string Empty without options.
	 */
	public static function group( string $title, string $options ): string {
		return '' === $options ? '' : sprintf( '<optgroup label="%1$s">%2$s</optgroup>', esc_attr( $title ), $options );
	}

	/**
	 * Returns the departments as a tree.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null   $chosen Chosen department.
	 * @param bool       $is_all Whether archived ones can be chosen as well.
	 * @param int[]|null $only   IDs of those that are offered, or null for all.
	 * @return string
	 */
	public static function departments( ?int $chosen, bool $is_all, ?array $only = null ): string {
		return self::options( self::tree( Departments::NAME, $chosen, $is_all, $only ), $chosen );
	}

	/**
	 * Returns the departments or regions as a tree.
	 *
	 * @since 0.1.0
	 *
	 * @param string     $taxonomy Taxonomy.
	 * @param int|null   $chosen   Chosen one.
	 * @param bool       $is_all   Whether archived ones can be chosen as well.
	 * @param int[]|null $only     IDs of those that are offered, or null for all.
	 * @return array[] Those with a level have spaces before their name.
	 *
	 * @phpstan-return list<Choice>
	 */
	public static function tree( string $taxonomy, ?int $chosen = null, bool $is_all = false, ?array $only = null ): array {
		$terms = array();
		foreach ( self::terms( $taxonomy ) as $term ) {
			if ( null === $only || in_array( $term->term_id, $only, true ) ) {
				$terms[ $term->term_id ] = $term;
			}
		}
		$children = array();
		foreach ( $terms as $term ) {
			// One whose parent is not offered is at the top.
			$children[ isset( $terms[ $term->parent ] ) ? $term->parent : 0 ][] = $term;
		}

		return self::branch( $children, 0, 0, $chosen, $is_all );
	}

	/**
	 * Returns the departments or regions below one.
	 *
	 * @since 0.1.0
	 *
	 * @param array<int, list<WP_Term>> $children  Terms by the ID of their parent.
	 * @param int                       $parent_id ID of the parent.
	 * @param int                       $depth     Levels above.
	 * @param int|null                  $chosen    Chosen one.
	 * @param bool                      $is_all    Whether archived ones can be chosen as well.
	 * @return array[]
	 *
	 * @phpstan-return list<Choice>
	 */
	private static function branch( array $children, int $parent_id, int $depth, ?int $chosen, bool $is_all ): array {
		$choices = array();
		foreach ( $children[ $parent_id ] ?? array() as $term ) {
			$below       = self::branch( $children, $term->term_id, $depth + 1, $chosen, $is_all );
			$is_archived = Archive::has( $term->term_id );
			$is_disabled = $is_archived && ! $is_all && $chosen !== $term->term_id;
			// An archived one is only a heading for those below it.
			if ( ! $is_disabled || array() !== $below ) {
				$choices[] = array(
					'value'    => $term->term_id,
					'label'    => str_repeat( "\u{00A0}", 3 * $depth ) . self::with_state( $term->name, $is_archived ),
					'name'     => $term->name,
					'disabled' => $is_disabled,
				);
			}
			array_push( $choices, ...$below );
		}

		return $choices;
	}

	/**
	 * Returns the positions. One that comes with a role says so.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null $chosen Chosen position.
	 * @param bool     $is_all Whether archived ones can be chosen as well.
	 * @return string
	 */
	public static function positions( ?int $chosen, bool $is_all ): string {
		return self::options( self::position_list( $chosen, $is_all ), $chosen );
	}

	/**
	 * Returns the positions as a list.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null $chosen Chosen position.
	 * @param bool     $is_all Whether archived ones can be chosen as well.
	 * @return array[]
	 *
	 * @phpstan-return list<Choice>
	 */
	public static function position_list( ?int $chosen = null, bool $is_all = false ): array {
		$choices = array();
		foreach ( self::terms( Positions::NAME ) as $term ) {
			$is_archived = Archive::has( $term->term_id );
			if ( $is_all || ! $is_archived || $chosen === $term->term_id ) {
				$role      = Position_Role::of( $term->term_id );
				$name      = self::with_state( $term->name, $is_archived );
				$choices[] = array(
					'value'    => $term->term_id,
					/* translators: 1: name of a position, 2: name of a role. */
					'label'    => null === $role ? $name : sprintf( __( '%1$s (role: %2$s)', 'intrapress' ), $name, $role->label() ),
					'name'     => $term->name,
					'disabled' => false,
				);
			}
		}

		return $choices;
	}

	/**
	 * Returns the locations.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null   $chosen Chosen location.
	 * @param bool       $is_all Whether drafts and those in the Trash can be chosen as well.
	 * @param int[]|null $only   IDs of those that are offered, or null for all.
	 * @return string
	 */
	public static function locations( ?int $chosen, bool $is_all, ?array $only = null ): string {
		return self::options( self::location_list( $chosen, $is_all, $only ), $chosen );
	}

	/**
	 * Returns the locations as a list, the headquarters first.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null   $chosen Chosen location.
	 * @param bool       $is_all Whether drafts and those in the Trash can be chosen as well.
	 * @param int[]|null $only   IDs of those that are offered, or null for all.
	 * @return array[]
	 *
	 * @phpstan-return list<Choice>
	 */
	public static function location_list( ?int $chosen = null, bool $is_all = false, ?array $only = null ): array {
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
		$choices   = array();
		foreach ( Headquarters::first( $locations ) as $location ) {
			if ( ( null === $only || in_array( $location->ID, $only, true ) ) && ( $is_all || 'publish' === $location->post_status || $chosen === $location->ID ) ) {
				$choices[] = array(
					'value'    => $location->ID,
					'label'    => self::location( $location ),
					'name'     => Labels::location( $location->ID ),
					'disabled' => false,
				);
			}
		}

		return $choices;
	}

	/**
	 * Returns roles, each with the kind of area it is for unless that can be any.
	 *
	 * @since 0.1.0
	 *
	 * @param Role[]      $roles  Roles.
	 * @param string|null $chosen Key of the chosen role.
	 * @return string
	 */
	public static function roles( array $roles, ?string $chosen ): string {
		$html = '';
		foreach ( $roles as $role ) {
			$text  = $role->label();
			$html .= self::option(
				$role->key,
				match ( true ) {
					count( $role->scopes ) > 2                           => $text,
					/* translators: %s: name of a role. */
					in_array( Scope_Type::Organization, $role->scopes, true ) => sprintf( __( '%s (whole organization)', 'intrapress' ), $text ),
					/* translators: %s: name of a role. */
					in_array( Scope_Type::Department, $role->scopes, true ) => sprintf( __( '%s (department)', 'intrapress' ), $text ),
					/* translators: %s: name of a role. */
					in_array( Scope_Type::Location, $role->scopes, true ) => sprintf( __( '%s (location)', 'intrapress' ), $text ),
					default                                              => $text,
				},
				$chosen
			);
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
