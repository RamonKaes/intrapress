<?php
/**
 * Sender and audience of a content.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Answers whether somebody may let a content out, in the name of one area and for others.
 *
 * It is not decided yet whether some senders, such as human resources or a committee, may write to everybody in their own name.
 * Until then the strict rule holds, without an exception for anybody: whoever publishes or approves needs the right for the sender and for every
 * audience. This class is the only place that knows the rule.
 *
 * @since 0.1.0
 */
final class Publishing {

	/**
	 * Returns every part for which the right is needed, with the permissions that give it. A part without any is what is missing.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id   ID of the person.
	 * @param Right    $right     Right, `Right::Publish` or `Right::Approve`.
	 * @param Scope    $sender    Area in whose name the content is sent.
	 * @param Scope[]  $audiences Areas it is meant for.
	 * @param int|null $time      Another time than now, as Unix time.
	 * @return list<array{is_sender: bool, scope: Scope, reasons: list<Permission>}>|WP_Error
	 *
	 * @phpstan-param list<Scope> $audiences
	 */
	public static function parts( int $user_id, Right $right, Scope $sender, array $audiences, ?int $time = null ): array|WP_Error {
		$parts = array();
		foreach ( array( $sender, ...$audiences ) as $index => $scope ) {
			$reasons = Access::reasons( $user_id, Module::News, $right, array( $scope ), $time );
			if ( $reasons instanceof WP_Error ) {
				return $reasons;
			}
			$parts[] = array(
				'is_sender' => 0 === $index,
				'scope'     => $scope,
				'reasons'   => $reasons,
			);
		}

		return $parts;
	}

	/**
	 * Tells whether somebody may let a content out. Without an audience nobody may.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id   ID of the person.
	 * @param Right    $right     Right, `Right::Publish` or `Right::Approve`.
	 * @param Scope    $sender    Area in whose name the content is sent.
	 * @param Scope[]  $audiences Areas it is meant for.
	 * @param int|null $time      Another time than now, as Unix time.
	 * @return bool
	 *
	 * @phpstan-param list<Scope> $audiences
	 */
	public static function may( int $user_id, Right $right, Scope $sender, array $audiences, ?int $time = null ): bool {
		$parts = self::parts( $user_id, $right, $sender, $audiences, $time );

		return ! $parts instanceof WP_Error && array() !== $audiences && ! in_array( array(), array_column( $parts, 'reasons' ), true );
	}
}
