<?php
/**
 * Pages an area can begin with.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Blocks\Markup;
use IntraPress\Blocks\Variations;
use IntraPress\News\Section;
use IntraPress\Permissions\Module;
use WP_Block_Patterns_Registry;
use WP_Post;
use WP_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Suggests info pages for each kind of area, as block patterns. So WordPress offers them for every new info page, and **Info Pages > Suggested Info Pages** makes several of them at once.
 *
 * Their texts are headings, and questions that only the editor shows (`placeholder`): whoever publishes a page without an answer publishes no text of ours.
 *
 * A theme or another plugin adds one by registering a pattern in one of the categories with the block type `core/post-content`, and an administrator by making a pattern in one of them.
 *
 * @since 0.1.0
 *
 * @phpstan-type Page array{title: string, pattern: string, description: string, blocks: list<mixed>}
 */
final class Suggestions {

	/**
	 * Name of the post meta with the key of the suggestion a page was made from. Whoever renames the page can still be told that there is one.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const MARK = '_intrapress_suggestion';

	/**
	 * Block type of a pattern for the whole text of a new page.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const BLOCK = 'core/post-content';

	/**
	 * Number of the list with news. Without one the editor adds one as soon as somebody opens the page, which then counts as changed. With a usual one it would share its page number with the next list somebody adds.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const LIST_ID = 2147483646;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'add' ) );
	}

	/**
	 * Registers the mark. It is only written by `Creation` and an import: whoever could change it could have a page taken for another one.
	 *
	 * @since 0.1.0
	 */
	public static function register_mark(): void {
		register_post_meta(
			Post_Type::NAME,
			self::MARK,
			array(
				'type'          => 'string',
				'description'   => __( 'Suggestion the page was made from', 'intrapress' ),
				'single'        => true,
				'show_in_rest'  => false,
				'auth_callback' => '__return_false',
			)
		);
	}

	/**
	 * Registers categories and patterns while the module is on.
	 *
	 * @since 0.1.0
	 */
	public static function add(): void {
		if ( ! Module::Info_Pages->is_on() ) {
			return;
		}
		foreach ( Page_Set::cases() as $set ) {
			register_block_pattern_category( $set->category(), array( 'label' => $set->label() ) );
			foreach ( self::pages( $set ) as $name => $page ) {
				register_block_pattern(
					$name,
					array(
						'title'       => $page['pattern'],
						'description' => $page['description'],
						'categories'  => array( $set->category() ),
						'blockTypes'  => array( self::BLOCK ),
						'postTypes'   => array( Post_Type::NAME ),
						'content'     => Markup::of( $page['blocks'] ),
					)
				);
			}
		}
	}

	/**
	 * Returns the suggestions for a kind of area: ours, those of themes and other plugins, and those that were made on this site.
	 *
	 * @since 0.1.0
	 *
	 * @param Page_Set $set Kind of area.
	 * @return list<Suggestion>
	 */
	public static function of( Page_Set $set ): array {
		$pages       = self::pages( $set );
		$suggestions = array();
		foreach ( WP_Block_Patterns_Registry::get_instance()->get_all_registered() as $pattern ) {
			$has  = static fn ( string $property, string $value ): bool => in_array( $value, (array) ( $pattern[ $property ] ?? array() ), true );
			$text = static fn ( string $property ): string => is_string( $pattern[ $property ] ?? null ) ? $pattern[ $property ] : '';
			if ( ! $has( 'categories', $set->category() ) || ! $has( 'blockTypes', self::BLOCK ) || ( isset( $pattern['postTypes'] ) && ! $has( 'postTypes', Post_Type::NAME ) ) ) {
				continue;
			}
			// WordPress does not offer the first kind either. A page without a title could not be told from others.
			if ( ! ( $pattern['inserter'] ?? true ) || '' === trim( $text( 'title' ) ) ) {
				continue;
			}
			// A pattern has a name that tells it from the others, such as "Overview of a Location".
			$suggestions[] = new Suggestion( $text( 'name' ), $pages[ $text( 'name' ) ]['title'] ?? $text( 'title' ), $text( 'description' ), $text( 'content' ) );
		}

		return array( ...$suggestions, ...self::own( $set ) );
	}

	/**
	 * Returns the suggestions that were made on this site, under **Appearance > Patterns**.
	 *
	 * An author may publish patterns as well and choose any category. Those of accounts that may edit only their own posts are left out, or each author could suggest pages to the whole organization.
	 *
	 * @since 0.1.0
	 *
	 * @param Page_Set $set Kind of area.
	 * @return list<Suggestion>
	 */
	private static function own( Page_Set $set ): array {
		$query = new WP_Query(
			array(
				'post_type'              => 'wp_block',
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => -1,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
				'tax_query'              => array( // phpcs:ignore WordPress.DB.SlowDBQuery -- The patterns of one category, for a form.
					array(
						'taxonomy' => 'wp_pattern_category',
						'field'    => 'slug',
						'terms'    => $set->category(),
					),
				),
			)
		);
		$own   = array();
		foreach ( (array) $query->posts as $post ) {
			if ( $post instanceof WP_Post && '' !== trim( $post->post_title ) && user_can( (int) $post->post_author, 'edit_others_posts' ) ) {
				$own[] = new Suggestion( "wp_block/$post->post_name", $post->post_title, $post->post_excerpt, $post->post_content );
			}
		}

		return $own;
	}

	/**
	 * Returns our own suggestions for a kind of area.
	 *
	 * @since 0.1.0
	 *
	 * @param Page_Set $set Kind of area.
	 * @return array<string, Page> Name of the pattern to the page.
	 */
	private static function pages( Page_Set $set ): array {
		return match ( $set ) {
			Page_Set::Organization => array(
				'intrapress/page-about-us'       => self::page(
					__( 'About Us', 'intrapress' ),
					__( 'What the organization does, how it began, and where it works.', 'intrapress' ),
					self::question( __( 'What does the organization do, and for whom?', 'intrapress' ) ),
					self::heading( __( 'Our History', 'intrapress' ) ),
					self::question( __( 'When did it begin, and what were the most important steps since then?', 'intrapress' ) ),
					self::heading( __( 'Where We Work', 'intrapress' ) ),
					self::question( __( 'Which locations are there, and what is done at each of them?', 'intrapress' ) )
				),
				'intrapress/page-rules'          => self::page(
					__( 'Rules', 'intrapress' ),
					__( 'Working time, sick leave, vacation, safety, and where the full text of the rules is.', 'intrapress' ),
					self::question( __( 'For whom do these rules apply, and since when?', 'intrapress' ) ),
					self::heading( __( 'Working Time and Breaks', 'intrapress' ) ),
					self::question( __( 'When does work begin and end, and how are breaks arranged?', 'intrapress' ) ),
					self::heading( __( 'Sick Leave and Vacation', 'intrapress' ) ),
					self::question( __( 'Whom does somebody tell that they are ill, and until when? How is vacation requested?', 'intrapress' ) ),
					self::heading( __( 'Safety and Data Protection', 'intrapress' ) ),
					self::question( __( 'What does everybody have to know, and whom do they ask?', 'intrapress' ) ),
					self::heading( __( 'Full Text', 'intrapress' ) ),
					self::question( __( 'Where can the rules be read in full?', 'intrapress' ) )
				),
				'intrapress/page-work-equipment' => self::page(
					__( 'Work Equipment', 'intrapress' ),
					__( 'What everybody gets, how to request more, and what to do if something is broken or lost.', 'intrapress' ),
					self::heading( __( 'What Everybody Gets', 'intrapress' ) ),
					self::question( __( 'Which equipment does everybody get, such as a computer, a phone or protective clothing?', 'intrapress' ) ),
					self::heading( __( 'Requesting Something', 'intrapress' ) ),
					self::question( __( 'How is it requested, who approves it, and how long does it take?', 'intrapress' ) ),
					self::heading( __( 'Broken or Lost', 'intrapress' ) ),
					self::question( __( 'Where is it reported, and what has to be done at once?', 'intrapress' ) )
				),
				'intrapress/page-first-steps'    => self::page(
					__( 'First Steps', 'intrapress' ),
					__( 'What new colleagues need before their first day, on it, and in the first weeks.', 'intrapress' ),
					self::heading( __( 'Before the First Day', 'intrapress' ) ),
					self::question( __( 'What do new colleagues have to send in or bring along?', 'intrapress' ) ),
					self::heading( __( 'The First Day', 'intrapress' ) ),
					self::question( __( 'Where do they report, at what time, and who meets them there?', 'intrapress' ) ),
					self::heading( __( 'The First Weeks', 'intrapress' ) ),
					self::question( __( 'Which training do they get, and whom do they ask if they do not know something?', 'intrapress' ) )
				),
			),
			Page_Set::Location     => array(
				'intrapress/page-location-overview' => array( 'pattern' => __( 'Overview of a Location', 'intrapress' ) ) + self::page(
					__( 'Overview', 'intrapress' ),
					__( 'What is done at the location, what visitors should know, and its news.', 'intrapress' ),
					self::question( __( 'What is done here, and who works here?', 'intrapress' ) ),
					self::heading( __( 'Good to Know', 'intrapress' ) ),
					self::question( __( 'What should somebody know before they come here for the first time?', 'intrapress' ) ),
					...self::news()
				),
				'intrapress/page-getting-here'      => self::page(
					__( 'Getting Here and Parking', 'intrapress' ),
					__( 'How to get here by public transport, by car, by bicycle or on foot, parking, and step-free access.', 'intrapress' ),
					self::heading( __( 'By Public Transport', 'intrapress' ) ),
					self::question( __( 'Which line and which stop, and how far is it from there?', 'intrapress' ) ),
					self::heading( __( 'By Car', 'intrapress' ) ),
					self::question( __( 'Which address is right for navigation, and which entrance?', 'intrapress' ) ),
					self::heading( __( 'Parking', 'intrapress' ) ),
					self::question( __( 'Where may staff and visitors park, and do they need a permit?', 'intrapress' ) ),
					self::heading( __( 'By Bicycle and on Foot', 'intrapress' ) ),
					self::question( __( 'Where can bicycles be parked, and which entrance is open?', 'intrapress' ) ),
					self::heading( __( 'Step-Free Access', 'intrapress' ) ),
					self::question( __( 'Which entrance, elevators and parking spaces can be used without steps?', 'intrapress' ) )
				),
				'intrapress/page-canteen'           => self::page(
					__( 'Canteen', 'intrapress' ),
					__( 'Where it is, when it is open, how to pay, and what there is for special diets.', 'intrapress' ),
					self::heading( __( 'Where and When', 'intrapress' ) ),
					self::question( __( 'Where is it, and at what times is there something to eat?', 'intrapress' ) ),
					self::heading( __( 'Paying', 'intrapress' ) ),
					self::question( __( 'How do staff and guests pay?', 'intrapress' ) ),
					self::heading( __( 'Diets and Allergies', 'intrapress' ) ),
					self::question( __( 'What is there without meat, and where are the ingredients listed?', 'intrapress' ) )
				),
				'intrapress/page-opening-hours'     => self::page(
					__( 'Opening Hours', 'intrapress' ),
					__( 'When the building and the reception are open, and what applies on public holidays.', 'intrapress' ),
					self::heading( __( 'Building', 'intrapress' ) ),
					self::question( __( 'On which days and at what times is the building open, and who can enter outside of them?', 'intrapress' ) ),
					self::heading( __( 'Reception', 'intrapress' ) ),
					self::question( __( 'When is somebody at the reception, and who receives visitors at other times?', 'intrapress' ) ),
					self::heading( __( 'Exceptions', 'intrapress' ) ),
					self::question( __( 'What applies on public holidays and while the organization is closed?', 'intrapress' ) )
				),
			),
			Page_Set::Department   => array(
				'intrapress/page-department-overview' => array( 'pattern' => __( 'Overview of a Department', 'intrapress' ) ) + self::page(
					__( 'Overview', 'intrapress' ),
					__( 'What the department does, when to turn to it, and its news.', 'intrapress' ),
					self::question( __( 'What does the department do, and for whom?', 'intrapress' ) ),
					self::heading( __( 'When to Turn to Us', 'intrapress' ) ),
					self::question( __( 'With which requests do others come here, and what should they have ready?', 'intrapress' ) ),
					...self::news()
				),
				'intrapress/page-tasks'               => self::page(
					__( 'Tasks', 'intrapress' ),
					__( 'What the department takes care of, and what others take care of.', 'intrapress' ),
					self::heading( __( 'What We Take Care Of', 'intrapress' ) ),
					self::item( __( 'Which task, and for whom?', 'intrapress' ) ),
					self::heading( __( 'What Others Take Care Of', 'intrapress' ) ),
					self::question( __( 'Which requests often arrive here by mistake, and who takes care of them?', 'intrapress' ) )
				),
				'intrapress/page-instructions'        => self::page(
					__( 'Instructions', 'intrapress' ),
					__( 'How something is done, step by step, and answers to common questions.', 'intrapress' ),
					self::question( __( 'What is this about, and what is needed for it?', 'intrapress' ) ),
					self::heading( __( 'Step by Step', 'intrapress' ) ),
					self::item( __( 'What has to be done first?', 'intrapress' ), true ),
					self::heading( __( 'Common Questions', 'intrapress' ) ),
					self::question( __( 'What do others often ask, and what is the answer?', 'intrapress' ) )
				),
			),
		};
	}

	/**
	 * Returns a page.
	 *
	 * @since 0.1.0
	 *
	 * @param string $title       Title of the page and of the pattern.
	 * @param string $description What it is about.
	 * @param array  ...$blocks   Blocks, as for `Markup`.
	 * @return array
	 *
	 * @phpstan-param array<mixed> ...$blocks
	 * @phpstan-return Page
	 */
	private static function page( string $title, string $description, array ...$blocks ): array {
		return array(
			'title'       => $title,
			'pattern'     => $title,
			'description' => $description,
			'blocks'      => array_values( $blocks ),
		);
	}

	/**
	 * Returns a heading.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text Text.
	 * @return array<mixed>
	 */
	private static function heading( string $text ): array {
		return array( 'core/heading', array( 'content' => $text ) );
	}

	/**
	 * Returns an empty paragraph with a question that only the editor shows.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text Question.
	 * @return array<mixed>
	 */
	private static function question( string $text ): array {
		return array( 'core/paragraph', array( 'placeholder' => $text ) );
	}

	/**
	 * Returns a list with one empty entry and a question that only the editor shows.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text       Question.
	 * @param bool   $is_ordered Whether the entries are numbered.
	 * @return array<mixed>
	 */
	private static function item( string $text, bool $is_ordered = false ): array {
		return array( 'core/list', $is_ordered ? array( 'ordered' => true ) : array(), array( array( 'core/list-item', array( 'placeholder' => $text ) ) ) );
	}

	/**
	 * Returns the list with the news of the area of the page, as a list of blocks.
	 *
	 * @since 0.1.0
	 *
	 * @return list<array<mixed>> None while there is no news.
	 */
	private static function news(): array {
		if ( ! Module::News->is_on() ) {
			return array();
		}
		$list    = Variations::block( Section::Area );
		$list[1] = array( 'queryId' => self::LIST_ID ) + $list[1];

		return array( $list );
	}
}
