<?php
/**
 * Fields of a location.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Locations;

use IntraPress\Capabilities;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what is stored about a location besides its name, each as a post meta.
 *
 * The form, the REST API and the database use the same rule for what a value may be. None of the
 * fields is required.
 *
 * @since 0.1.0
 */
enum Field: string {

	/**
	 * Address, several lines without a fixed order: that differs from country to country.
	 *
	 * @since 0.1.0
	 */
	case Address = 'address';

	/**
	 * Country, a code of ISO 3166-1 such as `DE`.
	 *
	 * @since 0.1.0
	 */
	case Country = 'country';

	/**
	 * Time zone, a name such as `Europe/Berlin`. Without one the time zone of the site holds.
	 *
	 * @since 0.1.0
	 */
	case Time_Zone = 'time_zone';

	/**
	 * Languages spoken there, the main one first, as language tags such as `de` or `zh-Hans`.
	 *
	 * @since 0.1.0
	 */
	case Languages = 'languages';

	/**
	 * Longest address, in characters.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const ADDRESS_LENGTH = 500;

	/**
	 * Largest number of languages.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const LANGUAGES_LIMIT = 20;

	/**
	 * Returns the key of the post meta. The underscore keeps it out of the custom fields WordPress shows.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function key(): string {
		return '_intrapress_' . $this->value;
	}

	/**
	 * Registers the post meta.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		$schema = match ( $this ) {
			self::Address   => array( 'maxLength' => self::ADDRESS_LENGTH ),
			self::Languages => array(
				'items'    => array( 'type' => 'string' ),
				'maxItems' => self::LANGUAGES_LIMIT,
			),
			default         => array(),
		};
		register_post_meta(
			Post_Type::NAME,
			$this->key(),
			array(
				'type'              => self::Languages === $this ? 'array' : 'string',
				'label'             => $this->label(),
				'description'       => $this->description(),
				'single'            => true,
				'default'           => $this->none(),
				'sanitize_callback' => fn ( mixed $value ): string|array => $this->normalize( $value ) ?? $this->none(),
				'auth_callback'     => fn ( bool $allowed, string $key, int $post_id, int $user_id ): bool => user_can( $user_id, 'edit_post', $post_id ) && $this->is_open_to( $user_id ),
				'revisions_enabled' => true,
				'show_in_rest'      => array(
					'name'   => $this->value,
					'schema' => $schema,
				),
			)
		);
	}

	/**
	 * Tells whether somebody who may edit a location may change this field as well.
	 *
	 * The time zone says when a day begins there, and with it when each role and each assignment begins and ends. So it is about the whole
	 * organization, as the status is, and needs the same right.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the user.
	 * @return bool
	 */
	public function is_open_to( int $user_id ): bool {
		return self::Time_Zone !== $this || user_can( $user_id, Capabilities::CREATE_LOCATIONS );
	}

	/**
	 * Returns the value of a field without one.
	 *
	 * @since 0.1.0
	 *
	 * @return ($this is self::Languages ? array{} : '')
	 */
	private function none(): string|array {
		return self::Languages === $this ? array() : '';
	}

	/**
	 * Brings a value into the form in which it is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value, without slashes.
	 * @return string|string[]|null Null if the field does not accept it.
	 */
	public function normalize( mixed $value ): string|array|null {
		if ( self::Languages === $this ) {
			return self::normalize_languages( $value );
		}
		if ( ! is_string( $value ) ) {
			return null;
		}
		if ( self::Address === $this ) {
			// What is not UTF-8 comes back empty from WordPress. That is a loss, not an empty address.
			if ( '' !== $value && '' === wp_check_invalid_utf8( $value ) ) {
				return null;
			}
			$value = sanitize_textarea_field( str_replace( array( "\r\n", "\r", "\0" ), array( "\n", "\n", '' ), $value ) );

			return mb_strlen( $value ) <= self::ADDRESS_LENGTH ? $value : null;
		}
		$is_valid = '' === $value || ( self::Country === $this ? Countries::is_valid( $value ) : Time_Zones::is_valid( $value ) );

		return $is_valid ? $value : null;
	}

	/**
	 * Brings a list of languages into the form in which it is stored: each once, in the order given.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $value Value.
	 * @return string[]|null Null if one of them is no language.
	 */
	private static function normalize_languages( mixed $value ): ?array {
		if ( ! is_array( $value ) ) {
			return null;
		}
		$languages = array();
		foreach ( $value as $language ) {
			// The form sends an empty text for each choice that was left out.
			if ( '' === $language ) {
				continue;
			}
			if ( ! is_string( $language ) || ! Languages::is_valid( $language ) ) {
				return null;
			}
			$languages[ $language ] = $language;
		}

		return count( $languages ) <= self::LANGUAGES_LIMIT ? array_values( $languages ) : null;
	}

	/**
	 * Returns the value of a location. What is stored but not valid, by older code for example, counts as none.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the location or of one of its revisions.
	 * @return ($this is self::Languages ? string[] : string)
	 */
	public function of( int $post_id ): string|array {
		return $this->normalize( get_metadata_raw( 'post', $post_id, $this->key(), true ) ) ?? $this->none();
	}

	/**
	 * Returns the value as text for people.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the location or of one of its revisions.
	 * @return string Empty for none.
	 */
	public function text( int $post_id ): string {
		$value = $this->of( $post_id );
		if ( is_array( $value ) ) {
			return implode( wp_get_list_item_separator(), array_map( array( Languages::class, 'name' ), $value ) );
		}

		return self::Country === $this && '' !== $value ? Countries::name( $value ) : $value;
	}

	/**
	 * Returns the label.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::Address   => __( 'Address', 'intrapress' ),
			self::Country   => __( 'Country', 'intrapress' ),
			self::Time_Zone => __( 'Time zone', 'intrapress' ),
			self::Languages => __( 'Languages', 'intrapress' ),
		};
	}

	/**
	 * Describes the value for those who use the REST API.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private function description(): string {
		return match ( $this ) {
			self::Address   => __( 'Address, with line breaks.', 'intrapress' ),
			self::Country   => __( 'Country as a code of ISO 3166-1, such as DE. Empty for none.', 'intrapress' ),
			self::Time_Zone => __( 'Name of the time zone, such as Europe/Berlin. Empty for that of the site.', 'intrapress' ),
			self::Languages => __( 'Languages spoken there, the main one first, as language tags such as de or zh-Hans.', 'intrapress' ),
		};
	}

	/**
	 * Says why a value was refused.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function refusal(): string {
		return match ( $this ) {
			/* translators: %s: number of characters. */
			self::Address   => sprintf( __( 'The address has to be text of at most %s characters.', 'intrapress' ), number_format_i18n( self::ADDRESS_LENGTH ) ),
			self::Country   => __( 'The country is not known.', 'intrapress' ),
			self::Time_Zone => __( 'The time zone is not known.', 'intrapress' ),
			/* translators: %s: number of languages. */
			self::Languages => sprintf( __( 'One of the languages is not known, or there are more than %s.', 'intrapress' ), number_format_i18n( self::LANGUAGES_LIMIT ) ),
		};
	}
}
