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
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use WP_Error;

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
	 * Records a change. About a content for a committee or by one the log says that something changed, but not what. The same holds for a rule or a sender this version does not know, since it could be about one.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $post_id ID of the content.
	 * @param string[] $before  Keys of the rules before.
	 * @param string[] $after   Keys of the rules after.
	 */
	public static function changed( int $post_id, array $before, array $after ): void {
		$is_closed = self::is_closed( array( ...$before, ...$after ), Term_Store::stored( $post_id, Senders::TAXONOMY ) );
		Log::record( Action::Audience_Changed, $post_id, self::values( Field::Audience, $before ), self::values( Field::Audience, $after ), 0, $is_closed );
	}

	/**
	 * Records another sender, in the same way.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $post_id ID of the content.
	 * @param string[] $before  Keys of the sender before, none if there was none.
	 * @param string[] $after   Keys of the sender after.
	 */
	public static function sender_changed( int $post_id, array $before, array $after ): void {
		$is_closed = self::is_closed( Audiences::keys( $post_id ), array( ...$before, ...$after ) );
		Log::record( Action::Sender_Changed, $post_id, self::values( Field::Sender, $before ), self::values( Field::Sender, $after ), 0, $is_closed );
	}

	/**
	 * Tells whether a content is closed because of a rule or a sender, or could be.
	 *
	 * @since 0.1.0
	 *
	 * @param string[]|WP_Error $rules   Keys of rules.
	 * @param string[]|WP_Error $senders Keys of senders.
	 * @return bool
	 */
	private static function is_closed( array|WP_Error $rules, array|WP_Error $senders ): bool {
		return $rules instanceof WP_Error || $senders instanceof WP_Error
			|| array() !== array_filter( $rules, array( Rule::class, 'is_closed' ) ) || array() !== array_filter( $senders, array( Senders::class, 'is_closed' ) );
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
