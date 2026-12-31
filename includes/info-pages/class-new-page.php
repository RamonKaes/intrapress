<?php
/**
 * What a new info page begins with.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Audience\Areas;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Rules;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Capabilities;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use IntraPress\Visibility\Known_Ids;
use WP_Error;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Says for whom a new page is meant and where it stands if nobody has said so.
 *
 * A page is new as long as it has no area. The status does not tell: the block editor saves by itself after a minute, and the page is a draft then. Once it has an area, nothing comes by itself any more, or the audience would change without a word.
 *
 * Whoever saves a page puts this into what they save, before anything is checked. `Audience\Editor` knows nothing of it, since a program says what it wants.
 *
 * @since 0.1.0
 */
final class New_Page {

	/**
	 * Tells whether a page has no area yet.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the page.
	 * @return bool False if that cannot be read.
	 */
	public static function is_new( int $post_id ): bool {
		return array() === Term_Store::stored( $post_id, Senders::TAXONOMY );
	}

	/**
	 * Returns what will stand above a page that gets an area: what was chosen, if it can stand there. One in the Trash gives nothing, see `Places::above()`.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area   Area of the page.
	 * @param int   $chosen ID of the page that was chosen, 0 for none.
	 * @return int ID, or 0 if the page goes to the top.
	 */
	public static function above( Scope $area, int $chosen ): int {
		$is_possible = $chosen > 0 && 'trash' !== get_post_status( $chosen ) && Known_Ids::NONE !== Known_Ids::post( $chosen ) && null === Place::refusal( array( Senders::key( $area ) ), $chosen );

		return $is_possible ? $chosen : 0;
	}

	/**
	 * Returns the audience a page gets: below another page the one of that, otherwise the one its area gives.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area  Area of the page.
	 * @param int   $above ID of the page above, 0 for none.
	 * @return list<Rule>|WP_Error|null Null if whoever is logged in may not write to anybody in the name of the area.
	 */
	public static function audience( Scope $area, int $above ): array|WP_Error|null {
		return self::audience_of_above( $area, $above ) ?? self::audience_of_area( $area );
	}

	/**
	 * Returns the audience the page above gives.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area  Area of the page.
	 * @param int   $above ID of the page above, 0 for none.
	 * @return list<Rule>|WP_Error|null Null if it gives none. Who may not edit it is told only what applies to themselves, and gets none.
	 */
	public static function audience_of_above( Scope $area, int $above ): array|WP_Error|null {
		if ( $above < 1 || ! current_user_can( 'edit_post', $above ) ) {
			return null;
		}
		$keys = Audiences::keys( $above );
		if ( $keys instanceof WP_Error ) {
			return $keys;
		}
		$rules = Audiences::rules( $keys );
		// A rule for something that is archived by now stays where it is, but nobody could choose it again.
		$possible = array_values( array_filter( $rules, static fn ( Rule $rule ): bool => null === Rules::check( array( $rule ), array(), null ) ) );

		return array() !== $rules && array() === $possible ? null : self::first( $area, array( $possible ) );
	}

	/**
	 * Returns the audience an area gives.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area Area of the page.
	 * @return list<Rule>|WP_Error|null Null if whoever is logged in may not write to anybody in its name.
	 */
	public static function audience_of_area( Scope $area ): array|WP_Error|null {
		return self::first( $area, self::given( $area ) );
	}

	/**
	 * Returns the first audience that whoever is logged in may write to in the name of an area. Nobody is always allowed.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area    Area.
	 * @param array $choices Audiences.
	 * @return list<Rule>|WP_Error|null
	 *
	 * @phpstan-param list<list<Rule>> $choices
	 */
	private static function first( Scope $area, array $choices ): array|WP_Error|null {
		$may = Capabilities::may_address( Module::Info_Pages, $area );
		foreach ( $choices as $rules ) {
			$reached = Areas::of( $rules );
			if ( $reached instanceof WP_Error ) {
				return $reached;
			}
			if ( array() === $rules || $may( $reached ) ) {
				return $rules;
			}
		}

		return null;
	}

	/**
	 * Tells whether whoever is logged in can ask what a page would have in an area: they may write in its name, or edit the page, and it is there already.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area    Area.
	 * @param int   $post_id ID of the page, 0 for one that is not stored yet.
	 * @return bool
	 */
	public static function may_ask( Scope $area, int $post_id ): bool {
		if ( Capabilities::may_write_as( Module::Info_Pages )( $area, array() ) ) {
			return true;
		}
		$stored = $post_id > 0 && Post_Type::NAME === get_post_type( $post_id ) && current_user_can( 'edit_post', $post_id ) ? Senders::of( $post_id ) : null;

		return $stored instanceof Scope && $stored->equals( $area );
	}

	/**
	 * Returns the audiences an area gives, the first one that is allowed counts.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area Area.
	 * @return list<list<Rule>>
	 */
	private static function given( Scope $area ): array {
		$rules = match ( $area->type ) {
			Scope_Type::Organization, Scope_Type::Human_Resources => array( Rule::organization() ),
			Scope_Type::Location                                  => array( Rule::place( 0, $area->location_id ) ),
			// A right does not reach a sub-department that inherits none.
			Scope_Type::Department, Scope_Type::Team              => array( Rule::place( $area->id, $area->location_id ), Rule::place( $area->id, $area->location_id, with_sub_departments: false ) ),
			default                                               => array(),
		};

		return array_map( static fn ( Rule $rule ): array => array( $rule ), array_values( array_filter( $rules ) ) );
	}

	/**
	 * Returns the number with which a page stands last among those that whoever is logged in sees beside it. That of a hidden page would tell that there is one.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area  Area of the page.
	 * @param int   $above ID of the page above, 0 for none.
	 * @return int
	 */
	public static function order( Scope $area, int $above ): int {
		$query = new WP_Query(
			array(
				'post_type'      => Post_Type::NAME,
				'post_status'    => 'any',
				'post_parent'    => $above,
				'posts_per_page' => 1,
				'orderby'        => 'menu_order',
				'order'          => 'DESC',
				'no_found_rows'  => true,
				'tax_query'      => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- One page of one area, and only when a page is new.
					array(
						'taxonomy' => Senders::TAXONOMY,
						'field'    => 'slug',
						'terms'    => Senders::key( $area ),
					),
				),
			)
		);
		$last  = $query->posts[0] ?? null;

		return 1 + ( $last instanceof WP_Post ? max( 0, $last->menu_order ) : 0 );
	}
}
