<?php
/**
 * Field for the role of a position.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Organization\Position_Role;
use IntraPress\Organization\Positions;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the role to the forms of the positions and to their list.
 *
 * @since 0.1.0
 */
final class Position_Role_Field {

	/**
	 * Name of the field and the nonce.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const NAME = 'intrapress_position_role';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		$name = Positions::NAME;
		add_action( "{$name}_add_form_fields", array( self::class, 'show_new' ) );
		add_action( "{$name}_edit_form_fields", array( self::class, 'show' ) );
		add_action( "created_$name", array( self::class, 'save' ) );
		add_action( "edited_$name", array( self::class, 'save' ) );
		add_filter( "manage_edit-{$name}_columns", array( self::class, 'add_column' ) );
		add_filter( "manage_{$name}_custom_column", array( self::class, 'show_column' ), 10, 3 );
	}

	/**
	 * Shows the field in the form for a new position.
	 *
	 * @since 0.1.0
	 */
	public static function show_new(): void {
		echo '<div class="form-field"><label for="' . esc_attr( self::NAME ) . '">' . esc_html__( 'Role', 'intrapress' ) . '</label>';
		self::show_choice( 0, '', __( 'Whoever is assigned in this position gets this role for the place of the assignment, once somebody who may grant it has confirmed it.', 'intrapress' ) );
		echo '</div>';
	}

	/**
	 * Shows the field in the form of a position.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Term $term Position.
	 */
	public static function show( WP_Term $term ): void {
		echo '<tr class="form-field"><th scope="row"><label for="' . esc_attr( self::NAME ) . '">' . esc_html__( 'Role', 'intrapress' ) . '</label></th><td>';
		self::show_choice( $term->term_id, (string) Position_Role::of( $term->term_id )?->key, __( 'Whoever is assigned in this position gets this role for the place of the assignment, once somebody who may grant it has confirmed it. If you choose another role, everybody in this position loses the old one at once, and the new one has to be confirmed for each of them. If you choose the old one again later, what was confirmed for it counts again.', 'intrapress' ) );
		echo '</td></tr>';
	}

	/**
	 * Shows the list to choose from.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $term_id     ID of the position, or 0 for a new one.
	 * @param string $chosen      Key of the role, or an empty text for none.
	 * @param string $description What the role does.
	 */
	private static function show_choice( int $term_id, string $chosen, string $description ): void {
		wp_nonce_field( self::NAME . "_$term_id", self::NAME . '_nonce', false );
		printf(
			'<select name="%1$s" id="%1$s" aria-describedby="%1$s-description">%2$s</select><p id="%1$s-description" class="description">%3$s</p>',
			esc_attr( self::NAME ),
			Choices::option( '', __( 'None', 'intrapress' ), null ) . Choices::roles( Position_Role::choices(), $chosen ), // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Choices escapes every option.
			esc_html( $description )
		);
	}

	/**
	 * Saves the field. Quick Edit and the REST API do not send its nonce and change nothing here.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the position.
	 */
	public static function save( int $term_id ): void {
		$nonce = sanitize_key( wp_unslash( $_POST[ self::NAME . '_nonce' ] ?? '' ) );
		$about = doing_action( 'created_' . Positions::NAME ) ? 0 : $term_id;
		if ( false === wp_verify_nonce( $nonce, self::NAME . "_$about" ) || ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared with the roles there are.
		$role = wp_unslash( $_POST[ self::NAME ] ?? '' );
		// A role that does not exist changes nothing, instead of taking the role from everybody.
		if ( Position_Role::normalize( $role ) === $role ) {
			update_term_meta( $term_id, Position_Role::KEY, $role );
		}
	}

	/**
	 * Adds the column.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $columns Columns; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function add_column( mixed $columns ): mixed {
		return is_array( $columns ) ? $columns + array( self::NAME => __( 'Role', 'intrapress' ) ) : $columns;
	}

	/**
	 * Shows the column.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $html    Content so far.
	 * @param string $column  Name of the column.
	 * @param int    $term_id ID of the position.
	 * @return mixed
	 */
	public static function show_column( mixed $html, string $column, int $term_id ): mixed {
		if ( self::NAME !== $column ) {
			return $html;
		}
		$role = Position_Role::of( $term_id );

		return null === $role ? '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'No role', 'intrapress' ) . '</span>' : esc_html( $role->label() );
	}
}
