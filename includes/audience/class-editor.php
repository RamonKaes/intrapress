<?php
/**
 * Changes of audiences.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Audit\Audience_Changes;
use IntraPress\Audit\Log;
use IntraPress\Database\Lock;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The only way to change for whom a content is meant and in whose name it is written.
 *
 * It decides about no rights; whoever calls it has to, as with `wp_set_object_terms()`. That is not enough though if somebody acts: a department can get
 * other sub-departments between the check and the change, and the right depends on them. So everything that acts for somebody hands over the question, `$may`, and it
 * is asked while nobody else can change the organization. `Capabilities::may_change_audience()` is that question for whoever is logged in and an audience, and `Capabilities::may_send_as()` for a sender. Whether they may edit the
 * content is asked by the caller alone.
 *
 * Whoever acts for somebody removes no rule this version does not know. The content is closed because of it, and would be open without it.
 *
 * @since 0.1.0
 */
final class Editor {

	/**
	 * Replaces the rules of a content. For whoever acts for somebody those this version does not know stay.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                $post_id ID of the content.
	 * @param Rule[]                             $rules All rules it has then. None means that it is for nobody.
	 * @param (callable(list<Scope>): bool)|null $may     Whether whoever wants it may write to all of these areas, or null for a change by the system.
	 * @return Rule[]|WP_Error Rules as they are stored.
	 *
	 * @phpstan-param list<Rule> $rules
	 * @phpstan-return list<Rule>|WP_Error
	 */
	public static function set( int $post_id, array $rules, ?callable $may = null ): array|WP_Error {
		return self::locked( $post_id, static fn (): array => $rules, $may );
	}

	/**
	 * Adds rules to a content and removes others. The rest stays as it is at that moment, whatever whoever wants it has seen before.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                $post_id ID of the content.
	 * @param Rule[]                             $added Rules it gets.
	 * @param string[]                           $gone Keys of rules that go.
	 * @param (callable(list<Scope>): bool)|null $may     Whether whoever wants it may write to all of these areas, or null for a change by the system.
	 * @return Rule[]|WP_Error Rules as they are stored.
	 *
	 * @phpstan-param list<Rule> $added
	 * @phpstan-return list<Rule>|WP_Error
	 */
	public static function change( int $post_id, array $added, array $gone, ?callable $may = null ): array|WP_Error {
		return self::locked( $post_id, static fn ( array $before ): array => array( ...Audiences::rules( array_diff( $before, $gone ) ), ...$added ), $may );
	}

	/**
	 * Changes the rules while nobody else can change anything.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                $post_id ID of the content.
	 * @param callable(string[]): list<Rule>     $choose Gets the keys of the rules it has, and returns all rules it has then.
	 * @param (callable(list<Scope>): bool)|null $may     Whether whoever wants it may write to all of these areas.
	 * @return Rule[]|WP_Error
	 *
	 * @phpstan-return list<Rule>|WP_Error
	 */
	private static function locked( int $post_id, callable $choose, ?callable $may ): array|WP_Error {
		if ( ! in_array( get_post_type( $post_id ), Audiences::types(), true ) ) {
			return new WP_Error( 'intrapress_audience_unknown', __( 'This content does not exist, or its kind has no audience.', 'intrapress' ), array( 'status' => 400 ) );
		}
		if ( ! self::lock() ) {
			return Lock::refusal();
		}
		try {
			$before = Audiences::keys( $post_id );

			return $before instanceof WP_Error ? $before : self::replace( $post_id, $before, $choose( $before ), $may );
		} finally {
			Lock::release();
		}
	}

	/**
	 * Changes in whose name a content is written.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                       $post_id ID of the content.
	 * @param Scope                                     $sender Area in whose name it is written then.
	 * @param (callable(Scope, list<Scope>): bool)|null $may     Whether whoever wants it may write in the name of an area to all of these areas, or null for a change by the system. It is asked for the sender the content had as well,
	 *                                                           and gets the areas the content is meant for, or none.
	 * @return Scope|WP_Error Sender as it is stored.
	 */
	public static function send_as( int $post_id, Scope $sender, ?callable $may = null ): Scope|WP_Error {
		if ( ! in_array( get_post_type( $post_id ), Senders::types(), true ) ) {
			return new WP_Error( 'intrapress_sender_unknown', __( 'This content does not exist, or its kind has no sender.', 'intrapress' ), array( 'status' => 400 ) );
		}
		if ( ! self::lock() ) {
			return Lock::refusal();
		}
		try {
			$before = Term_Store::stored( $post_id, Senders::TAXONOMY );

			return $before instanceof WP_Error ? $before : self::replace_sender( $post_id, $before, $sender, $may );
		} finally {
			Lock::release();
		}
	}

	/**
	 * Takes the lock of the organization and forgets what was read before: a role that was withdrawn while this request waited must not count.
	 *
	 * @since 0.1.0
	 *
	 * @return bool Whether it has the lock.
	 */
	private static function lock(): bool {
		$has_lock = Lock::take();
		if ( $has_lock ) {
			Access::forget();
		}

		return $has_lock;
	}

	/**
	 * Replaces the sender under the lock.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                       $post_id ID of the content.
	 * @param string[]                                  $before Keys it has.
	 * @param Scope                                     $sender New sender.
	 * @param (callable(Scope, list<Scope>): bool)|null $may     Whether whoever wants it may write in the name of an area to all of these areas.
	 * @return Scope|WP_Error
	 *
	 * @phpstan-param list<string> $before
	 */
	private static function replace_sender( int $post_id, array $before, Scope $sender, ?callable $may ): Scope|WP_Error {
		$key = Senders::key( $sender );
		if ( array( $key ) === $before ) {
			return $sender;
		}
		$error = Senders::check( $sender, $before, null === $may ? array() : Areas::of_content( $post_id ), $may );
		if ( null !== $error ) {
			return $error;
		}
		$id = Term_Store::term( $key, Senders::TAXONOMY );
		if ( $id > 0 ) {
			// WordPress adds the new one before it takes away the old one. If the request dies in between, a right is needed for both.
			wp_set_object_terms( $post_id, $id, Senders::TAXONOMY );
		}

		// As with the audience, the log says what is true now.
		$after = Term_Store::stored( $post_id, Senders::TAXONOMY );
		if ( $after instanceof WP_Error ) {
			Log::miss();
			return $after;
		}
		Audience_Changes::sender_changed( $post_id, $before, $after );

		return array( $key ) === $after ? $sender : new WP_Error( 'intrapress_sender_unwritten', __( 'The sender could not be stored. Please look at which one the content has now.', 'intrapress' ), array( 'status' => 500 ) );
	}

	/**
	 * Replaces the rules under the lock.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                $post_id ID of the content.
	 * @param string[]                           $before Keys of the rules it has.
	 * @param Rule[]                             $rules Rules.
	 * @param (callable(list<Scope>): bool)|null $may     Whether whoever wants it may write to all of these areas.
	 * @return Rule[]|WP_Error
	 *
	 * @phpstan-param list<string> $before
	 * @phpstan-param list<Rule> $rules
	 * @phpstan-return list<Rule>|WP_Error
	 */
	private static function replace( int $post_id, array $before, array $rules, ?callable $may ): array|WP_Error {
		$wanted = array();
		foreach ( $rules as $rule ) {
			$wanted[ $rule->key() ] ??= $rule;
		}
		$error = Rules::check( array_values( $wanted ), $before, $may );
		if ( null !== $error ) {
			return $error;
		}

		$unknown = null === $may ? array() : array_filter( $before, static fn ( string $key ): bool => null === Rule::from_key( $key ) );
		$keys    = array( ...array_map( 'strval', array_keys( $wanted ) ), ...array_values( $unknown ) );
		// First what goes: if the request dies in between, the content reaches fewer people and not more.
		$gone = array_values( array_diff( $before, $keys ) );
		if ( array() !== $gone ) {
			wp_remove_object_terms( $post_id, $gone, Audiences::TAXONOMY );
		}
		$ids = array_filter( array_map( static fn ( string $key ): int => Term_Store::term( $key, Audiences::TAXONOMY ), array_values( array_diff( $keys, $before ) ) ) );
		if ( array() !== $ids ) {
			wp_add_object_terms( $post_id, $ids, Audiences::TAXONOMY );
		}

		// Other code can change what WordPress stores, and the database can refuse it. The log says what is true now.
		$after = Audiences::keys( $post_id );
		if ( $after instanceof WP_Error ) {
			Log::miss();
			return $after;
		}
		Audience_Changes::changed( $post_id, $before, $after );

		return array() === array_diff( $keys, $after ) && array() === array_diff( $after, $keys ) ? Audiences::rules( $after ) : self::unwritten();
	}

	/**
	 * Returns the error for a change that did not arrive as a whole.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	private static function unwritten(): WP_Error {
		return new WP_Error( 'intrapress_audience_unwritten', __( 'The audience could not be stored as a whole. Please look at which rules the content has now.', 'intrapress' ), array( 'status' => 500 ) );
	}
}
