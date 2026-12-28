<?php
/**
 * Forms of the assignments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Assignments\Days;
use IntraPress\Assignments\Editor;
use IntraPress\Assignments\Labels;
use IntraPress\Assignments\Rules;
use IntraPress\Capabilities;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Shows and saves the forms to add, transfer, end, correct and delete an assignment.
 *
 * They need no script. If something is refused, the form comes again with everything that was entered and the reason
 * at the field. Each form sends along what the assignment was when it was opened, so that nobody writes over the change of
 * somebody else without knowing.
 *
 * @since 0.1.0
 */
final class Assignment_Form {

	/**
	 * Name of the fields.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const NAME = 'intrapress_assignment';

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
	 * Sets up a form.
	 *
	 * @since 0.1.0
	 *
	 * @param string          $does             What it does: `add`, `transfer`, `end`, `edit` or `delete`.
	 * @param Assignment|null $assignment       Assignment it is about, or null for a new one.
	 * @param int             $user_id          ID of the person, or 0 if it has to be entered.
	 * @param bool            $is_main_location Whether it is about a main location and not a task.
	 */
	private function __construct( private string $does, private ?Assignment $assignment, private int $user_id, private bool $is_main_location ) {
		$this->values = array(
			'person'     => '',
			'department' => null === $assignment ? '' : (string) $assignment->department_id,
			'location'   => null === $assignment ? '' : (string) $assignment->location_id,
			'position'   => null === $assignment ? '0' : (string) $assignment->position_id,
			'main_task'  => null !== $assignment && self::is_main_task( $assignment ) ? '1' : '',
			'first_day'  => null === $assignment || 'transfer' === $does ? '' : $assignment->first_day,
			'last_day'   => null === $assignment || 'transfer' === $does ? '' : (string) $assignment->last_day,
		);
		if ( 'end' === $does && null !== $assignment && '' === $this->values['last_day'] ) {
			$this->values['last_day'] = Days::today( Days::zone( $assignment->location_id ) );
		}
	}

	/**
	 * Tells whether an assignment is the main task, by its mark or because the person has no marked one.
	 *
	 * @since 0.1.0
	 *
	 * @param Assignment $assignment Assignment.
	 * @return bool
	 */
	private static function is_main_task( Assignment $assignment ): bool {
		if ( ! $assignment->holds_at( time() ) ) {
			return $assignment->is_primary;
		}
		$all = Assignments::of( $assignment->user_id );

		return $all instanceof WP_Error ? $assignment->is_primary : Assignments::main_task( $all, time() )?->id === $assignment->id;
	}

	/**
	 * Returns the form the address asks for, if the user may use it.
	 *
	 * @since 0.1.0
	 *
	 * @return self|null Null if it asks for the list.
	 */
	public static function from_request(): ?self {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Only compared and read as numbers; save() checks the nonce.
		$does = $_GET['do'] ?? '';
		if ( ! in_array( $does, array( 'add', 'transfer', 'end', 'edit', 'delete' ), true ) ) {
			return null;
		}
		$id      = filter_var( $_GET['id'] ?? 0, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$user_id = filter_var( $_GET['user'] ?? 0, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
		$is_main = 'main_location' === ( $_GET['kind'] ?? '' );
		// phpcs:enable

		if ( 'add' === $does ) {
			self::require_right( Capabilities::EDIT_ASSIGNMENTS, (int) $user_id );
			if ( false !== $user_id && ! is_user_member_of_blog( $user_id ) ) {
				self::stop( __( 'There is no such person on this site.', 'intrapress' ), 404 );
			}

			return new self( $does, null, (int) $user_id, $is_main );
		}

		$right = 'delete' === $does ? Capabilities::DELETE_ASSIGNMENTS : Capabilities::EDIT_ASSIGNMENTS;
		$found = Assignments::get( (int) $id );
		if ( ! $found instanceof Assignment ) {
			// Whether it exists is told only to those who may change all.
			self::require_right( $right, 0 );
			self::stop( null === $found ? __( 'The assignment does not exist any more.', 'intrapress' ) : $found->get_error_message(), null === $found ? 404 : 500 );
		}
		self::require_right( $right, $found );

		return new self( $does, $found, $found->user_id, $found->is_main_location() );
	}

	/**
	 * Ends the request if the user has not a right.
	 *
	 * @since 0.1.0
	 *
	 * @param string         $right Right.
	 * @param Assignment|int $about Assignment or ID of the person it is needed for.
	 */
	private static function require_right( string $right, Assignment|int $about ): void {
		if ( ! current_user_can( $right, $about ) ) {
			self::stop( __( 'Sorry, you are not allowed to do that.', 'intrapress' ), 403 );
		}
	}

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
	 * Returns the name of the nonce.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private function nonce(): string {
		return self::NAME . "_{$this->does}_" . ( $this->assignment->id ?? 0 );
	}

	/**
	 * Saves the form if it was sent.
	 *
	 * @since 0.1.0
	 *
	 * @return string Address to go to, or an empty text if the form has to be shown.
	 */
	public function save(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in the next step.
		if ( ! isset( $_POST[ self::NAME ] ) ) {
			return '';
		}
		check_admin_referer( $this->nonce() );

		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Rules::values() lets nothing through but numbers and days, and the rest is compared.
		$sent  = wp_unslash( $_POST[ self::NAME ] );
		$sent  = array_map( array( self::class, 'clean' ), is_array( $sent ) ? $sent : array() );
		$state = $sent['state'] ?? 'x';
		// A browser sends nothing for an empty box.
		$this->values = array_intersect_key( $sent, $this->values ) + array( 'main_task' => '' ) + $this->values;

		$result = $this->write( $state );
		if ( $result instanceof WP_Error ) {
			$this->error = $result;
			if ( 'intrapress_assignment_changed' === $result->get_error_code() ) {
				$this->reload();
			}

			return '';
		}

		return Assignments_Screen::url(
			array(
				'user'    => $result->user_id,
				'message' => $this->does,
			)
		);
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
	 * Hands the values to the editor.
	 *
	 * @since 0.1.0
	 *
	 * @param string $state What the assignment was when the form was opened.
	 * @return Assignment|WP_Error
	 */
	private function write( string $state ): Assignment|WP_Error {
		$id    = $this->assignment->id ?? 0;
		$right = 'delete' === $this->does ? Capabilities::DELETE_ASSIGNMENTS : Capabilities::EDIT_ASSIGNMENTS;
		$may   = static fn ( Assignment|int $about ): bool => current_user_can( $right, $about );
		if ( 'delete' === $this->does ) {
			return Editor::delete( $id, $state, $may );
		}
		if ( 'end' === $this->does ) {
			return '' === $this->values['last_day'] ? Rules::refuse( 'last_day', __( 'Enter the last day.', 'intrapress' ) ) : Editor::change( $id, array( 'last_day' => $this->values['last_day'] ), $state, $may );
		}

		$values = array(
			'first_day' => $this->values['first_day'],
			'last_day'  => $this->values['last_day'],
			'location'  => $this->values['location'],
		);
		if ( ! $this->is_main_location ) {
			$values += array(
				'department' => $this->values['department'],
				'position'   => $this->values['position'],
				'main_task'  => '1' === $this->values['main_task'],
			);
			if ( in_array( $values['department'], array( '', '0' ), true ) ) {
				return Rules::refuse( 'department', __( 'Choose a department.', 'intrapress' ) );
			}
		}
		if ( '' === $values['location'] ) {
			return Rules::refuse( 'location', __( 'Choose a location.', 'intrapress' ) );
		}

		if ( 'add' === $this->does ) {
			$user_id = $this->person();

			return $user_id instanceof WP_Error ? $user_id : Editor::add( array( 'user' => $user_id ) + $values, $may );
		}

		return 'transfer' === $this->does ? Editor::transfer( $id, $values, $state, $may ) : Editor::change( $id, $values, $state, $may );
	}

	/**
	 * Finds the person that was entered, by username or email address, as WordPress does to add a user to a site.
	 *
	 * @since 0.1.0
	 *
	 * @return int|WP_Error ID.
	 */
	private function person(): int|WP_Error {
		if ( 0 !== $this->user_id ) {
			return $this->user_id;
		}
		$name = $this->values['person'];
		$user = is_email( $name ) ? get_user_by( 'email', $name ) : get_user_by( 'login', $name );
		if ( ! $user instanceof WP_User || ! is_user_member_of_blog( $user->ID ) ) {
			return Rules::refuse( 'person', __( 'There is no person with this username or email address on this site.', 'intrapress' ) );
		}

		return current_user_can( Capabilities::EDIT_ASSIGNMENTS, $user->ID ) ? $user->ID : Rules::refuse( 'person', __( 'Sorry, you are not allowed to assign this person.', 'intrapress' ), 403 );
	}

	/**
	 * Reads the assignment again after somebody else has changed it, so that saving once more is a decision.
	 *
	 * @since 0.1.0
	 */
	private function reload(): void {
		$current = Assignments::get( $this->assignment->id ?? 0 );
		if ( ! $current instanceof Assignment || ! current_user_can( Capabilities::READ_ASSIGNMENTS, $current ) ) {
			return;
		}
		$this->assignment = $current;
		$this->error      = new WP_Error(
			'intrapress_assignment_changed',
			sprintf(
				/* translators: 1: assignment, such as "Sales, Hamburg", 2: period, such as "since January 1, 2027". */
				__( 'Somebody has changed this assignment in the meantime, so nothing was changed. It is now: %1$s, %2$s. The form has what you entered; send it again if you still want that.', 'intrapress' ),
				Labels::text( $current ),
				$current->period()
			)
		);
	}

	/**
	 * Returns the heading.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function heading(): string {
		return $this->titles()[0];
	}

	/**
	 * Returns the heading and the button.
	 *
	 * @since 0.1.0
	 *
	 * @return array{string, string}
	 */
	private function titles(): array {
		return match ( $this->does ) {
			'transfer' => array( __( 'Transfer Person', 'intrapress' ), __( 'Transfer', 'intrapress' ) ),
			'end'      => array( __( 'End Assignment', 'intrapress' ), __( 'Set Last Day', 'intrapress' ) ),
			'edit'     => array( __( 'Correct Assignment', 'intrapress' ), __( 'Save Correction', 'intrapress' ) ),
			'delete'   => array( __( 'Delete Assignment', 'intrapress' ), __( 'Delete Permanently', 'intrapress' ) ),
			default    => $this->is_main_location
				? array( __( 'Add Main Location', 'intrapress' ), __( 'Add Main Location', 'intrapress' ) )
				: array( __( 'Add Assignment', 'intrapress' ), __( 'Add Assignment', 'intrapress' ) ),
		};
	}

	/**
	 * Says what the form is for.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private function explanation(): string {
		return match ( $this->does ) {
			'transfer' => __( 'Enter where the person works from then on. The old assignment ends on the day before, if it does not end earlier, and stays in the list.', 'intrapress' ),
			'end'      => __( 'For somebody who leaves without a new assignment. It stays in the list.', 'intrapress' ),
			'edit'     => __( 'Only for mistakes. If the work of the person changes, transfer them instead, so that the past stays readable.', 'intrapress' ),
			'delete'   => __( 'Only for an assignment that never existed. If it did, end it instead, so that it can still be said later who worked where. This cannot be undone.', 'intrapress' ),
			default    => $this->is_main_location
				? __( 'The location at which the person has their place, whatever department they work in.', 'intrapress' )
				: __( 'The department in which the person works, at which location, and as what.', 'intrapress' ),
		};
	}

	/**
	 * Shows the form.
	 *
	 * @since 0.1.0
	 */
	public function render(): void {
		list( $title, $button ) = $this->titles();
		echo '<div class="wrap"><h1>' . esc_html( $title ) . '</h1>';
		if ( null !== $this->error ) {
			wp_admin_notice( esc_html( $this->error->get_error_message() ), array( 'type' => 'error' ) );
		}
		echo '<p>' . esc_html( $this->explanation() ) . '</p>';

		echo '<form method="post">';
		wp_nonce_field( $this->nonce() );
		printf( '<input type="hidden" name="%1$s[state]" value="%2$s" />', esc_attr( self::NAME ), esc_attr( null === $this->assignment ? '' : $this->assignment->state() ) );
		echo '<table class="form-table" role="presentation">';
		if ( 0 === $this->user_id ) {
			$this->show_field( 'person', __( 'Person', 'intrapress' ), sprintf( '<input type="text" class="regular-text" autocapitalize="none" autocorrect="off" value="%s" ', esc_attr( $this->values['person'] ) ), __( 'Username or email address.', 'intrapress' ), true );
		} else {
			self::show_text( __( 'Person', 'intrapress' ), Assignments_List_Table::name( $this->user_id ) );
		}
		if ( null !== $this->assignment ) {
			self::show_text( 'transfer' === $this->does ? __( 'So far', 'intrapress' ) : __( 'Assignment', 'intrapress' ), Labels::text( $this->assignment ) . wp_get_list_item_separator() . $this->assignment->period() );
		}
		if ( in_array( $this->does, array( 'add', 'transfer', 'edit' ), true ) ) {
			$this->show_place();
			$this->show_field( 'first_day', __( 'First day', 'intrapress' ), $this->day( 'first_day' ), $this->is_main_location ? '' : __( 'In the past, today or in the future.', 'intrapress' ), true );
		}
		if ( 'delete' !== $this->does ) {
			$this->show_field( 'last_day', __( 'Last day', 'intrapress' ), $this->day( 'last_day' ), 'end' === $this->does ? __( 'This day still counts.', 'intrapress' ) : __( 'This day still counts. Leave it empty if the end is open.', 'intrapress' ), 'end' === $this->does );
		}
		echo '</table><p class="submit">';
		submit_button( $button, 'primary', 'submit', false );
		printf( ' <a href="%1$s" class="button">%2$s</a>', esc_url( Assignments_Screen::url( 0 === $this->user_id ? array() : array( 'user' => $this->user_id ) ) ), esc_html__( 'Cancel', 'intrapress' ) );
		echo '</p></form></div>';
	}

	/**
	 * Shows department, location, position and main task, or the location alone.
	 *
	 * @since 0.1.0
	 */
	private function show_place(): void {
		$id     = fn ( string $name ): ?int => is_numeric( $this->values[ $name ] ) ? (int) $this->values[ $name ] : null;
		$choose = Assignment_Choices::option( '', __( '— Select —', 'intrapress' ), '' );
		if ( ! $this->is_main_location ) {
			$this->show_field( 'department', __( 'Department', 'intrapress' ), '<select>' . $choose . Assignment_Choices::departments( $id( 'department' ), false ) . '</select>', '', true );
		}
		$this->show_field(
			'location',
			__( 'Location', 'intrapress' ),
			'<select>' . $choose . ( $this->is_main_location ? '' : Assignment_Choices::option( 0, __( 'All locations', 'intrapress' ), $id( 'location' ) ) ) . Assignment_Choices::locations( $id( 'location' ), false ) . '</select>',
			$this->is_main_location ? '' : __( 'All locations is for somebody who works for the department wherever it is.', 'intrapress' ),
			true
		);
		if ( ! $this->is_main_location ) {
			$this->show_field( 'position', __( 'Position', 'intrapress' ), '<select>' . Assignment_Choices::option( 0, __( 'None', 'intrapress' ), $id( 'position' ) ?? 0 ) . Assignment_Choices::positions( $id( 'position' ), false ) . '</select>' );
			$this->show_field( 'main_task', __( 'Main task', 'intrapress' ), sprintf( '<input type="checkbox" value="1"%s ', checked( $this->values['main_task'], '1', false ) ), __( 'If another one is marked at the same time, the mark moves here. If none is, the one that began first is the main task.', 'intrapress' ) );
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
}
