<?php
/**
 * Writing to the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Database\DB;
use IntraPress\Database\Schema;
use IntraPress\Options;

defined( 'ABSPATH' ) || exit;

/**
 * Records changes. This is the only way into the audit log, and there is none to change an entry.
 *
 * The log can be used to watch people, so it takes as little as possible, and the caller cannot make
 * it take more: only the actions and fields of the lists `Action` and `Field`, and only if a value
 * differs. Reading something changes nothing, so it cannot be recorded. Who acts and when is not for
 * the caller to say.
 *
 * @since 0.1.0
 */
final class Log {

	/**
	 * Version of the tables that brought the table of the log.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const SINCE_DB_VERSION = 2;

	/**
	 * Tells whether the current site has the log. It has none before its first request with the
	 * plugin, and none if the plugin is active on other sites of the network only.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public static function exists(): bool {
		$version = get_option( Options::DB_VERSION );

		return is_numeric( $version ) && (int) $version >= self::SINCE_DB_VERSION;
	}

	/**
	 * Records a change that has been made.
	 *
	 * If the entry cannot be written, the change stays: taking a right away must not fail because
	 * the log is full. The time of the failure is kept, and the screen of the log and Site Health
	 * say that entries are missing.
	 *
	 * @since 0.1.0
	 *
	 * @param Action               $action       What was done.
	 * @param int                  $object_id    ID of the object, 0 if it has none.
	 * @param array<string, mixed> $before       Values before, by the key of the field; empty for something new.
	 * @param array<string, mixed> $after        Values after; empty for something that is gone.
	 * @param int                  $user_id      User the change is about. For an object that is a user, it is that one.
	 * @param bool                 $is_protected Whether this object is in a protected area, although others of its kind are not.
	 * @return bool Whether the log has everything it should have, also if nothing changed.
	 */
	public static function record( Action $action, int $object_id, array $before, array $after, int $user_id = 0, bool $is_protected = false ): bool {
		$type   = $action->object_type();
		$values = self::values( $action, $before, $after, $is_protected || $type->is_protected() );
		if ( null === $values ) {
			return true;
		}
		if ( ! self::exists() ) {
			// The site should have the log if an upgrade failed, so the entry is missing.
			if ( false !== get_option( Options::DB_UPGRADE_FAILED ) ) {
				self::miss();
			}
			return false;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery -- A table of the plugin.
		$written = DB::wpdb()->insert(
			Schema::table( 'audit_log' ),
			array(
				'created_at'  => current_time( 'mysql', true ),
				'actor_id'    => get_current_user_id(),
				'origin'      => Origin::current()->value,
				'action'      => $action->value,
				'object_type' => $type->value,
				'object_id'   => $object_id,
				'user_id'     => Object_Type::User === $type ? $object_id : $user_id,
				'old_values'  => Entry::encode( $values[0] ),
				'new_values'  => Entry::encode( $values[1] ),
			)
		);
		if ( false === $written ) {
			self::miss();
			return false;
		}

		return true;
	}

	/**
	 * Notes that an entry is missing. The site health and the screen of the log say so.
	 *
	 * @since 0.1.0
	 */
	public static function miss(): void {
		update_option( Options::AUDIT_LOG_FAILED, time(), false );
	}

	/**
	 * Reduces the values to what the log may keep.
	 *
	 * @since 0.1.0
	 *
	 * @param Action               $action       What was done.
	 * @param array<string, mixed> $before       Values before.
	 * @param array<string, mixed> $after        Values after.
	 * @param bool                 $is_protected Whether the object is in a protected area.
	 * @return array{array<string, string|int|bool|null>, array<string, string|int|bool|null>}|null Values before
	 *                                                                                              and after, null if nothing changed.
	 */
	public static function values( Action $action, array $before, array $after, bool $is_protected ): ?array {
		$old    = array();
		$new    = array();
		$fields = array();
		foreach ( $action->fields() as $field ) {
			$key            = $field->value;
			$fields[ $key ] = true;

			$old_value = $field->normalize( $before[ $key ] ?? null );
			$new_value = $field->normalize( $after[ $key ] ?? null );
			if ( ( null === $old_value && isset( $before[ $key ] ) ) || ( null === $new_value && isset( $after[ $key ] ) ) ) {
				/* translators: %s: key of a field. */
				_doing_it_wrong( __METHOD__, esc_html( sprintf( __( 'The field %s does not accept this kind of value.', 'intrapress' ), $key ) ), '0.1.0' );
			}
			if ( $old_value === $new_value ) {
				continue;
			}
			if ( null !== $old_value ) {
				$old[ $key ] = $old_value;
			}
			if ( null !== $new_value ) {
				$new[ $key ] = $new_value;
			}
		}

		$unknown = array_keys( array_diff_key( $before + $after, $fields ) );
		if ( array() !== $unknown || ( array() === $before + $after && array() !== $fields ) ) {
			_doing_it_wrong( __METHOD__, esc_html__( 'A change needs values, and only those of the fields its action lists.', 'intrapress' ), '0.1.0' );
		}
		if ( array() === $old + $new && array() !== $fields ) {
			return null;
		}

		return $is_protected ? array( array(), array() ) : array( $old, $new );
	}

	/**
	 * Returns when an entry could last not be written, as long as it would still be in the log.
	 *
	 * @since 0.1.0
	 *
	 * @return ?int Timestamp, or null if the log is complete.
	 */
	public static function last_failure(): ?int {
		$time = get_option( Options::AUDIT_LOG_FAILED );

		return is_numeric( $time ) && (int) $time >= Retention::cutoff() ? (int) $time : null;
	}
}
