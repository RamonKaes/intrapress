<?php
/**
 * Info pages with more readers than the page above.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Rule_Type;
use IntraPress\Visibility\Tree;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Finds the rules by which a page reaches people who do not see the one above it.
 *
 * That is allowed: such people get the page one level higher. But it is often a mistake, so the editors and the list say it. The rules are compared, by the departments and locations there are now, and not the people: those change every day. Each rule has to be part of one of the page above.
 *
 * Nothing is said to whoever may not edit the page above, since they do not know its whole audience.
 *
 * @since 0.1.0
 */
final class More_Readers {

	/**
	 * Returns the rules that are part of none of the page above.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[] $rules Rules of the page.
	 * @param int    $above ID of the page above, 0 for none.
	 * @return list<Rule>|null Null if it cannot be said.
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	public static function rules( array $rules, int $above ): ?array {
		if ( $above < 1 || array() === $rules ) {
			return array();
		}
		$of_above = current_user_can( 'edit_post', $above ) ? Audiences::of( $above ) : null;

		return is_array( $of_above ) ? self::beyond( $rules, $of_above ) : null;
	}

	/**
	 * Returns the same for a page as it is stored, below the one that whoever is logged in sees above it. Whoever may not edit the page itself does not know its audience.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $page Page.
	 * @return list<Rule>|null Null if it cannot be said.
	 */
	public static function of_page( WP_Post $page ): ?array {
		if ( ! current_user_can( 'edit_post', $page->ID ) ) {
			return null;
		}
		$above = Tree::above( $page );
		$rules = Audiences::of( $page->ID );

		return null === $above || $rules instanceof WP_Error ? null : self::rules( $rules, $above );
	}

	/**
	 * Returns the pages directly below one that reach people who do not see it, as far as whoever is logged in may edit them.
	 *
	 * @since 0.1.0
	 *
	 * @param int         $post_id ID of the page.
	 * @param Rule[]|null $rules   Rules it is to have, or null for those it has.
	 * @return list<WP_Post>
	 *
	 * @phpstan-param list<Rule>|null $rules
	 */
	public static function below( int $post_id, ?array $rules = null ): array {
		$rules ??= Audiences::of( $post_id );
		if ( $rules instanceof WP_Error || ! current_user_can( 'edit_post', $post_id ) ) {
			return array();
		}

		$pages = Places::below( $post_id );
		// All at once, for their audiences and the areas they belong to.
		update_object_term_cache( array_map( static fn ( WP_Post $page ): int => $page->ID, $pages ), Post_Type::NAME );

		return array_values(
			array_filter(
				$pages,
				static function ( WP_Post $page ) use ( $rules ): bool {
					$own = current_user_can( 'edit_post', $page->ID ) ? Audiences::of( $page->ID ) : null;

					return is_array( $own ) && ! in_array( self::beyond( $own, $rules ), array( null, array() ), true );
				}
			)
		);
	}

	/**
	 * Compares two audiences.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[] $rules    Rules of the page.
	 * @param Rule[] $of_above Rules of the page above.
	 * @return list<Rule>|null Rules that are part of none of the others, or null if the database does not answer.
	 */
	private static function beyond( array $rules, array $of_above ): ?array {
		$beyond = array();
		$units  = array();
		foreach ( $rules as $rule ) {
			$unit = $rule->unit();
			if ( $unit instanceof WP_Error ) {
				return null;
			}
			foreach ( $of_above as $index => $other ) {
				$units[ $index ] ??= $other->unit();
				if ( $units[ $index ] instanceof WP_Error ) {
					return null;
				}
				// Nothing is known of the people of a committee.
				$is_part = Rule_Type::Committee === $rule->type && Rule_Type::Organization !== $other->type ? $rule->key() === $other->key() : $units[ $index ]->contains( $unit );
				if ( $is_part ) {
					continue 2;
				}
			}
			$beyond[] = $rule;
		}

		return $beyond;
	}

	/**
	 * Says that a page has more readers.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[]|null $rules Rules that are part of none of the page above.
	 * @return string Sentence without HTML, empty for none.
	 */
	public static function sentence( ?array $rules ): string {
		return null === $rules || array() === $rules ? ''
			/* translators: %s: rules of an audience, such as "Sales, Hamburg". */
			: sprintf( __( 'This page reaches people who do not see the one above it: %s.', 'intrapress' ), implode( '; ', array_map( static fn ( Rule $rule ): string => $rule->label(), $rules ) ) );
	}

	/**
	 * Says that pages below another one have more readers.
	 *
	 * @since 0.1.0
	 *
	 * @param int $count Number of pages.
	 * @return string Sentence without HTML.
	 */
	public static function sentence_below( int $count ): string {
		/* translators: %s: number of pages. */
		return sprintf( _n( '%s page directly below this one reaches people who do not see this one.', '%s pages directly below this one reach people who do not see this one.', $count, 'intrapress' ), number_format_i18n( $count ) );
	}

	/**
	 * Says that a page cannot be compared with the one above it.
	 *
	 * @since 0.1.0
	 *
	 * @return string Sentence without HTML.
	 */
	public static function unknown(): string {
		return __( 'You may not edit the page above, so nothing is said here about whether this page has more readers.', 'intrapress' );
	}
}
