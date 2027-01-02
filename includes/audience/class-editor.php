<?php
/**
 * Changes of audiences.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use Closure;
use IntraPress\Audit\Audience_Changes;
use IntraPress\Audit\Log;
use IntraPress\Database\Lock;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Tree_Changes;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The only way to change for whom a content is meant and in whose name it is written.
 *
 * It decides about no rights; whoever calls it has to, as with `wp_set_object_terms()`. That is not enough though if somebody acts: a department can get
 * other sub-departments between the check and the change, and the right depends on them. So everything that acts for somebody hands over the question, `$may`, and it
 * is asked while nobody else can change the organization. `Capabilities::may_change_audience()` is that question for whoever is logged in and an audience, and `Capabilities::may_send_as()` for a sender, alone or with the audience. Whether they may edit the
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
		return self::locked( $post_id, Audiences::chosen( $added, $gone ), $may );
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
			return self::unknown_audience();
		}
		if ( ! self::lock() ) {
			return Lock::refusal();
		}
		try {
			$before = Audiences::keys( $post_id );
			if ( $before instanceof WP_Error ) {
				return $before;
			}
			$rules = self::once( $choose( $before ) );

			return Rules::check( $rules, $before, $may ) ?? ( null === $may ? null : self::refuse_none( $post_id, $before, $rules ) ) ?? self::replace( $post_id, $before, $rules, null !== $may );
		} finally {
			Lock::release();
		}
	}

	/**
	 * Changes sender and audience in one step, for whoever saves a whole content.
	 *
	 * One after the other they would be asked with what the other was before: whoever turns a message of human resources to everybody into one of Sales to Sales may do so, but neither has Sales the right for everybody nor human
	 * resources to be left with less.
	 *
	 * The rules that go are taken away first, then the sender changes, then the new rules come. If the request dies in between, the content reaches fewer people and not more.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                       $post_id ID of the content.
	 * @param Scope|null                                $sender  Area in whose name it is written then, or null to leave that as it is.
	 * @param Rule[]|Closure|null                       $rules   All rules it has then, `Audiences::chosen()`, or null to leave them as they are.
	 * @param (callable(Scope, list<Scope>): bool)|null $may     Whether whoever wants it may write in the name of an area to all of these areas, or null for a change by the system. As for `send_as()`.
	 * @return WP_Error|null Null if both are stored.
	 *
	 * @phpstan-param list<Rule>|(Closure(string[]): list<Rule>)|null $rules
	 */
	public static function address( int $post_id, ?Scope $sender, array|Closure|null $rules, ?callable $may = null ): ?WP_Error {
		$type = get_post_type( $post_id );
		if ( null !== $rules && ! in_array( $type, Audiences::types(), true ) ) {
			return self::unknown_audience();
		}
		if ( null !== $sender && ! in_array( $type, Senders::types(), true ) ) {
			return self::unknown_sender();
		}
		if ( ! self::lock() ) {
			return Lock::refusal();
		}
		try {
			$before  = Audiences::keys( $post_id );
			$rules   = self::resolve( $rules, $before );
			$senders = Term_Store::stored( $post_id, Senders::TAXONOMY );
			$error   = self::check( $senders, $before, $sender, $rules, $may );
			if ( null !== $error || $senders instanceof WP_Error ) {
				return $error;
			}
			$change = static fn (): ?WP_Error => null === $sender ? null : self::replace_sender( $post_id, $senders, array( Senders::key( $sender ) ) );
			if ( null === $rules || $before instanceof WP_Error ) {
				$stored = $change();
			} else {
				$error  = null === $may ? null : self::refuse_none( $post_id, $before, $rules );
				$stored = $error ?? self::replace( $post_id, $before, self::once( $rules ), null !== $may, $change );
			}
			$error = $stored instanceof WP_Error ? $stored : null;
			if ( null !== $sender && ( null === $error || ! Tree_Changes::is_awaited( $post_id ) ) ) {
				// Not before both are stored. If one of them is refused, an `Exchange` gives the content the old ones back, and it has to be where it was.
				Tree_Changes::settle( $post_id, array( Senders::key( $sender ) ) !== $senders );
			}

			return $error;
		} finally {
			Lock::release();
		}
	}

	/**
	 * Says what `address()` would refuse, without a change, so that a content is not saved if its audience would be refused afterwards.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                       $post_id ID of the content, or 0 for a new one.
	 * @param Scope|null                                $sender  Area in whose name it is written then, or null to leave that as it is.
	 * @param Rule[]|Closure|null                       $rules   As for `address()`.
	 * @param (callable(Scope, list<Scope>): bool)|null $may     As for `address()`.
	 * @param string|null                               $status  Status it gets with the same step, or null if it stays.
	 * @return WP_Error|null
	 *
	 * @phpstan-param list<Rule>|(Closure(string[]): list<Rule>)|null $rules
	 */
	public static function refusal( int $post_id, ?Scope $sender, array|Closure|null $rules, ?callable $may, ?string $status = null ): ?WP_Error {
		$before = $post_id > 0 ? Audiences::keys( $post_id ) : array();
		$rules  = self::resolve( $rules, $before );
		$error  = self::check( $post_id > 0 ? Term_Store::stored( $post_id, Senders::TAXONOMY ) : array(), $before, $sender, $rules, $may );

		$is_withdrawn = null !== $status && ! Publication::is_out( $status );

		return $error ?? ( null === $may || null === $rules || $is_withdrawn || $before instanceof WP_Error ? null : self::refuse_none( $post_id, $before, $rules ) );
	}

	/**
	 * Works out the rules a content has then.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[]|Closure|null $rules  As for `address()`.
	 * @param string[]|WP_Error   $before Keys of the rules it has, or why they are not known. Then nothing is stored.
	 * @return list<Rule>|null
	 *
	 * @phpstan-param list<Rule>|(Closure(string[]): list<Rule>)|null $rules
	 */
	private static function resolve( array|Closure|null $rules, array|WP_Error $before ): ?array {
		return $rules instanceof Closure ? $rules( $before instanceof WP_Error ? array() : $before ) : $rules;
	}

	/**
	 * Takes rules away from a content that is out, before its new text is stored. Otherwise somebody who should no longer get it would see the new text until the audience is stored as well.
	 *
	 * Afterwards it can be for nobody. Whoever calls it stores the new rules in the same request, with `address()`.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                       $post_id ID of the content.
	 * @param string[]                                  $gone    Keys of the rules that go. One this version does not know stays.
	 * @param (callable(Scope, list<Scope>): bool)|null $may     As for `address()`.
	 * @return WP_Error|null Null if they are gone.
	 */
	public static function withhold( int $post_id, array $gone, ?callable $may ): ?WP_Error {
		if ( ! self::lock() ) {
			return Lock::refusal();
		}
		try {
			$before = Audiences::keys( $post_id );
			if ( $before instanceof WP_Error || array() === array_intersect( $before, $gone ) ) {
				return $before instanceof WP_Error ? $before : null;
			}
			$left   = Audiences::rules( array_diff( $before, $gone ) );
			$stored = self::check( Term_Store::stored( $post_id, Senders::TAXONOMY ), $before, null, $left, $may ) ?? self::replace( $post_id, $before, $left, null !== $may );

			return $stored instanceof WP_Error ? $stored : null;
		} finally {
			Lock::release();
		}
	}

	/**
	 * Checks a sender and rules together.
	 *
	 * @since 0.1.0
	 *
	 * @param string[]|WP_Error                         $senders Keys of the sender the content has.
	 * @param string[]|WP_Error                         $before  Keys of the rules it has.
	 * @param Scope|null                                $sender  New sender, or null.
	 * @param Rule[]|null                               $rules   All rules it has then, or null.
	 * @param (callable(Scope, list<Scope>): bool)|null $may     Whether whoever wants it may write in the name of an area to all of these areas.
	 * @return WP_Error|null
	 *
	 * @phpstan-param list<string>|WP_Error $senders
	 * @phpstan-param list<string>|WP_Error $before
	 * @phpstan-param list<Rule>|null $rules
	 */
	private static function check( array|WP_Error $senders, array|WP_Error $before, ?Scope $sender, ?array $rules, ?callable $may ): ?WP_Error {
		$from = $senders instanceof WP_Error ? $senders : Senders::from_keys( $senders );
		if ( null !== $sender && array( Senders::key( $sender ) ) !== $senders ) {
			if ( $senders instanceof WP_Error ) {
				return $senders;
			}
			// The old sender is asked with everybody the content is meant for now, the new one with everybody it will be meant for.
			$known = $before instanceof WP_Error ? $before : Areas::of_keys( $before, Audiences::rules( $before ) );
			$after = null === $rules || $before instanceof WP_Error ? $known : Areas::of_keys( $before, $rules );
			$error = Senders::check( $sender, $senders, $known, $may, $after );
			if ( null !== $error ) {
				return $error;
			}
			$from = $sender;
		}
		if ( null === $rules || $before instanceof WP_Error ) {
			return null === $rules || ! $before instanceof WP_Error ? null : $before;
		}

		if ( null !== $may && $from instanceof WP_Error && 'intrapress_sender_several' === $from->get_error_code() && array() !== array_diff( array_map( static fn ( Rule $rule ): string => $rule->key(), $rules ), $before ) ) {
			// Nobody can have the right to add somebody, and that is the reason.
			return $from;
		}

		// As long as there is no sender, each area is asked for in its own name.
		return Rules::check(
			$rules,
			$before,
			null === $may ? null : static fn ( array $areas ): bool => match ( true ) {
				$from instanceof WP_Error => false,
				null === $from            => array() === array_filter( $areas, static fn ( Scope $area ): bool => ! $may( $area, array( $area ) ) ),
				default                   => $may( $from, $areas ),
			}
		);
	}

	/**
	 * Refuses to take away the last rule of a content that is out. For an audience that is wrong there are the draft and the Trash.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $post_id ID of the content.
	 * @param string[] $before  Keys of the rules it has.
	 * @param Rule[]   $rules   Rules it would have.
	 * @return WP_Error|null
	 */
	private static function refuse_none( int $post_id, array $before, array $rules ): ?WP_Error {
		return array() === $rules && array() !== Audiences::rules( $before ) && Publication::needs_audience( $post_id )
			? Publication::missing( Field::NAME, __( 'What is published needs an audience. To withdraw it, make it a draft or move it to the Trash.', 'intrapress' ) ) : null;
	}

	/**
	 * Leaves out a rule that is there twice.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[] $rules Rules.
	 * @return list<Rule>
	 */
	private static function once( array $rules ): array {
		$found = array();
		foreach ( $rules as $rule ) {
			$found[ $rule->key() ] ??= $rule;
		}

		return array_values( $found );
	}

	/**
	 * Returns the error for a content without an audience.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	private static function unknown_audience(): WP_Error {
		return new WP_Error( 'intrapress_audience_unknown', __( 'This content does not exist, or its kind has no audience.', 'intrapress' ), array( 'status' => 400 ) );
	}

	/**
	 * Returns the error for a content without a sender.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	private static function unknown_sender(): WP_Error {
		return new WP_Error( 'intrapress_sender_unknown', __( 'This content does not exist, or its kind has no sender.', 'intrapress' ), array( 'status' => 400 ) );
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
			return self::unknown_sender();
		}

		return self::address( $post_id, $sender, null, $may ) ?? $sender;
	}

	/**
	 * Takes the sender of a content away again, for `Exchange`, if the audience that came with it could not be stored.
	 *
	 * Nobody is asked for a right, since the content had none right before, or the several ones it gets back.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $post_id ID of the content.
	 * @param string[] $keys    Keys of the several senders it had, or none.
	 *
	 * @phpstan-param list<string> $keys
	 */
	public static function forget_sender( int $post_id, array $keys = array() ): void {
		if ( ! self::lock() ) {
			return;
		}
		$before = Term_Store::stored( $post_id, Senders::TAXONOMY );
		if ( ! $before instanceof WP_Error ) {
			self::replace_sender( $post_id, $before, $keys );
		}
		Lock::release();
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
	 * Replaces the sender under the lock, after it was checked.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $post_id ID of the content.
	 * @param string[] $before  Keys it has.
	 * @param string[] $keys    Key of the new sender, or none. Several only if it had them before.
	 * @return WP_Error|null Null if it is stored.
	 *
	 * @phpstan-param list<string> $before
	 * @phpstan-param list<string> $keys
	 */
	private static function replace_sender( int $post_id, array $before, array $keys ): ?WP_Error {
		if ( $keys === $before ) {
			return null;
		}
		$ids = array_map( static fn ( string $key ): int => Term_Store::term( $key, Senders::TAXONOMY ), $keys );
		if ( ! in_array( 0, $ids, true ) ) {
			// WordPress adds the new one before it takes away the old one. If the request dies in between, a right is needed for both, and whoever has it chooses one, see `Senders::all()`.
			wp_set_object_terms( $post_id, $ids, Senders::TAXONOMY );
		}

		// As with the audience, the log says what is true now.
		$after = Term_Store::stored( $post_id, Senders::TAXONOMY );
		if ( $after instanceof WP_Error ) {
			Log::miss();
			return $after;
		}
		Audience_Changes::sender_changed( $post_id, $before, $after );

		return array() === array_diff( $keys, $after ) && count( $keys ) === count( $after ) ? null : new WP_Error( 'intrapress_sender_unwritten', __( 'The sender could not be stored. Please look at which one the content has now.', 'intrapress' ), array( 'status' => 500 ) );
	}

	/**
	 * Replaces the rules under the lock, after they were checked.
	 *
	 * @since 0.1.0
	 *
	 * @param int                          $post_id   ID of the content.
	 * @param string[]                     $before    Keys of the rules it has.
	 * @param Rule[]                       $rules     Rules, each once.
	 * @param bool                         $is_person Whether it is for somebody and not for the system. Then the rules this version does not know stay.
	 * @param (callable(): ?WP_Error)|null $between What happens after the rules that go and before those that come. If it fails, none come.
	 * @return Rule[]|WP_Error
	 *
	 * @phpstan-param list<string> $before
	 * @phpstan-param list<Rule> $rules
	 * @phpstan-return list<Rule>|WP_Error
	 */
	private static function replace( int $post_id, array $before, array $rules, bool $is_person, ?callable $between = null ): array|WP_Error {
		$unknown = $is_person ? array_filter( $before, static fn ( string $key ): bool => null === Rule::from_key( $key ) ) : array();
		$keys    = array( ...array_map( static fn ( Rule $rule ): string => $rule->key(), $rules ), ...array_values( $unknown ) );
		// First what goes: if the request dies in between, the content reaches fewer people and not more.
		$gone = array_values( array_diff( $before, $keys ) );
		if ( array() !== $gone ) {
			wp_remove_object_terms( $post_id, $gone, Audiences::TAXONOMY );
		}
		$error = null === $between ? null : $between();
		$ids   = null === $error ? array_filter( array_map( static fn ( string $key ): int => Term_Store::term( $key, Audiences::TAXONOMY ), array_values( array_diff( $keys, $before ) ) ) ) : array();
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

		return $error ?? ( array() === array_diff( $keys, $after ) && array() === array_diff( $after, $keys ) ? Audiences::rules( $after ) : self::unwritten() );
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
