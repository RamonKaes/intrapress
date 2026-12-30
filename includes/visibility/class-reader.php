<?php
/**
 * Reader of contents.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Visibility;

use IntraPress\Assignments\Assignments;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Contents;
use IntraPress\Audience\Regions;
use IntraPress\Audience\Rule_Terms;
use IntraPress\Audience\Sender_Terms;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use IntraPress\Database\DB;
use IntraPress\Database\Term_Map;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Grants;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Decides which contents somebody sees. The rules stand in docs/visibility.md, and this is the only place that knows them.
 *
 * `may_read()` answers for one content and `where()` for a list. Both compare the rules of the content with the same lists, so they cannot say different things.
 *
 * Attachments and revisions belong to the content they hang on and are seen with it. Everything else in WordPress is none of its business and always seen.
 *
 * If the database does not answer, the reader is nobody.
 *
 * @since 0.1.0
 */
final class Reader {

	/**
	 * Post types that belong to the post above them.
	 *
	 * @since 0.1.0
	 *
	 * @var list<string>
	 */
	public const PARTS = array( 'attachment', 'revision' );

	/**
	 * Makes the database work out a list once and keep it, instead of looking up one row after the other. The number is the highest there can be, as the manual of MySQL has it for "all rows".
	 *
	 * @since 0.1.0
	 */
	private const ALL_ROWS = 'LIMIT 18446744073709551615';

	/**
	 * Readers of this request with everything they depend on, so that a page with many contents does not work them out for each.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, array{string, self}>
	 */
	private static array $known = array();

	/**
	 * Sets up a reader.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id ID of the person, 0 for nobody.
	 * @param int|null $time    Time for the audience, null for now.
	 * @param int[]    $member  Rules they belong to.
	 * @param array[]  $groups  For content types that are asked for in the same way: which of their own contents they see, null if they have none, and what each of their rights opens.
	 *
	 * @phpstan-param list<int>                                                                                       $member
	 * @phpstan-param list<array{types: list<string>, has_sender: bool, own: Open_Set|null, sets: list<Open_Set>}> $groups
	 */
	private function __construct(
		private readonly int $user_id,
		private readonly ?int $time,
		private readonly array $member,
		private readonly array $groups,
	) {}

	/**
	 * Returns the reader for a person.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id ID of the person, 0 for a visitor.
	 * @param int|null $time    Another time than now for the audience, as Unix time. Rights are always those of now.
	 * @return self
	 */
	public static function of( int $user_id, ?int $time = null ): self {
		if ( $user_id < 1 || array() === Audiences::types() || ! Access::is_active( $user_id ) ) {
			return self::nobody();
		}
		$key = self::key( $user_id, $time );
		if ( ( self::$known[ $user_id ][0] ?? '' ) === $key ) {
			return self::$known[ $user_id ][1];
		}
		$reader = self::make( $user_id, $time );
		// Whoever could not be asked for is asked for again. A command that goes through all people must not keep them.
		if ( $reader->user_id > 0 ) {
			self::$known             = count( self::$known ) < 50 ? self::$known : array();
			self::$known[ $user_id ] = array( $key, $reader );
		}

		return $reader;
	}

	/**
	 * Says so if it cannot be found out what a person sees. They see nothing then, which looks as if there were nothing.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return WP_Error|null Null if the database answers, and for somebody who sees nothing anyway.
	 */
	public static function unreadable( int $user_id ): ?WP_Error {
		return $user_id > 0 && array() !== Audiences::types() && Access::is_active( $user_id ) && 0 === self::of( $user_id )->user_id
			? new WP_Error( 'intrapress_contents_unreadable', __( 'It could not be found out what you can see. The log of the server says why.', 'intrapress' ), array( 'status' => 500 ) ) : null;
	}

	/**
	 * Returns everything a reader depends on as a text. A change of roles, assignments, rules, departments or regions gives another one, and so does each second.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id ID of the person.
	 * @param int|null $time    Time for the audience.
	 * @return string
	 */
	private static function key( int $user_id, ?int $time ): string {
		$types = array_map( static fn ( string $type ): string => "$type/" . Audiences::module( $type )?->value . '/' . (int) in_array( $type, Senders::types(), true ), Audiences::types() );
		$off   = implode( ',', Audiences::switched_off() );

		return implode( ':', array( get_current_blog_id(), $time ?? 'now', time(), (int) Regions::is_on(), $off, (int) is_super_admin( $user_id ), (int) Grants::exist(), Grants::stamp(), Assignments::stamp(), Term_Map::stamp(), wp_cache_get_last_changed( 'posts' ), ...$types ) );
	}

	/**
	 * Works out a reader.
	 *
	 * @since 0.1.0
	 *
	 * @param int      $user_id     ID of a person with an account that is in use.
	 * @param int|null $time        Time for the audience.
	 * @param bool     $has_written Whether it is known that they have written something.
	 * @return self
	 */
	private static function make( int $user_id, ?int $time, bool $has_written = false ): self {
		$member  = Contents::terms( $user_id, $time );
		$has_own = $has_written ? true : Contents::has_written( $user_id );
		if ( $member instanceof WP_Error || null === $has_own ) {
			return self::nobody();
		}

		$types   = array();
		$rights  = array();
		$is_long = $has_own;
		foreach ( self::shown_types() as $type ) {
			$found = self::areas( $user_id, Audiences::module( $type )->value ?? '' );
			if ( $found instanceof WP_Error ) {
				return self::nobody();
			}
			// Where somebody has the same rights in several modules, as every role gives them, one condition is enough for all of them.
			$name            = (string) wp_json_encode( $found );
			$rights[ $name ] = $found;
			$types[ $name ][ (int) in_array( $type, Senders::types(), true ) ][] = $type;

			$is_long = $is_long || array() !== array_filter( $found, static fn ( array $areas ): bool => self::is_everywhere( $areas ) || array() !== self::to_everybody( $areas ) );
		}
		// Every rule has to be read for this. Most people need nothing of it.
		$closed         = $is_long ? Rule_Terms::closed() : array();
		$closed_senders = $is_long ? Sender_Terms::closed() : array();
		if ( $closed instanceof WP_Error || $closed_senders instanceof WP_Error ) {
			return self::nobody();
		}

		$groups = array();
		foreach ( $types as $name => $kinds ) {
			$opened = $member;
			$sets   = array();
			foreach ( $rights[ $name ] as $areas ) {
				$within  = Rule_Terms::within( $areas );
				$senders = Sender_Terms::within( $areas );
				$free    = Sender_Terms::within( self::to_everybody( $areas ) );
				if ( $within instanceof WP_Error || $senders instanceof WP_Error || $free instanceof WP_Error ) {
					return self::nobody();
				}
				$open   = Rule_Set::all_but( self::without( $closed, $within ) );
				$sets[] = self::is_everywhere( $areas )
					? new Open_Set( $open, Rule_Set::all_but( self::without( $closed_senders, $senders ), Senders::TAXONOMY ) )
					: new Open_Set( Rule_Set::only( $within ), Rule_Set::only( $senders, Senders::TAXONOMY ) );
				if ( array() !== $free ) {
					// What is written in their name, whoever it is for.
					$sets[] = new Open_Set( $open, Rule_Set::only( $free, Senders::TAXONOMY ), true );
				}
				array_push( $opened, ...array_intersect( $closed, $within ) );
			}
			$own = $has_own ? new Open_Set( Rule_Set::all_but( self::without( $closed, $opened ) ), Rule_Set::all_but( $closed_senders, Senders::TAXONOMY ) ) : null;
			foreach ( $kinds as $has_sender => $names ) {
				$groups[] = array(
					'types'      => $names,
					'has_sender' => 1 === $has_sender,
					'own'        => 1 === $has_sender ? $own : $own?->without_sender(),
					'sets'       => 1 === $has_sender ? $sets : array_values( array_filter( array_map( static fn ( Open_Set $set ): ?Open_Set => $set->without_sender(), $sets ) ) ),
				);
			}
		}

		return new self( $user_id, $time, $member, $groups );
	}

	/**
	 * Returns a list without what is in another one.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $terms IDs.
	 * @param int[] $gone  IDs that are taken out.
	 * @return list<int>
	 */
	private static function without( array $terms, array $gone ): array {
		return array_values( array_diff( $terms, $gone ) );
	}

	/**
	 * Returns where somebody has a right that opens the contents of a module. Rights for the same areas are one.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id ID of the person.
	 * @param string $name    Module, or empty for none.
	 * @return list<list<Scope>>|WP_Error
	 */
	private static function areas( int $user_id, string $name ): array|WP_Error {
		$module = Module::tryFrom( $name );
		$rights = null === $module ? array() : Access::rights( $user_id, $module );
		if ( $rights instanceof WP_Error ) {
			return $rights;
		}
		// Whoever may create something does not see what others have written because of that.
		$rights = array_filter( $rights, static fn ( string $right ): bool => Right::Create->value !== $right, ARRAY_FILTER_USE_KEY );

		return array_values( array_unique( $rights, SORT_REGULAR ) );
	}

	/**
	 * Tells whether the whole organization is among some areas.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $areas Areas.
	 * @return bool
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	private static function is_everywhere( array $areas ): bool {
		return in_array( Scope_Type::Organization, array_column( $areas, 'type' ), true );
	}

	/**
	 * Returns those of some areas in whose name somebody writes to everybody.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope[] $areas Areas.
	 * @return list<Scope>
	 *
	 * @phpstan-param list<Scope> $areas
	 */
	private static function to_everybody( array $areas ): array {
		return array_values( array_filter( $areas, static fn ( Scope $area ): bool => $area->type->writes_to_everybody() ) );
	}

	/**
	 * Returns the reader who sees no content at all, such as a visitor.
	 *
	 * @since 0.1.0
	 *
	 * @return self
	 */
	public static function nobody(): self {
		return new self( 0, null, array(), array() );
	}

	/**
	 * Tells whether the audience can matter for posts of some types.
	 *
	 * @since 0.1.0
	 *
	 * @param string[] $types Names of post types. None and `any` stand for all of them, as in `WP_Query`.
	 * @return bool
	 */
	public static function concerns( array $types ): bool {
		$contents = Audiences::types();

		return array() !== $contents && ( array() === $types || array() !== array_intersect( $types, array( '', 'any', ...$contents, ...self::PARTS ) ) );
	}

	/**
	 * Returns the content whose audience decides about a post.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Post.
	 * @return WP_Post|null The post itself if it is a file whose content was deleted. Null if no audience decides.
	 */
	public static function content_of( WP_Post $post ): ?WP_Post {
		$content = in_array( $post->post_type, self::PARTS, true ) && $post->post_parent > 0 ? get_post( $post->post_parent ) : $post;
		if ( $content instanceof WP_Post && in_array( $content->post_type, Audiences::types(), true ) ) {
			return $content;
		}

		return null === Files::mark_of( $post ) ? null : $post;
	}

	/**
	 * Tells whether the person sees a post.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public function may_read( WP_Post $post ): bool {
		$mark = Files::mark_of( $post );
		if ( null !== $mark && ! $this->may_open_marked( $mark, (int) $post->post_author ) ) {
			return false;
		}
		$content = self::content_of( $post );
		if ( null === $content || ( null !== $mark && $content === $post ) ) {
			return true;
		}
		if ( ! in_array( $content->post_type, self::shown_types(), true ) ) {
			return false;
		}
		$rules = 0 === $this->user_id ? Audiences::unreadable() : Audiences::term_ids( $content->ID );
		if ( $rules instanceof WP_Error ) {
			return false;
		}

		$is_own = $this->user_id === (int) $content->post_author;
		if ( $is_own && array() === array_filter( array_column( $this->groups, 'own' ) ) ) {
			// Their first one. WordPress works out its address before it says that there is another post.
			return self::make( $this->user_id, $this->time, true )->may_read( $post );
		}

		$is_public = in_array( $content->post_status, self::public_statuses(), true );

		return ( $is_public && array() !== array_intersect( $rules, $this->member ) ) || $this->may_open( $content->post_type, $rules, $content->ID, $is_own, $is_public );
	}

	/**
	 * Tells whether the person sees a file whose content was deleted. The rules went with it, so nobody can say any more who belonged to the audience.
	 *
	 * @since 0.1.0
	 *
	 * @param string $mark     What the mark of the file says.
	 * @param int    $uploader ID of whoever uploaded it.
	 * @return bool
	 */
	private function may_open_marked( string $mark, int $uploader ): bool {
		return $this->user_id > 0 && ! in_array( $mark, Audiences::switched_off(), true ) && ( Files::of_uploader( $this->user_id ) === $mark || ( $this->user_id === $uploader && ! str_starts_with( $mark, '#' ) ) || $this->may_open( $mark ) );
	}

	/**
	 * Tells whether the person sees a content because they wrote it, or because of one of their rights.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type       Content type.
	 * @param int[]  $rules      Rules of the content.
	 * @param int    $content_id ID of the content, 0 if it was deleted. Nobody knows its rules and its sender any more then.
	 * @param bool   $is_own     Whether they wrote it.
	 * @param bool   $is_public  Whether it is published.
	 * @return bool
	 *
	 * @phpstan-param list<int> $rules
	 */
	private function may_open( string $type, array $rules = array(), int $content_id = 0, bool $is_own = false, bool $is_public = false ): bool {
		foreach ( $this->groups as $group ) {
			if ( ! in_array( $type, $group['types'], true ) ) {
				continue;
			}
			$sets    = array_filter( array( $is_own ? $group['own'] : null, ...$group['sets'] ) );
			$senders = array() !== $sets && $group['has_sender'] && $content_id > 0 ? Term_Store::term_ids( $content_id, Senders::TAXONOMY ) : array();

			return ! $senders instanceof WP_Error && array() !== array_filter( $sets, static fn ( Open_Set $set ): bool => $set->has( $rules, $senders, $is_public ) );
		}

		return false;
	}

	/**
	 * Returns the condition for posts the person sees. It lets through whatever has no audience.
	 *
	 * @since 0.1.0
	 *
	 * @param string   $posts Name of the table of the posts in the query, or its alias.
	 * @param string[] $only  Post types the query is limited to, empty if they are not known. The condition leaves out what is not among them, contents as well as files and revisions. It is
	 *                        shorter then, and the database can stay in an index.
	 * @return string Prepared SQL.
	 */
	public function where( string $posts, array $only = array() ): string {
		$types = Audiences::types();
		if ( array() === $types ) {
			return '1 = 1';
		}
		if ( array() !== $only && array() === array_diff( $only, $types ) ) {
			return $this->where_content( $posts );
		}
		$wpdb  = DB::wpdb();
		$parts = array( self::has_type( $posts, array( ...$types, ...self::PARTS ), 'NOT IN' ), $this->where_content( $posts ) );
		if ( array() === $only || array() !== array_intersect( $only, array( '', 'any', ...self::PARTS ) ) ) {
			// A part whose content is not there belongs to nobody any more, as in WordPress. If the content was deleted, its files have a mark.
			$of_hidden = $wpdb->prepare( 'EXISTS ( SELECT 1 FROM %i AS content WHERE content.ID = %i.post_parent AND ', $wpdb->posts, $posts ) . self::has_type( 'content', $types ) . ' AND NOT ' . $this->where_content( 'content' ) . ' )';
			$parts[]   = '( ' . self::has_type( $posts, self::PARTS ) . " AND NOT $of_hidden AND NOT " . $this->where_marked( $posts ) . ' )';
		}

		return '( ' . implode( ' OR ', $parts ) . ' )';
	}

	/**
	 * Returns the condition for files whose content was deleted and that the person does not see, as `may_open_marked()`. The database makes a list of them once: there are few of them, and to look for
	 * the mark of each file takes several times as long.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of the posts in the query, or its alias.
	 * @return string Prepared SQL.
	 */
	private function where_marked( string $posts ): string {
		$wpdb = DB::wpdb();
		$mark = $wpdb->prepare( "SELECT marked.ID FROM %i AS mark INNER JOIN %i AS marked ON marked.ID = mark.post_id WHERE mark.meta_key = %s AND LOCATE( CONCAT( marked.post_parent, ':' ), mark.meta_value ) <> 1", $wpdb->postmeta, $wpdb->posts, Files::MARK );
		if ( $this->user_id > 0 ) {
			$open = array( Files::of_uploader( $this->user_id ), ...array_filter( Audiences::types(), fn ( string $type ): bool => $this->may_open( $type ) ) );
			// Whoever uploaded a file sees it, unless its mark names nobody but them, or a type whose module is switched off.
			$mark .= $wpdb->prepare( " AND ( marked.post_author <> %d OR LOCATE( '#', mark.meta_value ) > 0", $this->user_id );
			foreach ( Audiences::switched_off() as $type ) {
				$mark .= $wpdb->prepare( " OR SUBSTRING_INDEX( mark.meta_value, ':', -1 ) = %s", $type );
			}
			$mark .= ' )';
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each mark.
			$mark .= $wpdb->prepare( " AND SUBSTRING_INDEX( mark.meta_value, ':', -1 ) NOT IN ( " . implode( ', ', array_fill( 0, count( $open ), '%s' ) ) . ' )', ...$open );
		}

		return $wpdb->prepare( '%i.ID', $posts ) . " IN ( $mark )";
	}

	/**
	 * Returns the condition for comments on posts the person sees. It lets through those on whatever has no audience.
	 *
	 * @since 0.1.0
	 *
	 * @param string $comments Name of the table of the comments in the query, or its alias.
	 * @param bool   $is_few   Whether the query is limited to some posts or comments. Then the database looks at the post of each comment. For a list or a number that would mean to read
	 *                         thousands of posts from the table, so it makes a list of hidden contents from the index instead. Both give the same answer.
	 * @return string Prepared SQL.
	 */
	public function where_comment( string $comments, bool $is_few = false ): string {
		$types = Audiences::types();
		if ( array() === $types ) {
			return '1 = 1';
		}
		$wpdb = DB::wpdb();
		$each = $wpdb->prepare( 'NOT EXISTS ( SELECT 1 FROM %i AS commented WHERE commented.ID = %i.comment_post_ID AND NOT ', $wpdb->posts, $comments ) . $this->where( 'commented' ) . ' )';
		if ( $is_few ) {
			return $each;
		}
		$is_none_of = static fn ( string $condition ): string => $wpdb->prepare( '%i.comment_post_ID NOT IN ( SELECT ID FROM ( SELECT listed.ID FROM %i AS listed WHERE ', $comments, $wpdb->posts ) . "$condition " . self::ALL_ROWS . ' ) AS list )';

		return '( ' . $is_none_of( self::has_type( 'listed', $types ) . ' AND NOT ' . $this->where_content( 'listed' ) ) . ' AND ( ' . $is_none_of( self::has_type( 'listed', self::PARTS ) ) . " OR $each ) )";
	}

	/**
	 * Returns the condition for contents the person sees, for a query that finds nothing but contents.
	 *
	 * The form matters: with the author as a column of its own the database would leave the index and read every row, see docs/data-model.md.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of the posts in the query, or its alias.
	 * @return string Prepared SQL.
	 */
	private function where_content( string $posts ): string {
		$wpdb     = DB::wpdb();
		$statuses = self::public_statuses();
		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each status.
		$is_public = (string) $wpdb->prepare( '%i.post_status IN ( ' . implode( ', ', array_fill( 0, count( $statuses ), '%s' ) ) . ' )', $posts, ...$statuses );
		$parts     = array();
		if ( array() !== $this->member ) {
			$parts[] = "( $is_public AND " . $wpdb->prepare( '%i.ID IN ( SELECT object_id FROM %i WHERE term_taxonomy_id IN ', $posts, $wpdb->term_relationships ) . '( ' . DB::numbers( $this->member ) . ' ) ) )';
		}
		$is_own = $wpdb->prepare( '%i.ID IN ( SELECT ID FROM %i WHERE post_author = %d ) AND ', $posts, $wpdb->posts, $this->user_id );
		$own    = array_filter( array_map( static fn ( array $group ): ?string => $group['own']?->where( $posts, $is_public ), $this->groups ), 'is_string' );
		if ( 1 === count( array_unique( $own ) ) ) {
			// The usual case. Only a right in a committee makes a difference between the types.
			$parts[] = "( $is_own{$own[0]} )";
			$own     = array();
		}
		foreach ( $this->groups as $index => $group ) {
			$is_type = self::has_type( $posts, $group['types'] );
			if ( isset( $own[ $index ] ) ) {
				$parts[] = "( $is_type AND $is_own{$own[ $index ]} )";
			}
			foreach ( $group['sets'] as $set ) {
				$parts[] = "( $is_type AND " . $set->where( $posts, $is_public ) . ' )';
			}
		}

		if ( 1 === count( $parts ) ) {
			// It finds nothing. Without an OR MariaDB would begin with the audience and read each of its contents from the table, which takes thirty times as long, see docs/data-model.md.
			$parts[] = $wpdb->prepare( '%i.ID IN ( SELECT ID FROM %i WHERE ID = 0 )', $posts, $wpdb->posts );
		}

		$types = self::shown_types();

		return array() === $parts || array() === $types ? '( 1 = 0 )' : '( ' . self::has_type( $posts, $types ) . ' AND ( ' . implode( ' OR ', $parts ) . ' ) )';
	}

	/**
	 * Returns the content types that can be seen at all: those whose module is on.
	 *
	 * @since 0.1.0
	 *
	 * @return list<string>
	 */
	private static function shown_types(): array {
		return array_values( array_diff( Audiences::types(), Audiences::switched_off() ) );
	}

	/**
	 * Returns the condition that leaves out contents, files and revisions, for queries that ask for none of them.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of the posts in the query, or its alias.
	 * @return string Prepared SQL.
	 */
	public static function where_other( string $posts ): string {
		return self::has_type( $posts, array( ...Audiences::types(), ...self::PARTS ), 'NOT IN' );
	}

	/**
	 * Returns the condition for the type of a post.
	 *
	 * @since 0.1.0
	 *
	 * @param string   $posts    Name of the table of the posts in the query, or its alias.
	 * @param string[] $types    Names of post types, at least one.
	 * @param string   $operator `IN` or `NOT IN`.
	 * @return string Prepared SQL.
	 *
	 * @phpstan-param list<string>    $types
	 * @phpstan-param 'IN'|'NOT IN'   $operator
	 */
	private static function has_type( string $posts, array $types, string $operator = 'IN' ): string {
		$in = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		return (string) DB::wpdb()->prepare( "%i.post_type $operator ( $in )", $posts, ...$types ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders -- One placeholder for each type.
	}

	/**
	 * Returns the statuses in which the audience sees a content, those WordPress shows to everybody.
	 *
	 * @since 0.1.0
	 *
	 * @return list<string>
	 */
	private static function public_statuses(): array {
		return array_values( get_post_stati( array( 'public' => true ) ) );
	}
}
