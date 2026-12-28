<?php
/**
 * Entry of the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * An entry as it was written. It has no way to change it.
 *
 * Actions, objects and fields are kept as they stand in the database: older or newer code may have
 * written some this code does not know. Their keys are shown then.
 *
 * @since 0.1.0
 */
final class Entry {

	/**
	 * Sets up an entry.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                 $id          ID.
	 * @param string                              $created_at  Time in UTC, `Y-m-d H:i:s`.
	 * @param int                                 $actor_id    User who made the change, or 0.
	 * @param string                              $origin      How it was made, see `Origin`.
	 * @param string                              $action      What was done, see `Action`.
	 * @param string                              $object_type Kind of the object, see `Object_Type`.
	 * @param int                                 $object_id   ID of the object, or 0.
	 * @param int                                 $user_id     User the change is about, or 0.
	 * @param array<string, string|int|bool|null> $before      Values before, by field.
	 * @param array<string, string|int|bool|null> $after       Values after, by field.
	 */
	public function __construct(
		public readonly int $id,
		public readonly string $created_at,
		public readonly int $actor_id,
		public readonly string $origin,
		public readonly string $action,
		public readonly string $object_type,
		public readonly int $object_id,
		public readonly int $user_id,
		public readonly array $before,
		public readonly array $after,
	) {}

	/**
	 * Makes an entry from a row of the table.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $row Row.
	 * @return self
	 */
	public static function from_row( array $row ): self {
		// The database hands on every value as text.
		$row = array_filter( $row, 'is_string' );

		return new self(
			(int) ( $row['id'] ?? 0 ),
			$row['created_at'] ?? '',
			(int) ( $row['actor_id'] ?? 0 ),
			$row['origin'] ?? '',
			$row['action'] ?? '',
			$row['object_type'] ?? '',
			(int) ( $row['object_id'] ?? 0 ),
			(int) ( $row['user_id'] ?? 0 ),
			self::decode( $row['old_values'] ?? '' ),
			self::decode( $row['new_values'] ?? '' )
		);
	}

	/**
	 * Writes values as text. What is not UTF-8 in a value is replaced, so that the entry is not lost.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, string|int|bool|null> $values Values by field.
	 * @return string Empty for none.
	 */
	public static function encode( array $values ): string {
		return array() === $values ? '' : (string) wp_json_encode( $values, JSON_INVALID_UTF8_SUBSTITUTE );
	}

	/**
	 * Reads values from text.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text Text.
	 * @return array<string, string|int|bool|null>
	 */
	private static function decode( string $text ): array {
		$values = array();
		foreach ( (array) json_decode( $text, true ) as $field => $value ) {
			if ( is_string( $value ) || is_int( $value ) || is_bool( $value ) ) {
				$values[ (string) $field ] = $value;
			}
		}

		return $values;
	}

	/**
	 * Returns what changed, field by field.
	 *
	 * @since 0.1.0
	 *
	 * @return array<int, array{field: string, before: string|int|bool|null, after: string|int|bool|null}>
	 */
	public function changes(): array {
		$changes = array();
		foreach ( array_keys( $this->before + $this->after ) as $field ) {
			$changes[] = array(
				'field'  => $field,
				'before' => $this->before[ $field ] ?? null,
				'after'  => $this->after[ $field ] ?? null,
			);
		}

		return $changes;
	}

	/**
	 * Describes the changes for people.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, array<int|string, string>> $names Names of departments, locations and the like by field and ID, and audiences by their value, as far as the reader may see them.
	 * @return string[] A text per field.
	 */
	public function descriptions( array $names = array() ): array {
		$text  = static function ( ?Field $field, string|int|bool|null $value ) use ( $names ): ?string {
			return null === $value ? null : $names[ $field->value ?? '' ][ is_string( $value ) ? $value : (int) $value ] ?? $field?->format( $value ) ?? (string) $value;
		};
		$texts = array();
		foreach ( $this->changes() as $change ) {
			$field = Field::tryFrom( $change['field'] );
			$label = $field?->label() ?? $change['field'];
			$old   = $text( $field, $change['before'] );
			$new   = $text( $field, $change['after'] );

			if ( null !== $old && null !== $new ) {
				/* translators: 1: name of a field, such as "Role", 2: its new value, 3: its old value. */
				$texts[] = sprintf( __( '%1$s: %2$s (before: %3$s)', 'intrapress' ), $label, $new, $old );
			} else {
				/* translators: 1: name of a field, such as "Role", or what was done, 2: its value, or what it is about. */
				$texts[] = sprintf( __( '%1$s: %2$s', 'intrapress' ), $label, $new ?? $old );
			}
		}

		return $texts;
	}

	/**
	 * Returns the label of the action.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function action_label(): string {
		return Action::tryFrom( $this->action )?->label() ?? $this->action;
	}

	/**
	 * Returns the label of the kind of object.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function object_label(): string {
		return Object_Type::tryFrom( $this->object_type )?->label() ?? $this->object_type;
	}
}
