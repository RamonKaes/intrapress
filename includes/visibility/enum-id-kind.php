<?php
/**
 * Kinds of IDs in a request.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

defined( 'ABSPATH' ) || exit;

/**
 * Says what the ID in a request is of.
 *
 * @since 0.1.0
 */
enum Id_Kind {

	/**
	 * A post, attachment or revision.
	 *
	 * @since 0.1.0
	 */
	case Post;

	/**
	 * A comment.
	 *
	 * @since 0.1.0
	 */
	case Comment;

	/**
	 * The picture above a post, where -1 stands for none.
	 *
	 * @since 0.1.0
	 */
	case Picture;
}
