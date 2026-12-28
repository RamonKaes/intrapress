<?php
/**
 * Kinds of rights.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what somebody can be allowed to do in a module.
 *
 * @since 0.1.0
 */
enum Right: string {

	/**
	 * See it, also as a draft, and outside of what the audience of a content allows anyway.
	 *
	 * @since 0.1.0
	 */
	case Read = 'read';

	/**
	 * Add something.
	 *
	 * @since 0.1.0
	 */
	case Create = 'create';

	/**
	 * Change something.
	 *
	 * @since 0.1.0
	 */
	case Edit = 'edit';

	/**
	 * Show something to its audience.
	 *
	 * @since 0.1.0
	 */
	case Publish = 'publish';

	/**
	 * Release what somebody else wants to publish.
	 *
	 * @since 0.1.0
	 */
	case Approve = 'approve';

	/**
	 * Delete something.
	 *
	 * @since 0.1.0
	 */
	case Delete = 'delete';

	/**
	 * Decide what concerns more than one object, such as the tree of departments.
	 *
	 * @since 0.1.0
	 */
	case Manage = 'manage';
}
