<?php
/**
 * Saving what stands above a content.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Audience\Senders;
use IntraPress\Database\DB;
use IntraPress\Database\Lock;
use Throwable;
use WP_Error;
use WP_Post;
use WP_REST_Request;

defined( 'ABSPATH' ) || exit;

/**
 * Lets nobody move a content by accident, and no content below itself.
 *
 * Whoever does not see the content above gets the next one that they see, or none, and a form or a program sends that back. So what was shown keeps what is stored. A hidden content and one that does not exist are the same
 * here as well.
 *
 * WordPress writes back the parent the request has read before, whatever is saved. So a statement has a parent only if somebody moves the content, or a move of somebody else in the same moment would be undone.
 *
 * Two people could move two contents below each other in the same moment. WordPress looks for such a circle in its cache and makes one content of it the first of a tree. So who moves a content has the lock of the
 * organization, and what stands above is read from the database.
 *
 * @since 0.1.0
 */
final class Tree_Changes {

	/**
	 * Argument of a content type: a function `( int $post_id, int $above ): ?WP_Error` that says why a content cannot stand below another one. It is asked under the lock when a content is moved and when it gets an area, and with the ID 0 while a new one is stored.
	 * An error with another status than 400 says that the answer is not known.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ARGUMENT = 'intrapress_parent';

	/**
	 * Contents that are being moved, by their key: the ID of the one above, how many times this request has taken the lock for it, and whether it is about to be written.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, array{above: int, locks: int, is_ready: bool}>
	 */
	private static array $moves = array();

	/**
	 * Parents of contents that are being saved and stay where they are, by the key of the content.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, int>
	 */
	private static array $kept = array();

	/**
	 * Contents this request has moved, by their key.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, true>
	 */
	private static array $moved = array();

	/**
	 * Contents that get another area while they are saved, by their key, with the ID of what was chosen to stand above them, or null if nothing was.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, int|null>
	 */
	private static array $changing = array();

	/**
	 * Adds the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		// Before WordPress looks for a circle, with priority 10: it does not say what it did.
		add_filter( 'wp_insert_post_parent', array( self::class, 'keep_parent' ), 9, 4 );
		// Last, so that others find all values and can still move the content.
		add_filter( 'wp_insert_post_data', array( self::class, 'leave_out_parent' ), PHP_INT_MAX, 2 );
		// Nothing of WordPress comes between this and the statement.
		add_action( 'pre_post_update', array( self::class, 'expect_statement' ), PHP_INT_MAX );
		// The first of them comes right behind the statement, before anybody hears of the change. An import can switch it off.
		add_action( 'clean_post_cache', array( self::class, 'unlock' ), PHP_INT_MIN );
		add_action( 'post_updated', array( self::class, 'unlock' ), PHP_INT_MIN );
		add_action( 'rest_api_init', array( self::class, 'watch_requests' ) );
	}

	/**
	 * Watches the types whose contents can stand below others.
	 *
	 * @since 0.1.0
	 */
	public static function watch_requests(): void {
		foreach ( Tree::types() as $type ) {
			// Last, as another plugin can name another parent.
			add_filter( "rest_pre_insert_$type", array( self::class, 'refuse_parent' ), PHP_INT_MAX, 2 );
		}
		add_filter( 'rest_request_after_callbacks', array( self::class, 'end_request' ), PHP_INT_MIN, 3 );
	}

	/**
	 * Keeps what stands above a content if it is not to be moved, or cannot be.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $parent_id ID of the one above that is to be stored.
	 * @param mixed $post_id   ID of the content, 0 for a new one.
	 * @param mixed $values    What WordPress stores.
	 * @param mixed $given     What it was given.
	 * @return mixed
	 */
	public static function keep_parent( mixed $parent_id, mixed $post_id = 0, mixed $values = array(), mixed $given = array() ): mixed {
		$post = is_numeric( $post_id ) && (int) $post_id > 0 ? get_post( (int) $post_id ) : null;
		$type = is_array( $values ) && isset( $values['post_type'] ) ? $values['post_type'] : $post?->post_type;
		if ( ! in_array( $type, Tree::types(), true ) ) {
			return $parent_id;
		}
		$above = is_numeric( $parent_id ) ? (int) $parent_id : 0;
		if ( ! $post instanceof WP_Post ) {
			// An import adds contents of others as well, and whoever runs it does not see each of them.
			$is_hidden = $above > 0 && is_user_logged_in() && ! defined( 'WP_IMPORTING' ) && Known_Ids::NONE === Known_Ids::post( $above );
			return $is_hidden || ( $above > 0 && null !== self::refusal( $type, 0, $above ) ) ? 0 : $parent_id;
		}
		$key = self::key( $post->ID );
		// The result of a query can be saved by somebody else than the one it was shown to. After a move in the same request it is too old to say that nothing is to be moved.
		$shown    = is_array( $given ) && ! isset( self::$moved[ $key ] ) ? $given[ Tree_Queries::SHOWN ] ?? null : null;
		$is_shown = is_numeric( $shown ) && (int) $shown === $above;
		// WordPress saves a draft by itself while the form is open, and before it shows a preview. The form would not know of a move.
		$is_open = doing_filter( 'heartbeat_received' ) || ( is_array( $given ) && 'dopreview' === ( $given['wp-preview'] ?? '' ) );
		if ( ! $is_shown && ! $is_open && true === self::is_move( $post, $above ) ) {
			if ( array_key_exists( $key, self::$changing ) ) {
				// Not before the area is stored, see `settle()`.
				self::$changing[ $key ] = $above;
			} elseif ( null === self::allow( $post, $above ) ) {
				self::$moved[ $key ] = true;

				return $parent_id;
			}
		}
		if ( self::seems_circular( $post ) ) {
			// WordPress looks for a circle next, and this one can be in the cache only: what was read before, together with what others have moved since.
			self::way_up( $post->post_parent );
			$post = get_post( $post->ID ) ?? $post;
		}
		self::$kept[ $key ] = $post->post_parent;

		return $post->post_parent;
	}

	/**
	 * Takes the parent of a content that stays where it is out of what WordPress writes.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data  Values for the table.
	 * @param mixed $given What WordPress was given, with the ID.
	 * @return mixed
	 */
	public static function leave_out_parent( mixed $data, mixed $given = array() ): mixed {
		$id   = is_array( $given ) ? $given['ID'] ?? 0 : 0;
		$key  = self::key( is_numeric( $id ) ? (int) $id : 0 );
		$kept = self::$kept[ $key ] ?? null;
		unset( self::$kept[ $key ] );
		// Not if WordPress takes the content out of a circle, or another plugin moves it.
		if ( null !== $kept && is_array( $data ) && is_numeric( $data['post_parent'] ?? null ) && (int) $data['post_parent'] === $kept ) {
			unset( $data['post_parent'] );
		}

		return $data;
	}

	/**
	 * Remembers that a move is written next, so that the lock can go after that. Others can clean the cache before.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID of the content.
	 */
	public static function expect_statement( mixed $post_id ): void {
		$key = self::key( is_numeric( $post_id ) ? (int) $post_id : 0 );
		if ( isset( self::$moves[ $key ] ) ) {
			self::$moves[ $key ]['is_ready'] = true;
		}
	}

	/**
	 * Refuses in the REST API what would leave a content where it is without a word: to move it below itself, or while the database does not say what is above it.
	 *
	 * Not for an autosave: WordPress does not look whether it was refused, and would keep an empty text.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $prepared What WordPress is about to store, or an error.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public static function refuse_parent( mixed $prepared, mixed $request = null ): mixed {
		if ( $request instanceof WP_REST_Request && 1 === preg_match( '#/autosaves$#i', $request->get_route() ) ) {
			return $prepared;
		}
		if ( ! is_object( $prepared ) || ! isset( $prepared->ID, $prepared->post_parent ) || ! is_numeric( $prepared->ID ) || ! is_numeric( $prepared->post_parent ) ) {
			return $prepared;
		}
		$post    = get_post( (int) $prepared->ID );
		$above   = (int) $prepared->post_parent;
		$is_move = $post instanceof WP_Post ? self::is_move( $post, $above ) : false;
		if ( null === $is_move ) {
			return self::no_answer();
		}

		return $post instanceof WP_Post && $is_move ? self::allow( $post, $above ) ?? $prepared : $prepared;
	}

	/**
	 * Lets others move something again if a request of the REST API was refused after this one took the lock.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $response Answer.
	 * @param mixed $handler  Not used.
	 * @param mixed $request  Request.
	 * @return mixed
	 */
	public static function end_request( mixed $response, mixed $handler = array(), mixed $request = null ): mixed {
		$id = $request instanceof WP_REST_Request ? $request->get_param( 'id' ) : 0;
		self::release( is_numeric( $id ) ? (int) $id : 0 );

		return $response;
	}

	/**
	 * Tells whether a content is to be moved. Whoever names what is stored or what they were shown does not want that.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post  Content.
	 * @param int     $above ID of the one above, 0 for none.
	 * @return bool|null Null if the database does not answer, as nobody knows then what they were shown.
	 */
	private static function is_move( WP_Post $post, int $above ): ?bool {
		if ( $above === $post->post_parent ) {
			return false;
		}
		// Without a person nobody was shown anything.
		if ( ! is_user_logged_in() ) {
			return true;
		}
		if ( $above > 0 && Known_Ids::NONE === Known_Ids::post( $above ) ) {
			return false;
		}
		$shown = Tree::above( $post );

		return null === $shown ? null : $shown !== $above;
	}

	/**
	 * Returns the error for a database that does not answer.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Error
	 */
	private static function no_answer(): WP_Error {
		return new WP_Error( 'intrapress_parent_unknown', __( 'The database did not answer, so nothing was changed. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) );
	}

	/**
	 * Takes the lock for a move and tells why it cannot be.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post  Content.
	 * @param int     $above ID of the one above, 0 for none.
	 * @return WP_Error|null Null if it can be moved. The lock is kept then until it is written.
	 *
	 * @throws Throwable What the function of the type throws.
	 */
	private static function allow( WP_Post $post, int $above ): ?WP_Error {
		if ( 0 === $above ) {
			// At the top nothing can go wrong.
			return null;
		}
		if ( ! Lock::take() ) {
			return Lock::refusal();
		}
		$key = self::key( $post->ID );
		$way = self::way_up( $above );
		// If it gets another area, whoever stores that has asked, and it is moved later.
		$is_later = array_key_exists( $key, self::$changing );
		try {
			$refusal = match ( true ) {
				null === $way                      => self::no_answer(),
				self::is_circle( $post->ID, $way ) => new WP_Error( 'intrapress_below_itself', __( 'Nothing can stand below itself or below something that stands below it.', 'intrapress' ), array( 'status' => 400 ) ),
				default                            => $is_later ? null : self::refusal( $post->post_type, $post->ID, $above ),
			};
		} catch ( Throwable $exception ) {
			// Thrown by the function of the type. Whoever catches it goes on without the lock.
			Lock::release();
			throw $exception;
		}
		if ( null !== $refusal ) {
			Lock::release();

			return $refusal;
		}
		self::$moves[ $key ] = array(
			'above'    => $above,
			'locks'    => 1 + ( self::$moves[ $key ]['locks'] ?? 0 ),
			'is_ready' => false,
		);

		return null;
	}

	/**
	 * Tells whether a content would stand below itself, or below a circle, where nobody could say where it is.
	 *
	 * @since 0.1.0
	 *
	 * @param int   $post_id ID of the content.
	 * @param int[] $way     IDs of what it is to stand below, the next one first.
	 * @return bool
	 */
	private static function is_circle( int $post_id, array $way ): bool {
		return in_array( $post_id, $way, true ) || array_unique( $way ) !== $way;
	}

	/**
	 * Says that a content gets another area while it is saved. What stands above it is then stored after that, by `settle()`: if the area or the audience is refused, the content keeps its place.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 */
	public static function await_area( int $post_id ): void {
		self::$changing[ self::key( $post_id ) ] = null;
	}

	/**
	 * Tells whether a content is about to get another area.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return bool
	 */
	public static function is_awaited( int $post_id ): bool {
		return array_key_exists( self::key( $post_id ), self::$changing );
	}

	/**
	 * Ends that, whether another area was stored or not.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 */
	public static function forget_area( int $post_id ): void {
		unset( self::$changing[ self::key( $post_id ) ] );
	}

	/**
	 * Puts a content where it can stand after its area was stored, by the function its type has for that. What stands below it and does not fit moves up, as if the content had been deleted. The content itself goes to the top, unless something that fits was chosen above it.
	 *
	 * Whoever gives a content its area can see another one above it than the one that is stored, with a hidden one in between. What they see counts then: the content goes to the top if that does not fit, and stays below it if it does. Somebody who only saves it moves nothing that fits.
	 *
	 * It goes by what is stored, so it moves nothing if everything fits, and whatever a request has left behind is put right by the next one. What was left behind further down belongs to it: otherwise it would leave together with something hidden in between, and that would tell of it.
	 * The content itself comes last: until then it says where the others have to go. The caller has the lock.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 */
	public static function settle( int $post_id ): void {
		$is_new = self::is_awaited( $post_id );
		$chosen = self::$changing[ self::key( $post_id ) ] ?? null;
		self::forget_area( $post_id );
		$type  = (string) get_post_type( $post_id );
		$above = in_array( $type, Tree::types(), true ) ? self::stored( $post_id ) : null;
		if ( null === $above || $above < 0 ) {
			return;
		}
		$left = self::left_below( $type, $post_id );
		if ( null === $left ) {
			return;
		}
		$places = array();
		// The one above can be gone, or still to come with an import.
		$possible = false !== get_post_type( $above ) ? array( $post_id, $above ) : array( $post_id );
		foreach ( $left as $id ) {
			$places[ self::first_that_fits( $type, $id, $possible ) ][] = $id;
		}
		foreach ( $places as $place => $ids ) {
			if ( ! self::put( $ids, $place ) ) {
				return;
			}
		}
		$is_possible = null !== $chosen && ( 0 === $chosen || ( null === self::refusal( $type, $post_id, $chosen ) && ! self::is_circle( $post_id, self::way_up( $chosen ) ?? array( $post_id ) ) ) );
		$is_staying  = self::fits( $type, $post_id, $above );
		$post        = get_post( $post_id );
		$shown       = $is_new && $above > 0 && $post instanceof WP_Post ? (int) Tree::above( $post ) : 0;
		$is_other    = $shown > 0 && $shown !== $above && 'trash' !== get_post_status( $shown );
		$place       = match ( true ) {
			$is_possible                                         => $chosen,
			$is_other && ! self::fits( $type, $post_id, $shown ) => 0,
			$is_staying                                          => $above,
			$is_new                                              => $is_other ? $shown : 0,
			// Left behind by the one above, so it goes where that one would have put it, as far as somebody sees it.
			default                                              => $post instanceof WP_Post ? self::first_that_fits( $type, $post_id, Tree::all_above( $post ) ) : 0,
		};
		if ( $place !== $above ) {
			self::put( array( $post_id ), $place );
		}
	}

	/**
	 * Finds what cannot stay where it is among all that stands below a content.
	 *
	 * Right below the content that is everything that does not fit. Further down nobody has changed anything, so there the type is asked only about what has another sender than the one above it.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type    Name of the type.
	 * @param int    $post_id ID of the content.
	 * @return list<int>|null IDs, those in the Trash as well, or one would come out of it below a content of another area. Null if the database does not answer.
	 */
	private static function left_below( string $type, int $post_id ): ?array {
		$wpdb = DB::wpdb();
		$left = array();
		$seen = array( $post_id => true );
		$next = array( $post_id );
		while ( array() !== $next ) {
			$rows = DB::rows(
				(string) $wpdb->prepare(
					'SELECT below.ID, below.post_parent, EXISTS (
						SELECT 1 FROM %i AS own
						INNER JOIN %i AS own_kind ON own_kind.term_taxonomy_id = own.term_taxonomy_id AND own_kind.taxonomy = %s
						INNER JOIN %i AS theirs ON theirs.term_taxonomy_id <> own.term_taxonomy_id
						INNER JOIN %i AS their_kind ON their_kind.term_taxonomy_id = theirs.term_taxonomy_id AND their_kind.taxonomy = %s
						WHERE own.object_id = below.ID AND theirs.object_id = below.post_parent
					) AS is_other FROM %i AS below WHERE below.post_type = %s',
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					Senders::TAXONOMY,
					$wpdb->term_relationships,
					$wpdb->term_taxonomy,
					Senders::TAXONOMY,
					$wpdb->posts,
					$type
				) . ' AND below.post_parent IN ( ' . DB::numbers( $next ) . ' )'
			);
			if ( null === $rows ) {
				return null;
			}
			$next = array();
			foreach ( $rows as $row ) {
				list( $id, $above, $is_other ) = array_map( static fn ( string $name ): int => is_numeric( $row[ $name ] ?? null ) ? (int) $row[ $name ] : 0, array( 'ID', 'post_parent', 'is_other' ) );
				if ( $id <= 0 || isset( $seen[ $id ] ) ) {
					continue;
				}
				$seen[ $id ] = true;
				$next[]      = $id;
				if ( ( $above === $post_id || 1 === $is_other ) && ! self::fits( $type, $id, $above ) ) {
					$left[] = $id;
				}
			}
		}

		return $left;
	}

	/**
	 * Returns the first one of several contents below which another one can stand.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type    Name of the type.
	 * @param int    $post_id ID of the content.
	 * @param int[]  $above   IDs of those that are possible.
	 * @return int ID, 0 if it fits nowhere.
	 */
	private static function first_that_fits( string $type, int $post_id, array $above ): int {
		foreach ( $above as $id ) {
			if ( self::fits( $type, $post_id, $id ) ) {
				return $id;
			}
		}

		return 0;
	}

	/**
	 * Does the same for a content that was saved, unless it is about to get another area or somebody else has the lock.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 */
	public static function repair( int $post_id ): void {
		if ( ! self::is_awaited( $post_id ) && Lock::take() ) {
			self::settle( $post_id );
			Lock::release();
		}
	}

	/**
	 * Tells whether a content can stay below another one. Without an answer it can, so that nothing is moved by mistake.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type    Name of the type.
	 * @param int    $post_id ID of the content.
	 * @param int    $above   ID of the one above, 0 for none.
	 * @return bool
	 */
	private static function fits( string $type, int $post_id, int $above ): bool {
		$data = $above > 0 ? self::refusal( $type, $post_id, $above )?->get_error_data() : null;

		return ! is_array( $data ) || 400 !== ( $data['status'] ?? 0 );
	}

	/**
	 * Puts contents below another one, as WordPress does with those below a page that is deleted: nobody has changed them, so their date stays.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids   IDs of the contents.
	 * @param int   $above ID of the one above, 0 for none.
	 * @return bool Whether it is stored.
	 */
	private static function put( array $ids, int $above ): bool {
		$wpdb    = DB::wpdb();
		$is_done = false !== $wpdb->query( $wpdb->prepare( 'UPDATE %i SET post_parent = %d', $wpdb->posts, $above ) . ' WHERE ID IN ( ' . DB::numbers( $ids ) . ' )' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL, PluginCheck.Security.DirectDB.UnescapedDBParameter -- WordPress has no function for it, the cache is cleaned below, and the IDs are numbers.
		array_map( 'clean_post_cache', $ids );

		return $is_done;
	}

	/**
	 * Asks the content type why a content cannot stand below another one.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type    Name of the type.
	 * @param int    $post_id ID of the content, 0 for a new one.
	 * @param int    $above   ID of the one above.
	 * @return WP_Error|null
	 */
	private static function refusal( string $type, int $post_id, int $above ): ?WP_Error {
		$check  = get_object_vars( get_post_type_object( $type ) ?? new \stdClass() )[ self::ARGUMENT ] ?? null;
		$answer = is_callable( $check ) ? $check( $post_id, $above ) : null;

		return $answer instanceof WP_Error ? $answer : null;
	}

	/**
	 * Lets others move something again after a content was written.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID of the content.
	 */
	public static function unlock( mixed $post_id ): void {
		$id = is_numeric( $post_id ) ? (int) $post_id : 0;
		// On the way to the Trash WordPress changes the slug first, and cleans the cache after that as well.
		if ( self::$moves[ self::key( $id ) ]['is_ready'] ?? false ) {
			self::release( $id );
		}
	}

	/**
	 * Gives back the lock that was taken to move a content.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID of the content.
	 */
	private static function release( int $id ): void {
		$locks = self::$moves[ self::key( $id ) ]['locks'] ?? 0;
		unset( self::$moves[ self::key( $id ) ] );
		while ( $locks-- > 0 ) {
			Lock::release();
		}
	}

	/**
	 * Returns the key of a content. Another site of a network can have the same ID.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID.
	 * @return string
	 */
	private static function key( int $id ): string {
		return get_current_blog_id() . ':' . $id;
	}

	/**
	 * Tells whether what this request knows of the contents above one ends in a circle, as WordPress looks for it.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Content.
	 * @return bool
	 */
	private static function seems_circular( WP_Post $post ): bool {
		$passed = array();
		$id     = $post->post_parent;
		while ( $id > 0 && ! isset( $passed[ $id ] ) ) {
			$passed[ $id ] = true;
			$id            = get_post( $id )->post_parent ?? 0;
		}

		return $id > 0;
	}

	/**
	 * Returns a content and all above it, as the database has them now or this request is about to write them.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID of the content, 0 for none.
	 * @return list<int>|null IDs. If they stand in a circle, the last one is there twice. Null if the database does not answer.
	 */
	private static function way_up( int $id ): ?array {
		$way   = array();
		$first = $id;
		$gone  = array();
		while ( $id > 0 ) {
			$is_circle = in_array( $id, $way, true );
			$way[]     = $id;
			if ( $is_circle ) {
				break;
			}
			$above = self::stored( $id );
			if ( null === $above ) {
				return null;
			}
			if ( $above < 0 && ! in_array( $id, $gone, true ) ) {
				// Perhaps somebody has deleted it right now, and what stood below it has moved up.
				$gone[] = $id;
				$way    = array();
				$id     = $first;
				continue;
			}
			$post = get_post( $id );
			if ( $post instanceof WP_Post && $post->post_parent !== $above ) {
				// Somebody has moved it since this request read it, and WordPress looks into the cache next.
				clean_post_cache( $post );
			}
			$id = self::$moves[ self::key( $id ) ]['above'] ?? $above;
		}

		return $way;
	}

	/**
	 * Returns what the database has above a content now.
	 *
	 * @since 0.1.0
	 *
	 * @param int $id ID of the content.
	 * @return int|null ID, 0 for none, -1 if the content is not there, or null if the database does not answer.
	 */
	private static function stored( int $id ): ?int {
		$wpdb = DB::wpdb();
		$rows = DB::rows( (string) $wpdb->prepare( 'SELECT post_parent FROM %i WHERE ID = %d', $wpdb->posts, $id ) );
		if ( null === $rows ) {
			return null;
		}

		return is_numeric( $rows[0]['post_parent'] ?? null ) ? (int) $rows[0]['post_parent'] : -1;
	}
}
