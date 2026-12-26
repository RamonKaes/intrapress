<?php
/**
 * Changes of audiences in the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Rule_Type;

defined( 'ABSPATH' ) || exit;

/**
 * Records for whom a content is meant, and for whom it was before.
 *
 * Who could see what and since when is what the log is for, and nothing else says it: rules have no revisions. The entry has the ID of the content and
 * never its title, since whoever reads the log need not belong to its audience.
 *
 * @since 0.1.0
 */
final class Audience_Changes {

	/**
	 * Records a change. About a content for a committee the log says that something changed, but not what.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $post_id ID of the content.
	 * @param string[] $before  Keys of the rules before.
	 * @param string[] $after   Keys of the rules after.
	 */
	public static function changed( int $post_id, array $before, array $after ): void {
		$types = array_column( Audiences::rules( array( ...$before, ...$after ) ), 'type' );
		Log::record( Action::Audience_Changed, $post_id, self::values( $before ), self::values( $after ), 0, in_array( Rule_Type::Committee, $types, true ) );
	}

	/**
	 * Returns the recorded values.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $keys Keys of rules.
	 * @return array<string, string>
	 */
	private static function values( array $keys ): array {
		natsort( $keys );

		return array( Field::Audience->value => implode( ', ', $keys ) );
	}
}
