<?php
/**
 * Change of the audience of a content together with its text.
 *
 * @package IntraPress
 * @since   0.1.0
 */

namespace IntraPress\Audience;

use IntraPress\Capabilities;
use IntraPress\Database\Lock;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Keeps the audience of a content together with its text while WordPress saves both one after the other.
 *
 * Nobody else changes an audience from the check until the new one is stored. If the rules that go were taken away and the save fails, they come back. If the text is stored already by then, the content becomes a draft before.
 *
 * @since 0.1.0
 */
final class Exchange {

	/**
	 * Keys of the rules the content had before, or null if none of them has to come back.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]|null
	 */
	private ?array $before = null;

	/**
	 * Whether this change holds the lock.
	 *
	 * @since 0.1.0
	 *
	 * @var bool
	 */
	private bool $is_locked = false;

	/**
	 * Prepares the change.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content, or 0 for a new one.
	 */
	public function __construct( private readonly int $post_id ) {}

	/**
	 * Returns how many hooks are being carried out inside each other.
	 *
	 * All hooks of one save have the same number. If another plugin saves the content in between, it does so in one of them, and the number is higher. WordPress itself saves a form once more if the first time failed, with the same number.
	 *
	 * If another plugin catches an exception from one of its hooks, WordPress goes on counting too high. So nothing may be left undone because the number is higher than expected.
	 *
	 * @since 0.1.0
	 *
	 * @return int
	 */
	public static function level(): int {
		$hooks = $GLOBALS['wp_current_filter'] ?? null;

		return is_array( $hooks ) ? count( $hooks ) : 0;
	}

	/**
	 * Keeps others from changing an audience until `release()` or `end()`.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error|null Null if it is so.
	 */
	public function begin(): ?WP_Error {
		if ( ! $this->is_locked && ! Lock::take() ) {
			return Lock::refusal();
		}
		$this->is_locked = true;
		$before          = Audiences::keys( $this->post_id );
		$this->before    = $before instanceof WP_Error ? null : $before;

		return $before instanceof WP_Error ? $before : null;
	}

	/**
	 * Takes rules away, as the last step before the new text of a content that is out is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $gone Keys of the rules that go.
	 * @return WP_Error|null Null if they are gone.
	 */
	public function take( array $gone ): ?WP_Error {
		return array() === $gone ? null : Editor::withhold( $this->post_id, $gone, Capabilities::may_send_as( $this->post_id ) );
	}

	/**
	 * Lets others change an audience again. The new one is stored, or nothing was changed, so no rule has to come back.
	 *
	 * @since 0.1.0
	 */
	public function release(): void {
		$this->before = null;
		if ( $this->is_locked ) {
			$this->is_locked = false;
			Lock::release();
		}
	}

	/**
	 * Ends the change, and gives the content back the rules it has lost if the new ones are not stored. It does nothing the second time.
	 *
	 * Nobody is asked for a right, since these rules were there before. If the new text is out and cannot be taken back, they stay away.
	 *
	 * @since 0.1.0
	 *
	 * @param bool $is_written Whether the new text is stored.
	 */
	public function end( bool $is_written ): void {
		$after = null === $this->before ? null : Audiences::keys( $this->post_id );
		$lost  = is_array( $after ) ? array_diff( $this->before ?? array(), $after ) : array();
		if ( array() !== $lost && ( ! $is_written || $this->is_withdrawn() ) ) {
			Editor::address( $this->post_id, null, Audiences::chosen( Audiences::rules( $lost ), array() ) );
		}
		$this->release();
	}

	/**
	 * Makes a draft of the content if it is out.
	 *
	 * @since 0.1.0
	 *
	 * @return bool Whether it is one now.
	 */
	private function is_withdrawn(): bool {
		$is_out = fn (): bool => Publication::is_out( get_post( $this->post_id )->post_status ?? 'new' );
		if ( $is_out() ) {
			Publication::withdraw( $this->post_id );
		}

		return ! $is_out();
	}
}
