<?php
/**
 * Test data of the measurement.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Measure;

/**
 * Makes an organization and its contents, always the same ones for the same size, and answers
 * the questions of the measurement in plain PHP, as the reference for the answers of the variants.
 *
 * 0 stands for "none" in an assignment and for "any" in a rule.
 */
final class Stock {

	public const PEOPLE      = 5000;
	public const LOCATIONS   = 50;
	public const DEPARTMENTS = 200;
	public const POSITIONS   = 15;
	public const COMMITTEES  = 20;
	public const NOW         = '2026-12-22 12:00:00';

	/**
	 * Department to its parent, 0 at the top.
	 *
	 * @var array<int, int>
	 */
	public array $parents = array();

	/**
	 * Person to assignments: department, location, position, start, end or null.
	 *
	 * @var array<int, array<int, array{int, int, int, string, ?string}>>
	 */
	public array $assignments = array();

	/**
	 * Person to memberships: committee, start, end or null.
	 *
	 * @var array<int, array<int, array{int, string, ?string}>>
	 */
	public array $memberships = array();

	/**
	 * Content to rules: department, location, position, committee.
	 *
	 * @var array<int, array<int, array{int, int, int, int}>>
	 */
	public array $rules = array();

	/**
	 * Location of each department that exists at one location only.
	 *
	 * @var array<int, int>
	 */
	private array $local = array();

	/**
	 * Makes the organization.
	 */
	public function __construct() {
		mt_srand( 20261222 );
		for ( $department = 1; $department <= self::DEPARTMENTS; $department++ ) {
			// 20 departments at the top, 80 below them, 100 below those.
			$this->parents[ $department ] = match ( true ) {
				$department <= 20  => 0,
				$department <= 100 => mt_rand( 1, 20 ),
				default            => mt_rand( 21, 100 ),
			};
			$this->local[ $department ] = mt_rand( 1, 100 ) <= 40 ? mt_rand( 1, self::LOCATIONS ) : 0;
		}

		for ( $person = 1; $person <= self::PEOPLE; $person++ ) {
			// The first locations are large, the last ones small.
			$home = (int) ceil( self::LOCATIONS * ( mt_rand( 1, 1000 ) / 1000 ) ** 2 );

			$this->assignments[ $person ] = array( array( 0, $home, 0, '2020-01-01 00:00:00', null ) );
			$this->memberships[ $person ] = array();
			for ( $count = 1 + (int) ( mt_rand( 1, 100 ) <= 20 ); $count > 0; $count-- ) {
				$department = mt_rand( 1, self::DEPARTMENTS );
				$location   = mt_rand( 1, 100 ) <= 5 ? 0 : ( $this->local[ $department ] ? $this->local[ $department ] : $home );

				$this->assignments[ $person ][] = array( $department, $location, mt_rand( 1, self::POSITIONS ), ...self::period() );
			}
			if ( mt_rand( 1, 100 ) <= 5 ) {
				$this->memberships[ $person ][] = array( mt_rand( 1, self::COMMITTEES ), ...self::period() );
			}
		}
	}

	/**
	 * Returns start and end: one in ten is over, one in twenty has not begun.
	 *
	 * @return array{string, ?string}
	 */
	private static function period(): array {
		$case  = mt_rand( 1, 100 );
		$start = sprintf( '20%02d-%02d-01 00:00:00', mt_rand( 15, 25 ), mt_rand( 1, 12 ) );

		return match ( true ) {
			$case <= 10 => array( '2014-01-01 00:00:00', $start ),
			$case <= 15 => array( '2027-02-01 00:00:00', null ),
			$case <= 40 => array( $start, '2027-06-30 22:00:00' ),
			default     => array( $start, null ),
		};
	}

	/**
	 * Makes contents up to a number.
	 *
	 * @param int $contents Number.
	 * @return int[] IDs of the new ones.
	 */
	public function grow( int $contents ): array {
		$new = array();
		for ( $content = count( $this->rules ) + 1; $content <= $contents; $content++ ) {
			$rules = array();
			for ( $count = mt_rand( 1, 100 ) <= 30 ? mt_rand( 2, 4 ) : 1; $count > 0; $count-- ) {
				$department = mt_rand( 1, self::DEPARTMENTS );
				$location   = mt_rand( 1, self::LOCATIONS );
				$case       = mt_rand( 1, 100 );

				$rule = match ( true ) {
					$case <= 5  => array( 0, 0, 0, 0 ),
					$case <= 30 => array( 0, $location, 0, 0 ),
					$case <= 55 => array( $department, 0, 0, 0 ),
					$case <= 85 => array( $department, $this->local[ $department ] ? $this->local[ $department ] : $location, 0, 0 ),
					$case <= 90 => array( 0, 0, mt_rand( 1, self::POSITIONS ), 0 ),
					$case <= 95 => array( $department, 0, mt_rand( 1, self::POSITIONS ), 0 ),
					default     => array( 0, 0, 0, mt_rand( 1, self::COMMITTEES ) ),
				};
				$rules[ implode( '-', $rule ) ] = $rule;
			}
			$this->rules[ $content ] = array_values( $rules );
			$new[]                   = $content;
		}

		return $new;
	}

	/**
	 * Returns the type and the status of a content: one in five is a document, one in ten a draft.
	 *
	 * @param int $content ID.
	 * @return array{string, string}
	 */
	public static function kind( int $content ): array {
		return array( 0 === $content % 5 ? 'measure_document' : 'measure_news', 3 === $content % 10 ? 'draft' : 'publish' );
	}

	/**
	 * Returns a department with those above it.
	 *
	 * @param int $department ID, or 0.
	 * @return int[]
	 */
	public function with_ancestors( int $department ): array {
		$line = array();
		while ( 0 !== $department ) {
			$line[]     = $department;
			$department = $this->parents[ $department ];
		}

		return $line;
	}

	/**
	 * Returns a department with those below it.
	 *
	 * @param int $department ID.
	 * @return int[]
	 */
	public function with_descendants( int $department ): array {
		$found = array( $department );
		foreach ( array_keys( $this->parents, $department, true ) as $child ) {
			$found = array_merge( $found, $this->with_descendants( $child ) );
		}

		return $found;
	}

	/**
	 * Tells whether a period holds now.
	 *
	 * @param string  $start Start.
	 * @param ?string $end   End, or null.
	 * @return bool
	 */
	public static function holds( string $start, ?string $end ): bool {
		return $start <= self::NOW && ( null === $end || $end > self::NOW );
	}

	/**
	 * Reference: tells whether rules address a person.
	 *
	 * @param int                                   $person ID.
	 * @param array<int, array{int, int, int, int}> $rules  Rules.
	 * @return bool
	 */
	public function addresses( int $person, array $rules ): bool {
		foreach ( $rules as list( $department, $location, $position, $committee ) ) {
			if ( 0 !== $committee ) {
				foreach ( $this->memberships[ $person ] as $membership ) {
					if ( $membership[0] === $committee && self::holds( $membership[1], $membership[2] ) ) {
						return true;
					}
				}
				continue;
			}
			if ( 0 === $department && 0 === $location && 0 === $position ) {
				return true;
			}
			foreach ( $this->assignments[ $person ] as $own ) {
				if ( self::holds( $own[3], $own[4] )
					&& ( 0 === $department || in_array( $department, $this->with_ancestors( $own[0] ), true ) )
					// Without a location, an assignment counts everywhere, but for rules on departments only.
					&& ( 0 === $location || $location === $own[1] || ( 0 === $own[1] && 0 !== $department ) )
					&& ( 0 === $position || $position === $own[2] ) ) {
					return true;
				}
			}
		}

		return false;
	}
}
