<?php
/**
 * Meta box for sender and audience in the classic editor.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Labels;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Publication;
use IntraPress\Audience\Reach;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Capabilities;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Shows sender and audience of a content where there is no block editor, as WordPress has the categories twice as well. In the block editor `Audience_Panel` takes its place.
 *
 * There is no script. Each time it is saved, one more rule can be added. What was sent is stored by `Content_Form`.
 *
 * @since 0.1.0
 *
 * @phpstan-import-type Sent from Own_Fields
 */
final class Audience_Box {

	/**
	 * Name of the nonce, and start of the names of the fields.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const FORM = 'intrapress_audience';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ) );
		add_action( 'admin_notices', array( self::class, 'warn' ) );
	}

	/**
	 * Says above the form that what was just saved is out and reaches nobody. WordPress asks nothing before it publishes from this form, and on a narrow screen the box is far below. The block editor says it before.
	 *
	 * @since 0.1.0
	 */
	public static function warn(): void {
		$screen = get_current_screen();
		$post   = get_post();
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nothing is changed; WordPress puts it into the address after it has saved.
		if ( ! isset( $_GET['message'] ) || 'post' !== $screen?->base || $screen->is_block_editor() || ! $post instanceof WP_Post || ! in_array( $post->post_type, Audiences::types(), true ) || ! Publication::is_out( $post->post_status ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$rules = Audiences::of( $post->ID );
		$reach = $rules instanceof WP_Error ? $rules : self::reach( $rules, $post );
		// Without a rule there is nobody who could belong to it later.
		if ( array() !== $rules && $reach instanceof Reach && $reach->is_nobody() ) {
			wp_admin_notice( esc_html( Reach::warning() ), array( 'type' => 'warning' ) );
		}
	}

	/**
	 * Returns how many people the rules of a content reach, as far as whoever is logged in may know it.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[]  $rules Rules.
	 * @param WP_Post $post  Content.
	 * @return Reach|WP_Error
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	private static function reach( array $rules, WP_Post $post ): Reach|WP_Error {
		return Reach::for_user( get_current_user_id(), $rules, Capabilities::may_change_audience( $post->ID ) );
	}

	/**
	 * Adds the box to the contents that have an audience.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Name of the post type.
	 */
	public static function add( string $type ): void {
		if ( in_array( $type, Audiences::types(), true ) ) {
			add_meta_box( 'intrapress-audience', self::has_sender( $type ) ? Senders::label( $type, 'sender_and_audience' ) : __( 'Audience', 'intrapress' ), array( self::class, 'show' ), $type, 'side', 'core', array( '__back_compat_meta_box' => true ) );
		}
	}

	/**
	 * Tells whether contents of a type have a sender.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Name of the post type.
	 * @return bool
	 */
	private static function has_sender( string $type ): bool {
		return in_array( $type, Senders::types(), true );
	}

	/**
	 * Shows the box.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Content.
	 */
	public static function show( WP_Post $post ): void {
		$rules = Audiences::of( $post->ID );
		// Without a script the list cannot follow the sender. It offers what is possible with any of them.
		$choices = Audience_Choices::of( get_current_user_id(), Audiences::module( $post->post_type ) );
		$senders = self::has_sender( $post->post_type ) ? Sender_Choices::of( get_current_user_id(), Audiences::module( $post->post_type ) ) : null;
		if ( $rules instanceof WP_Error || $choices instanceof WP_Error || $senders instanceof WP_Error ) {
			// Without the fields nothing is changed when the content is saved.
			wp_admin_notice(
				esc_html( $rules instanceof WP_Error ? $rules->get_error_message() : Audiences::unreadable()->get_error_message() ),
				array(
					'type'               => 'error',
					'additional_classes' => array( 'inline' ),
				)
			);
			return;
		}
		wp_nonce_field( self::FORM . '_' . $post->ID, self::FORM . '_nonce', false );
		if ( null !== $senders ) {
			self::show_sender( $post, Senders::of( $post->ID ), $senders );
		}
		self::show_rules( $rules, $post );
		if ( $choices->is_empty() ) {
			echo '<p>' . esc_html( Audience_Choices::nothing() ) . '</p>';
			return;
		}
		if ( $choices->has_organization && ! in_array( Rule::organization()->key(), array_map( static fn ( Rule $rule ): string => $rule->key(), $rules ), true ) ) {
			printf( '<p><label><input type="checkbox" name="%1$s[organization]" value="1" /> %2$s</label></p>', esc_attr( self::FORM ), esc_html__( 'Add the whole organization', 'intrapress' ) );
		}
		self::show_new( $choices );
	}

	/**
	 * Shows the area in whose name the content is written, and what else can be chosen.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post             $post    Content.
	 * @param Scope|WP_Error|null $sender  Sender, null if none is chosen yet, or why it is not known.
	 * @param Sender_Choices      $choices What can be chosen.
	 */
	private static function show_sender( WP_Post $post, Scope|WP_Error|null $sender, Sender_Choices $choices ): void {
		$type    = $post->post_type;
		$several = $sender instanceof WP_Error ? Senders::several( $post->ID ) : array();
		if ( array() !== $several ) {
			wp_admin_notice(
				esc_html( Senders::advice( $several ) ),
				array(
					'type'               => 'warning',
					'additional_classes' => array( 'inline' ),
				)
			);
			if ( $choices->is_empty() ) {
				return;
			}
			// None of them is chosen, so a form nobody has touched leaves both.
			$sender = null;
		}
		if ( $sender instanceof WP_Error || $choices->is_empty() ) {
			echo '<p>' . esc_html( sprintf( Senders::label( $type, 'sender_is' ), null === $sender ? __( 'Nobody', 'intrapress' ) : Labels::area( $sender instanceof Scope ? $sender : null ) ) ) . '</p>';
			return;
		}
		$chosen = null === $sender && 'auto-draft' === $post->post_status ? Senders::from_key( $choices->only ) : $sender;
		$values = null === $chosen ? array( '', '' ) : $choices->values( $chosen );
		$other  = '';
		if ( null !== $chosen && null === $values ) {
			// Chosen by somebody else. It stays as long as nobody chooses another one.
			$values = array( Senders::key( $chosen ), '' );
			$other  = Choices::option( $values[0], Labels::area( $chosen ), $values[0] );
		}
		$areas = Choices::option( '', __( '— Select —', 'intrapress' ), $values[0] ) . $other . $choices->areas( $values[0] );
		echo '<fieldset aria-describedby="intrapress-audience-sender-help"><legend class="screen-reader-text">' . esc_html( Senders::label( $type, 'sender' ) ) . '</legend>';
		// Whoever saves an old form means what they have chosen in it, and not what it was opened with. That can also be an area that is only suggested for a new item.
		printf( '<input type="hidden" name="%1$s[sender_shown]" value="%2$s" />', esc_attr( self::FORM ), esc_attr( null === $chosen ? '' : Senders::key( $chosen ) ) );
		self::show_list( 'sender', Senders::label( $type, 'sender_field' ), $areas );
		if ( array() !== $choices->departments && array() !== $choices->places ) {
			$places = $choices->places( $values[1], Scope_Type::Department === $chosen?->type );
			// Without a script the list stays there for every sender.
			$help = array() === $choices->whole && array() === $choices->locations ? '' : __( 'It counts for a department only.', 'intrapress' );
			self::show_list( 'sender_place', __( 'Location of the department', 'intrapress' ), $places, $help );
		}
		echo '<p class="description" id="intrapress-audience-sender-help">' . esc_html( Senders::label( $type, 'sender_help' ) ) . '</p></fieldset>';
	}

	/**
	 * Shows the rules the content has. One whose mark is taken away is removed.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[]  $rules Rules.
	 * @param WP_Post $post  Content.
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	private static function show_rules( array $rules, WP_Post $post ): void {
		$own = Content_Form::fields( $post->post_type );
		if ( array() === $rules && null !== $own && $own::gives_audience( $post->ID ) ) {
			// Without this a form nobody has touched would mean that the content is for nobody.
			printf( '<p><label><input type="checkbox" name="%1$s[given]" value="1" checked="checked" aria-describedby="%1$s-given-help" /> %2$s</label></p>', esc_attr( self::FORM ), esc_html__( 'The audience its area gives', 'intrapress' ) );
			printf( '<p class="description" id="%1$s-given-help">%2$s</p>', esc_attr( self::FORM ), esc_html__( 'Below another page it is the audience of that one, if you may edit it. What you add here comes on top.', 'intrapress' ) );
			return;
		}
		if ( array() === $rules ) {
			echo '<p>' . esc_html__( 'Nobody yet. A content reaches only those you choose here.', 'intrapress' ) . '</p>';
			self::show_offer( $post );
			return;
		}
		printf( '<fieldset aria-labelledby="%s-chosen">', esc_attr( self::FORM ) );
		Content_Form::show_title( self::FORM . '-chosen', __( 'Chosen audience', 'intrapress' ) );
		foreach ( $rules as $rule ) {
			printf(
				'<p><input type="hidden" name="%1$s[shown][]" value="%2$s" /><label><input type="checkbox" name="%1$s[kept][]" value="%2$s" checked="checked" /> %3$s</label></p>',
				esc_attr( self::FORM ),
				esc_attr( $rule->key() ),
				esc_html( $rule->label() )
			);
		}
		echo '</fieldset>';
		$reach = self::reach( $rules, $post );
		if ( $reach instanceof Reach && $reach->is_nobody() ) {
			wp_admin_notice(
				esc_html( Reach::warning() ),
				array(
					'type'               => 'warning',
					'additional_classes' => array( 'inline' ),
				)
			);
		} elseif ( $reach instanceof Reach ) {
			echo '<p>' . esc_html( $reach->text() ) . '</p>';
		}
		self::show_offer( $post );
	}

	/**
	 * Shows the choice of another audience the content can take over, if there is one.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Content.
	 */
	private static function show_offer( WP_Post $post ): void {
		$own   = Content_Form::fields( $post->post_type );
		$offer = null === $own ? null : $own::offered_audience( $post->ID );
		if ( null !== $offer ) {
			// It is another value than for a new content, so that an old form does not take over anything.
			printf(
				'<p><label><input type="checkbox" name="%1$s[given]" value="offered" aria-describedby="%1$s-given-help" /> %2$s</label></p><p class="description" id="%1$s-given-help">%3$s</p>',
				esc_attr( self::FORM ),
				esc_html( $offer['label'] ),
				esc_html( $offer['help'] )
			);
		}
	}

	/**
	 * Shows the fields for one more rule.
	 *
	 * @since 0.1.0
	 *
	 * @param Audience_Choices $choices What can be chosen.
	 */
	private static function show_new( Audience_Choices $choices ): void {
		$select = __( '— Select —', 'intrapress' );
		printf( '<fieldset aria-labelledby="%s-new" aria-describedby="intrapress-audience-help">', esc_attr( self::FORM ) );
		Content_Form::show_title( self::FORM . '-new', __( 'Add people by their work', 'intrapress' ) );
		echo '<p class="description" id="intrapress-audience-help">' . esc_html__( 'What you choose here has to apply together, such as Sales in Hamburg. Add others separately.', 'intrapress' ) . '</p>';
		self::show_list( 'department', __( 'Department', 'intrapress' ), Choices::option( '', $choices->has_all_departments ? __( 'Any department', 'intrapress' ) : $select, null ) . Choices::options( $choices->departments ) );
		printf( '<p><label><input type="checkbox" name="%1$s[sub_departments]" value="1" checked="checked" /> %2$s</label></p>', esc_attr( self::FORM ), esc_html__( 'With all sub-departments, also those that are added later', 'intrapress' ) );
		$places = Choices::options( $choices->locations, prefix: 'location-' );
		if ( array() !== $choices->regions ) {
			$places = Choices::group( __( 'Regions', 'intrapress' ), Choices::options( $choices->regions, prefix: 'region-' ) ) . Choices::group( __( 'Locations', 'intrapress' ), $places );
		}
		self::show_list( 'place', array() === $choices->regions ? __( 'Location', 'intrapress' ) : __( 'Location or region', 'intrapress' ), Choices::option( '', $choices->has_all_locations ? __( 'Any location', 'intrapress' ) : $select, null ) . $places );
		if ( array() !== $choices->positions ) {
			self::show_list( 'position', __( 'Position', 'intrapress' ), Choices::option( '', __( 'Any position', 'intrapress' ), null ) . Choices::options( $choices->positions ) );
		}
		echo '<p class="description">' . esc_html__( 'Save to add more of them.', 'intrapress' ) . '</p></fieldset>';
	}

	/**
	 * Shows a list.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name    Name of the field.
	 * @param string $label   Label.
	 * @param string $options Options, escaped.
	 * @param string $help    What has to be known about it, or empty.
	 */
	private static function show_list( string $name, string $label, string $options, string $help = '' ): void {
		$field_id = self::FORM . "-$name";
		Content_Form::show_label( $field_id, $label );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- `Choices::option()` escapes the options.
		printf( '<select name="%1$s[%2$s]" id="%3$s" class="widefat"%4$s>%5$s</select>', esc_attr( self::FORM ), esc_attr( $name ), esc_attr( $field_id ), '' === $help ? '' : sprintf( ' aria-describedby="%s-help"', esc_attr( $field_id ) ), $options );
		if ( '' !== $help ) {
			printf( '<p class="description" id="%1$s-help">%2$s</p>', esc_attr( $field_id ), esc_html( $help ) );
		}
	}

	/**
	 * Reads what was sent for a content.
	 *
	 * WordPress has checked its own nonce and the right to edit before. This one says that the fields come from this box, since other ways of saving use the same hooks.
	 * What somebody else has changed meanwhile stays: only a rule that was shown and has no mark any more is removed, and only a sender that is not the one that was shown is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $post_id ID of the content.
	 * @param string $type    Its post type.
	 * @return array|null Null if the box was not sent. The sender is null if it stays.
	 *
	 * @phpstan-return Sent|null
	 */
	public static function sent( int $post_id, string $type ): ?array {
		$nonce = sanitize_key( wp_unslash( $_POST[ self::FORM . '_nonce' ] ?? '' ) );
		if ( ! in_array( $type, Audiences::types(), true ) || false === wp_verify_nonce( $nonce, self::FORM . '_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only known keys and numbers are taken from it.
		$sent   = wp_unslash( $_POST[ self::FORM ] ?? array() );
		$sent   = is_array( $sent ) ? $sent : array();
		$text   = static fn ( string $name ): string => is_string( $sent[ $name ] ?? null ) ? $sent[ $name ] : '';
		$sender = self::has_sender( $type ) ? Sender_Choices::chosen( $text( 'sender' ), $text( 'sender_place' ) ) : null;
		$shown  = Senders::from_key( $text( 'sender_shown' ) );

		return array(
			'sender'   => null !== $shown && true === $sender?->equals( $shown ) && null !== Senders::of( $post_id, true ) ? null : $sender,
			'added'    => self::added( $sent ),
			'is_given' => '1' === $text( 'given' ),
			'is_taken' => 'offered' === $text( 'given' ),
			'gone'     => array_values( array_diff( self::texts( $sent['shown'] ?? array() ), self::texts( $sent['kept'] ?? array() ) ) ),
		);
	}

	/**
	 * Reads the new rules.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $sent What was sent.
	 * @return list<Rule>
	 */
	private static function added( array $sent ): array {
		$place = is_string( $sent['place'] ?? null ) ? $sent['place'] : '';
		$id    = static fn ( mixed $value ): int => is_string( $value ) && ctype_digit( $value ) ? (int) $value : 0;

		return array_values(
			array_filter(
				array(
					'1' === ( $sent['organization'] ?? '' ) ? Rule::organization() : null,
					Rule::place(
						$id( $sent['department'] ?? '' ),
						str_starts_with( $place, 'location-' ) ? $id( substr( $place, strlen( 'location-' ) ) ) : 0,
						str_starts_with( $place, 'region-' ) ? $id( substr( $place, strlen( 'region-' ) ) ) : 0,
						$id( $sent['position'] ?? '' ),
						'1' === ( $sent['sub_departments'] ?? '' )
					),
				)
			)
		);
	}

	/**
	 * Returns the texts in a value that was sent.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return list<string>
	 */
	private static function texts( mixed $value ): array {
		return is_array( $value ) ? array_values( array_filter( $value, 'is_string' ) ) : array();
	}
}
