<?php
/**
 * Number of people an audience has.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Assignments\People;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Says how many people a content reaches now, and how exactly somebody may know it.
 *
 * A small number tells something about people, such as whether anybody in Hamburg has a certain position. Whoever may see the assignments there gets the exact number,
 * and whoever may only write there the order of magnitude, which is what an author needs. `Permissions\Reach` is something else: there it is about rights.
 *
 * @since 0.1.0
 */
final class Reach {

	/**
	 * A number that is not exact is a multiple of this one, and below it nothing is said.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	public const STEP = 10;

	/**
	 * Sets up a number.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $people   Number of people. If it is not exact, there are at least as many.
	 * @param bool $is_exact Whether it is exact.
	 */
	private function __construct( public readonly int $people, public readonly bool $is_exact ) {}

	/**
	 * Counts the people for whom at least one rule fits, each of them once. It asks for no right, so nobody may be shown the number without `for_user()`.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule[]   $rules Rules.
	 * @param int|null $time  Another time than now, as Unix time.
	 * @return int|WP_Error
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	public static function count( array $rules, ?int $time = null ): int|WP_Error {
		$units = array();
		foreach ( $rules as $rule ) {
			$unit = $rule->unit();
			if ( $unit instanceof WP_Error ) {
				return $unit;
			}
			$units[] = $unit;
		}

		return People::count( $units, $time );
	}

	/**
	 * Tells whether somebody may know the exact number.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                                 $user_id ID of whoever asks.
	 * @param Rule[]                                              $rules   Rules.
	 * @param callable(list<\IntraPress\Permissions\Scope>): bool $may     Whether they may write to all of these areas.
	 * @return bool|WP_Error False if they may only know the order of magnitude, and an error if nothing at all.
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	public static function is_exact_for( int $user_id, array $rules, callable $may ): bool|WP_Error {
		$areas = Areas::of( $rules );
		if ( $areas instanceof WP_Error ) {
			return $areas;
		}
		$is_exact = true;
		foreach ( $areas as $area ) {
			$is_exact = $is_exact && Access::may( $user_id, Module::Assignments, Right::Read, array( $area ) );
		}
		if ( $is_exact || $may( $areas ) ) {
			return $is_exact;
		}

		return Access::unreadable( $user_id ) ?? new WP_Error( 'intrapress_audience_reach_refused', __( 'You are not allowed to know how many people this audience has.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Returns the number as far as somebody may know it.
	 *
	 * @since 0.1.0
	 *
	 * @param int                                                 $user_id ID of whoever asks.
	 * @param Rule[]                                              $rules   Rules. Without any the number is 0, which tells nothing about anybody.
	 * @param callable(list<\IntraPress\Permissions\Scope>): bool $may     Whether they may write to all of these areas.
	 * @return self|WP_Error
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	public static function for_user( int $user_id, array $rules, callable $may ): self|WP_Error {
		$is_exact = self::is_exact_for( $user_id, $rules, $may );
		if ( $is_exact instanceof WP_Error ) {
			return $is_exact;
		}
		$people = self::count( $rules );
		if ( $people instanceof WP_Error ) {
			return $people;
		}

		return new self( $is_exact ? $people : $people - $people % self::STEP, $is_exact );
	}

	/**
	 * Tells whether the audience has nobody, as far as somebody may know it. With a number that is not exact it can also be a few people.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_nobody(): bool {
		return $this->is_exact && 0 === $this->people;
	}

	/**
	 * Returns what somebody should know who publishes for nobody. It is a warning only: an item can be meant for those who begin next week.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public static function warning(): string {
		return __( 'Reaches nobody now. Whoever belongs to the audience later will see it.', 'intrapress' );
	}

	/**
	 * Returns the number as a sentence.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function text(): string {
		if ( ! $this->is_exact && $this->people < self::STEP ) {
			/* translators: %s: number. */
			return sprintf( __( 'Reaches fewer than %s people now, or nobody.', 'intrapress' ), number_format_i18n( self::STEP ) );
		}
		if ( ! $this->is_exact ) {
			/* translators: %s: number, a multiple of ten. */
			return sprintf( __( 'Reaches at least %s people now.', 'intrapress' ), number_format_i18n( $this->people ) );
		}
		if ( 0 === $this->people ) {
			return __( 'Reaches nobody now.', 'intrapress' );
		}

		/* translators: %s: number. */
		return sprintf( _n( 'Reaches %s person now.', 'Reaches %s people now.', $this->people, 'intrapress' ), number_format_i18n( $this->people ) );
	}
}
