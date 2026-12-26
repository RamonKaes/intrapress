<?php
/**
 * Changes of audiences.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Audit\Audience_Changes;
use IntraPress\Database\Lock;
use IntraPress\Permissions\Access;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The only way to change for whom a content is meant.
 *
 * It decides about no rights; whoever calls it has to, as with `wp_set_object_terms()`. That is not enough though if somebody acts: a department can get
 * other sub-departments between the check and the change, and the right depends on them. So everything that acts for somebody hands over the question, `$may`, and it
 * is asked while nobody else can change the organization. `Capabilities::may_address()` is that question for whoever is logged in. Whether they may edit the
 * content is asked by the caller alone.
 *
 * @since 0.1.0
 */
final class Editor {

	/**
	 * Replaces the rules of a content.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                                        $post_id ID of the content.
	 * @param Rule[]                                                     $rules   All rules it has then. None means that it is for nobody.
	 * @param (callable(list<\IntraPress\Permissions\Scope>): bool)|null $may     Whether whoever wants it may write to all of these areas, or null for a change by the system.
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
	 * @param int                                                        $post_id ID of the content.
	 * @param Rule[]                                                     $added   Rules it gets.
	 * @param string[]                                                   $gone    Keys of rules that go.
	 * @param (callable(list<\IntraPress\Permissions\Scope>): bool)|null $may     Whether whoever wants it may write to all of these areas, or null for a change by the system.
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
	 * @param int                                                        $post_id ID of the content.
	 * @param callable(string[]): list<Rule>                             $choose  Gets the keys of the rules it has, and returns all rules it has then.
	 * @param (callable(list<\IntraPress\Permissions\Scope>): bool)|null $may     Whether whoever wants it may write to all of these areas.
	 * @return Rule[]|WP_Error
	 *
	 * @phpstan-return list<Rule>|WP_Error
	 */
	private static function locked( int $post_id, callable $choose, ?callable $may ): array|WP_Error {
		if ( ! in_array( get_post_type( $post_id ), Audiences::types(), true ) ) {
			return new WP_Error( 'intrapress_audience_unknown', __( 'This content does not exist, or its kind has no audience.', 'intrapress' ), array( 'status' => 400 ) );
		}
		if ( ! Lock::take() ) {
			return Lock::refusal();
		}
		// A role that was withdrawn while this request waited must not count, and WordPress keeps what it has read before.
		Access::forget();
		try {
			$before = Audiences::keys( $post_id );

			return $before instanceof WP_Error ? $before : self::replace( $post_id, $before, $choose( $before ), $may );
		} finally {
			Lock::release();
		}
	}

	/**
	 * Replaces the rules under the lock.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                                        $post_id ID of the content.
	 * @param string[]                                                   $before  Keys of the rules it has.
	 * @param Rule[]                                                     $rules   Rules.
	 * @param (callable(list<\IntraPress\Permissions\Scope>): bool)|null $may     Whether whoever wants it may write to all of these areas.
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

		$keys = array_map( 'strval', array_keys( $wanted ) );
		// First what goes: if the request dies in between, the content reaches fewer people and not more.
		$gone = array_values( array_diff( $before, $keys ) );
		if ( array() !== $gone ) {
			wp_remove_object_terms( $post_id, $gone, Audiences::TAXONOMY );
		}
		$ids = array_filter( array_map( array( self::class, 'term' ), array_values( array_diff( $keys, $before ) ) ) );
		if ( array() !== $ids ) {
			wp_add_object_terms( $post_id, $ids, Audiences::TAXONOMY );
		}

		// Other code can change what WordPress stores, and the database can refuse it. The log says what is true now.
		$after = Audiences::keys( $post_id );
		if ( $after instanceof WP_Error ) {
			return $after;
		}
		Audience_Changes::changed( $post_id, $before, $after );

		return array() === array_diff( $keys, $after ) && array() === array_diff( $after, $keys ) ? Audiences::rules( $after ) : self::unwritten();
	}

	/**
	 * Returns the term of a rule, and adds it if no content had this rule before.
	 *
	 * @since 0.1.0
	 *
	 * @param string $key Key of the rule.
	 * @return int ID, or 0 if there is none with exactly this key.
	 */
	private static function term( string $key ): int {
		$found = get_term_by( 'slug', $key, Audiences::TAXONOMY );
		if ( false === $found ) {
			$added = wp_insert_term( $key, Audiences::TAXONOMY, array( 'slug' => $key ) );
			$found = is_array( $added ) ? get_term( $added['term_id'], Audiences::TAXONOMY ) : null;
		}

		// The slug decides whom the rule reaches, so one that a plugin has changed must not be used.
		return $found instanceof \WP_Term && $found->slug === $key ? $found->term_id : 0;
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
