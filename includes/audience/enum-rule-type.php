<?php
/**
 * Kinds of rules.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what a rule of an audience can be about. The keys are those of the REST API.
 *
 * @since 0.1.0
 */
enum Rule_Type: string {

	/**
	 * The whole organization.
	 *
	 * @since 0.1.0
	 */
	case Organization = 'organization';

	/**
	 * A department, a location or region, a position, or several of them in the same assignment.
	 *
	 * @since 0.1.0
	 */
	case Place = 'place';

	/**
	 * A committee. There are none yet, so nobody belongs to it and it cannot be chosen.
	 *
	 * @since 0.1.0
	 */
	case Committee = 'committee';
}
