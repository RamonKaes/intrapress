<?php
/**
 * Set of contents that a right opens.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

defined( 'ABSPATH' ) || exit;

/**
 * Says of a content whether its audience and its sender let somebody in, once in PHP and once in SQL.
 *
 * @since 0.1.0
 */
final class Open_Set {

	/**
	 * Sets up a set.
	 *
	 * @since 0.1.0
	 *
	 * @param Rule_Set      $audience  Audiences.
	 * @param Rule_Set|null $sender    Senders, or null if they do not matter.
	 * @param bool          $is_always Whether the sender counts for what is published as well.
	 */
	public function __construct( private readonly Rule_Set $audience, private readonly ?Rule_Set $sender = null, private readonly bool $is_always = false ) {}

	/**
	 * Returns the same set for a kind of content in whose type nobody writes in the name of an area. The audience decides alone there.
	 *
	 * @since 0.1.0
	 *
	 * @return self|null Null if a certain sender is what opens the contents of the set.
	 */
	public function without_sender(): ?self {
		return $this->is_always && false === $this->sender?->has( array() ) ? null : new self( $this->audience );
	}

	/**
	 * Tells whether a content is in the set.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $rules     All rules of the content, IDs of the terms in their taxonomy.
	 * @param int[] $senders   Its sender, in the same way.
	 * @param bool  $is_public Whether it is published.
	 * @return bool
	 *
	 * @phpstan-param list<int> $rules
	 * @phpstan-param list<int> $senders
	 */
	public function has( array $rules, array $senders, bool $is_public ): bool {
		return $this->audience->has( $rules ) && ( null === $this->sender || $this->sender->has( $senders ) || ( $is_public && ! $this->is_always && array() !== $rules ) );
	}

	/**
	 * Returns the condition for contents that are in the set.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts     Name of the table of the posts in the query.
	 * @param string $is_public Prepared SQL, whether a content is published.
	 * @return string Prepared SQL.
	 */
	public function where( string $posts, string $is_public ): string {
		$audience = $this->audience->where( $posts );
		$sender   = null === $this->sender ? Rule_Set::ALL : $this->sender->where( $posts );
		if ( Rule_Set::ALL === $sender ) {
			return $audience;
		}

		if ( $this->is_always ) {
			return "( $sender AND $audience )";
		}
		$some = $this->audience->where_some( $posts );

		// The sender of most contents is in the set. So the database rarely has to look for a rule.
		return Rule_Set::ALL === $some ? "( $audience AND ( $is_public OR $sender ) )" : "( $audience AND ( $sender OR ( $is_public AND $some ) ) )";
	}
}
