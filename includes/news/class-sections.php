<?php
/**
 * Lists of news that show a part of them.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\News;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Contents;
use IntraPress\Audience\Rule;
use IntraPress\Audience\One_Area;
use IntraPress\Audience\Senders;
use IntraPress\Database\DB;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Known_Ids;
use WP_Block;
use WP_Error;
use WP_Post;
use WP_Query;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Limits a list to a section, and makes the block Query Loop show one.
 *
 * As `Lists`, this is about order and no protection: `Visibility` decides who sees an item, also here. If something is not known, such as a section of a later version or a channel that is gone, the list is empty. All news in its place would
 * stand under a heading that says something else.
 *
 * @since 0.1.0
 */
final class Sections {

	/**
	 * Name of the query variable with the section. It is not public, so nobody can set it with an address.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const VARIABLE = 'intrapress_news_section';

	/**
	 * Name of the attribute of the Query Loop, in its `query`, and of the parameter of the REST API. The editor hands on what it does not know there, so the preview is limited as well.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PARAMETER = 'section';

	/**
	 * Name of the taxonomy in the filter of our lists that finds nothing, see `Variations::query()`.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const NOTHING = 'post_format';

	/**
	 * Name of the query variable with the channels of a section, as `channels()` returns them. They stand beside `tax_query`, where another plugin can replace them or join them with OR.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const CHANNELS = 'intrapress_news_channels';

	/**
	 * Name of the query variable with the area of a section, as `Senders::key()` returns it.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const AREA = 'intrapress_news_area';

	/**
	 * How many contents of an area the database may read one after the other to find its news, see `of_area()`.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const FEW = 2000;

	/**
	 * Items that a block with urgent news has shown on this page, by site and reader: a process can make a page with a list of another site, or the same list for several people.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, list<int>>
	 */
	private static array $shown = array();

	/**
	 * How many items the last block with urgent news has shown, or null if it is not known.
	 *
	 * @since 0.1.0
	 *
	 * @var int|null
	 */
	private static ?int $count = null;

	/**
	 * Both as they were before each answer of the REST API that is being made, the innermost last. A block can ask it while a page is made.
	 *
	 * @since 0.1.0
	 *
	 * @var list<array{array<string, list<int>>, int|null}>
	 */
	private static array $outside = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'query_loop_block_query_vars', array( self::class, 'limit_block' ), 10, 2 );
		add_filter( 'get_block_type_uses_context', array( self::class, 'tell_page' ) );
		add_action( 'pre_get_posts', array( self::class, 'take_channels' ), PHP_INT_MAX );
		add_filter( 'the_posts', array( self::class, 'remember' ), 10, 2 );
		add_filter( 'render_block_core/query', array( self::class, 'leave_out_block' ), 10, 2 );
		add_filter( 'render_block_context', array( self::class, 'ask_on_its_own' ), PHP_INT_MAX );
		add_action( 'wp', array( self::class, 'forget' ) );
		add_action( 'rest_api_init', array( self::class, 'separate_answers' ) );
		add_action( 'added_term_relationship', array( self::class, 'forget_queries' ), 10, 3 );
		add_action( 'deleted_term_relationships', array( self::class, 'forget_queries' ), 10, 3 );
	}

	/**
	 * Makes WordPress search for the items of a channel again after an item was put into one or taken out.
	 *
	 * It keeps the result of a query until a post changes, and only one with `tax_query` until a term does. The channels of a section are not there.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $post_id  ID of the item.
	 * @param mixed  $tt_ids   ID of the term in its taxonomy, or a list of them.
	 * @param string $taxonomy Taxonomy.
	 */
	public static function forget_queries( int $post_id, mixed $tt_ids, string $taxonomy ): void {
		if ( Channels::NAME === $taxonomy ) {
			wp_cache_set_posts_last_changed();
		}
	}

	/**
	 * Keeps what was shown apart for each answer of the REST API, and for each content in it. Each of them is a page of its own.
	 *
	 * @since 0.1.0
	 */
	public static function separate_answers(): void {
		add_filter( 'rest_request_before_callbacks', array( self::class, 'begin_answer' ), PHP_INT_MIN );
		add_filter( 'rest_request_after_callbacks', array( self::class, 'end_answer' ), PHP_INT_MAX );
		foreach ( get_post_types( array( 'show_in_rest' => true ) ) as $type ) {
			add_filter( "rest_prepare_$type", array( self::class, 'forget_after' ) );
		}
	}

	/**
	 * Begins an answer of the REST API with nothing shown.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $response Answer.
	 * @return mixed
	 */
	public static function begin_answer( mixed $response ): mixed {
		self::$outside[] = array( self::$shown, self::$count );
		self::forget();

		return $response;
	}

	/**
	 * Goes back to the page around an answer of the REST API.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $response Answer.
	 * @return mixed
	 */
	public static function end_answer( mixed $response ): mixed {
		list( self::$shown, self::$count ) = array_pop( self::$outside ) ?? array( array(), null );

		return $response;
	}

	/**
	 * Forgets what was shown after a content in an answer of the REST API.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $response Answer.
	 * @return mixed
	 */
	public static function forget_after( mixed $response ): mixed {
		self::forget();

		return $response;
	}

	/**
	 * Gives a list of a section a query of its own. With that of the page it would show all news under the heading of the section.
	 *
	 * The blocks in the list ask, with what it hands on to them. WordPress takes that from a list in another block before it asks a hook about the values of the list itself.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $context What a block gets from those around it.
	 * @return mixed
	 */
	public static function ask_on_its_own( mixed $context ): mixed {
		$query = is_array( $context ) ? $context['query'] ?? null : null;
		if ( is_array( $query ) && '' !== ( $query[ self::PARAMETER ] ?? '' ) && Post_Type::NAME === ( $query['postType'] ?? '' ) ) {
			$context['query'] = array( 'inherit' => false ) + $query;
		}

		return $context;
	}

	/**
	 * Lets the blocks that ask for the items of a list know the page on which they stand. WordPress tells it to every block that says it wants to know, and before WordPress 6.8 only few of these do.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $names Names of what a block gets from those around it.
	 * @return mixed
	 */
	public static function tell_page( mixed $names ): mixed {
		if ( ! is_array( $names ) || ! in_array( 'query', $names, true ) ) {
			return $names;
		}
		foreach ( array( 'postId', 'postType' ) as $name ) {
			if ( ! in_array( $name, $names, true ) ) {
				$names[] = $name;
			}
		}

		return $names;
	}

	/**
	 * Makes a block Query Loop that shows news and nothing else a list of `Lists`, limited to its section.
	 *
	 * The page numbers and the note that nothing was found ask on their own, with the same arguments.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $vars  Arguments of the query.
	 * @param mixed $block Block that asks: the list, the page numbers or the note that nothing was found.
	 * @return mixed
	 */
	public static function limit_block( mixed $vars, mixed $block ): mixed {
		$asked = $block instanceof WP_Block && is_array( $block->context['query'] ?? null ) ? $block->context['query'] : array();
		if ( ! is_array( $vars ) || Post_Type::NAME !== ( $asked['postType'] ?? '' ) ) {
			return $vars;
		}
		if ( ! Module::News->is_on() ) {
			// WordPress shows posts in place of a type it has no page for.
			return array( 'post__in' => array( 0 ) ) + $vars;
		}
		$vars['tax_query'] = self::without_nothing( is_array( $vars['tax_query'] ?? null ) ? $vars['tax_query'] : array() ); // phpcs:ignore WordPress.DB.SlowDBQuery -- It takes a condition away.
		$section           = $asked[ self::PARAMETER ] ?? '';
		if ( '' !== $section || '' === ( $vars['s'] ?? '' ) ) {
			$vars[ Lists::VARIABLE ] = true;
		}
		$name = $block instanceof WP_Block ? $block->name : '';
		if ( in_array( $name, array( 'core/post-template', 'core/query-no-results' ), true ) ) {
			// These two show no number, and to count all items takes longer than the list.
			$vars['no_found_rows'] = true;
		}
		if ( '' !== $section ) {
			$vars[ self::VARIABLE ] = $section;
		}
		if ( Section::Channel->value === $section ) {
			$vars[ self::CHANNELS ] = self::channels( $asked['channels'] ?? null );
		}
		if ( Section::Area->value === $section ) {
			$vars[ self::AREA ] = self::area_of( $block instanceof WP_Block ? $block->context['postId'] ?? 0 : 0 );
		}
		if ( Section::Urgent->value !== $section ) {
			$vars['post__not_in'] = array_values( array_unique( array( ...wp_parse_id_list( (array) ( $vars['post__not_in'] ?? array() ) ), ...self::shown() ) ) ); // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.PostNotIn_post__not_in -- The few items of an urgent list, measured in docs/data-model.md.
		} elseif ( 'core/post-template' === $name ) {
			$vars['intrapress_news_remember'] = true;
		}

		return $vars;
	}

	/**
	 * Takes the filter that finds nothing out of the conditions of a list. It is there for the time without the plugin.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $conditions Conditions as in `tax_query`. WordPress puts them one level deeper if the list has a filter for formats as well.
	 * @return array<mixed>
	 */
	private static function without_nothing( array $conditions ): array {
		$rest = array();
		foreach ( $conditions as $key => $condition ) {
			$is_group = is_array( $condition ) && ! isset( $condition['taxonomy'] );
			$kept     = $is_group ? self::without_nothing( $condition ) : $condition;
			// WordPress takes away the only term, since none has the ID 0. It takes an empty group for a condition that nothing fulfills as well, so one stays only if somebody else has put it there.
			$is_nothing = $is_group ? array() === $kept && array() !== $condition : is_array( $kept ) && self::NOTHING === $kept['taxonomy'] && 'IN' === self::operator( $kept ) && isset( $kept['terms'] ) && array() === array_filter( (array) $kept['terms'] );
			if ( ! $is_nothing ) {
				$rest[ $key ] = $kept;
			}
		}

		return $rest;
	}

	/**
	 * Returns how a condition of `tax_query` compares, as WordPress reads it.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed> $condition Condition.
	 * @return string In capital letters.
	 */
	private static function operator( array $condition ): string {
		$operator = $condition['operator'] ?? 'IN';

		return is_string( $operator ) ? strtoupper( $operator ) : '';
	}

	/**
	 * Returns the channels somebody asks for. A block names them as the parameter `channels` of the REST API does, so that the page and the preview in the editor show the same: as IDs, or as an object with `terms` and `include_children`.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $asked Attribute or parameter.
	 * @return array{terms: list<int>, include_children: bool} Without `include_children` those below them are not meant, as everywhere in the REST API.
	 */
	public static function channels( mixed $asked ): array {
		$asked = is_array( $asked ) ? $asked : array( 'terms' => $asked );
		$terms = wp_is_numeric_array( $asked ) ? $asked : $asked['terms'] ?? array();
		// The REST API takes a text with commas for a list.
		$terms = is_array( $terms ) || is_scalar( $terms ) ? wp_parse_list( is_array( $terms ) ? $terms : (string) $terms ) : array();

		return array(
			'terms'            => array_values( array_filter( array_map( static fn ( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $terms ) ) ),
			'include_children' => wp_validate_boolean( $asked['include_children'] ?? false ),
		);
	}

	/**
	 * Returns the area of a content, for the news of that area on its page.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $post_id ID of the content.
	 * @return string Key as in `Senders`. Empty if it has none, if it only happens to be the first of a list, and if the reader does not see it: the list would tell which area it has.
	 */
	private static function area_of( mixed $post_id ): string {
		$id   = is_numeric( $post_id ) ? Known_Ids::post( (int) $post_id ) : 0;
		$area = $id > 0 && ! self::is_leftover( $id ) ? Senders::of( $id ) : null;

		return $area instanceof Scope ? Senders::key( $area ) : '';
	}

	/**
	 * Tells whether a content is only the first or the last item of an archive or a search. Outside of its loop WordPress keeps one of them as the current post, and tells each block that it stands there.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return bool
	 */
	private static function is_leftover( int $post_id ): bool {
		$main = $GLOBALS['wp_query'] ?? null;
		$post = $GLOBALS['post'] ?? null;

		// An item of another loop is an object of its own, also if it is the same content.
		return $main instanceof WP_Query && ! $main->is_singular() && ! $main->in_the_loop && $post instanceof WP_Post && $post->ID === $post_id && in_array( $post, (array) $main->posts, true );
	}

	/**
	 * Returns the condition for the items of a section.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query  Query.
	 * @param string   $posts  Name of the table of posts in the statement.
	 * @param int[]    $urgent Items that are urgent now.
	 * @return string Prepared SQL, empty if the query names no section.
	 *
	 * @phpstan-param list<int> $urgent
	 */
	public static function where( WP_Query $query, string $posts, array $urgent ): string {
		$name = $query->get( self::VARIABLE );
		if ( '' === $name ) {
			return '';
		}
		$everybody = self::everybody();
		return match ( is_string( $name ) ? Section::tryFrom( $name ) : null ) {
			Section::Urgent       => array() === $urgent ? '1 = 0' : "$posts.ID IN ( " . DB::numbers( $urgent ) . ' ) AND ' . self::has_term( $posts, self::own() ),
			Section::Organization => self::has_term( $posts, $everybody ),
			Section::Own_Area     => self::has_term( $posts, array_values( array_diff( self::own(), $everybody ) ) ) . ' AND NOT ' . self::has_term( $posts, $everybody ),
			Section::Channel      => self::has_term( $posts, self::channel_terms( $query->get( self::CHANNELS ) ) ),
			Section::Area         => self::of_area( $posts, $query->get( self::AREA ) ),
			default               => '1 = 0',
		};
	}

	/**
	 * Returns the rule for the whole organization.
	 *
	 * @since 0.1.0
	 *
	 * @return list<int> ID of the term in its taxonomy. None if no content has the rule yet.
	 */
	private static function everybody(): array {
		$term = get_term_by( 'slug', Rule::organization()->key(), Audiences::TAXONOMY );

		return $term instanceof WP_Term ? array( $term->term_taxonomy_id ) : array();
	}

	/**
	 * Returns the condition for the items of an area.
	 *
	 * Most areas have few contents. Then the database should begin with them: 1 to 12 ms in place of 45 to 120, and up to 237 with MySQL. With the thousands of the whole organization MariaDB took up to 550 ms for that.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of posts in the statement.
	 * @param mixed  $key   Key as in `Senders`.
	 * @return string Prepared SQL in brackets. It finds nothing if there is no such area, or if nothing is written in its name yet.
	 */
	private static function of_area( string $posts, mixed $key ): string {
		// WordPress would find an area by other forms of its key as well.
		$term = is_string( $key ) && Senders::from_key( $key ) instanceof Scope ? get_term_by( 'slug', $key, Senders::TAXONOMY ) : null;

		return $term instanceof WP_Term ? One_Area::without_others( $posts, $term->term_taxonomy_id ) . ' AND ' . self::has_term( $posts, array( $term->term_taxonomy_id ), $term->count > self::FEW ) : '( 1 = 0 )';
	}

	/**
	 * Returns the rules that fit the reader because of where they work, with the one for the whole organization.
	 *
	 * @since 0.1.0
	 *
	 * @return list<int> None if the database does not answer. `Visibility` says so then.
	 */
	private static function own(): array {
		$terms = Contents::terms( get_current_user_id() );

		return $terms instanceof WP_Error ? array() : $terms;
	}

	/**
	 * Returns the condition for items with one of some terms.
	 *
	 * The second half finds nothing. Without an OR MariaDB would begin with the terms and read each of their items from the table, see docs/data-model.md.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts   Name of the table of posts in the statement.
	 * @param int[]  $terms   IDs of the terms in their taxonomy.
	 * @param bool   $is_many Whether they can have many items, so that the database must not begin with them.
	 * @return string Prepared SQL in brackets.
	 *
	 * @phpstan-param list<int> $terms
	 */
	private static function has_term( string $posts, array $terms, bool $is_many = true ): string {
		$wpdb = DB::wpdb();
		if ( array() === $terms ) {
			return '( 1 = 0 )';
		}
		$found = (string) $wpdb->prepare( '%i.ID IN ( SELECT object_id FROM %i WHERE term_taxonomy_id IN ', $posts, $wpdb->term_relationships ) . '( ' . DB::numbers( $terms ) . ' ) )';

		return "( $found" . ( $is_many ? (string) $wpdb->prepare( ' OR %i.ID IN ( SELECT ID FROM %i WHERE ID = 0 )', $posts, $wpdb->posts ) : '' ) . ' )';
	}

	/**
	 * Takes the channels of a section out of the conditions of WordPress, which joins the tables and groups the result: 780 ms for a channel with 10,000 items. `where()` asks for them in its own way.
	 *
	 * The REST API has them there as well, and a plugin names them there. Only the usual condition is taken: items in one of some channels, named by their IDs. Any other stays with WordPress, and the section finds nothing if it has no other channel.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 */
	public static function take_channels( WP_Query $query ): void {
		$conditions = $query->get( 'tax_query' );
		if ( Section::Channel->value !== $query->get( self::VARIABLE ) || ! is_array( $conditions ) ) {
			return;
		}
		$known                   = $query->get( self::CHANNELS );
		list( $rest, $channels ) = self::split_channels( $conditions, is_array( $known ) ? $known : null );
		if ( null !== $channels ) {
			$query->set( 'tax_query', $rest );
			$query->set( self::CHANNELS, $channels );
		}
	}

	/**
	 * Returns the conditions of a list without the one for its channels, and these. Another plugin can have put all conditions into a group, beside one of its own.
	 *
	 * @since 0.1.0
	 *
	 * @param array<mixed>      $conditions Conditions as in `tax_query`.
	 * @param array<mixed>|null $known      Channels of the section, or null to take the first ones. A condition for others is a filter beside them.
	 * @return array{array<mixed>, array<mixed>|null} Null if there is none, or only as one of several possibilities.
	 */
	private static function split_channels( array $conditions, ?array $known ): array {
		$groups   = array_filter( $conditions, 'is_array' );
		$relation = $conditions['relation'] ?? 'AND';
		if ( is_string( $relation ) && 'OR' === strtoupper( $relation ) && count( $groups ) > 1 ) {
			return array( $conditions, null );
		}
		foreach ( $groups as $key => $condition ) {
			if ( Channels::NAME === ( $condition['taxonomy'] ?? '' ) && 'IN' === self::operator( $condition ) && 'term_id' === ( $condition['field'] ?? 'term_id' ) ) {
				// Here WordPress means those below as well, unless somebody says otherwise, and takes any text for a yes.
				$channels = self::channels(
					array(
						'terms'            => (array) ( $condition['terms'] ?? array() ),
						'include_children' => (bool) ( $condition['include_children'] ?? true ),
					)
				);
				if ( null === $known || $known === $channels ) {
					unset( $conditions[ $key ] );
					return array( $conditions, $channels );
				}
			}
		}
		foreach ( $groups as $key => $group ) {
			list( $rest, $found ) = self::split_channels( $group, $known );
			if ( null !== $found ) {
				$conditions[ $key ] = $rest;
				// WordPress finds nothing for an empty group.
				return array( array() === $rest ? array_diff_key( $conditions, array( $key => 0 ) ) : $conditions, $found );
			}
		}

		return array( $conditions, null );
	}

	/**
	 * Returns the channels of a section, with those below them if they are meant.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $asked Channels as `channels()` returns them.
	 * @return list<int> IDs of the terms in their taxonomy. None while channels are off, and if there is no such channel.
	 */
	private static function channel_terms( mixed $asked ): array {
		$asked = self::channels( $asked );
		$ids   = $asked['terms'];
		if ( array() === $ids || ! Channels::is_on() ) {
			return array();
		}
		foreach ( $asked['include_children'] ? $ids : array() as $id ) {
			$below = get_term_children( $id, Channels::NAME );
			$ids   = array( ...$ids, ...( is_array( $below ) ? array_values( array_filter( $below, 'is_int' ) ) : array() ) );
		}
		$terms = get_terms(
			array(
				'taxonomy'   => Channels::NAME,
				'include'    => $ids,
				'hide_empty' => false,
				'fields'     => 'tt_ids',
			)
		);

		return is_array( $terms ) ? array_values( array_filter( array_map( static fn ( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $terms ) ) ) : array();
	}

	/**
	 * Remembers what a block with urgent news shows, so that the others on the page leave it out.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed    $posts Items; another plugin may have made something else of them.
	 * @param WP_Query $query Query.
	 * @return mixed
	 */
	public static function remember( mixed $posts, WP_Query $query ): mixed {
		if ( true === $query->get( 'intrapress_news_remember' ) && is_array( $posts ) ) {
			$ids = array_values( array_map( static fn ( WP_Post $post ): int => $post->ID, array_filter( $posts, static fn ( mixed $post ): bool => $post instanceof WP_Post ) ) );
			self::restore( array_values( array_unique( array( ...self::shown(), ...$ids ) ) ) );
			self::$count = count( $ids );
		}

		return $posts;
	}

	/**
	 * Leaves out a block with urgent news if there are none, and every block with news while the module is off, together with its heading.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $html  HTML of the block.
	 * @param mixed $block Block as it is parsed.
	 * @return mixed
	 */
	public static function leave_out_block( mixed $html, mixed $block ): mixed {
		$attributes = is_array( $block ) && is_array( $block['attrs'] ?? null ) ? $block['attrs'] : array();
		$asked      = is_array( $attributes['query'] ?? null ) ? $attributes['query'] : array();
		if ( Post_Type::NAME === ( $asked['postType'] ?? '' ) && ! Module::News->is_on() ) {
			return '';
		}
		if ( Section::Urgent->value !== ( $asked[ self::PARAMETER ] ?? '' ) ) {
			return $html;
		}
		$count       = self::$count;
		self::$count = null;

		return 0 === $count ? '' : $html;
	}

	/**
	 * Returns what blocks with urgent news have shown the reader on this page.
	 *
	 * @since 0.1.0
	 *
	 * @return list<int> IDs.
	 */
	public static function shown(): array {
		return self::$shown[ self::page() ] ?? array();
	}

	/**
	 * Sets what blocks with urgent news have shown the reader on this page.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs.
	 *
	 * @phpstan-param list<int> $ids
	 */
	public static function restore( array $ids ): void {
		self::$shown[ self::page() ] = $ids;
	}

	/**
	 * Returns the key of what was shown.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	private static function page(): string {
		return get_current_blog_id() . ':' . get_current_user_id();
	}

	/**
	 * Forgets what was shown. A process that makes several pages by itself has to call it before each of them.
	 *
	 * @since 0.1.0
	 */
	public static function forget(): void {
		self::$shown = array();
		self::$count = null;
	}
}
