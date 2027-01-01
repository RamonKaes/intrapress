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
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Tree_Changes;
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
	 * Sender the content had before, or null if it had none.
	 *
	 * @since 0.1.0
	 *
	 * @var Scope|null
	 */
	private ?Scope $sender = null;

	/**
	 * Whether the content had no sender before, and it is not only unknown.
	 *
	 * @since 0.1.0
	 *
	 * @var bool
	 */
	private bool $is_without_sender = false;

	/**
	 * Keys of the senders the content had before if it had several, otherwise none.
	 *
	 * @since 0.1.0
	 *
	 * @var list<string>
	 */
	private array $several = array();

	/**
	 * Whether somebody else had said before that the content gets another sender, who takes that back as well.
	 *
	 * @since 0.1.0
	 *
	 * @var bool
	 */
	private bool $is_awaited;

	/**
	 * Texts the content had before, by their columns.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, string>
	 */
	private array $texts;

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
	public function __construct( private readonly int $post_id ) {
		$this->texts      = $this->texts();
		$this->is_awaited = Tree_Changes::is_awaited( $post_id );
	}

	/**
	 * Returns the texts the content has now.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string> By their columns.
	 */
	private function texts(): array {
		return $this->post_id > 0 ? Publication::texts( (array) get_post( $this->post_id ) ) : array();
	}

	/**
	 * Tells whether the content has another text than before.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	public function has_new_text(): bool {
		return $this->texts() !== $this->texts;
	}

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
		$this->is_locked         = true;
		$before                  = Audiences::keys( $this->post_id );
		$this->before            = $before instanceof WP_Error ? null : $before;
		$keys                    = Term_Store::stored( $this->post_id, Senders::TAXONOMY );
		$sender                  = $keys instanceof WP_Error ? $keys : Senders::from_keys( $keys );
		$this->several           = is_array( $keys ) && count( $keys ) > 1 ? $keys : array();
		$this->sender            = $sender instanceof Scope ? $sender : null;
		$this->is_without_sender = null === $sender;
		$this->texts             = $this->texts();
		// Before the lock is released there. Another plugin can stop the request with `wp_die()`.
		add_action( 'shutdown', array( $this, 'stop' ), 0 );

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
		if ( ! $this->is_awaited ) {
			Tree_Changes::forget_area( $this->post_id );
		}
		remove_action( 'shutdown', array( $this, 'stop' ), 0 );
		if ( $this->is_locked ) {
			$this->is_locked = false;
			Lock::release();
		}
	}

	/**
	 * Ends the change, and gives the content back the sender and the rules it has lost if the new ones are not stored. If it had no sender, it has none again, and if it had several, it has them again. It does nothing the second time.
	 *
	 * Nobody is asked for a right, since both were there before. If the new text is out and cannot be taken back, they stay away.
	 *
	 * @since 0.1.0
	 *
	 * @param bool $is_written Whether the new text is stored.
	 */
	public function end( bool $is_written ): void {
		$rules     = null === $this->before ? null : Audiences::keys( $this->post_id );
		$lost      = is_array( $rules ) ? array_diff( $this->before ?? array(), $rules ) : array();
		$new       = is_array( $rules ) ? array_diff( $rules, $this->before ?? array() ) : array();
		$is_known  = null !== $this->before && ( null !== $this->sender || $this->is_without_sender || array() !== $this->several );
		$now       = $is_known ? Senders::of( $this->post_id, true ) : null;
		$is_first  = null === $this->sender && $now instanceof Scope;
		$is_theirs = ! $is_known || null === $this->sender || $now instanceof WP_Error || true === $now?->equals( $this->sender );
		if ( array() !== $lost || ! $is_theirs || $is_first ) {
			// With the old sender it stays where it is, whatever was chosen for the new one.
			Tree_Changes::await_area( $this->post_id );
			if ( ! $is_written || $this->is_withdrawn() ) {
				Editor::address( $this->post_id, $is_theirs ? null : $this->sender, array() === $lost && array() === $new ? null : Audiences::chosen( Audiences::rules( $lost ), $new ) );
				if ( $is_first ) {
					Editor::forget_sender( $this->post_id, $this->several );
				}
			}
		}
		$this->release();
	}

	/**
	 * Ends the change if the request does before anybody else could.
	 *
	 * @since 0.1.0
	 */
	public function stop(): void {
		$this->end( $this->has_new_text() );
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
