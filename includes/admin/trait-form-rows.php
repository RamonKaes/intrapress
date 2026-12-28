<?php
/**
 * Rows of a form in the admin.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Days;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the fields of a form as WordPress does under **Users > Add User**, says at a field why its value was refused, and reads what was sent.
 *
 * Whoever uses it has the constant `NAME`: all fields are sent under it.
 *
 * @since 0.1.0
 */
trait Form_Rows {

	/**
	 * What went wrong.
	 *
	 * @since 0.1.0
	 *
	 * @var ?WP_Error
	 */
	private ?WP_Error $error = null;

	/**
	 * What is in the fields.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, string>
	 */
	private array $values;

	/**
	 * Ends the request with a reason.
	 *
	 * @since 0.1.0
	 *
	 * @param string $reason Reason.
	 * @param int    $status Status.
	 */
	private static function stop( string $reason, int $status ): never {
		wp_die(
			esc_html( $reason ),
			'',
			array(
				'response'  => (int) $status,
				'back_link' => true,
			)
		);
	}

	/**
	 * Returns what was sent, after the nonce was checked.
	 *
	 * @since 0.1.0
	 *
	 * @param string $nonce Name of the nonce.
	 * @return array<string>|null Values by field, or null if the form was not sent.
	 */
	private static function sent( string $nonce ): ?array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in the next step.
		if ( ! isset( $_POST[ self::NAME ] ) ) {
			return null;
		}
		check_admin_referer( $nonce );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- The editors let nothing through but numbers and days, and the rest is compared.
		$sent = wp_unslash( $_POST[ self::NAME ] );

		return array_map( array( self::class, 'clean' ), is_array( $sent ) ? $sent : array() );
	}

	/**
	 * Cleans a value of the form. What is no text, or text that WordPress throws away because it is not UTF-8, must not count as
	 * left empty: an empty last day means an open end.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return string
	 */
	private static function clean( mixed $value ): string {
		$text = is_string( $value ) ? sanitize_text_field( $value ) : '';

		return '' === $text && ( ! is_string( $value ) || '' !== trim( $value ) ) ? 'x' : $text;
	}

	/**
	 * Finds the person that was entered, by username or email address, as WordPress does to add a user to a site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Username or email address.
	 * @return int|null ID, or null if there is none on this site.
	 */
	private static function find_person( string $name ): ?int {
		$user = is_email( $name ) ? get_user_by( 'email', $name ) : get_user_by( 'login', $name );

		return $user instanceof WP_User && is_user_member_of_blog( $user->ID ) ? $user->ID : null;
	}

	/**
	 * Returns the reason if there is no such person.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private static function no_person(): string {
		return __( 'There is no person with this username or email address on this site.', 'intrapress' );
	}

	/**
	 * Begins the form.
	 *
	 * @since 0.1.0
	 *
	 * @param string $nonce Name of the nonce.
	 * @param string $state What is changed, as it was when the form was opened. An empty text for something new.
	 */
	private static function open( string $nonce, string $state ): void {
		echo '<form method="post">';
		wp_nonce_field( $nonce );
		printf( '<input type="hidden" name="%1$s[state]" value="%2$s" />', esc_attr( self::NAME ), esc_attr( $state ) );
		echo '<table class="form-table" role="presentation">';
	}

	/**
	 * Ends the form with its buttons.
	 *
	 * @since 0.1.0
	 *
	 * @param string $button Text of the button.
	 * @param string $back   Address to go back to.
	 */
	private static function close( string $button, string $back ): void {
		echo '</table><p class="submit">';
		submit_button( $button, 'primary', 'submit', false );
		printf( ' <a href="%1$s" class="button">%2$s</a>', esc_url( $back ), esc_html__( 'Cancel', 'intrapress' ) );
		echo '</p></form>';
	}

	/**
	 * Shows the row with the person: a field to enter one, or the name.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID, or 0 if they have to be entered.
	 */
	private function show_person( int $user_id ): void {
		if ( 0 === $user_id ) {
			$this->show_field( 'person', __( 'Person', 'intrapress' ), sprintf( '<input type="text" class="regular-text" autocapitalize="none" autocorrect="off" value="%s" ', esc_attr( $this->values['person'] ?? '' ) ), __( 'Username or email address.', 'intrapress' ), true );
		} else {
			self::show_text( __( 'Person', 'intrapress' ), People_List_Table::name( $user_id ) );
		}
	}

	/**
	 * Returns a field for a day.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the field.
	 * @return string
	 */
	private function day( string $name ): string {
		return sprintf( '<input type="date" min="%1$s" max="%2$s" value="%3$s" ', esc_attr( Days::FIRST ), esc_attr( Days::LAST ), esc_attr( $this->values[ $name ] ) );
	}

	/**
	 * Shows a row that can only be read.
	 *
	 * @since 0.1.0
	 *
	 * @param string $label Label.
	 * @param string $text  Text.
	 */
	private static function show_text( string $label, string $text ): void {
		echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td>' . esc_html( $text ) . '</td></tr>';
	}

	/**
	 * Shows a row with a field, its description, and the reason if its value was refused.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name        Name of the field.
	 * @param string $label       Label.
	 * @param string $control     Start of an `<input>`, or a whole `<select>`, already escaped. The attributes that connect it are added here.
	 * @param string $description Description.
	 * @param bool   $is_required Whether it has to be filled in.
	 */
	private function show_field( string $name, string $label, string $control, string $description = '', bool $is_required = false ): void {
		$id     = self::NAME . "-$name";
		$data   = $this->error?->get_error_data();
		$params = is_array( $data ) && is_array( $data['params'] ?? null ) ? $data['params'] : array();
		$reason = is_string( $params[ $name ] ?? null ) ? $params[ $name ] : '';
		$texts  = array_filter( array( '' === $reason ? '' : "$id-error", '' === $description ? '' : "$id-description" ) );

		$attributes = sprintf( ' name="%1$s[%2$s]" id="%3$s"', esc_attr( self::NAME ), esc_attr( $name ), esc_attr( $id ) )
			. ( array() === $texts ? '' : ' aria-describedby="' . esc_attr( implode( ' ', $texts ) ) . '"' )
			. ( '' === $reason ? '' : ' aria-invalid="true"' )
			. ( $is_required ? ' required' : '' );
		$control    = str_starts_with( $control, '<select>' ) ? '<select' . $attributes . substr( $control, strlen( '<select' ) ) : $control . $attributes . ' />';

		echo '<tr><th scope="row"><label for="' . esc_attr( $id ) . '">' . esc_html( $label );
		echo $is_required ? ' <span class="description">' . esc_html__( '(required)', 'intrapress' ) . '</span>' : '';
		echo '</label></th><td>' . $control; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- See the parameter.
		echo '' === $reason ? '' : '<p class="error-message" id="' . esc_attr( "$id-error" ) . '"><strong>' . esc_html( $reason ) . '</strong></p>';
		echo '' === $description ? '' : '<p class="description" id="' . esc_attr( "$id-description" ) . '">' . esc_html( $description ) . '</p>';
		echo '</td></tr>';
	}

	/**
	 * Returns a value as number.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the field.
	 * @return int|null Null if it is none.
	 */
	private function number( string $name ): ?int {
		$id = filter_var( $this->values[ $name ] ?? '', FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 0 ) ) );

		return false === $id ? null : $id;
	}
}
