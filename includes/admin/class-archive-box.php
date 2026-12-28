<?php
/**
 * Box to archive a department or position.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Organization\Archive;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Adds a box to the forms of departments and positions, and a column to their lists.
 *
 * The form to add one does not have it: whoever adds a department wants to use it.
 *
 * @since 0.1.0
 */
final class Archive_Box {

	/**
	 * Name of the box and the nonce.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const NAME = 'intrapress_archived';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		foreach ( array( Departments::NAME, Positions::NAME ) as $taxonomy ) {
			add_action( "{$taxonomy}_edit_form_fields", array( self::class, 'show' ), 20 );
			add_action( "edited_$taxonomy", array( self::class, 'save' ) );
			add_filter( "manage_edit-{$taxonomy}_columns", array( self::class, 'add_column' ), 20 );
			add_filter( "manage_{$taxonomy}_custom_column", array( self::class, 'show_column' ), 10, 3 );
		}
	}

	/**
	 * Shows the box.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Term $term Department or position.
	 */
	public static function show( WP_Term $term ): void {
		echo '<tr><th scope="row">' . esc_html__( 'Archive', 'intrapress' ) . '</th><td>';
		wp_nonce_field( self::NAME . "_{$term->term_id}", self::NAME . '_nonce', false );
		printf(
			'<label for="%1$s"><input type="checkbox" name="%1$s" id="%1$s" value="1" aria-describedby="%1$s-description"%2$s /> %3$s</label><p class="description" id="%1$s-description">%4$s</p></td></tr>',
			esc_attr( self::NAME ),
			checked( Archive::has( $term->term_id ), true, false ),
			esc_html__( 'Do not offer for new assignments', 'intrapress' ),
			esc_html__( 'For one that no longer exists. New contents cannot be meant for it either. Whoever is assigned stays assigned until you transfer them or end it, and the history stays.', 'intrapress' )
		);
	}

	/**
	 * Saves the box. Quick Edit and the REST API do not send its nonce and change nothing here.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the department or position.
	 */
	public static function save( int $term_id ): void {
		$nonce = sanitize_key( wp_unslash( $_POST[ self::NAME . '_nonce' ] ?? '' ) );
		if ( false !== wp_verify_nonce( $nonce, self::NAME . "_$term_id" ) && current_user_can( 'edit_term', $term_id ) ) {
			// A browser sends nothing for an empty box.
			update_term_meta( $term_id, Archive::KEY, isset( $_POST[ self::NAME ] ) );
		}
	}

	/**
	 * Adds the column.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $columns Columns.
	 * @return mixed
	 */
	public static function add_column( mixed $columns ): mixed {
		return is_array( $columns ) ? $columns + array( self::NAME => __( 'Status', 'intrapress' ) ) : $columns;
	}

	/**
	 * Shows the column.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $html    Content so far.
	 * @param string $column  Name of the column.
	 * @param int    $term_id ID of the department or position.
	 * @return mixed
	 */
	public static function show_column( mixed $html, string $column, int $term_id ): mixed {
		if ( self::NAME !== $column ) {
			return $html;
		}

		return Archive::has( $term_id ) ? esc_html__( 'Archived', 'intrapress' ) : esc_html__( 'Active', 'intrapress' );
	}
}
