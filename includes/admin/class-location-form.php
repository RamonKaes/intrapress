<?php
/**
 * Form for a location.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Labels;
use IntraPress\Capabilities;
use IntraPress\Locations\Countries;
use IntraPress\Locations\Field;
use IntraPress\Locations\Headquarters;
use IntraPress\Locations\Languages;
use IntraPress\Locations\Post_Type;
use IntraPress\Locations\Time_Zones;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the fields of a location to the form of WordPress, as meta boxes.
 *
 * The box to publish is replaced, as WordPress does for attachments: a location has no date, password or
 * public page, and "Visibility: Public" would be wrong. There is no script of our own.
 *
 * @since 0.1.0
 */
final class Location_Form {

	/**
	 * Name of the nonce, and start of the names of the fields.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const FORM = 'intrapress_location';

	/**
	 * Parameter of the address that names the refused fields after saving.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const REFUSED = 'intrapress_refused';

	/**
	 * Number of languages that can always be chosen. One more than there are is offered in any case.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const LANGUAGE_CHOICES = 3;

	/**
	 * Fields refused in this request.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private static array $refused = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'add_meta_boxes_' . Post_Type::NAME, array( self::class, 'add_boxes' ) );
		add_action( 'save_post_' . Post_Type::NAME, array( self::class, 'save' ), 10, 2 );
		add_filter( 'enter_title_here', array( self::class, 'title_placeholder' ), 10, 2 );
		add_filter( 'post_updated_messages', array( self::class, 'add_messages' ) );
		add_filter( 'redirect_post_location', array( self::class, 'add_refused' ) );
		add_filter( 'removable_query_args', array( self::class, 'add_removable' ) );
		add_action( 'admin_notices', array( self::class, 'show_refused' ) );
		add_action( 'load-post.php', array( self::class, 'add_help' ) );
		add_action( 'load-post-new.php', array( self::class, 'add_help' ) );
	}

	/**
	 * Adds and removes meta boxes.
	 *
	 * @since 0.1.0
	 */
	public static function add_boxes(): void {
		// WordPress shows values of other plugins there, and an own key can be typed. Neither belongs to a location.
		remove_meta_box( 'postcustom', Post_Type::NAME, 'normal' );
		// The slug stands in no address.
		remove_meta_box( 'slugdiv', Post_Type::NAME, 'normal' );
		// The same ID takes the place of the box of WordPress.
		add_meta_box( 'submitdiv', __( 'Save', 'intrapress' ), array( self::class, 'show_save_box' ), null, 'side', 'high' );
		add_meta_box( 'intrapress-location', __( 'Location Details', 'intrapress' ), array( self::class, 'show_fields' ), null, 'normal', 'high' );
	}

	/**
	 * Asks for the name of the location instead of a title.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $text Text of WordPress.
	 * @param WP_Post $post Post.
	 * @return mixed
	 */
	public static function title_placeholder( mixed $text, WP_Post $post ): mixed {
		return Post_Type::NAME === $post->post_type ? __( 'Name of the location', 'intrapress' ) : $text;
	}

	/**
	 * Shows status and buttons, with the names and classes of `attachment_submit_meta_box()`.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Location.
	 */
	public static function show_save_box( WP_Post $post ): void {
		$is_active = in_array( $post->post_status, array( 'publish', 'auto-draft' ), true );

		echo '<div class="submitbox" id="submitpost"><div id="minor-publishing"><div id="misc-publishing-actions"><div class="misc-pub-section">';
		if ( ! current_user_can( Capabilities::CREATE_LOCATIONS ) ) {
			/* translators: %s: status of the location. */
			echo esc_html( sprintf( __( 'Status: %s', 'intrapress' ), $is_active ? __( 'Active', 'intrapress' ) : __( 'Draft', 'intrapress' ) ) );
		} else {
			echo '<label for="post_status">' . esc_html__( 'Status', 'intrapress' ) . '</label> <select name="post_status" id="post_status" aria-describedby="intrapress-status-description">';
			echo '<option value="publish"' . selected( $is_active, true, false ) . '>' . esc_html__( 'Active', 'intrapress' ) . '</option>';
			echo '<option value="draft"' . selected( $is_active, false, false ) . '>' . esc_html__( 'Draft', 'intrapress' ) . '</option></select>';
			echo '<p class="description" id="intrapress-status-description">' . esc_html__( 'A draft is a location in preparation.', 'intrapress' ) . '</p>';
		}
		echo '</div></div><div class="clear"></div></div><div id="major-publishing-actions"><div id="delete-action">';
		if ( 'auto-draft' !== $post->post_status && ! Headquarters::is( $post->ID ) && current_user_can( 'delete_post', $post->ID ) ) {
			printf( '<a class="submitdelete deletion" href="%1$s">%2$s</a>', esc_url( (string) get_delete_post_link( $post->ID ) ), esc_html( EMPTY_TRASH_DAYS ? __( 'Move to Trash', 'intrapress' ) : __( 'Delete permanently', 'intrapress' ) ) );
		}
		echo '</div><div id="publishing-action"><span class="spinner"></span>';
		submit_button( __( 'Save', 'intrapress' ), 'primary large', 'save', false, array( 'id' => 'publish' ) );
		echo '</div><div class="clear"></div></div></div>';
	}

	/**
	 * Shows the fields.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Location.
	 */
	public static function show_fields( WP_Post $post ): void {
		wp_nonce_field( self::FORM . '_' . $post->ID, self::FORM . '_nonce', false );
		echo '<table class="form-table" role="presentation">';

		self::show_label( Field::Address );
		printf(
			'<textarea name="%1$s[address]" id="%1$s-address" class="large-text" rows="4" maxlength="%2$d">%3$s</textarea></td></tr>',
			esc_attr( self::FORM ),
			(int) Field::ADDRESS_LENGTH,
			esc_textarea( Field::Address->text( $post->ID ) )
		);

		self::show_label( Field::Country );
		self::show_choices( 'country', self::FORM . '-country', __( '&mdash; Select &mdash;', 'intrapress' ), Countries::all(), Field::Country->text( $post->ID ), Field::Country->of( $post->ID ) );
		echo '</td></tr>';

		self::show_time_zone( $post->ID );
		self::show_languages( Field::Languages->of( $post->ID ) );
		if ( current_user_can( Capabilities::CHOOSE_HEADQUARTERS ) ) {
			self::show_headquarters( $post->ID );
		}
		echo '</table>';
	}

	/**
	 * Shows the time zone: a list to choose from, or its name for those who may not change it.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the location.
	 */
	private static function show_time_zone( int $post_id ): void {
		$zone = Field::Time_Zone->of( $post_id );
		/* translators: %s: name of the time zone, such as Europe/Berlin. */
		$none = sprintf( __( 'Same as the site (%s)', 'intrapress' ), Time_Zones::name( wp_timezone() ) );
		if ( ! Field::Time_Zone->is_open_to( get_current_user_id() ) ) {
			printf(
				'<tr><th scope="row">%1$s</th><td>%2$s<p class="description">%3$s</p></td></tr>',
				esc_html( Field::Time_Zone->label() ),
				esc_html( '' === $zone ? $none : $zone ),
				esc_html__( 'Only intranet administrators change it, since it decides when roles and assignments at this location begin and end.', 'intrapress' )
			);

			return;
		}
		self::show_label( Field::Time_Zone );
		printf(
			'<select name="%1$s[time_zone]" id="%1$s-time_zone" aria-describedby="%1$s-time_zone-description"><option value="">%2$s</option>%3$s</select><p class="description" id="%1$s-time_zone-description">%4$s</p></td></tr>',
			esc_attr( self::FORM ),
			esc_html( $none ),
			wp_kses(
				Time_Zones::options( $zone ),
				array(
					'optgroup' => array(
						'label' => true,
						'dir'   => true,
					),
					'option'   => array(
						'value'    => true,
						'selected' => true,
						'dir'      => true,
					),
				)
			),
			esc_html__( 'Choose a city in the same time zone. Roles and assignments at this location begin and end by it.', 'intrapress' )
		);
	}

	/**
	 * Shows the box for the headquarters. What it was when the form was opened goes along, so that a form that was
	 * open for long does not take the mark back from another location.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the location.
	 */
	private static function show_headquarters( int $post_id ): void {
		$current = Headquarters::id();
		$is      = $current === $post_id;
		$text    = __( 'There is one headquarters at most. It comes first where a location is chosen, and gives nobody rights.', 'intrapress' );
		if ( ! $is && $current > 0 ) {
			/* translators: %s: name of a location. */
			$text .= ' ' . sprintf( __( 'At the moment it is %s. Check the box to change that.', 'intrapress' ), Labels::location( $current ) );
		}
		printf(
			'<tr><th scope="row">%1$s</th><td><input type="hidden" name="%2$s[was_headquarters]" value="%3$d" /><label for="%2$s-headquarters"><input type="checkbox" name="%2$s[headquarters]" id="%2$s-headquarters" value="1" aria-describedby="%2$s-headquarters-description"%4$s /> %5$s</label><p class="description" id="%2$s-headquarters-description">%6$s</p></td></tr>',
			esc_html__( 'Headquarters', 'intrapress' ),
			esc_attr( self::FORM ),
			(int) $is,
			checked( $is, true, false ),
			esc_html__( 'This is the headquarters', 'intrapress' ),
			esc_html( $text )
		);
	}

	/**
	 * Starts the row of a field.
	 *
	 * @since 0.1.0
	 *
	 * @param Field $field Field.
	 */
	private static function show_label( Field $field ): void {
		printf( '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td>', esc_attr( self::FORM . '-' . $field->value ), esc_html( $field->label() ) );
	}

	/**
	 * Shows a list to choose from.
	 *
	 * @since 0.1.0
	 *
	 * @param string                $name     Name of the field.
	 * @param string                $id       ID of the element.
	 * @param string                $none     Text for no choice.
	 * @param array<string, string> $choices  Values with their names.
	 * @param string                $text     Name of the current value, which can be missing in the list.
	 * @param string                $selected Current value.
	 */
	private static function show_choices( string $name, string $id, string $none, array $choices, string $text, string $selected ): void {
		if ( '' !== $selected ) {
			$choices += array( $selected => $text );
		}
		printf( '<select name="%1$s[%2$s" id="%3$s"><option value="">%4$s</option>', esc_attr( self::FORM ), esc_attr( str_contains( $name, '[' ) ? $name : "$name]" ), esc_attr( $id ), esc_html( $none ) );
		foreach ( $choices as $value => $label ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $value ), selected( $selected, $value, false ), esc_html( $label ) );
		}
		echo '</select>';
	}

	/**
	 * Shows the languages, a list for each: the first is the main one, and no script is needed.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $chosen Tags.
	 */
	private static function show_languages( array $chosen ): void {
		$choices = Languages::all();
		$rows    = min( Field::LANGUAGES_LIMIT, max( self::LANGUAGE_CHOICES, count( $chosen ) + 1 ) );

		printf( '<tr><th scope="row">%1$s</th><td><fieldset aria-describedby="%2$s-languages-description"><legend class="screen-reader-text">%1$s</legend>', esc_html( Field::Languages->label() ), esc_attr( self::FORM ) );
		for ( $row = 0; $row < $rows; $row++ ) {
			$id = self::FORM . "-language-$row";
			/* translators: %s: number, 2 or higher. */
			$label = sprintf( __( 'Language %s', 'intrapress' ), number_format_i18n( $row + 1 ) );
			if ( 0 === $row ) {
				$label = __( 'Main language', 'intrapress' );
			}
			$tag = $chosen[ $row ] ?? '';
			echo '<p><label for="' . esc_attr( $id ) . '">' . esc_html( $label ) . '</label><br />';
			self::show_choices( 'languages][]', $id, __( '&mdash; None &mdash;', 'intrapress' ), $choices, Languages::name( $tag ), $tag );
			echo '</p>';
		}
		printf( '</fieldset><p class="description" id="%1$s-languages-description">%2$s</p></td></tr>', esc_attr( self::FORM ), esc_html__( 'Languages people speak at this location. Save to add more of them.', 'intrapress' ) );
	}

	/**
	 * Stores the fields of the form. A value that is refused leaves the old one as it is.
	 *
	 * WordPress has checked its own nonce and the right to edit before. This one says that the fields
	 * come from this form, since other ways of saving fire the same hook.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id ID of the location.
	 * @param WP_Post $post    Location.
	 */
	public static function save( int $post_id, WP_Post $post ): void {
		$nonce = sanitize_key( wp_unslash( $_POST[ self::FORM . '_nonce' ] ?? '' ) );
		if ( false === wp_verify_nonce( $nonce, self::FORM . '_' . $post_id ) || ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		self::$refused = array();
		$title         = $_POST['post_title'] ?? ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only looked at; WordPress stores it.
		if ( ! is_string( $title ) || ! Post_Type::is_name( wp_unslash( $title ) ) ) {
			self::$refused[] = 'draft' === $post->post_status ? 'name' : 'new_name';
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Each value is checked and brought into its form below.
		$values = wp_unslash( $_POST[ self::FORM ] ?? array() );
		$values = is_array( $values ) ? $values : array();
		foreach ( Field::cases() as $field ) {
			if ( ! array_key_exists( $field->value, $values ) ) {
				continue;
			}
			$value = $field->normalize( $values[ $field->value ] );
			if ( ! $field->is_open_to( get_current_user_id() ) ) {
				// The form does not have it. Whoever opened it when they still had the right hears that nothing came of it.
				if ( $value !== $field->of( $post_id ) ) {
					self::$refused[] = 'right';
				}
			} elseif ( null === $value ) {
				self::$refused[] = $field->value;
			} else {
				update_post_meta( $post_id, $field->key(), wp_slash( $value ) );
			}
		}

		$is = '1' === ( $values[ Headquarters::NAME ] ?? '' );
		if ( isset( $values['was_headquarters'] ) && ( '1' === $values['was_headquarters'] ) !== $is && current_user_can( Capabilities::CHOOSE_HEADQUARTERS ) ) {
			Headquarters::set( $post_id, $is );
		}
	}

	/**
	 * Hands the refused fields on to the next page.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $location Address.
	 * @return mixed
	 */
	public static function add_refused( mixed $location ): mixed {
		return is_string( $location ) && array() !== self::$refused ? add_query_arg( self::REFUSED, implode( ',', self::$refused ), $location ) : $location;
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
	 * Says what was not saved, and why.
	 *
	 * @since 0.1.0
	 */
	public static function show_refused(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; only known names count.
		$names = $_GET[ self::REFUSED ] ?? '';
		if ( ! is_string( $names ) || Post_Type::NAME !== get_current_screen()?->id ) {
			return;
		}
		foreach ( array_unique( explode( ',', $names ) ) as $name ) {
			$text = match ( $name ) {
				'name'     => __( 'A location needs a name. It stays a draft until it has one.', 'intrapress' ),
				'new_name' => __( 'A location needs a name. The old one was kept.', 'intrapress' ),
				'right'    => __( 'Only intranet administrators change the time zone. The old value was kept.', 'intrapress' ),
				/* translators: %s: reason, a whole sentence. */
				default    => null === Field::tryFrom( $name ) ? '' : sprintf( __( '%s The old value was kept.', 'intrapress' ), Field::from( $name )->refusal() ),
			};
			if ( '' !== $text ) {
				wp_admin_notice( esc_html( $text ), array( 'type' => 'error' ) );
			}
		}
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
		if ( is_array( $messages ) ) {
			$messages[ Post_Type::NAME ] = array(
				0  => '',
				1  => __( 'Location saved.', 'intrapress' ),
				2  => __( 'Custom field updated.', 'intrapress' ),
				3  => __( 'Custom field deleted.', 'intrapress' ),
				4  => __( 'Location saved.', 'intrapress' ),
				// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Nothing is changed.
				5  => isset( $_GET['revision'] ) ? __( 'Location restored to an earlier revision.', 'intrapress' ) : false,
				6  => __( 'Location saved.', 'intrapress' ),
				10 => __( 'Location saved as a draft.', 'intrapress' ),
			);
		}

		return $messages;
	}

	/**
	 * Adds the help.
	 *
	 * @since 0.1.0
	 */
	public static function add_help(): void {
		$screen = get_current_screen();
		if ( null === $screen || Post_Type::NAME !== $screen->post_type ) {
			return;
		}
		$screen->add_help_tab(
			array(
				'id'      => 'intrapress-location',
				'title'   => __( 'Location Details', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Only the name is required. The address can have as many lines as are usual in the country.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'The first language is the main one. If a language or a country has no name but a code, the PHP extension intl is missing on the server.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'intrapress-changes',
				'title'   => __( 'Changes', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'A new name or address changes nothing for the people of the location. Earlier versions are listed under Revisions.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'The audit log records when a location is added, changes its status, becomes the headquarters or is deleted.', 'intrapress' ) . '</p>',
			)
		);
		Locations_Screen::add_help_sidebar( $screen );
	}
}
