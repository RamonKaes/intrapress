<?php
/**
 * List of the info pages of one area.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Audience\Senders;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use WP_Query;
use WP_Rewrite;

defined( 'ABSPATH' ) || exit;

/**
 * Gives each area a list at `/info/location-3/`. It is the archive of the type, limited to the area.
 *
 * An area without a page for whoever is logged in and one that does not exist are the same: a list nobody finds anything in. So the answer cannot tell which of them it was.
 *
 * @since 0.1.0
 */
final class Area_Page {

	/**
	 * Name of the query variable with the key of the area, as in the filter of the list in the admin.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const VARIABLE = 'intrapress_area';

	/**
	 * Keys as they stand in an address, as `Senders::key()` writes them. Everything else below `/info/` is left to WordPress.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const KEYS = 'organization|human_resources|(?:location|committee)-[1-9][0-9]*|department-[1-9][0-9]*(?:-location-[1-9][0-9]*)?';

	/**
	 * Value of `post__in` for a list with nothing in it.
	 *
	 * @since 0.1.0
	 *
	 * @var list<int>
	 */
	private const NOTHING = array( 0 );

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'add_address' ) );
		add_filter( 'query_vars', array( self::class, 'allow_variable' ) );
		add_action( 'pre_get_posts', array( self::class, 'limit' ) );
		add_filter( 'pre_handle_404', array( self::class, 'say_not_found' ), 10, 2 );
		add_filter( 'post_type_archive_title', array( self::class, 'name' ), 10, 2 );
		add_filter( 'get_the_archive_title_prefix', array( self::class, 'prefix' ) );
		add_filter( 'document_title_parts', array( self::class, 'name_document' ) );
	}

	/**
	 * Adds the addresses, in the form in which `register_post_type()` adds those of an archive. They come and go with the module, see `Rewrite_Rules`.
	 *
	 * @since 0.1.0
	 */
	public static function add_address(): void {
		$rewrite = $GLOBALS['wp_rewrite'] ?? null;
		if ( ! $rewrite instanceof WP_Rewrite || ! Module::Info_Pages->is_on() ) {
			return;
		}
		$start = $rewrite->root . Post_Type::SLUG . '/(' . self::KEYS . ')/';
		$query = 'index.php?post_type=' . Post_Type::NAME . '&' . self::VARIABLE . '=$matches[1]';
		add_rewrite_rule( "$start?$", $query, 'top' );
		add_rewrite_rule( "$start$rewrite->pagination_base/([0-9]{1,})/?$", "$query&paged=\$matches[2]", 'top' );
	}

	/**
	 * Lets an address name the area.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $names Names of query variables.
	 * @return mixed
	 */
	public static function allow_variable( mixed $names ): mixed {
		return is_array( $names ) && Module::Info_Pages->is_on() ? array( ...$names, self::VARIABLE ) : $names;
	}

	/**
	 * Returns the address of the list of an area. It is there also if nobody finds anything in it.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key Key of the area.
	 * @return string Empty while the module is off.
	 */
	public static function link( string $key ): string {
		$archive = get_post_type_archive_link( Post_Type::NAME );
		if ( ! is_string( $archive ) || '' === $archive ) {
			return '';
		}
		// As `get_post_type_archive_link()` decides it.
		if ( ! get_option( 'permalink_structure' ) || ! is_array( get_post_type_object( Post_Type::NAME )?->rewrite ) ) {
			return add_query_arg( self::VARIABLE, $key, $archive );
		}
		// Another plugin can add something to the address, such as the language.
		list( $path, $rest ) = explode( '?', $archive, 2 ) + array( '', '' );

		return user_trailingslashit( trailingslashit( $path ) . $key, 'post_type_archive' ) . ( '' === $rest ? '' : "?$rest" );
	}

	/**
	 * Returns the key of the area a query asks for.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $query Query, a `WP_Query`.
	 * @return mixed Empty for none, and for every query but the one for the archive.
	 */
	private static function asked( mixed $query ): mixed {
		return $query instanceof WP_Query && ! is_admin() && $query->is_main_query() && $query->is_post_type_archive( Post_Type::NAME ) ? $query->get( self::VARIABLE ) : '';
	}

	/**
	 * Returns the area whose list is shown.
	 *
	 * @since 0.1.0
	 *
	 * @return Scope|null Null everywhere else, also where the answer is 404, and for a search in the area, which WordPress names and shows as a search.
	 */
	public static function current(): ?Scope {
		$query = $GLOBALS['wp_query'] ?? null;
		$key   = $query instanceof WP_Query && $query->is_search() ? '' : self::asked( $query );

		return is_string( $key ) ? Senders::from_key( $key ) : null;
	}

	/**
	 * Limits the archive to the pages of the area, in the order in which readers go through them.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $query Query, a `WP_Query`.
	 */
	public static function limit( mixed $query ): void {
		$key = self::asked( $query );
		if ( '' === $key || ! $query instanceof WP_Query ) {
			return;
		}
		$area = is_string( $key ) ? Senders::from_key( $key ) : null;
		$ids  = null === $area ? array() : Branches::of( $area )->ids();
		$query->set( 'post__in', array() === $ids ? self::NOTHING : $ids );
		$query->set( 'orderby', 'post__in' );
	}

	/**
	 * Answers with 404 if the area has no page for whoever is logged in. WordPress does not for an archive, since its type exists. These are the steps it takes for every other address it does not know.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $is_handled Whether another plugin has answered.
	 * @param mixed $query      Query, a `WP_Query`.
	 * @return mixed
	 */
	public static function say_not_found( mixed $is_handled, mixed $query = null ): mixed {
		if ( false !== $is_handled || ! $query instanceof WP_Query || '' === self::asked( $query ) || self::NOTHING !== $query->get( 'post__in' ) ) {
			return $is_handled;
		}
		$query->set_404();
		status_header( 404 );
		nocache_headers();

		return true;
	}

	/**
	 * Names the area in the title of the archive, and in the breadcrumbs of WordPress.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $title Title, HTML.
	 * @param mixed $type  Name of the post type.
	 * @return mixed
	 */
	public static function name( mixed $title, mixed $type = '' ): mixed {
		$area = Post_Type::NAME === $type ? self::current() : null;

		return null === $area ? $title : esc_html( Senders::name( $area ) );
	}

	/**
	 * Says in front of the name what the list has, unless a theme leaves out what stands there.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $prefix What stands in front of the title of an archive.
	 * @return mixed
	 */
	public static function prefix( mixed $prefix ): mixed {
		return '' === $prefix || null === self::current() ? $prefix : esc_html__( 'Info Pages:', 'intrapress' );
	}

	/**
	 * Says the same in the title of the document.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $parts Parts of the title.
	 * @return mixed
	 */
	public static function name_document( mixed $parts ): mixed {
		$area = is_array( $parts ) ? self::current() : null;
		if ( null !== $area ) {
			/* translators: %s: name of an area, such as "Sales, Hamburg". */
			$parts['title'] = sprintf( __( 'Info Pages: %s', 'intrapress' ), Senders::name( $area ) );
		}

		return $parts;
	}
}
