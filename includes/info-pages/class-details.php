<?php
/**
 * What an info page has besides its text.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use DateTimeImmutable;
use IntraPress\Audience\Publication;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Says who is responsible for an info page and when it has to be reviewed.
 *
 * A page goes live only with both. Later the account can be deleted. The page stays then, can still be saved, and nobody is responsible until somebody is chosen.
 *
 * @since 0.1.0
 */
final class Details {

	/**
	 * Months until the first review.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const MONTHS = 12;

	/**
	 * Sets up the values.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $responsible ID of the account of whoever is responsible, 0 for nobody. The account can be gone, see `person()`.
	 * @param string $review_date Day of the review, as `2027-12-31`, or empty for none.
	 */
	public function __construct(
		public readonly int $responsible = 0,
		public readonly string $review_date = '',
	) {}

	/**
	 * Returns the details of a page.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the page.
	 * @return self
	 */
	public static function of( int $post_id ): self {
		$value = static fn ( Field $field ): string => $field->sanitize( get_post_meta( $post_id, $field->key(), true ) );

		return $post_id > 0 ? new self( (int) $value( Field::Responsible ), $value( Field::Review ) ) : new self();
	}

	/**
	 * Loads the accounts of whoever is responsible for some pages, so that a list asks for all of them at once.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $post_ids IDs of the pages.
	 */
	public static function load_people( array $post_ids ): void {
		if ( count( $post_ids ) > 1 ) {
			update_meta_cache( 'post', $post_ids );
			cache_users( array_values( array_unique( array_filter( array_map( static fn ( int $id ): int => self::of( $id )->responsible, $post_ids ) ) ) ) );
		}
	}

	/**
	 * Returns whoever is responsible.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_User|null Null for nobody, also if the account is gone or belongs to another site of the network.
	 */
	public function person(): ?WP_User {
		$user = $this->responsible > 0 && is_user_member_of_blog( $this->responsible ) ? get_userdata( $this->responsible ) : false;

		return false === $user ? null : $user;
	}

	/**
	 * Returns the day of the first review: today in a year, or in the last days of a shorter month its last one.
	 *
	 * @since 0.1.0
	 *
	 * @param DateTimeImmutable|null $now Moment in the time zone of the site, or null for now.
	 * @return string
	 */
	public static function first_review( ?DateTimeImmutable $now = null ): string {
		$now ??= current_datetime();
		/**
		 * Filters after how many months a new info page is due for its first review. Everybody who may edit the page can choose another day.
		 *
		 * @since 0.1.0
		 *
		 * @param int $months Number of months, from 1 to 1200. A larger one counts as 1200, anything else as 12.
		 */
		$months = apply_filters( 'intrapress_review_months', self::MONTHS );
		$months = is_int( $months ) && $months > 0 ? min( $months, 1200 ) : self::MONTHS;
		$month  = $now->modify( 'first day of this month' )->modify( "+$months months" );

		return $month->format( 'Y-m-' ) . sprintf( '%02d', min( (int) $now->format( 'j' ), (int) $month->format( 't' ) ) );
	}

	/**
	 * Returns what a new page has if nobody has chosen it: whoever is logged in is responsible, and the first review is due in a year.
	 *
	 * @since 0.1.0
	 *
	 * @return self What is there stays.
	 */
	public function filled(): self {
		$user_id = get_current_user_id();
		$person  = null === $this->person() && Responsible::can_be_chosen( $user_id ) ? $user_id : $this->responsible;

		return new self( $person, '' === $this->review_date ? self::first_review() : $this->review_date );
	}

	/**
	 * Tells whether the page is due for review: on the day itself and after it.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function is_due(): bool {
		return '' !== $this->review_date && $this->review_date <= current_datetime()->format( 'Y-m-d' );
	}

	/**
	 * Says what is missing for the page to go live.
	 *
	 * @since 0.1.0
	 *
	 * @param int|null $start Moment at which it goes live, as Unix time, or null if it is out already.
	 * @return WP_Error|null
	 */
	public function refusal( ?int $start ): ?WP_Error {
		return match ( true ) {
			null === $start           => null,
			null === $this->person()  => Publication::missing( 'responsible', __( 'Choose who is responsible for the page before you publish. Readers tell them about mistakes.', 'intrapress' ) ),
			'' === $this->review_date => Publication::missing( 'review_date', __( 'Choose a day for the next review of the page before you publish.', 'intrapress' ) ),
			default                   => null,
		};
	}

	/**
	 * Says what is missing for a stored page to go live, for `Publication`.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $post_id    ID of the page, 0 for one that is not stored yet.
	 * @param int|null $start      Moment at which it goes live, as Unix time, or null if it is out already.
	 * @param bool     $is_planned Whether it was scheduled for that moment before. Then it goes out also if the account is gone by now.
	 * @return WP_Error|null
	 */
	public static function check( int $post_id, ?int $start = null, bool $is_planned = false ): ?WP_Error {
		return $post_id > 0 ? self::of( $post_id )->refusal( $is_planned ? null : $start ) : null;
	}

	/**
	 * Tells whether something would be lost that a page has now. An account that is gone is no loss.
	 *
	 * @since 0.1.0
	 *
	 * @param self $after What the page has then.
	 * @return bool
	 */
	public function loses( self $after ): bool {
		return ( null !== $this->person() && null === $after->person() ) || ( '' !== $this->review_date && '' === $after->review_date );
	}

	/**
	 * Stores the details of a page. Nothing is left of what is not set.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the page.
	 * @return bool Whether everything is stored.
	 *
	 * @phpstan-param positive-int $post_id
	 */
	public function store( int $post_id ): bool {
		foreach ( array(
			Field::Responsible->key() => $this->responsible > 0 ? (string) $this->responsible : '',
			Field::Review->key()      => $this->review_date,
		) as $key => $value ) {
			if ( '' === $value ) {
				delete_post_meta( $post_id, $key );
			} else {
				update_post_meta( $post_id, $key, $value );
			}
		}
		$stored = self::of( $post_id );

		// Neither function says whether nothing had to be changed or the database refused it.
		return $stored->responsible === $this->responsible && $stored->review_date === $this->review_date;
	}
}
