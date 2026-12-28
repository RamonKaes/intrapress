<?php
/**
 * Meta box for the audience in the classic editor.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Reach;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Rules;
use IntraPress\Capabilities;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the audience of a content where there is no block editor, as WordPress has the categories twice as well. In the block editor `Audience_Panel` takes its place.
 *
 * There is no script. Each time it is saved, one more rule can be added.
 *
 * @since 0.1.0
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
	 * Parameter of the address that names the rules that were refused after saving.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const REFUSED = 'intrapress_audience_refused';

	/**
	 * Keys of the rules that were not added or not removed in this request, by the ID of the content.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, string[]>
	 */
	private static array $refused = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes', array( self::class, 'add' ) );
		add_action( 'save_post', array( self::class, 'save' ), 10, 2 );
		add_filter( 'redirect_post_location', array( self::class, 'add_refused' ), 10, 2 );
		add_filter( 'removable_query_args', array( self::class, 'add_removable' ) );
		add_action( 'admin_notices', array( self::class, 'show_refused' ) );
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
			add_meta_box( 'intrapress-audience', __( 'Audience', 'intrapress' ), array( self::class, 'show' ), $type, 'side', 'core', array( '__back_compat_meta_box' => true ) );
		}
	}

	/**
	 * Shows the box.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Content.
	 */
	public static function show( WP_Post $post ): void {
		$rules   = Audiences::of( $post->ID );
		$choices = Audience_Choices::of( get_current_user_id(), Audiences::module( $post->post_type ) );
		if ( $rules instanceof WP_Error || $choices instanceof WP_Error ) {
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
		self::show_rules( $rules, $post->ID );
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
	 * Shows the rules the content has. One whose mark is taken away is removed.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[] $rules   Rules.
	 * @param int    $post_id ID of the content.
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	private static function show_rules( array $rules, int $post_id ): void {
		if ( array() === $rules ) {
			echo '<p>' . esc_html__( 'Nobody yet. A content reaches only those you choose here.', 'intrapress' ) . '</p>';
			return;
		}
		echo '<fieldset><legend>' . esc_html__( 'Chosen audience', 'intrapress' ) . '</legend>';
		foreach ( $rules as $rule ) {
			printf(
				'<p><input type="hidden" name="%1$s[shown][]" value="%2$s" /><label><input type="checkbox" name="%1$s[kept][]" value="%2$s" checked="checked" /> %3$s</label></p>',
				esc_attr( self::FORM ),
				esc_attr( $rule->key() ),
				esc_html( $rule->label() )
			);
		}
		echo '</fieldset>';
		$reach = Reach::for_user( get_current_user_id(), $rules, Capabilities::may_change_audience( $post_id ) );
		if ( $reach instanceof Reach ) {
			echo '<p>' . esc_html( $reach->text() ) . '</p>';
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
		echo '<fieldset aria-describedby="intrapress-audience-help"><legend>' . esc_html__( 'Add people by their work', 'intrapress' ) . '</legend>';
		echo '<p class="description" id="intrapress-audience-help">' . esc_html__( 'What you choose here has to apply together, such as Sales in Hamburg. Add others separately.', 'intrapress' ) . '</p>';
		self::show_list( 'department', __( 'Department', 'intrapress' ), Choices::option( '', $choices->has_all_departments ? __( 'Any department', 'intrapress' ) : $select, null ) . self::options( $choices->departments ) );
		printf( '<p><label><input type="checkbox" name="%1$s[sub_departments]" value="1" checked="checked" /> %2$s</label></p>', esc_attr( self::FORM ), esc_html__( 'With all sub-departments, also those that are added later', 'intrapress' ) );
		$places = self::options( $choices->locations, 'location-' );
		if ( array() !== $choices->regions ) {
			$places = sprintf( '<optgroup label="%1$s">%2$s</optgroup><optgroup label="%3$s">%4$s</optgroup>', esc_attr__( 'Regions', 'intrapress' ), self::options( $choices->regions, 'region-' ), esc_attr__( 'Locations', 'intrapress' ), $places );
		}
		self::show_list( 'place', array() === $choices->regions ? __( 'Location', 'intrapress' ) : __( 'Location or region', 'intrapress' ), Choices::option( '', $choices->has_all_locations ? __( 'Any location', 'intrapress' ) : $select, null ) . $places );
		if ( array() !== $choices->positions ) {
			self::show_list( 'position', __( 'Position', 'intrapress' ), Choices::option( '', __( 'Any position', 'intrapress' ), null ) . self::options( $choices->positions ) );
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
	 */
	private static function show_list( string $name, string $label, string $options ): void {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- `Choices::option()` escapes the options.
		printf( '<p><label for="%1$s-%2$s">%3$s</label><br /><select name="%1$s[%2$s]" id="%1$s-%2$s" class="widefat">%4$s</select></p>', esc_attr( self::FORM ), esc_attr( $name ), esc_html( $label ), $options );
	}

	/**
	 * Returns choices as options.
	 *
	 * @since 0.1.0
	 *
	 * @param array[] $choices Choices.
	 * @param string  $prefix  What stands before the ID, so that a location and a region can be in one list.
	 * @return string
	 *
	 * @phpstan-param list<array{value: int, label: string, name: string, disabled: bool}> $choices
	 */
	private static function options( array $choices, string $prefix = '' ): string {
		return implode( '', array_map( static fn ( array $choice ): string => Choices::option( $prefix . $choice['value'], $choice['label'], null, $choice['disabled'] ), $choices ) );
	}

	/**
	 * Stores what was sent.
	 *
	 * WordPress has checked its own nonce and the right to edit before. This one says that the fields come from this box, since other ways of saving fire the same hook.
	 * What somebody else has changed meanwhile stays: only a rule that was shown and has no mark any more is removed.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id ID of the content.
	 * @param WP_Post $post    Content.
	 */
	public static function save( int $post_id, WP_Post $post ): void {
		$nonce = sanitize_key( wp_unslash( $_POST[ self::FORM . '_nonce' ] ?? '' ) );
		if ( ! in_array( $post->post_type, Audiences::types(), true ) || false === wp_verify_nonce( $nonce, self::FORM . '_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}
		unset( self::$refused[ $post_id ] );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only known keys and numbers are taken from it.
		$sent  = wp_unslash( $_POST[ self::FORM ] ?? array() );
		$sent  = is_array( $sent ) ? $sent : array();
		$added = self::added( $sent );
		$gone  = array_diff( self::texts( $sent['shown'] ?? array() ), self::texts( $sent['kept'] ?? array() ) );
		if ( array() === $added && array() === $gone ) {
			return;
		}
		$result = Editor::change( $post_id, $added, $gone, Capabilities::may_change_audience( $post_id ) );
		if ( $result instanceof WP_Error ) {
			// Of the rules that go only these can be refused.
			$closed                    = Audiences::rules( array_filter( $gone, array( Rule::class, 'is_closed' ) ) );
			self::$refused[ $post_id ] = array_map( static fn ( Rule $rule ): string => $rule->key(), array( ...$closed, ...$added ) );
		}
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

	/**
	 * Hands the refused rules on to the next page.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $location Address.
	 * @param int   $post_id  ID of the content that was saved.
	 * @return mixed
	 */
	public static function add_refused( mixed $location, int $post_id ): mixed {
		return is_string( $location ) && isset( self::$refused[ $post_id ] ) ? add_query_arg( self::REFUSED, implode( ',', array( '0', ...self::$refused[ $post_id ] ) ), $location ) : $location;
	}

	/**
	 * Lets WordPress take the parameter out of the address after it was shown.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $names Names of parameters.
	 * @return mixed
	 */
	public static function add_removable( mixed $names ): mixed {
		return is_array( $names ) ? array( ...$names, self::REFUSED ) : $names;
	}

	/**
	 * Says that the audience was not changed, and why. The reason is worked out again from the rule, so that nobody can make the page say something else with an address.
	 *
	 * @since 0.1.0
	 */
	public static function show_refused(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; only keys of rules count.
		$keys = $_GET[ self::REFUSED ] ?? null;
		$post = get_post();
		if ( ! is_string( $keys ) || 'post' !== get_current_screen()?->base || ! $post instanceof WP_Post || ! in_array( $post->post_type, Audiences::types(), true ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$before = Audiences::keys( $post->ID );
		$error  = $before instanceof WP_Error ? $before : null;
		$reason = __( 'Please try again.', 'intrapress' );
		if ( is_array( $before ) ) {
			$known = Audiences::rules( $before );
			foreach ( Audiences::rules( array_slice( explode( ',', $keys ), 0, 4 ) ) as $rule ) {
				// One the content has was to be removed.
				$others  = array_values( array_filter( $known, static fn ( Rule $other ): bool => $other->key() !== $rule->key() ) );
				$error ??= Rules::check( count( $others ) < count( $known ) ? $others : array( ...$known, $rule ), $before, Capabilities::may_change_audience( $post->ID ) );
			}
		}
		if ( null !== $error ) {
			$data   = $error->get_error_data();
			$params = is_array( $data ) && is_array( $data['params'] ?? null ) ? $data['params'] : array();
			$first  = reset( $params );
			$reason = is_string( $first ) ? $first : $error->get_error_message();
		}
		/* translators: %s: reason, a whole sentence. */
		wp_admin_notice( esc_html( sprintf( __( 'The audience was not changed. %s', 'intrapress' ), $reason ) ), array( 'type' => 'error' ) );
	}
}
