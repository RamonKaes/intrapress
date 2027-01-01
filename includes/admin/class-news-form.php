<?php
/**
 * What the form of a news item has beside those of other contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\News\Details;
use IntraPress\News\Field;
use IntraPress\News\Post_Type;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Meta box of the classic editor for urgent, pinned and the end, and the texts after saving. In the block editor a panel takes the place of the box.
 *
 * What is missing for an item to go live says `Content_Form`. An item that is out and is said to be urgent without an end does not count as urgent; the box says so.
 *
 * @since 0.1.0
 *
 * @phpstan-import-type Sent from Own_Fields
 */
final class News_Form implements Own_Fields {

	/**
	 * Name of the nonce, and start of the names of the fields.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const FORM = 'intrapress_news';

	/**
	 * Handle of the script for the block editor.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SCRIPT = 'intrapress-news-panel';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes_' . Post_Type::NAME, array( self::class, 'add' ) );
		Content_Form::add_fields( Post_Type::NAME, self::class );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue' ) );
		add_filter( 'post_updated_messages', array( self::class, 'add_messages' ) );
		add_filter( 'bulk_post_updated_messages', array( self::class, 'add_bulk_messages' ), 10, 2 );
	}

	/**
	 * Loads the panel of the block editor.
	 *
	 * @since 0.1.0
	 */
	public static function enqueue(): void {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( 'post' !== $screen?->base || Post_Type::NAME !== $screen->post_type ) {
			return;
		}
		wp_enqueue_script(
			self::SCRIPT,
			plugins_url( 'assets/js/news-panel.js', \IntraPress\PLUGIN_FILE ),
			array( 'wp-components', 'wp-data', 'wp-editor', 'wp-element', 'wp-i18n', 'wp-plugins' ),
			\IntraPress\VERSION,
			array( 'in_footer' => true )
		);
		wp_set_script_translations( self::SCRIPT, 'intrapress', \IntraPress\PLUGIN_DIR . '/languages' );
		$settings = array(
			'type' => Post_Type::NAME,
			'help' => self::help(),
		);
		wp_add_inline_script( self::SCRIPT, 'window.intrapressNews = ' . wp_json_encode( $settings, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}

	/**
	 * Adds the box.
	 *
	 * @since 0.1.0
	 */
	public static function add(): void {
		add_meta_box( 'intrapress-news', __( 'Place in lists', 'intrapress' ), array( self::class, 'show' ), Post_Type::NAME, 'side', 'core', array( '__back_compat_meta_box' => true ) );
	}

	/**
	 * Shows the box.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Item.
	 */
	public static function show( WP_Post $post ): void {
		$details = Details::of( $post->ID );
		wp_nonce_field( self::FORM . '_' . $post->ID, self::FORM . '_nonce', false );
		self::show_mark( Field::Urgent, $details->is_urgent, __( 'Stands in front of all others until its end.', 'intrapress' ) );
		self::show_mark( Field::Pinned, $details->is_pinned, __( 'Stands in front of those that are not pinned.', 'intrapress' ) );
		$is_missing = $details->is_urgent && null === $details->end;
		Content_Form::show_label( self::FORM . '-end', Field::End->label() );
		printf(
			'<input type="datetime-local" name="%1$s[end]" id="%1$s-end" value="%2$s" aria-describedby="%1$s-end-help%3$s" />',
			esc_attr( self::FORM ),
			esc_attr( null === $details->end ? '' : get_date_from_gmt( $details->end, 'Y-m-d\TH:i' ) ),
			esc_attr( $is_missing ? ' ' . self::FORM . '-end-missing' : '' )
		);
		if ( $is_missing ) {
			printf( '<p id="%1$s-end-missing"><strong>%2$s</strong></p>', esc_attr( self::FORM ), esc_html__( 'Without an end it does not count as urgent.', 'intrapress' ) );
		}
		printf( '<p class="description" id="%1$s-end-help">%2$s</p>', esc_attr( self::FORM ), esc_html( self::help() ) );
	}

	/**
	 * Returns what happens at the end, and in which time zone it is, for both editors.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function help(): string {
		/* translators: %s: time zone of the site, such as "Europe/Berlin" or "+02:00". */
		return sprintf( __( 'Then it leaves all lists. Those it is meant for still find it by search and link. Time zone: %s.', 'intrapress' ), wp_timezone_string() );
	}

	/**
	 * Shows a checkbox.
	 *
	 * @since 0.1.0
	 *
	 * @param Field  $field Field.
	 * @param bool   $is    Whether it is set.
	 * @param string $help  What it does.
	 */
	private static function show_mark( Field $field, bool $is, string $help ): void {
		printf(
			'<p><label><input type="checkbox" name="%1$s[%2$s]" value="1" aria-describedby="%1$s-%2$s-help"%3$s /> %4$s</label></p><p class="description" id="%1$s-%2$s-help">%5$s</p>',
			esc_attr( self::FORM ),
			esc_attr( $field->value ),
			checked( $is, true, false ),
			esc_html( $field->label() ),
			esc_html( $help )
		);
	}

	/**
	 * Tells that an item gets no audience by itself.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the item.
	 * @return bool
	 */
	public static function gives_audience( int $post_id ): bool {
		return false;
	}

	/**
	 * Offers no other audience.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the news item.
	 * @return array{label: string, help: string}|null
	 */
	public static function offered_audience( int $post_id ): ?array {
		return null;
	}

	/**
	 * Adds nothing to what was sent.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id ID of the item.
	 * @param array   $sent    What was sent.
	 * @param mixed[] $postarr Slashed data as it was handed to WordPress.
	 * @return array
	 *
	 * @phpstan-param Sent $sent
	 * @phpstan-return Sent
	 */
	public static function fill( int $post_id, array $sent, array $postarr ): array {
		return $sent;
	}

	/**
	 * Has nothing to say about what was not done, besides what `Content_Form` says.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the item.
	 * @return list<string>
	 */
	public static function refused( int $post_id ): array {
		return array();
	}

	/**
	 * Returns the sentences for a name. There are none.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function explain( string $name ): string {
		return '';
	}

	/**
	 * Stores what was sent. WordPress has checked its own nonce before; this one says that the fields come from this box. `Content_Form` has asked for the right to edit the item before anything was changed: whoever takes the last audience away can have lost it by now.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $post_id   ID of the item.
	 * @param bool $stays_out Not used: none of the fields is needed for it.
	 * @return bool False if it could not be stored as it was sent.
	 */
	public static function save( int $post_id, bool $stays_out ): bool {
		$nonce = sanitize_key( wp_unslash( $_POST[ self::FORM . '_nonce' ] ?? '' ) );
		if ( $post_id < 1 || false === wp_verify_nonce( $nonce, self::FORM . '_' . $post_id ) ) {
			return true;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only a one and a date are taken from it.
		$sent = wp_unslash( $_POST[ self::FORM ] ?? array() );
		$sent = is_array( $sent ) ? $sent : array();
		$end  = is_string( $sent['end'] ?? null ) ? $sent['end'] : '';

		return ( new Details( '1' === ( $sent['urgent'] ?? '' ), '1' === ( $sent['pinned'] ?? '' ), '' === $end ? null : self::moment( $end ) ?? Details::of( $post_id )->end ) )->store( $post_id );
	}

	/**
	 * Reads a moment in the time zone of the site, as browsers send it.
	 *
	 * @since 0.1.0
	 *
	 * @param string $value Value of the field.
	 * @return string|null In UTC as it is stored, or null if it is none.
	 */
	private static function moment( string $value ): ?string {
		if ( 1 !== preg_match( '/^(\d{4})-(\d{2})-(\d{2})T([01]\d|2[0-3]):([0-5]\d)/', $value, $found ) || ! wp_checkdate( (int) $found[2], (int) $found[3], (int) $found[1], $value ) ) {
			return null;
		}

		return Details::moment( (int) strtotime( get_gmt_from_date( "$found[1]-$found[2]-$found[3] $found[4]:$found[5]:00" ) . ' UTC' ) );
	}

	/**
	 * Adds the messages after saving. Those of WordPress speak of posts.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $messages Messages by post type.
	 * @return mixed
	 */
	public static function add_messages( mixed $messages ): mixed {
		$post = get_post();
		if ( ! is_array( $messages ) || ! $post instanceof WP_Post || Post_Type::NAME !== $post->post_type ) {
			return $messages;
		}
		$link    = static fn ( string $address, string $text ): string => sprintf( ' <a href="%1$s">%2$s</a>', esc_url( $address ), esc_html( $text ) );
		$view    = $link( (string) get_permalink( $post ), __( 'View news item', 'intrapress' ) );
		$preview = $link( (string) get_preview_post_link( $post ), __( 'Preview news item', 'intrapress' ) );
		/* translators: 1: date, 2: time. */
		$start = sprintf( __( 'News item scheduled for %1$s, %2$s.', 'intrapress' ), get_the_date( '', $post ), get_the_time( '', $post ) );

		$messages[ Post_Type::NAME ] = array(
			0  => '',
			1  => esc_html__( 'News item updated.', 'intrapress' ) . $view,
			2  => esc_html__( 'Custom field updated.', 'intrapress' ),
			3  => esc_html__( 'Custom field deleted.', 'intrapress' ),
			4  => esc_html__( 'News item updated.', 'intrapress' ),
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nothing is changed.
			5  => isset( $_GET['revision'] ) ? esc_html__( 'News item restored to an earlier revision.', 'intrapress' ) : false,
			6  => esc_html__( 'News item published.', 'intrapress' ) . $view,
			7  => esc_html__( 'News item saved.', 'intrapress' ),
			8  => esc_html__( 'News item submitted for review.', 'intrapress' ) . $preview,
			9  => esc_html( $start ) . $preview,
			10 => esc_html__( 'News item saved as a draft.', 'intrapress' ) . $preview,
		);

		return $messages;
	}

	/**
	 * Adds the messages after something was done with several items.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed              $messages Messages by post type.
	 * @param array<string, int> $counts   Numbers of items.
	 * @return mixed
	 */
	public static function add_bulk_messages( mixed $messages, array $counts = array() ): mixed {
		if ( is_array( $messages ) ) {
			$counts += array_fill_keys( array( 'updated', 'locked', 'deleted', 'trashed', 'untrashed' ), 0 );

			$messages[ Post_Type::NAME ] = array(
				/* translators: %s: number of news items. */
				'updated'   => _n( '%s news item updated.', '%s news items updated.', $counts['updated'], 'intrapress' ),
				/* translators: %s: number of news items. */
				'locked'    => _n( '%s news item not updated, somebody is editing it.', '%s news items not updated, somebody is editing them.', $counts['locked'], 'intrapress' ),
				/* translators: %s: number of news items. */
				'deleted'   => _n( '%s news item permanently deleted.', '%s news items permanently deleted.', $counts['deleted'], 'intrapress' ),
				/* translators: %s: number of news items. */
				'trashed'   => _n( '%s news item moved to the Trash.', '%s news items moved to the Trash.', $counts['trashed'], 'intrapress' ),
				/* translators: %s: number of news items. */
				'untrashed' => _n( '%s news item restored from the Trash.', '%s news items restored from the Trash.', $counts['untrashed'], 'intrapress' ),
			);
		}

		return $messages;
	}
}
