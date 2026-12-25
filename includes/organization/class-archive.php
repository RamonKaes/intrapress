<?php
/**
 * Archived departments and positions.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Organization;

defined( 'ABSPATH' ) || exit;

/**
 * Takes a department or position out of the choice that no longer exists.
 *
 * It cannot be deleted as long as somebody worked there, and terms have neither a status nor a Trash. So a field says that nobody
 * new can be assigned. It ends no assignment and takes nobody's rights away.
 *
 * @since 0.1.0
 */
final class Archive {

	/**
	 * Key of the term meta: `1` if archived, empty or missing if not.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const KEY = '_intrapress_archived';

	/**
	 * Registers the field for a taxonomy.
	 *
	 * @since 0.1.0
	 *
	 * @param string $taxonomy Taxonomy.
	 */
	public static function register( string $taxonomy ): void {
		register_term_meta(
			$taxonomy,
			self::KEY,
			array(
				'type'              => 'boolean',
				'label'             => __( 'Archived', 'intrapress' ),
				'description'       => __( 'Whether nobody new can be assigned.', 'intrapress' ),
				'single'            => true,
				'default'           => false,
				'sanitize_callback' => 'rest_sanitize_boolean',
				'auth_callback'     => static fn ( bool $allowed, string $key, int $term_id, int $user_id ): bool => user_can( $user_id, 'edit_term', $term_id ),
				'show_in_rest'      => array( 'name' => 'archived' ),
			)
		);
	}

	/**
	 * Tells whether a department or position is archived.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID.
	 * @return bool
	 */
	public static function has( int $term_id ): bool {
		return '1' === get_metadata_raw( 'term', $term_id, self::KEY, true );
	}
}
