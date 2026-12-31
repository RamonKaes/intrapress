<?php
/**
 * Fields of an info page.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Assignments\Days;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what is stored about an info page besides its text and its place, each as a post meta. `Details` reads and writes them.
 *
 * @since 0.1.0
 */
enum Field: string {

	/**
	 * ID of the account of whoever is responsible for the content.
	 *
	 * @since 0.1.0
	 */
	case Responsible = 'responsible';

	/**
	 * Day from which the page is due for review, as `2027-12-31`.
	 *
	 * @since 0.1.0
	 */
	case Review = 'review';

	/**
	 * Registers all fields.
	 *
	 * They are not in the `meta` of the REST API: there somebody could choose an account they do not see. `Info_Pages_Controller` has them as properties of their own.
	 *
	 * @since 0.1.0
	 */
	public static function register_all(): void {
		foreach ( self::cases() as $field ) {
			register_post_meta(
				Post_Type::NAME,
				$field->key(),
				array(
					'type'              => 'string',
					'description'       => $field->label(),
					'single'            => true,
					'show_in_rest'      => false,
					'sanitize_callback' => array( $field, 'sanitize' ),
					// The box "Custom Fields" and the ways for single metas of WordPress know none of the rules.
					'auth_callback'     => '__return_false',
				)
			);
		}
	}

	/**
	 * Returns the name of the post meta.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function key(): string {
		return '_intrapress_' . $this->value;
	}

	/**
	 * Returns the name for people.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::Responsible => __( 'Responsible person', 'intrapress' ),
			self::Review      => __( 'Review date', 'intrapress' ),
		};
	}

	/**
	 * Returns the form in which a value is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return string Empty if it is none.
	 */
	public function sanitize( mixed $value ): string {
		if ( self::Review === $this ) {
			return Days::is_valid( $value ) ? (string) $value : '';
		}

		return is_numeric( $value ) && (int) $value > 0 && (string) (int) $value === (string) $value ? (string) $value : '';
	}
}
