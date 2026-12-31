<?php
/**
 * Lists of locations and regions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Database\DB;
use IntraPress\Locations\Countries;
use IntraPress\Locations\Deletion;
use IntraPress\Locations\Field;
use IntraPress\Locations\Headquarters;
use IntraPress\Locations\Names;
use IntraPress\Locations\Post_Type;
use IntraPress\Locations\Time_Zones;
use IntraPress\Organization\Term_Deletion;
use IntraPress\Permissions\Scope;
use WP_Post;
use WP_Query;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Adapts the lists of WordPress for posts and terms: columns, filters, order, messages and help.
 *
 * @since 0.1.0
 */
final class Locations_Screen {

	/**
	 * Parameter of the filter by country.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const COUNTRY = 'intrapress_country';

	/**
	 * Parameter with the number of locations that were not deleted because they are in use.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const KEPT = 'intrapress_kept';

	/**
	 * Parameter that says that the headquarters was among the locations to delete.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const KEPT_HEADQUARTERS = 'intrapress_kept_headquarters';

	/**
	 * The headquarters, if this request kept it.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private static int $kept_headquarters = 0;

	/**
	 * Locations that this request kept.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private static int $kept = 0;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		$type = Post_Type::NAME;
		add_filter( "manage_{$type}_posts_columns", array( self::class, 'columns' ) );
		add_filter( "manage_edit-{$type}_sortable_columns", array( self::class, 'sortable_columns' ) );
		add_action( "manage_{$type}_posts_custom_column", array( self::class, 'show_column' ), 10, 2 );
		add_filter( "views_edit-{$type}", array( self::class, 'views' ) );
		add_filter( 'disable_months_dropdown', array( self::class, 'is_disabled' ), 10, 2 );
		add_filter( 'quick_edit_enabled_for_post_type', array( self::class, 'is_enabled' ), 10, 2 );
		add_action( 'restrict_manage_posts', array( self::class, 'show_filters' ), 10, 2 );
		add_action( 'pre_get_posts', array( self::class, 'filter' ) );
		add_filter( 'post_row_actions', array( self::class, 'row_actions' ), 10, 2 );
		add_filter( 'display_post_states', array( self::class, 'states' ), 10, 2 );
		add_filter( 'bulk_post_updated_messages', array( self::class, 'add_messages' ), 10, 2 );
		add_action( 'load-edit.php', array( self::class, 'load' ) );
		add_action( 'load-post.php', array( self::class, 'explain_refusals' ) );
		add_action( 'load-edit-tags.php', array( self::class, 'load' ) );
		add_filter( 'removable_query_args', array( self::class, 'add_removable_parameter' ) );

		$region = Post_Type::REGION;
		add_action( "{$region}_edit_form", array( Departments_Screen::class, 'explain_obstacle' ) );
		add_filter( "{$region}_row_actions", array( Departments_Screen::class, 'row_actions' ), 10, 2 );
		add_action( "after-{$region}-table", array( Term_Deletion::class, 'forget' ) );
	}

	/**
	 * Returns the columns of the list.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $columns Columns of WordPress; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function columns( mixed $columns ): mixed {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		// When a location was added is in the audit log.
		unset( $columns['date'] );
		$columns['title'] = __( 'Name', 'intrapress' );
		foreach ( array( Field::Country, Field::Time_Zone, Field::Languages ) as $field ) {
			$columns[ $field->value ] = $field->label();
		}

		return $columns;
	}

	/**
	 * Leaves the name as the only column to sort by.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $columns Sortable columns.
	 * @return mixed
	 */
	public static function sortable_columns( mixed $columns ): mixed {
		if ( is_array( $columns ) ) {
			unset( $columns['date'] );
			// Sorted by name from the start.
			$columns['title'] = array( 'title', false, __( 'Name', 'intrapress' ), __( 'Table ordered by Name.', 'intrapress' ), 'asc' );
		}

		return $columns;
	}

	/**
	 * Shows a cell of our columns.
	 *
	 * @since 0.1.0
	 *
	 * @param string $column  Column.
	 * @param int    $post_id ID of the location.
	 */
	public static function show_column( string $column, int $post_id ): void {
		$field = Field::tryFrom( $column );
		if ( null === $field ) {
			return;
		}
		if ( Field::Time_Zone === $field ) {
			$zone = Time_Zones::of( $post_id );
			/* translators: 1: time zone, such as Europe/Berlin, 2: the time there now. */
			echo esc_html( sprintf( __( '%1$s, now %2$s', 'intrapress' ), Time_Zones::name( $zone ), (string) wp_date( Audit_Log_Screen::format( 'time_format' ), null, $zone ) ) );
			return;
		}
		$text = $field->text( $post_id );
		echo '' === $text ? '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'None', 'intrapress' ) . '</span>' : esc_html( $text );
	}

	/**
	 * Adapts the links above the list: published locations are called active, as in the form.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $views Links.
	 * @return mixed
	 */
	public static function views( mixed $views ): mixed {
		if ( ! is_array( $views ) ) {
			return $views;
		}
		if ( is_string( $views['publish'] ?? null ) ) {
			// The text stands between the link and the number.
			$views['publish'] = preg_replace( '/(<a\b[^>]*>)[^<]*(?=<span)/', '$1' . esc_html__( 'Active', 'intrapress' ) . ' ', $views['publish'] );
		}

		return $views;
	}

	/**
	 * Disables the filter by month, which says when a location was added here.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $is_disabled Whether it is disabled.
	 * @param string $post_type   Post type.
	 * @return mixed
	 */
	public static function is_disabled( mixed $is_disabled, string $post_type ): mixed {
		return Post_Type::NAME === $post_type ? true : $is_disabled;
	}

	/**
	 * Disables Quick Edit. It has date, password and visibility, but none of the fields of a location.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $is_enabled Whether it is enabled.
	 * @param string $post_type  Post type.
	 * @return mixed
	 */
	public static function is_enabled( mixed $is_enabled, string $post_type ): mixed {
		return Post_Type::NAME === $post_type ? false : $is_enabled;
	}

	/**
	 * Reads a filter of the address.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the parameter.
	 * @return string Empty for none.
	 */
	private static function parameter( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; sanitized below.
		$value = wp_unslash( $_GET[ $name ] ?? '' );

		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}

	/**
	 * Shows the filters by region and country, if there is something to choose.
	 *
	 * @since 0.1.0
	 *
	 * @param string $post_type Post type.
	 * @param string $which     `top` or `bottom`.
	 */
	public static function show_filters( string $post_type, string $which ): void {
		if ( Post_Type::NAME !== $post_type || 'top' !== $which ) {
			return;
		}

		// WordPress uses the same two parameters for the links in the column.
		$region = wp_dropdown_categories(
			array(
				'taxonomy'        => Post_Type::REGION,
				'name'            => 'term',
				'id'              => 'intrapress-region',
				'value_field'     => 'slug',
				'selected'        => self::parameter( 'term' ),
				'show_option_all' => __( 'All regions', 'intrapress' ),
				'orderby'         => 'name',
				'hierarchical'    => true,
				'hide_if_empty'   => true,
				'echo'            => false,
			)
		);
		if ( '' !== $region ) {
			echo '<input type="hidden" name="taxonomy" value="' . esc_attr( Post_Type::REGION ) . '" />';
			echo '<label for="intrapress-region" class="screen-reader-text">' . esc_html__( 'Filter by region', 'intrapress' ) . '</label>';
			echo $region; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by WordPress.
		}

		$countries = self::countries_in_use();
		if ( array() !== $countries ) {
			echo '<label for="intrapress-country" class="screen-reader-text">' . esc_html__( 'Filter by country', 'intrapress' ) . '</label>';
			echo '<select name="' . esc_attr( self::COUNTRY ) . '" id="intrapress-country"><option value="">' . esc_html__( 'All countries', 'intrapress' ) . '</option>';
			foreach ( $countries as $code => $name ) {
				printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $code ), selected( self::parameter( self::COUNTRY ), $code, false ), esc_html( $name ) );
			}
			echo '</select>';
		}
	}

	/**
	 * Returns the countries that have a location, as WordPress collects the months of posts.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string> Code to name.
	 */
	private static function countries_in_use(): array {
		$wpdb = DB::wpdb();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- WordPress has no function for the values of a post meta.
		$codes = $wpdb->get_col( (string) $wpdb->prepare( 'SELECT DISTINCT m.meta_value FROM %i m JOIN %i p ON p.ID = m.post_id WHERE m.meta_key = %s AND p.post_type = %s', $wpdb->postmeta, $wpdb->posts, Field::Country->key(), Post_Type::NAME ) );

		return Names::sort( array_values( array_filter( $codes, static fn ( ?string $code ): bool => null !== $code && Countries::is_valid( $code ) ) ), array( Countries::class, 'name' ) );
	}

	/**
	 * Applies the filter by country, and sorts by name if nothing else was chosen.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 */
	public static function filter( WP_Query $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() || Post_Type::NAME !== $query->get( 'post_type' ) || 'edit-' . Post_Type::NAME !== get_current_screen()?->id ) {
			return;
		}
		if ( '' === self::parameter( 'orderby' ) ) {
			$query->set( 'orderby', 'title' );
			$query->set( 'order', 'ASC' );
		}
		$country = self::parameter( self::COUNTRY );
		if ( Countries::is_valid( $country ) ) {
			$query->set(
				'meta_query',
				array(
					array(
						'key'   => Field::Country->key(),
						'value' => $country,
					),
				)
			);
		}
	}

	/**
	 * Leaves out the links to the Trash and to delete a location for good if that would be refused, and adds the one for its pages.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $actions Links.
	 * @param WP_Post $post    Post.
	 * @return mixed
	 */
	public static function row_actions( mixed $actions, WP_Post $post ): mixed {
		if ( is_array( $actions ) && Headquarters::is( $post->ID ) ) {
			unset( $actions['trash'], $actions['delete'] );
		}
		if ( is_array( $actions ) && isset( $actions['delete'] ) && Post_Type::NAME === $post->post_type && false !== Deletion::is_used( $post->ID ) ) {
			unset( $actions['delete'] );
		}
		$link = is_array( $actions ) && Post_Type::NAME === $post->post_type && 'publish' === $post->post_status ? Suggested_Info_Pages_Screen::link( Scope::location( $post->ID ), $post->post_title ) : '';
		if ( '' !== $link && is_array( $actions ) ) {
			$actions['intrapress_pages'] = $link;
		}

		return $actions;
	}

	/**
	 * Says which location is the headquarters, and in the Trash why one cannot be deleted for good.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $states States behind the name.
	 * @param mixed $post   Post. WordPress 6.7 asks with null for an item of a menu whose post was deleted.
	 * @return mixed
	 */
	public static function states( mixed $states, mixed $post ): mixed {
		if ( ! is_array( $states ) || ! $post instanceof WP_Post ) {
			return $states;
		}
		if ( Headquarters::is( $post->ID ) ) {
			$states['intrapress_headquarters'] = __( 'Headquarters', 'intrapress' );
		}
		if ( Post_Type::NAME === $post->post_type && 'trash' === $post->post_status && false !== Deletion::is_used( $post->ID ) ) {
			$states['intrapress_used'] = __( 'In use', 'intrapress' );
		}

		return $states;
	}

	/**
	 * Adds the messages after something was done to several locations.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed              $messages Messages by post type.
	 * @param array<string, int> $counts   Numbers of locations.
	 * @return mixed
	 */
	public static function add_messages( mixed $messages, array $counts ): mixed {
		if ( is_array( $messages ) ) {
			$messages[ Post_Type::NAME ] = array(
				/* translators: %s: number of locations. */
				'updated'   => _n( '%s location updated.', '%s locations updated.', $counts['updated'], 'intrapress' ),
				/* translators: %s: number of locations. */
				'locked'    => _n( '%s location not updated, somebody is editing it.', '%s locations not updated, somebody is editing them.', $counts['locked'], 'intrapress' ),
				/* translators: %s: number of locations. */
				'deleted'   => _n( '%s location permanently deleted.', '%s locations permanently deleted.', $counts['deleted'], 'intrapress' ),
				/* translators: %s: number of locations. */
				'trashed'   => _n( '%s location moved to the Trash.', '%s locations moved to the Trash.', $counts['trashed'], 'intrapress' ),
				/* translators: %s: number of locations. */
				'untrashed' => _n( '%s location restored from the Trash.', '%s locations restored from the Trash.', $counts['untrashed'], 'intrapress' ),
			);
		}

		return $messages;
	}

	/**
	 * Lets WordPress stop with the reason if it cannot delete a location. By itself it stops with "Error in
	 * deleting the item".
	 *
	 * @since 0.1.0
	 */
	public static function explain_refusals(): void {
		add_filter( 'pre_trash_post', array( self::class, 'explain_refusal' ), PHP_INT_MAX, 2 );
		add_filter( 'pre_delete_post', array( self::class, 'explain_refusal' ), PHP_INT_MAX, 2 );
	}

	/**
	 * Stops with the reason.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $check Null if the deletion goes on.
	 * @param WP_Post $post  Post.
	 * @return mixed
	 */
	public static function explain_refusal( mixed $check, WP_Post $post ): mixed {
		if ( false === $check && Post_Type::NAME === $post->post_type ) {
			wp_die(
				/* translators: 1: name of the location, 2: reason, a whole sentence. */
				esc_html( sprintf( __( '%1$s: %2$s', 'intrapress' ), get_the_title( $post ), Deletion::refusal( $post->ID ) ) ),
				'',
				array(
					'response'  => 409,
					'back_link' => true,
				)
			);
		}

		return $check;
	}

	/**
	 * Keeps a location that is in use when several are deleted, and lets WordPress go on with the next one. By
	 * itself it stops at the first, so that a single one would block "Empty Trash" for all others forever.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $check Null if the deletion goes on.
	 * @param WP_Post $post  Post.
	 * @return mixed The post is what `wp_delete_post()` returns if all is well.
	 */
	public static function keep( mixed $check, WP_Post $post ): mixed {
		if ( false !== $check || Post_Type::NAME !== $post->post_type ) {
			return $check;
		}
		if ( Headquarters::is( $post->ID ) ) {
			self::$kept_headquarters = $post->ID;
		} else {
			++self::$kept;
		}

		return $post;
	}

	/**
	 * Corrects the numbers that WordPress passes on to the list after the deletion.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $location Address.
	 * @return mixed
	 */
	public static function count_kept( mixed $location ): mixed {
		if ( ! is_string( $location ) ) {
			return $location;
		}
		$location = remove_query_arg( array( self::KEPT, self::KEPT_HEADQUARTERS ), $location );
		$kept     = self::$kept + ( self::$kept_headquarters > 0 ? 1 : 0 );
		if ( 0 === $kept ) {
			return $location;
		}
		parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		$changes = array();
		// WordPress has one of the two in the address.
		foreach ( array( 'trashed', 'deleted' ) as $name ) {
			if ( is_numeric( $query[ $name ] ?? null ) ) {
				$changes[ $name ] = max( 0, (int) $query[ $name ] - $kept );
			}
		}
		if ( self::$kept > 0 ) {
			$changes[ self::KEPT ] = self::$kept;
		}
		if ( self::$kept_headquarters > 0 ) {
			$changes[ self::KEPT_HEADQUARTERS ] = 1;
			// The link "Undo" would fail over a location that is not in the Trash.
			if ( is_string( $query['ids'] ?? null ) ) {
				$changes['ids'] = implode( ',', array_diff( explode( ',', $query['ids'] ), array( (string) self::$kept_headquarters ) ) );
			}
		}

		return add_query_arg( $changes, $location );
	}

	/**
	 * Says how many locations were not deleted, and why.
	 *
	 * @since 0.1.0
	 */
	public static function show_kept(): void {
		if ( '1' === self::parameter( self::KEPT_HEADQUARTERS ) ) {
			wp_admin_notice(
				esc_html( Headquarters::refusal() ),
				array(
					'type'        => 'warning',
					'dismissible' => true,
				)
			);
		}
		$kept = absint( self::parameter( self::KEPT ) );
		if ( 0 === $kept ) {
			return;
		}
		/* translators: %s: number of locations. */
		$text = sprintf( _n( '%s location was not deleted.', '%s locations were not deleted.', $kept, 'intrapress' ), number_format_i18n( $kept ) );
		wp_admin_notice(
			esc_html( $text . ' ' . Deletion::refusal() ),
			array(
				'type'        => 'warning',
				'dismissible' => true,
			)
		);
	}

	/**
	 * Lets WordPress take the number out of the address once it was shown.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $parameters Parameters.
	 * @return mixed
	 */
	public static function add_removable_parameter( mixed $parameters ): mixed {
		if ( is_array( $parameters ) ) {
			$parameters[] = self::KEPT;
			$parameters[] = self::KEPT_HEADQUARTERS;
		}

		return $parameters;
	}

	/**
	 * Prepares the lists of locations and regions.
	 *
	 * @since 0.1.0
	 */
	public static function load(): void {
		$screen = get_current_screen();
		if ( null === $screen || Post_Type::NAME !== $screen->post_type ) {
			return;
		}

		if ( '' !== $screen->taxonomy && Post_Type::REGION !== $screen->taxonomy ) {
			return;
		}

		if ( 'edit-tags' === $screen->base ) {
			Term_Deletion::prime( Post_Type::REGION );
			$screen->add_help_tab(
				array(
					'id'      => 'overview',
					'title'   => __( 'Overview', 'intrapress' ),
					'content' => '<p>' . esc_html__( 'Regions group locations, for example by country or sales area, and can contain other regions. A location can be in several of them.', 'intrapress' ) . '</p>'
						. '<p>' . esc_html__( 'A region gives nobody rights. But if the settings of IntraPress allow it, a content can be meant for a region, and then its locations decide who sees the content.', 'intrapress' ) . '</p>'
						. '<p>' . esc_html__( 'Deleting a region keeps its locations. It cannot be deleted while a content is meant for it.', 'intrapress' ) . '</p>',
				)
			);
		} else {
			self::$kept              = 0;
			self::$kept_headquarters = 0;
			add_filter( 'pre_trash_post', array( self::class, 'keep' ), PHP_INT_MAX, 2 );
			add_filter( 'pre_delete_post', array( self::class, 'keep' ), PHP_INT_MAX, 2 );
			add_filter( 'wp_redirect', array( self::class, 'count_kept' ) );
			add_action( 'admin_notices', array( self::class, 'show_kept' ) );
			$screen->add_help_tab(
				array(
					'id'      => 'overview',
					'title'   => __( 'Overview', 'intrapress' ),
					'content' => '<p>' . esc_html__( 'Locations are the places at which people of your organization work. Only administrators see this list.', 'intrapress' ) . '</p>'
						. '<p>' . esc_html__( 'A location without a time zone of its own uses that of the site.', 'intrapress' ) . '</p>'
						. '<p>' . esc_html__( 'One location can be the headquarters. You choose it in the form of the location.', 'intrapress' ) . '</p>',
				)
			);
			$screen->add_help_tab(
				array(
					'id'      => 'deletion',
					'title'   => __( 'Deletion', 'intrapress' ),
					'content' => '<p>' . esc_html__( 'Moving a location to the Trash changes nothing for the people who are assigned to it. You can restore it with the status it had.', 'intrapress' ) . '</p>'
						. '<p>' . esc_html__( 'A location to which people are or were assigned cannot be deleted permanently, so that it can still be said later who worked where. The same holds as long as a department exists there or a content is meant for it.', 'intrapress' ) . '</p>',
				)
			);
		}
		self::add_help_sidebar( $screen );
	}

	/**
	 * Adds the link to the documentation.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Screen $screen Screen.
	 */
	public static function add_help_sidebar( WP_Screen $screen ): void {
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'For more information:', 'intrapress' ) . '</strong></p>'
			. '<p><a href="https://github.com/RamonKaes/intrapress/blob/main/docs/locations.md">' . esc_html__( 'Documentation on locations', 'intrapress' ) . '</a></p>'
		);
	}
}
