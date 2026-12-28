<?php
/**
 * Where a permission comes from.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the ways to get a permission, for whoever has to explain one.
 *
 * @since 0.1.0
 */
enum Source: string {

	/**
	 * Somebody granted a role.
	 *
	 * @since 0.1.0
	 */
	case Grant = 'grant';

	/**
	 * Everybody has it for what belongs to themselves.
	 *
	 * @since 0.1.0
	 */
	case Own_Data = 'own_data';

	/**
	 * The person is super admin of the network.
	 *
	 * @since 0.1.0
	 */
	case Super_Admin = 'super_admin';
}
