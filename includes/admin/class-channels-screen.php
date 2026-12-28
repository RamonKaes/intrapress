<?php
/**
 * Channels of the news in the admin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Capabilities;
use IntraPress\News\Channels;
use IntraPress\News\Post_Type;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Adapts the screen of WordPress for the channels, their box in the classic editor and their filter in the list of the news.
 *
 * WordPress counts the items of each category and offers those that are used most. Both would tell of items somebody does not see, so the numbers are always 0 and are not shown here.
 *
 * @since 0.1.0
 */
final class Channels_Screen {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		$name = Channels::NAME;
		add_filter( "manage_edit-{$name}_columns", array( Positions_Screen::class, 'columns' ) );
		add_filter( "manage_edit-{$name}_sortable_columns", array( Departments_Screen::class, 'sortable_columns' ) );
		add_filter( 'term_updated_messages', array( self::class, 'add_messages' ) );
		add_action( 'load-edit-tags.php', array( self::class, 'add_help' ) );
		add_action( 'load-term.php', array( self::class, 'add_help' ) );
		add_action( 'restrict_manage_posts', array( self::class, 'show_filter' ), 11, 2 );
	}

	/**
	 * Shows the box of the classic editor: that of WordPress without the tab for the channels that are used most.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Item.
	 */
	public static function show_box( WP_Post $post ): void {
		$name = Channels::NAME;
		if ( ! self::has_some() ) {
			echo '<p>' . esc_html__( 'There are no channels yet.', 'intrapress' );
			if ( current_user_can( Capabilities::MANAGE_CHANNELS ) ) {
				printf( ' <a href="%s">%s</a>', esc_url( admin_url( "edit-tags.php?taxonomy=$name&post_type=" . Post_Type::NAME ) ), esc_html__( 'Add a channel', 'intrapress' ) );
			}
			echo '</p>';

			return;
		}
		// The empty one says that the box was there, also if nothing is chosen.
		printf( '<div class="categorydiv"><div class="tabs-panel"><input type="hidden" name="tax_input[%1$s][]" value="0" /><ul id="%1$schecklist" class="categorychecklist form-no-clear">', esc_attr( $name ) );
		wp_terms_checklist(
			$post->ID,
			array(
				'taxonomy'     => $name,
				'popular_cats' => array(),
			)
		);
		echo '</ul></div></div>';
	}

	/**
	 * Tells whether there is a channel to choose.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	private static function has_some(): bool {
		$found = get_terms(
			array(
				'taxonomy'   => Channels::NAME,
				'hide_empty' => false,
				'number'     => 1,
				'fields'     => 'ids',
			)
		);

		return is_array( $found ) && array() !== $found;
	}

	/**
	 * Shows the filter of the list. WordPress uses the same two parameters for the links in the column.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type  Post type.
	 * @param string $which `top` or `bottom`.
	 */
	public static function show_filter( string $type, string $which ): void {
		if ( Post_Type::NAME !== $type || 'top' !== $which || ! Channels::is_on() || ! self::has_some() ) {
			return;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; sanitized below.
		$chosen = wp_unslash( $_GET['term'] ?? '' );
		echo '<input type="hidden" name="taxonomy" value="' . esc_attr( Channels::NAME ) . '" />';
		echo '<label for="intrapress-channel" class="screen-reader-text">' . esc_html__( 'Filter by channel', 'intrapress' ) . '</label>';
		wp_dropdown_categories(
			array(
				'taxonomy'        => Channels::NAME,
				'name'            => 'term',
				'id'              => 'intrapress-channel',
				'value_field'     => 'slug',
				'selected'        => is_string( $chosen ) ? sanitize_title( $chosen ) : '',
				'show_option_all' => __( 'All channels', 'intrapress' ),
				'orderby'         => 'name',
				'hierarchical'    => true,
				'hide_empty'      => false,
			)
		);
	}

	/**
	 * Adds the messages after saving. Those of WordPress speak of items.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $messages Messages by taxonomy.
	 * @return mixed
	 */
	public static function add_messages( mixed $messages ): mixed {
		if ( is_array( $messages ) ) {
			$messages[ Channels::NAME ] = array(
				0 => '',
				1 => __( 'Channel added.', 'intrapress' ),
				2 => __( 'Channel deleted.', 'intrapress' ),
				3 => __( 'Channel updated.', 'intrapress' ),
				4 => __( 'Channel not added. It needs a name that no other channel beside it has.', 'intrapress' ),
				5 => __( 'Channel not updated. It needs a name, and a slug that no other channel has.', 'intrapress' ),
				6 => __( 'Channels deleted.', 'intrapress' ),
			);
		}

		return $messages;
	}

	/**
	 * Adds the help to the list and the form.
	 *
	 * @since 0.1.0
	 */
	public static function add_help(): void {
		$screen = get_current_screen();
		if ( null === $screen || Channels::NAME !== $screen->taxonomy ) {
			return;
		}
		$screen->add_help_tab(
			array(
				'id'      => 'overview',
				'title'   => __( 'Overview', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Channels sort the news, for example into Staff Magazine and IT Notices. Whoever writes an item chooses its channels. Who sees the item is decided by its audience alone.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Everybody in the intranet can read the names of all channels, so choose names that tell nothing confidential.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'If you delete a channel, its news items stay. How many there are is not shown, since that would tell of items you do not see.', 'intrapress' ) . '</p>',
			)
		);
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'For more information:', 'intrapress' ) . '</strong></p>'
			. '<p><a href="https://github.com/RamonKaes/intrapress/blob/main/docs/news.md">' . esc_html__( 'Documentation on news', 'intrapress' ) . '</a></p>'
		);
	}
}
