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
use IntraPress\Database\DB;
use IntraPress\Permissions\Module;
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
	 * Items that a block with urgent news has shown on this page.
	 *
	 * @since 0.1.0
	 *
	 * @var list<int>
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
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'query_loop_block_query_vars', array( self::class, 'limit_block' ), 10, 2 );
		add_filter( 'the_posts', array( self::class, 'remember' ), 10, 2 );
		add_filter( 'render_block_core/query', array( self::class, 'leave_out_block' ), 10, 2 );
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
		$section = $asked[ self::PARAMETER ] ?? '';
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
			$vars['tax_query'] = array( self::channels( $asked['channels'] ?? null ) ); // phpcs:ignore WordPress.DB.SlowDBQuery -- Measured, see docs/data-model.md.
		}
		if ( Section::Urgent->value !== $section ) {
			$vars['post__not_in'] = array_values( array_unique( array( ...array_filter( (array) ( $vars['post__not_in'] ?? array() ), 'is_int' ), ...self::$shown ) ) );
		} elseif ( 'core/post-template' === $name ) {
			$vars['intrapress_news_remember'] = true;
		}

		return $vars;
	}

	/**
	 * Returns the condition for the channels of a block. It has the form of the parameter `channels` of the REST API, since the editor hands it on.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $asked Attribute.
	 * @return array<string, mixed>
	 */
	private static function channels( mixed $asked ): array {
		$terms = is_array( $asked ) && is_array( $asked['terms'] ?? null ) ? $asked['terms'] : array();

		return array(
			'taxonomy'         => Channels::NAME,
			'terms'            => array_values( array_filter( array_map( static fn ( mixed $id ): int => is_numeric( $id ) ? (int) $id : 0, $terms ) ) ),
			'include_children' => true,
		);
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
		$of_all    = self::meant_for( $posts, $everybody );

		return match ( is_string( $name ) ? Section::tryFrom( $name ) : null ) {
			Section::Urgent       => array() === $urgent ? '1 = 0' : "$posts.ID IN ( " . DB::numbers( $urgent ) . ' )',
			Section::Organization => $of_all,
			Section::Own_Area     => self::meant_for( $posts, array_values( array_diff( self::own(), $everybody ) ) ) . " AND NOT ( $of_all )",
			Section::Channel      => Channels::is_on() && self::has_channel( $query ) ? '1 = 1' : '1 = 0',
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
	 * Returns the rules that fit the reader because of where they work.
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
	 * Returns the condition for items with one of some rules.
	 *
	 * @since 0.1.0
	 *
	 * @param string $posts Name of the table of posts in the statement.
	 * @param int[]  $rules IDs of the terms in their taxonomy.
	 * @return string Prepared SQL.
	 *
	 * @phpstan-param list<int> $rules
	 */
	private static function meant_for( string $posts, array $rules ): string {
		$wpdb = DB::wpdb();

		return array() === $rules ? '1 = 0' : (string) $wpdb->prepare( '%i.ID IN ( SELECT object_id FROM %i WHERE term_taxonomy_id IN ', $posts, $wpdb->term_relationships ) . '( ' . DB::numbers( $rules ) . ' ) )';
	}

	/**
	 * Tells whether a query names a channel. WordPress makes the condition of it, and finds nothing if there is no such channel.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Query $query Query.
	 * @return bool
	 */
	private static function has_channel( WP_Query $query ): bool {
		$conditions = $query->get( 'tax_query' );

		return is_array( $conditions ) && array() !== array_filter( $conditions, static fn ( mixed $condition ): bool => is_array( $condition ) && Channels::NAME === ( $condition['taxonomy'] ?? '' ) && 'NOT IN' !== ( $condition['operator'] ?? '' ) && ! empty( $condition['terms'] ) );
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
			$ids         = array_values( array_map( static fn ( WP_Post $post ): int => $post->ID, array_filter( $posts, static fn ( mixed $post ): bool => $post instanceof WP_Post ) ) );
			self::$shown = array_values( array_unique( array( ...self::$shown, ...$ids ) ) );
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
	 * Forgets what was shown, for a test or a process that makes more than one page.
	 *
	 * @since 0.1.0
	 */
	public static function forget(): void {
		self::$shown = array();
		self::$count = null;
	}
}
