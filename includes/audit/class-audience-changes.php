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
use IntraPress\Audience\Senders;
use IntraPress\Permissions\Scope;

defined( 'ABSPATH' ) || exit;

/**
 * Records for whom a content is meant and in whose name it is written, and what was before.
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
		Log::record( Action::Audience_Changed, $post_id, self::values( Field::Audience, $before ), self::values( Field::Audience, $after ), 0, in_array( Rule_Type::Committee, $types, true ) );
	}

	/**
	 * Records another sender. About a committee the log says that something changed, but not what.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $post_id ID of the content.
	 * @param string[] $before  Keys of the sender before, none if there was none.
	 * @param string[] $after   Keys of the sender after.
	 */
	public static function sender_changed( int $post_id, array $before, array $after ): void {
		$senders = array_filter( array_map( array( Senders::class, 'from_key' ), array( ...$before, ...$after ) ) );
		Log::record( Action::Sender_Changed, $post_id, self::values( Field::Sender, $before ), self::values( Field::Sender, $after ), 0, array() !== array_filter( $senders, static fn ( Scope $sender ): bool => $sender->type->is_protected() ) );
	}

	/**
	 * Returns the recorded values.
	 *
	 * @since 0.1.0
	 *
	 * @param Field    $field Field.
	 * @param string[] $keys  Keys of rules, or of the sender.
	 * @return array<string, string>
	 */
	private static function values( Field $field, array $keys ): array {
		natsort( $keys );

		return array( $field->value => implode( ', ', $keys ) );
	}
}
