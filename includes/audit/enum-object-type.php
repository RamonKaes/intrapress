<?php
/**
 * Kinds of objects in the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * Lists what a change in the audit log can be about.
 *
 * Every kind has to answer in `is_protected()`; there is no default, so that nobody can add a
 * committee and forget it. If only some objects of a kind are in such an area, whoever records the change says so.
 *
 * @since 0.1.0
 */
enum Object_Type: string {

	/**
	 * A WordPress user.
	 *
	 * @since 0.1.0
	 */
	case User = 'user';

	/**
	 * A setting of the site. It has no ID; the field says which one.
	 *
	 * @since 0.1.0
	 */
	case Setting = 'setting';

	/**
	 * A location. Its ID is that of the post.
	 *
	 * @since 0.1.0
	 */
	case Location = 'location';

	/**
	 * A department. Its ID is that of the term.
	 *
	 * @since 0.1.0
	 */
	case Department = 'department';

	/**
	 * A position. Its ID is that of the term.
	 *
	 * @since 0.1.0
	 */
	case Position = 'position';

	/**
	 * Assignment of a person.
	 *
	 * @since 0.1.0
	 */
	case Assignment = 'assignment';

	/**
	 * A role of WordPress. It has no ID; the field says which one.
	 *
	 * @since 0.1.0
	 */
	case Role = 'role';

	/**
	 * Role of a person in the intranet. One in a protected area says so by itself, see `Grant_Changes`.
	 *
	 * @since 0.1.0
	 */
	case Grant = 'grant';

	/**
	 * A region. Its ID is that of the term.
	 *
	 * @since 0.1.0
	 */
	case Region = 'region';

	/**
	 * A content, such as news. Its ID is that of the post. One for a committee says so by itself, see `Audience_Changes`.
	 *
	 * @since 0.1.0
	 */
	case Content = 'content';

	/**
	 * Tells whether an object is in a protected area, such as that of a committee. The log then says
	 * that something changed, but not what.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_protected(): bool {
		return match ( $this ) {
			self::User, self::Setting, self::Location, self::Department, self::Position, self::Assignment, self::Role, self::Grant, self::Region, self::Content => false,
		};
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
			self::User     => __( 'User', 'intrapress' ),
			self::Setting  => __( 'Setting', 'intrapress' ),
			self::Location => __( 'Location', 'intrapress' ),
			self::Department => __( 'Department', 'intrapress' ),
			self::Position => __( 'Position', 'intrapress' ),
			self::Assignment => __( 'Assignment', 'intrapress' ),
			self::Role => __( 'Role of WordPress', 'intrapress' ),
			self::Grant => __( 'Intranet role', 'intrapress' ),
			self::Region => __( 'Region', 'intrapress' ),
			self::Content => __( 'Content', 'intrapress' ),
		};
	}
}
