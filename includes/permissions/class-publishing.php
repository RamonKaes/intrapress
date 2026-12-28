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
 * Whoever writes needs the right for the sender and for every audience. Some senders may write to everybody, see `Scope_Type::writes_to_everybody()`: for them the right for the sender is enough.
 * Nobody gets into a protected area that way. This class is the only place that knows the rule.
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
	 * @param Module   $module    Module of the content.
	 * @param Right    $right     Right, such as `Right::Publish` or `Right::Approve`.
	 * @param Scope    $sender    Area in whose name the content is written.
	 * @param Scope[]  $audiences Areas it is meant for.
	 * @param int|null $time      Another time than now, as Unix time.
	 * @return list<array{is_sender: bool, scope: Scope, reasons: list<Permission>}>|WP_Error
	 *
	 * @phpstan-param list<Scope> $audiences
	 */
	public static function parts( int $user_id, Module $module, Right $right, Scope $sender, array $audiences, ?int $time = null ): array|WP_Error {
		if ( $sender->type->writes_to_everybody() ) {
			$audiences = array_filter( $audiences, static fn ( Scope $audience ): bool => $audience->type->is_protected() );
		}
		$parts = array();
		foreach ( array( $sender, ...array_values( $audiences ) ) as $index => $scope ) {
			$reasons = Access::reasons( $user_id, $module, $right, array( $scope ), $time );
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
	 * @param Module   $module    Module of the content.
	 * @param Right    $right     Right, such as `Right::Publish` or `Right::Approve`.
	 * @param Scope    $sender    Area in whose name the content is written.
	 * @param Scope[]  $audiences Areas it is meant for.
	 * @param int|null $time      Another time than now, as Unix time.
	 * @return bool
	 *
	 * @phpstan-param list<Scope> $audiences
	 */
	public static function may( int $user_id, Module $module, Right $right, Scope $sender, array $audiences, ?int $time = null ): bool {
		$parts = self::parts( $user_id, $module, $right, $sender, $audiences, $time );

		return ! $parts instanceof WP_Error && array() !== $audiences && ! in_array( array(), array_column( $parts, 'reasons' ), true );
	}

	/**
	 * Returns the areas somebody can write to, if they choose the right sender among those in whose name they may write. It is for what is offered, and allows nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $senders Areas in whose name they may write.
	 * @return list<Scope>
	 *
	 * @phpstan-param list<Scope> $senders
	 */
	public static function audiences( array $senders ): array {
		$is_everybody = array() !== array_filter( $senders, static fn ( Scope $sender ): bool => $sender->type->writes_to_everybody() );

		return $is_everybody ? array( Scope::organization(), ...array_values( array_filter( $senders, static fn ( Scope $sender ): bool => $sender->type->is_protected() ) ) ) : $senders;
	}
}
