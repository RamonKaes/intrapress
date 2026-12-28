<?php
/**
 * Reasons against a deletion.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Organization;

defined( 'ABSPATH' ) || exit;

/**
 * Lists why a department, position or region cannot be deleted.
 *
 * @since 0.1.0
 */
enum Obstacle {

	/**
	 * It has sub-departments.
	 *
	 * @since 0.1.0
	 */
	case Children;

	/**
	 * Somebody is or was assigned to it.
	 *
	 * @since 0.1.0
	 */
	case Assignments;

	/**
	 * Somebody has or had a role in the intranet for it.
	 *
	 * @since 0.1.0
	 */
	case Grants;

	/**
	 * A content is meant for it, also one in the Trash.
	 *
	 * @since 0.1.0
	 */
	case Audiences;

	/**
	 * A content is written in its name, also one in the Trash.
	 *
	 * @since 0.1.0
	 */
	case Sender;

	/**
	 * The database does not answer. That is no proof that nothing refers to it.
	 *
	 * @since 0.1.0
	 */
	case Unknown;

	/**
	 * Somebody else is changing the organization, and could put it to use.
	 *
	 * @since 0.1.0
	 */
	case Locked;

	/**
	 * Says it in a few words, for a list.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function label(): string {
		return match ( $this ) {
			self::Children    => __( 'Has sub-departments', 'intrapress' ),
			self::Assignments => __( 'People are or were assigned', 'intrapress' ),
			self::Grants      => __( 'Somebody has or had a role for it', 'intrapress' ),
			self::Audiences   => __( 'Contents are meant for it', 'intrapress' ),
			self::Sender      => __( 'Contents are written in its name', 'intrapress' ),
			self::Unknown,
			self::Locked      => __( 'Cannot be deleted now', 'intrapress' ),
		};
	}

	/**
	 * Says why the deletion is refused.
	 *
	 * @since 0.1.0
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return string
	 */
	public function refusal( string $taxonomy ): string {
		return match ( $this ) {
			self::Children    => __( 'A department with sub-departments cannot be deleted. Move or delete them first.', 'intrapress' ),
			self::Assignments => Positions::NAME === $taxonomy
				? __( 'A position cannot be deleted while people are or were assigned to it.', 'intrapress' )
				: __( 'A department cannot be deleted while people are or were assigned to it.', 'intrapress' ),
			self::Grants      => __( 'A department cannot be deleted while somebody has or had a role for it.', 'intrapress' ),
			self::Audiences   => match ( $taxonomy ) {
				Positions::NAME   => __( 'A position cannot be deleted while a content is meant for it, also one in the Trash. Choose another audience for the content first.', 'intrapress' ),
				Departments::NAME => __( 'A department cannot be deleted while a content is meant for it, also one in the Trash. Choose another audience for the content first.', 'intrapress' ),
				default           => __( 'A region cannot be deleted while a content is meant for it, also one in the Trash. Choose another audience for the content first.', 'intrapress' ),
			},
			self::Sender      => __( 'A department cannot be deleted while a content is written in its name, also one in the Trash. Choose another sender for the content first.', 'intrapress' ),
			self::Unknown     => __( 'The assignments, roles or audiences could not be read, so nothing was deleted.', 'intrapress' ),
			self::Locked      => __( 'Somebody else is changing the organization right now, so nothing was deleted. Please try again.', 'intrapress' ),
		};
	}
}
