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
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use WP_Error;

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

	use Form_Rows;

	/**
	 * Name of the fields.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const NAME = 'intrapress_assignment';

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
			$user_id = (int) $user_id;
			$areas   = Access::areas( get_current_user_id(), Module::Assignments, Right::Edit );
			$own     = $areas instanceof WP_Error ? $areas : Own_Areas::of( $areas );
			if ( $own instanceof WP_Error ) {
				self::stop( $own->get_error_message(), 500 );
			}
			// A main location is for the whole location.
			if ( array() === $areas || ( $is_main && ! $own->has_all_departments ) ) {
				self::stop( self::refusal(), 403 );
			}
			// The name of a person is told only to those who may change all of their assignments. Others enter whom they know.
			$user_id = current_user_can( Capabilities::EDIT_ASSIGNMENTS, $user_id ) ? $user_id : 0;
			if ( 0 !== $user_id && ! is_user_member_of_blog( $user_id ) ) {
				self::stop( __( 'There is no such person on this site.', 'intrapress' ), 404 );
			}

			return new self( $does, null, $user_id, $is_main );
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
			self::stop( self::refusal(), 403 );
		}
	}

	/**
	 * Returns the reason for somebody without the right.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private static function refusal(): string {
		return __( 'Sorry, you are not allowed to do that.', 'intrapress' );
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
		$sent = self::sent( $this->nonce() );
		if ( null === $sent ) {
			return '';
		}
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

		// The list shows the person, if it still has something of them that the user may see.
		$is_listed = current_user_can( Capabilities::READ_ASSIGNMENTS, 'delete' === $this->does ? $result->user_id : $result );

		return Assignments_Screen::url(
			( $is_listed ? array( 'user' => $result->user_id ) : array() ) + array(
				'message' => $this->does,
				'id'      => $result->id,
			)
		);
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
		$may   = Capabilities::may_assign( $right );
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
			);
			if ( $this->may_mark() ) {
				$values['main_task'] = '1' === $this->values['main_task'];
			}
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
	 * Tells whether the user may say what the main task is. That is about all tasks of the person, so an area is not enough. The mark stays as it
	 * is then, and the form does not have it.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	private function may_mark(): bool {
		return current_user_can( Capabilities::EDIT_ASSIGNMENTS, $this->user_id );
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

		return self::find_person( $this->values['person'] ) ?? Rules::refuse( 'person', self::no_person() );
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

		self::open( $this->nonce(), null === $this->assignment ? '' : $this->assignment->state() );
		$this->show_person( $this->user_id );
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
		self::close( $button, Assignments_Screen::url( 0 === $this->user_id ? array() : array( 'user' => $this->user_id ) ) );
		echo '</div>';
	}

	/**
	 * Shows department, location, position and main task, or the location alone.
	 *
	 * @since 0.1.0
	 */
	private function show_place(): void {
		$areas = Access::areas( get_current_user_id(), Module::Assignments, Right::Edit );
		$own   = $areas instanceof WP_Error ? $areas : Own_Areas::of( $areas );
		if ( $own instanceof WP_Error ) {
			wp_admin_notice( esc_html( $own->get_error_message() ), array( 'type' => 'error' ) );

			return;
		}
		$choose = Choices::option( '', __( '— Select —', 'intrapress' ), null );
		if ( ! $this->is_main_location ) {
			$this->show_field( 'department', __( 'Department', 'intrapress' ), '<select>' . $choose . Choices::departments( $this->number( 'department' ), false, $own->departments ) . '</select>', '', true );
		}
		$this->show_field(
			'location',
			__( 'Location', 'intrapress' ),
			'<select>' . $choose . ( $this->is_main_location || ! $own->has_all_locations ? '' : Choices::option( 0, __( 'All locations', 'intrapress' ), $this->number( 'location' ) ) ) . Choices::locations( $this->number( 'location' ), false, $own->locations ) . '</select>',
			$this->is_main_location || ! $own->has_all_locations ? '' : __( 'All locations is for somebody who works for the department wherever it is.', 'intrapress' ),
			true
		);
		if ( ! $this->is_main_location ) {
			$this->show_field( 'position', __( 'Position', 'intrapress' ), '<select>' . Choices::option( 0, __( 'None', 'intrapress' ), $this->number( 'position' ) ?? 0 ) . Choices::positions( $this->number( 'position' ), false ) . '</select>', __( 'If a role comes with the position, it holds once somebody who may grant it has confirmed it. If you may do so yourself, it is confirmed when you save.', 'intrapress' ) );
		}
		if ( ! $this->is_main_location && $this->may_mark() ) {
			$this->show_field( 'main_task', __( 'Main task', 'intrapress' ), sprintf( '<input type="checkbox" value="1"%s ', checked( $this->values['main_task'], '1', false ) ), __( 'If another one is marked at the same time, the mark moves here. If none is, the one that began first is the main task.', 'intrapress' ) );
		}
	}
}
