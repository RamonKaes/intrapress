<?php
/**
 * Rights.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

defined( 'ABSPATH' ) || exit;

/**
 * Translates the rights of the plugin into those a role has.
 *
 * No right of the plugin is stored in a role. Each is a meta capability, as `edit_post` is in
 * WordPress, and `current_user_can()` gives the same answer everywhere. Who has it changes here only.
 *
 * @since 0.1.0
 */
final class Capabilities {

	/**
	 * Right to read the audit log.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const READ_AUDIT_LOG = 'intrapress_read_audit_log';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( self::class, 'map' ), 10, 2 );
	}

	/**
	 * Says which capabilities of WordPress a right of the plugin needs.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $caps Capabilities needed so far; another plugin may have made something else of them.
	 * @param mixed $cap  Capability that is asked for.
	 * @return mixed
	 */
	public static function map( mixed $caps, mixed $cap ): mixed {
		return self::READ_AUDIT_LOG === $cap ? array( 'manage_options' ) : $caps;
	}
}
