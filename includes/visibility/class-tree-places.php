<?php
/**
 * Works out where contents belong that no longer fit below the one above them.
 *
 * @package IntraPress
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Senders;
use IntraPress\Database\DB;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Works out where a content and everything below it belong, for `Tree_Changes`. It moves nothing itself.
 *
 * What fits below another content is said by the function of the type, and what does not goes below the next one above that fits, or to the top. Whoever saves must find everything where it would be if all they do not see had been deleted, or the change would tell of it. So what they see goes by what they see
 * above it, and only what they do not see goes by everything. That is all of it if nobody is logged in.
 *
 * What fits is left alone, with everything between it and the next one above that is seen. What a request that died has left behind is put right, however far down.
 *
 * @since 0.1.0
 */
final class Tree_Places {

	/**
	 * What the function of the type has answered, as a status, by what it was asked.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, int>
	 */
	private array $answers = array();

	/**
	 * Takes what is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param string             $type    Name of the type.
	 * @param array<int, int>    $below   ID of the one above by the ID of each that can move: the content that was saved, then everything below it from the top down.
	 * @param array<int, int>    $higher  The same for what stands above the content, the next one first.
	 * @param array<int, string> $senders Senders by ID, the same text for the same ones, with a comma in it for several.
	 * @param array<int, true>   $seen    Those that whoever saves sees, by ID.
	 */
	private function __construct(
		private readonly string $type,
		private readonly array $below,
		private readonly array $higher,
		private readonly array $senders,
		private readonly array $seen,
	) {}

	/**
	 * Returns what has to move, for whoever is logged in.
	 *
	 * @since 0.1.0
	 *
	 * @param string   $type   Name of the type.
	 * @param int[]    $way    ID of the content that was saved, and of all above it, the next one first.
	 * @param bool     $is_new Whether it has just got another sender. It goes to the top then, unless what is shown above it fits.
	 * @param int|null $chosen ID of what was chosen to stand above it, 0 for the top, null if nothing was or if it cannot stand there.
	 * @return array<int, int>|null ID of the new one above, 0 for the top, by the ID of each that moves. Null if the database does not answer.
	 */
	public static function moves( string $type, array $way, bool $is_new = false, ?int $chosen = null ): ?array {
		$post_id = $way[0] ?? 0;
		$below   = self::below( $type, $post_id );
		if ( null === $below ) {
			return null;
		}
		$below = array( $post_id => $way[1] ?? 0 ) + $below;
		// Of a circle only what does not stand below the content as well. The one above can be gone, or still to come with an import.
		$above  = array_values( array_unique( array_filter( $way, static fn ( int $id ): bool => ! isset( $below[ $id ] ) && false !== get_post_type( $id ) ) ) );
		$higher = array();
		foreach ( $above as $index => $id ) {
			$higher[ $id ] = $above[ $index + 1 ] ?? 0;
		}
		$all     = array_keys( $below + $higher );
		$senders = self::senders( $all );
		$seen    = Tree::seen( $all );
		if ( null === $senders || null === $seen ) {
			return null;
		}
		if ( str_contains( $senders[ $post_id ] ?? '', ',' ) ) {
			// Nobody can say what fits before one of them is chosen.
			return array();
		}
		$places = new self( $type, $below, $higher, $senders, array_fill_keys( $seen, true ) );
		$moves  = $places->find( $post_id, $is_new, $chosen );

		return array() === array_filter( $places->answers, static fn ( int $status ): bool => $status >= 500 ) ? $moves : null;
	}

	/**
	 * Goes through everything from the top down.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $post_id ID of the content that was saved.
	 * @param bool     $is_new  Whether it has just got another sender.
	 * @param int|null $chosen  ID of what was chosen to stand above it.
	 * @return array<int, int> ID of the new one above by the ID of each that moves.
	 */
	private function find( int $post_id, bool $is_new, ?int $chosen ): array {
		// What is shown in the place of each one once all have moved: itself, or the next one above that is seen.
		$shown = array( 0 => 0 );
		foreach ( array_reverse( $this->higher, true ) as $id => $above ) {
			$shown[ $id ] = isset( $this->seen[ $id ] ) ? $id : $shown[ $above ];
		}
		$ways  = array( $post_id => array_keys( $this->higher ) );
		$moves = array();
		foreach ( $this->below as $id => $above ) {
			$ways[ $id ] = $ways[ $id ] ?? array( $above, ...$ways[ $above ] );
			$is_seen     = isset( $this->seen[ $id ] );
			$possible    = $is_seen ? array_values( array_filter( $ways[ $id ], fn ( int $other ): bool => isset( $this->seen[ $other ] ) ) ) : $ways[ $id ];
			$is_own      = $id === $post_id;
			$next        = $possible[0] ?? 0;
			// What is shown below the content, and that itself, has to fit there. Everything else only has to fit where it is stored.
			$is_asked = $is_new && $next > 0 && ( $is_own || $next === $post_id );
			if ( $is_own && null !== $chosen ) {
				$place = $chosen;
			} elseif ( ! $is_asked && $this->is_settled( $id, $above, $post_id ) ) {
				$place = $above;
			} else {
				// The content itself goes no further up than one level, or to the top.
				$goal  = $this->first_that_fits( $id, $is_own && $is_new ? array_slice( $possible, 0, 1 ) : $possible );
				$place = $goal;
				foreach ( $is_seen && ( 0 !== $goal || ! $is_own || ! $is_new ) ? $ways[ $id ] : array() as $other ) {
					// A hidden one on the way that comes to the same: whoever sees that one finds the content where it was.
					if ( $other === $goal || ( ! isset( $this->seen[ $other ] ) && $shown[ $other ] === $goal && $this->fits( $id, $other, $other === $above ) ) ) {
						$place = $other;
						break;
					}
				}
			}
			$shown[ $id ] = $is_seen ? $id : $shown[ $place ] ?? 0;
			if ( $place !== $above ) {
				$moves[ $id ] = $place;
			}
		}

		return $moves;
	}

	/**
	 * Tells whether a content fits where it is, and everything between it and the next one above that is seen as well.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id      ID of the content.
	 * @param int $above   ID of the one above, 0 for none.
	 * @param int $post_id ID of the content that was saved.
	 * @return bool
	 */
	private function is_settled( int $id, int $above, int $post_id ): bool {
		while ( $above > 0 ) {
			// In a circle the content that was saved stands below itself. Whatever stands below it comes past it then.
			if ( ( $id === $post_id && isset( $this->below[ $above ] ) ) || ! $this->fits( $id, $above, true ) ) {
				return false;
			}
			if ( isset( $this->seen[ $above ] ) ) {
				break;
			}
			$id    = $above;
			$above = $this->below[ $id ] ?? $this->higher[ $id ] ?? 0;
		}

		return true;
	}

	/**
	 * Returns the first one of several contents below which another one can stand.
	 *
	 * @since 0.1.0
	 *
	 * @param int   $id       ID of the content.
	 * @param int[] $possible IDs of those that are possible. It is below the first one already, or is shown there.
	 * @return int ID, 0 if it fits nowhere.
	 */
	private function first_that_fits( int $id, array $possible ): int {
		foreach ( $possible as $index => $other ) {
			if ( $this->fits( $id, $other, 0 === $index ) ) {
				return $other;
			}
		}

		return 0;
	}

	/**
	 * Tells whether a content can stand below another one. If nobody knows, it can stay there, but is not put there.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $id       ID of the content.
	 * @param int  $above    ID of the one above.
	 * @param bool $is_there Whether it stands there already.
	 * @return bool
	 */
	private function fits( int $id, int $above, bool $is_there ): bool {
		$key = ( $this->senders[ $id ] ?? '' ) . ':' . ( isset( $this->below[ $above ] ) || get_post_type( $above ) === $this->type ? $this->senders[ $above ] ?? '' : "#$above" );
		if ( ! isset( $this->answers[ $key ] ) ) {
			$refusal               = Tree_Changes::refusal( $this->type, $id, $above );
			$data                  = $refusal?->get_error_data();
			$this->answers[ $key ] = null === $refusal ? 200 : ( is_array( $data ) && is_numeric( $data['status'] ?? null ) ? (int) $data['status'] : 409 );
		}

		return 200 === $this->answers[ $key ] || ( $is_there && 400 !== $this->answers[ $key ] );
	}

	/**
	 * Returns everything below a content, also what is in the Trash: one could come out of it below a content of another area.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type    Name of the type.
	 * @param int    $post_id ID of the content.
	 * @return array<int, int>|null ID of the one above by the ID of each, from the top down. Null if the database does not answer.
	 */
	private static function below( string $type, int $post_id ): ?array {
		$wpdb  = DB::wpdb();
		$found = array();
		$next  = array( $post_id );
		while ( array() !== $next ) {
			$rows = DB::rows( (string) $wpdb->prepare( 'SELECT ID, post_parent FROM %i WHERE post_type = %s', $wpdb->posts, $type ) . ' AND post_parent IN ( ' . DB::numbers( $next ) . ' )' );
			if ( null === $rows ) {
				return null;
			}
			$next = array();
			foreach ( $rows as $row ) {
				list( $id, $above ) = array_map( static fn ( mixed $value ): int => is_numeric( $value ) ? (int) $value : 0, array( $row['ID'] ?? 0, $row['post_parent'] ?? 0 ) );
				// In a circle the first one comes again.
				if ( $id !== $post_id && ! isset( $found[ $id ] ) ) {
					$found[ $id ] = $above;
					$next[]       = $id;
				}
			}
		}

		return $found;
	}

	/**
	 * Returns the senders of several contents.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs.
	 * @return array<int, string>|null IDs of the terms with commas between them, by the ID of each content that has one. Null if the database does not answer.
	 */
	private static function senders( array $ids ): ?array {
		$wpdb = DB::wpdb();
		$rows = DB::rows(
			(string) $wpdb->prepare(
				'SELECT relation.object_id, GROUP_CONCAT( relation.term_taxonomy_id ORDER BY relation.term_taxonomy_id ) AS senders FROM %i AS relation
				INNER JOIN %i AS kind ON kind.term_taxonomy_id = relation.term_taxonomy_id WHERE kind.taxonomy = %s',
				$wpdb->term_relationships,
				$wpdb->term_taxonomy,
				Senders::TAXONOMY
			) . ' AND relation.object_id IN ( ' . DB::numbers( $ids ) . ' ) GROUP BY relation.object_id'
		);

		if ( null === $rows ) {
			return null;
		}
		$found = array();
		foreach ( $rows as $row ) {
			if ( is_numeric( $row['object_id'] ?? null ) && is_string( $row['senders'] ?? null ) ) {
				$found[ (int) $row['object_id'] ] = $row['senders'];
			}
		}

		return $found;
	}
}
