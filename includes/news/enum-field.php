<?php
/**
 * Fields of a news item.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\News;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what is stored about a news item besides its text, each as a post meta. `Details` reads and writes them.
 *
 * There is a row only for what is set. Few items are, and the lists look for the rows.
 *
 * @since 0.1.0
 */
enum Field: string {

	/**
	 * Whether it stands in front of everything until it ends.
	 *
	 * @since 0.1.0
	 */
	case Urgent = 'urgent';

	/**
	 * Whether it stands in front of what is not pinned, until it ends or somebody takes the pin away.
	 *
	 * @since 0.1.0
	 */
	case Pinned = 'pinned';

	/**
	 * Moment at which it leaves all lists, in UTC and in the form of the dates of a post.
	 *
	 * @since 0.1.0
	 */
	case End = 'end';

	/**
	 * Registers all fields.
	 *
	 * They are not in the `meta` of the REST API: there somebody could make an item urgent without an end. `News_Controller` has them as properties of their own.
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
			self::Urgent => __( 'Urgent', 'intrapress' ),
			self::Pinned => __( 'Pinned', 'intrapress' ),
			self::End    => __( 'End', 'intrapress' ),
		};
	}

	/**
	 * Returns the form in which a value is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return string Empty if it is none. An end that is empty has passed, for the database as for `Details`.
	 */
	public function sanitize( mixed $value ): string {
		if ( self::End !== $this ) {
			return in_array( $value, array( true, 1, '1' ), true ) ? '1' : '';
		}

		return is_string( $value ) && false !== \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value ) ? $value : '';
	}
}
