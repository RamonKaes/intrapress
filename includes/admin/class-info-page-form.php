<?php
/**
 * Place, responsible person and review date in the form of an info page, and the messages about info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Days;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Publication;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Capabilities;
use IntraPress\Info_Pages\Details;
use IntraPress\Info_Pages\Field;
use IntraPress\Info_Pages\More_Readers;
use IntraPress\Info_Pages\New_Page;
use IntraPress\Info_Pages\Place;
use IntraPress\Info_Pages\Places;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Info_Pages\Responsible;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Tree;
use IntraPress\Visibility\Tree_Queries;
use Closure;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * The box of the classic editor.
 *
 * The page above and the order have the names WordPress uses for them, so it stores them itself. There is no script, so the choice of the page above cannot follow the area: it has the pages of the area the page has.
 *
 * @since 0.1.0
 *
 * @phpstan-import-type Sent from Own_Fields
 */
final class Info_Page_Form implements Own_Fields {

	/**
	 * Name of the nonce, and start of the names of the fields.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const FORM = 'intrapress_info_page';

	/**
	 * Handle of the script for the block editor.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const SCRIPT = 'intrapress-info-page-panel';

	/**
	 * Pages that had no area when they were saved in this request.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, true>
	 */
	private static array $new = array();

	/**
	 * What was not stored of a page in this request, as names for `explain()`.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, list<string>>
	 */
	private static array $refused = array();

	/**
	 * Pages for which the audience of the page above was to be taken over in this request, and there was none.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, true>
	 */
	private static array $not_taken = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes_' . Post_Type::NAME, array( self::class, 'add' ) );
		add_action( 'enqueue_block_editor_assets', array( self::class, 'enqueue' ) );
		Content_Form::add_fields( Post_Type::NAME, self::class );
		// Before `Tree_Views` adds something to it.
		add_filter( 'wp_dropdown_pages', array( self::class, 'leave_out_parent' ), 5, 2 );
		add_filter( 'post_updated_messages', array( self::class, 'add_messages' ) );
		add_filter( 'bulk_post_updated_messages', array( self::class, 'add_bulk_messages' ), 10, 2 );
		add_action( 'admin_notices', array( self::class, 'show_more_readers' ) );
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
			plugins_url( 'assets/js/info-page-panel.js', \IntraPress\PLUGIN_FILE ),
			array( 'wp-a11y', 'wp-api-fetch', 'wp-components', 'wp-data', 'wp-editor', 'wp-element', 'wp-html-entities', 'wp-i18n', 'wp-notices', 'wp-plugins' ),
			\IntraPress\VERSION,
			array( 'in_footer' => true )
		);
		wp_set_script_translations( self::SCRIPT, 'intrapress', \IntraPress\PLUGIN_DIR . '/languages' );
		wp_add_inline_script( self::SCRIPT, 'window.intrapressInfoPage = ' . wp_json_encode( self::settings( (int) get_the_ID() ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES ) . ';', 'before' );
	}

	/**
	 * Returns what the panel needs to know at once.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the page.
	 * @return array<string, mixed>
	 */
	private static function settings( int $post_id ): array {
		$choices = Sender_Choices::of( get_current_user_id(), Module::Info_Pages );
		$own     = wp_get_current_user();
		$may     = Responsible::can_be_chosen( $own->ID );
		$page    = $post_id > 0 ? get_post( $post_id ) : null;

		return array(
			'type'        => Post_Type::NAME,
			'id'          => $post_id,
			'separator'   => wp_get_list_item_separator(),
			'only'        => $choices instanceof WP_Error ? '' : $choices->only,
			'me'          => array(
				'id'   => $may ? $own->ID : 0,
				'name' => $may ? $own->display_name : '',
			),
			'canSearch'   => current_user_can( Capabilities::READ_SOME_ASSIGNMENTS ),
			'standing'    => $page instanceof WP_Post ? Places::standing( $page ) : '',
			'staying'     => Places::staying( $post_id ),
			'several'     => self::several(),
			'firstReview' => Details::first_review(),
			'today'       => current_datetime()->format( 'Y-m-d' ),
			'first'       => Days::FIRST,
			'last'        => Days::LAST,
		);
	}

	/**
	 * Adds the box.
	 *
	 * @since 0.1.0
	 */
	public static function add(): void {
		add_meta_box( 'intrapress-info-page', __( 'Place and responsibility', 'intrapress' ), array( self::class, 'show' ), Post_Type::NAME, 'side', 'core', array( '__back_compat_meta_box' => true ) );
	}

	/**
	 * Leaves out the choice WordPress shows if the theme has templates for info pages. It would name pages of every area, and stand in the form a second time.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html      HTML of the choice.
	 * @param mixed $arguments Arguments for it.
	 * @return mixed
	 */
	public static function leave_out_parent( mixed $html, mixed $arguments = array() ): mixed {
		return is_array( $arguments ) && 'parent_id' === ( $arguments['name'] ?? '' ) && Post_Type::NAME === ( $arguments['post_type'] ?? '' ) ? '' : $html;
	}

	/**
	 * Shows the box.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Page.
	 */
	public static function show( WP_Post $post ): void {
		$is_new = New_Page::is_new( $post->ID );
		wp_nonce_field( self::FORM . '_' . $post->ID, self::FORM . '_nonce', false );
		self::show_place( $post, $is_new );
		self::show_care( $post->ID, $is_new );
	}

	/**
	 * Shows the page above and the order.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post   Page.
	 * @param bool    $is_new Whether it has no area yet.
	 */
	private static function show_place( WP_Post $post, bool $is_new ): void {
		$area = Senders::of( $post->ID );
		if ( null === $area ) {
			$choices = Sender_Choices::of( get_current_user_id(), Module::Info_Pages );
			$area    = $choices instanceof WP_Error ? $choices : Senders::from_key( $choices->only );
		}
		if ( $area instanceof Scope ) {
			$above   = (int) Places::above( $post );
			$places  = Places::of( $area, $post->ID );
			$shown   = in_array( $above, array_column( $places, 'id' ), true ) ? $above : 0;
			$options = Choices::option( 0, __( 'None, it stands at the top level', 'intrapress' ), $shown );
			foreach ( $places as $place ) {
				$options .= Choices::option( $place['id'], str_repeat( "\u{00A0}", 3 * $place['level'] ) . $place['title'], $shown );
			}
			Content_Form::show_label( 'parent_id', __( 'Parent', 'intrapress' ) );
			// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- `Choices::option()` escapes the options.
			printf( '<select name="parent_id" id="parent_id" class="widefat" aria-describedby="%1$s-above-help">%2$s</select>', esc_attr( self::FORM ), $options );
			// Whoever saves an old form means what they have chosen in it, see `Tree_Changes`.
			printf( '<input type="hidden" name="%1$s" value="%2$d" />', esc_attr( Tree_Queries::SHOWN ), (int) $shown );
			// The choice does not have the page above if that belongs to another area than the only one somebody has.
			$standing = 0 === $shown ? Places::standing( $post ) : '';
			$help     = array(
				__( 'The pages of its area.', 'intrapress' ),
				match ( true ) {
					'' !== $standing                           => $standing,
					// Below a page without an area it can stay.
					$shown > 0 && New_Page::is_new( $shown )   => '',
					default                                    => __( 'With another area it goes to the top there.', 'intrapress' ),
				},
				Places::staying( $post->ID ),
				$shown > 0 && ! $is_new && ! current_user_can( 'edit_post', $shown ) ? More_Readers::unknown() : '',
			);
		} else {
			$help = array( Places::standing( $post ), $area instanceof WP_Error && array() !== Senders::several( $post->ID ) ? self::several() : '', __( 'Choose an area and save. Then the pages it can stand below are here.', 'intrapress' ) );
		}
		printf( '<p class="description" id="%1$s-above-help">%2$s</p>', esc_attr( self::FORM ), esc_html( implode( ' ', array_filter( $help ) ) ) );
		Content_Form::show_label( 'menu_order', __( 'Order', 'intrapress' ) );
		printf(
			'<input type="number" name="menu_order" id="menu_order" class="small-text" step="1" value="%1$s" aria-describedby="%2$s-order-help" /><p class="description" id="%2$s-order-help">%3$s</p>',
			esc_attr( $is_new && 0 === $post->menu_order ? '' : (string) $post->menu_order ),
			esc_attr( self::FORM ),
			esc_html( $is_new ? __( 'The smallest number stands first. Without one the page comes behind the others.', 'intrapress' ) : __( 'The smallest number stands first.', 'intrapress' ) )
		);
	}

	/**
	 * Says what becomes of the tree once one of several areas is chosen for a page, for both editors.
	 *
	 * @since 0.1.0
	 *
	 * @return string It is no HTML.
	 */
	private static function several(): string {
		return __( 'The page above and the pages below stay where they are if they belong to the area you choose. Otherwise this page goes to the top, and those below it move up.', 'intrapress' );
	}

	/**
	 * Shows the responsible person and the review date.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $post_id ID of the page.
	 * @param bool $is_new  Whether it has no area yet.
	 */
	private static function show_care( int $post_id, bool $is_new ): void {
		$details = Details::of( $post_id );
		$details = $is_new ? $details->filled() : $details;
		$person  = $details->person();
		$own     = wp_get_current_user();
		$options = null === $person ? Choices::option( '', __( '— Select —', 'intrapress' ), '' ) : Choices::option( $person->ID, $person->display_name, $person->ID );
		if ( $own->ID !== $person?->ID && Responsible::can_be_chosen( $own->ID ) ) {
			$options .= Choices::option( $own->ID, $own->display_name, '' );
		}
		$rules       = Audiences::of( $post_id );
		$is_outsider = null !== $person && is_array( $rules ) && array() !== $rules && false === Responsible::belongs_to( $person->ID, $rules );
		self::show_shown( 'responsible', (string) ( $person->ID ?? '' ) );
		Content_Form::show_label( self::FORM . '-responsible', Field::Responsible->label() );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- `Choices::option()` escapes the options.
		printf( '<select name="%1$s[responsible]" id="%1$s-responsible" class="widefat" aria-describedby="%3$s%1$s-responsible-help">%2$s</select>', esc_attr( self::FORM ), $options, esc_attr( $is_outsider ? self::FORM . '-outsider ' : '' ) );
		if ( $is_outsider ) {
			printf( '<p id="%1$s-outsider"><strong>%2$s</strong></p>', esc_attr( self::FORM ), esc_html( self::outsider( $person->display_name ) ) );
		}
		printf( '<p class="description" id="%1$s-responsible-help">%2$s</p>', esc_attr( self::FORM ), esc_html__( 'Readers see the name, so they know whom to tell about a mistake. It gives no right.', 'intrapress' ) );
		if ( current_user_can( Capabilities::READ_SOME_ASSIGNMENTS ) ) {
			Content_Form::show_label( self::FORM . '-person', __( 'Another responsible person', 'intrapress' ) );
			printf(
				'<input type="text" name="%1$s[person]" id="%1$s-person" class="widefat" autocapitalize="none" autocorrect="off" value="" aria-describedby="%1$s-person-help" /><p class="description" id="%1$s-person-help">%2$s</p>',
				esc_attr( self::FORM ),
				esc_html__( 'Username or email address.', 'intrapress' )
			);
		}
		self::show_shown( 'review', $details->review_date );
		Content_Form::show_label( self::FORM . '-review', Field::Review->label() );
		printf(
			'<input type="date" name="%1$s[review]" id="%1$s-review" min="%2$s" max="%3$s" value="%4$s" aria-describedby="%5$s%1$s-review-help" />',
			esc_attr( self::FORM ),
			esc_attr( Days::FIRST ),
			esc_attr( Days::LAST ),
			esc_attr( $details->review_date ),
			esc_attr( $details->is_due() ? self::FORM . '-due ' : '' )
		);
		if ( $details->is_due() ) {
			printf( '<p id="%1$s-due"><strong>%2$s</strong></p>', esc_attr( self::FORM ), esc_html__( 'Due for review', 'intrapress' ) );
		}
		printf( '<p class="description" id="%1$s-review-help">%2$s</p>', esc_attr( self::FORM ), esc_html( self::review_help() ) );
	}

	/**
	 * Keeps what a field shows, so that an old form takes nothing back that somebody else has changed.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name  Name of the field.
	 * @param string $value Value.
	 */
	private static function show_shown( string $name, string $value ): void {
		printf( '<input type="hidden" name="%1$s[%2$s_shown]" value="%3$s" />', esc_attr( self::FORM ), esc_attr( $name ), esc_attr( $value ) );
	}

	/**
	 * Says that the responsible person is not among the readers.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function outsider( string $name ): string {
		/* translators: %s: name of a person. */
		return sprintf( __( '%s does not belong to the audience. Being responsible does not let anybody see the page.', 'intrapress' ), $name );
	}

	/**
	 * Says what the review date does.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function review_help(): string {
		return __( 'From this day on the page is marked as due for review. Readers see no difference.', 'intrapress' );
	}

	/**
	 * Tells whether the audience of a page comes by itself.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the page.
	 * @return bool
	 */
	public static function gives_audience( int $post_id ): bool {
		return New_Page::is_new( $post_id );
	}

	/**
	 * Offers the audience of the page above, if the page has another one. For nobody only if it is not published: one that is needs an audience.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the page.
	 * @return array{label: string, help: string}|null
	 */
	public static function offered_audience( int $post_id ): ?array {
		$post  = get_post( $post_id );
		$area  = null === $post ? null : Senders::of( $post_id );
		$above = $area instanceof Scope && null !== $post ? New_Page::above( $area, (int) Places::above( $post ) ) : 0;
		$rules = $area instanceof Scope ? New_Page::audience_of_above( $area, $above ) : null;
		$own   = Audiences::of( $post_id );
		if ( null === $post || ! is_array( $rules ) || ! is_array( $own ) || self::keys( $rules ) === self::keys( $own ) || ( array() === $rules && Publication::is_out( $post->post_status ) ) ) {
			return null;
		}
		$labels = array_map( static fn ( Rule $rule ): string => $rule->label(), $rules );

		return array(
			'label' => __( 'Take over the audience of the page above', 'intrapress' ),
			'help'  => implode(
				' ',
				array_filter(
					array(
						/* translators: %s: rules of an audience, such as "Sales, Hamburg". */
						sprintf( __( 'It is: %s.', 'intrapress' ), array() === $labels ? __( 'Nobody', 'intrapress' ) : implode( '; ', $labels ) ),
						More_Readers::sentence( More_Readers::rules( $own, $above ) ),
					)
				)
			),
		);
	}

	/**
	 * Returns the keys of rules in the same order each time.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[] $rules Rules.
	 * @return list<string>
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	private static function keys( array $rules ): array {
		$keys = array_map( static fn ( Rule $rule ): string => $rule->key(), $rules );
		sort( $keys );

		return $keys;
	}

	/**
	 * Puts the audience of the page above in the place of the one a page has. What is added in the same form comes on top.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id ID of the page.
	 * @param array   $sent    What was sent.
	 * @param mixed[] $postarr Slashed data as it was handed to WordPress.
	 * @return array|WP_Error
	 *
	 * @phpstan-param Sent $sent
	 * @phpstan-return Sent|WP_Error
	 */
	private static function take_over( int $post_id, array $sent, array $postarr ): array|WP_Error {
		$area   = $sent['sender'] ?? Senders::of( $post_id, true );
		$rules  = $area instanceof Scope ? New_Page::audience_of_above( $area, self::chosen_above( $post_id, $area, $postarr ) ) : null;
		$before = Audiences::of( $post_id );
		if ( $rules instanceof WP_Error || $before instanceof WP_Error ) {
			return $rules instanceof WP_Error ? $rules : $before;
		}
		if ( null === $rules ) {
			self::$not_taken[ $post_id ] = true;
			return $sent;
		}
		$has           = static fn ( array $keys ): Closure => static fn ( Rule $rule ): bool => ! in_array( $rule->key(), $keys, true );
		$sent['gone']  = array_values( array_diff( self::keys( $before ), self::keys( $rules ) ) );
		$sent['added'] = array_values( array_filter( array( ...$rules, ...array_filter( $sent['added'], $has( self::keys( $rules ) ) ) ), $has( array_diff( self::keys( $before ), $sent['gone'] ) ) ) );

		return $sent;
	}

	/**
	 * Returns the page above that the page has after the form is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id ID of the page.
	 * @param Scope   $area    Area the page has then.
	 * @param mixed[] $postarr Slashed data as it was handed to WordPress.
	 * @return int ID, or 0 for none.
	 */
	private static function chosen_above( int $post_id, Scope $area, array $postarr ): int {
		$page   = get_post( $post_id );
		$chosen = is_numeric( $postarr['post_parent'] ?? null ) ? (int) $postarr['post_parent'] : 0;
		$shown  = $postarr[ Tree_Queries::SHOWN ] ?? null;
		if ( null !== $page && ( $chosen === $page->post_parent || ( is_numeric( $shown ) && (int) $shown === $chosen ) ) ) {
			// Nobody moves it. What is stored above it can be hidden, and what they see counts, see `Tree_Changes::settle()`.
			$chosen = (int) Places::above( $page );
		}
		$above = $chosen > 0 ? get_post( $chosen ) : null;

		// It cannot stand below one of its own.
		return null === $above || in_array( $post_id, array( $chosen, ...Tree::all_above( $above ) ), true ) ? 0 : New_Page::above( $area, $chosen );
	}

	/**
	 * Adds audience and place to a page that gets its first area, and takes over the audience of the page above if that was chosen.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id ID of the page.
	 * @param array   $sent    What was sent.
	 * @param mixed[] $postarr Slashed data as it was handed to WordPress.
	 * @return array|WP_Error
	 *
	 * @phpstan-param Sent $sent
	 * @phpstan-return Sent|WP_Error
	 */
	public static function fill( int $post_id, array $sent, array $postarr ): array|WP_Error {
		if ( $sent['is_taken'] ) {
			return self::take_over( $post_id, $sent, $postarr );
		}
		$area = $sent['sender'];
		if ( null === $area || ! New_Page::is_new( $post_id ) ) {
			return $sent;
		}
		self::$new[ $post_id ] = true;
		$above                 = self::chosen_above( $post_id, $area, $postarr );
		if ( $sent['is_given'] && array() === Audiences::keys( $post_id ) ) {
			$rules = New_Page::audience( $area, $above );
			if ( $rules instanceof WP_Error ) {
				return $rules;
			}
			$given         = array_map( static fn ( Rule $rule ): string => $rule->key(), $rules ?? array() );
			$sent['added'] = array( ...$rules ?? array(), ...array_filter( $sent['added'], static fn ( Rule $rule ): bool => ! in_array( $rule->key(), $given, true ) ) );
		}
		// WordPress has made a zero of an empty field by now, and somebody can have written one.
		$is_empty = '0' !== ( $_POST['menu_order'] ?? '' ); // phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- WordPress has checked its nonce, and it is only compared.
		if ( $is_empty && 0 === ( is_numeric( $postarr['menu_order'] ?? null ) ? (int) $postarr['menu_order'] : 0 ) ) {
			$sent['order'] = New_Page::order( $area, $above );
		}

		return $sent;
	}

	/**
	 * Stores who is responsible and when the page is due. WordPress has checked its own nonce before; this one says that the fields come from this box.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $post_id   ID of the page.
	 * @param bool $stays_out Whether it was out before and still is after this. Then it keeps a review date, whatever its status is just now.
	 * @return bool False if it could not be stored as it was sent.
	 */
	public static function save( int $post_id, bool $stays_out ): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- WordPress has checked its nonce, and it is only compared.
		if ( $post_id < 1 || 'dopreview' === ( $_POST['wp-preview'] ?? '' ) ) {
			// The form stays open after a preview. Whoever takes a choice back in it would seem to have changed nothing.
			return true;
		}
		$stored = Details::of( $post_id );
		$before = isset( self::$new[ $post_id ] ) ? $stored->filled() : $stored;
		$nonce  = sanitize_key( wp_unslash( $_POST[ self::FORM . '_nonce' ] ?? '' ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only an ID, a day and a name to look for are taken from it.
		$sent    = false === wp_verify_nonce( $nonce, self::FORM . '_' . $post_id ) ? array() : wp_unslash( $_POST[ self::FORM ] ?? array() );
		$sent    = is_array( $sent ) ? $sent : array();
		$person  = self::sent_person( $before, $sent );
		$review  = self::sent_review( $before, $sent, $stays_out );
		$refused = array_keys(
			array_filter(
				array(
					'person' => null === $person,
					'review' => null === $review,
				)
			)
		);

		$details   = new Details( $person ?? $before->responsible, $review ?? $before->review_date );
		$is_stored = ( $details->responsible === $stored->responsible && $details->review_date === $stored->review_date ) || $details->store( $post_id );
		$refused   = $is_stored ? $refused : array( 'care' );

		self::$refused[ $post_id ] = $refused;

		return array() === $refused;
	}

	/**
	 * Returns who is to be responsible.
	 *
	 * @since 0.1.0
	 *
	 * @param Details      $before What the page has.
	 * @param array<mixed> $sent   Fields of the box, empty if it was not sent.
	 * @return int|null ID, or null for somebody who cannot be chosen.
	 */
	private static function sent_person( Details $before, array $sent ): ?int {
		$name  = is_string( $sent['person'] ?? null ) ? trim( sanitize_text_field( $sent['person'] ) ) : '';
		$value = is_string( $sent['responsible'] ?? null ) ? $sent['responsible'] : '';
		// What was only shown is no choice, unless there is nobody any more.
		if ( '' === $name && ( ! ctype_digit( $value ) || ( ( $sent['responsible_shown'] ?? '' ) === $value && null !== $before->person() ) ) ) {
			return $before->responsible;
		}
		$user_id = '' === $name ? (int) $value : Responsible::named( $name );
		// A name that was typed gets the same answer whoever it belongs to. Otherwise it would say what the username or the address of the responsible person is.
		$is_kept = '' === $name && $user_id > 0 && $before->responsible === $user_id;

		return $is_kept || Responsible::can_be_chosen( $user_id ) ? $user_id : null;
	}

	/**
	 * Returns the day of the review. A page that is out keeps one.
	 *
	 * @since 0.1.0
	 *
	 * @param Details      $before What the page has.
	 * @param array<mixed> $sent   Fields of the box, empty if it was not sent.
	 * @param bool         $is_out Whether the page is out.
	 * @return string|null Null for what is no day.
	 */
	private static function sent_review( Details $before, array $sent, bool $is_out ): ?string {
		$value = $sent['review'] ?? null;
		if ( ! is_string( $value ) || ( ( $sent['review_shown'] ?? '' ) === $value && '' !== $before->review_date ) ) {
			return $before->review_date;
		}

		return Days::is_valid( $value ) || ( '' === $value && ! $is_out ) ? $value : null;
	}

	/**
	 * Says what was not done.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the page.
	 * @return list<string>
	 */
	public static function refused( int $post_id ): array {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- It is only compared with what is stored, after WordPress has checked its nonce.
		$above = is_numeric( $_POST['parent_id'] ?? null ) ? (int) $_POST['parent_id'] : null;
		$shown = is_numeric( $_POST[ Tree_Queries::SHOWN ] ?? null ) ? (int) $_POST[ Tree_Queries::SHOWN ] : null;
		// phpcs:enable
		$post     = get_post( $post_id );
		$is_moved = null === $above || $above === $shown || null === $post || Tree::above( $post ) === $above;
		$is_taken = ! isset( self::$not_taken[ $post_id ] );
		unset( self::$not_taken[ $post_id ] );

		return array( ...self::$refused[ $post_id ] ?? array(), ...$is_moved ? array() : array( 'above' ), ...$is_taken ? array() : array( 'taken' ) );
	}

	/**
	 * Returns the sentences for a name.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @return string
	 */
	public static function explain( string $name ): string {
		return match ( $name ) {
			'person' => __( 'The responsible person was not changed. You can choose yourself, or somebody whose assignments you see.', 'intrapress' ),
			'review' => __( 'The review date was not changed. A page that is published needs one.', 'intrapress' ),
			'taken'  => __( 'No audience was taken over: there is no page above, or you may not write to all its readers.', 'intrapress' ),
			'above'  => __( 'The page does not stand below the one you chose. That one may belong to another area by now, or stand below this page itself. Please look at where it stands now.', 'intrapress' ),
			'care'   => __( 'The responsible person and the review date could not be stored. Please try again.', 'intrapress' ),
			default  => '',
		};
	}

	/**
	 * Says after saving if the page has more readers than the one above it, or those below it more than the page. The block editor does so before.
	 *
	 * @since 0.1.0
	 */
	public static function show_more_readers(): void {
		$screen = get_current_screen();
		$post   = get_post();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress puts it there after saving. Nothing is changed.
		if ( ! isset( $_GET['message'] ) || 'post' !== $screen?->base || $screen->is_block_editor() || ! $post instanceof WP_Post || Post_Type::NAME !== $post->post_type ) {
			return;
		}
		// Both ask what may be told.
		$sentence = More_Readers::sentence( More_Readers::of_page( $post ) );
		$below    = More_Readers::below( $post->ID );
		$html     = '' === $sentence ? '' : '<p>' . esc_html( $sentence ) . '</p>';
		if ( array() !== $below ) {
			$links = array_map( static fn ( WP_Post $page ): string => sprintf( '<li><a href="%1$s">%2$s</a></li>', esc_url( (string) get_edit_post_link( $page ) ), esc_html( Places::title( $page ) ) ), $below );
			$html .= '<p>' . esc_html( More_Readers::sentence_below( count( $below ) ) ) . '</p><ul class="ul-disc">' . implode( '', $links ) . '</ul>';
		}
		if ( '' !== $html ) {
			wp_admin_notice(
				$html,
				array(
					'type'           => 'warning',
					'dismissible'    => true,
					'paragraph_wrap' => false,
				)
			);
		}
	}

	/**
	 * Adds the messages of the editor. WordPress would speak of posts.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $messages Messages by post type; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function add_messages( mixed $messages ): mixed {
		$post = get_post();
		if ( ! is_array( $messages ) || ! $post instanceof WP_Post || Post_Type::NAME !== $post->post_type ) {
			return $messages;
		}
		$link    = static fn ( string $address, string $text ): string => sprintf( ' <a href="%1$s">%2$s</a>', esc_url( $address ), esc_html( $text ) );
		$view    = $link( (string) get_permalink( $post ), __( 'View info page', 'intrapress' ) );
		$preview = $link( (string) get_preview_post_link( $post ), __( 'Preview info page', 'intrapress' ) );
		/* translators: 1: date, 2: time. */
		$start = sprintf( __( 'Info page scheduled for %1$s, %2$s.', 'intrapress' ), get_the_date( '', $post ), get_the_time( '', $post ) );

		$messages[ Post_Type::NAME ] = array(
			0  => '',
			1  => esc_html__( 'Info page updated.', 'intrapress' ) . $view,
			2  => esc_html__( 'Custom field updated.', 'intrapress' ),
			3  => esc_html__( 'Custom field deleted.', 'intrapress' ),
			4  => esc_html__( 'Info page updated.', 'intrapress' ),
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nothing is changed.
			5  => isset( $_GET['revision'] ) ? esc_html__( 'Info page restored to an earlier revision.', 'intrapress' ) : false,
			6  => esc_html__( 'Info page published.', 'intrapress' ) . $view,
			7  => esc_html__( 'Info page saved.', 'intrapress' ),
			8  => esc_html__( 'Info page submitted for review.', 'intrapress' ) . $preview,
			9  => esc_html( $start ) . $preview,
			10 => esc_html__( 'Info page saved as a draft.', 'intrapress' ) . $preview,
		);

		return $messages;
	}

	/**
	 * Adds the messages of the list after something was done with several pages.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $messages Messages by post type; another plugin may have made something else of them.
	 * @param int[] $counts   Numbers of pages by what was done.
	 * @return mixed
	 *
	 * @phpstan-param array{updated?: int, locked?: int, deleted?: int, trashed?: int, untrashed?: int} $counts
	 */
	public static function add_bulk_messages( mixed $messages, array $counts = array() ): mixed {
		if ( is_array( $messages ) ) {
			$counts += array_fill_keys( array( 'updated', 'locked', 'deleted', 'trashed', 'untrashed' ), 0 );

			$messages[ Post_Type::NAME ] = array(
				/* translators: %s: number of info pages. */
				'updated'   => _n( '%s info page updated.', '%s info pages updated.', $counts['updated'], 'intrapress' ),
				/* translators: %s: number of info pages. */
				'locked'    => _n( '%s info page not updated, somebody is editing it.', '%s info pages not updated, somebody is editing them.', $counts['locked'], 'intrapress' ),
				/* translators: %s: number of info pages. */
				'deleted'   => _n( '%s info page permanently deleted.', '%s info pages permanently deleted.', $counts['deleted'], 'intrapress' ),
				/* translators: %s: number of info pages. */
				'trashed'   => _n( '%s info page moved to the Trash.', '%s info pages moved to the Trash.', $counts['trashed'], 'intrapress' ),
				/* translators: %s: number of info pages. */
				'untrashed' => _n( '%s info page restored from the Trash.', '%s info pages restored from the Trash.', $counts['untrashed'], 'intrapress' ),
			);
		}

		return $messages;
	}
}
