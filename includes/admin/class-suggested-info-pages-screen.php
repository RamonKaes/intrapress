<?php
/**
 * Screen that makes the first pages of an area.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Days;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Capabilities;
use IntraPress\Info_Pages\Creation;
use IntraPress\Info_Pages\Details;
use IntraPress\Info_Pages\New_Page;
use IntraPress\Info_Pages\Places;
use IntraPress\Info_Pages\Post_Type;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Error;
use WP_Post;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Shows **Info Pages > Suggested Info Pages**: a choice of the area, the pages it can begin with, and a button that makes drafts of those that are marked.
 *
 * The choice of the area is part of the address, so a department and a location can link to it. It works without a script.
 *
 * @since 0.1.0
 */
final class Suggested_Info_Pages_Screen {

	/**
	 * Name of the page in the address.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const PAGE = 'intrapress-suggested-info-pages';

	/**
	 * Name of the fields.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const NAME = 'intrapress_suggested_info_pages';

	/**
	 * Parameters that say what came of it.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private const RESULTS = array( 'created', 'skipped' );

	/**
	 * What can be chosen as area, or why it is not known.
	 *
	 * @since 0.1.0
	 *
	 * @var Sender_Choices|WP_Error|null
	 */
	private static Sender_Choices|WP_Error|null $choices = null;

	/**
	 * Chosen area, or null for none.
	 *
	 * @since 0.1.0
	 *
	 * @var Scope|null
	 */
	private static ?Scope $area = null;

	/**
	 * Suggestions for the area, or null if whoever is logged in cannot make pages of it.
	 *
	 * @since 0.1.0
	 *
	 * @var Suggestions_List_Table|null
	 */
	private static ?Suggestions_List_Table $table = null;

	/**
	 * What went wrong.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private static string $error = '';

	/**
	 * IDs of the pages that were made, and of those that are there by now, so that no second one was made.
	 *
	 * @since 0.1.0
	 *
	 * @var array{created: list<int>, skipped: list<int>}
	 */
	private static array $result = array(
		'created' => array(),
		'skipped' => array(),
	);

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'admin_menu', array( self::class, 'add_page' ) );
		add_filter( 'removable_query_args', array( self::class, 'add_removable' ) );
	}

	/**
	 * Returns an address of the screen.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope|null            $area   Area, or null for the choice.
	 * @param array<string, string> $result IDs of pages by `RESULTS`, separated by commas.
	 * @return string
	 */
	public static function url( ?Scope $area = null, array $result = array() ): string {
		return add_query_arg(
			array(
				'post_type' => Post_Type::NAME,
				'page'      => self::PAGE,
			) + ( null === $area ? array() : array( 'area' => Senders::key( $area ) ) ) + $result,
			admin_url( 'edit.php' )
		);
	}

	/**
	 * Returns the link for the row of a department or location in its list.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope  $area Area, which is active.
	 * @param string $name Its name.
	 * @return string Empty for whoever cannot make pages of it.
	 */
	public static function link( Scope $area, string $name ): string {
		if ( ! Creation::may( $area ) ) {
			return '';
		}

		return sprintf(
			'<a href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( self::url( $area ) ),
			/* translators: %s: name of a department or location. */
			esc_attr( sprintf( __( 'Suggested info pages for “%s”', 'intrapress' ), $name ) ),
			esc_html__( 'Suggested Info Pages', 'intrapress' )
		);
	}

	/**
	 * Lets WordPress take the result out of the address, so that it is not said again when the page is loaded once more.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $names Names of parameters; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function add_removable( mixed $names ): mixed {
		return is_array( $names ) && self::PAGE === self::asked( 'page' ) ? array( ...$names, ...self::RESULTS ) : $names;
	}

	/**
	 * Adds the page to the menu. While the module is off, nobody has the right.
	 *
	 * @since 0.1.0
	 */
	public static function add_page(): void {
		$title = __( 'Suggested Info Pages', 'intrapress' );
		$hook  = add_submenu_page( 'edit.php?post_type=' . Post_Type::NAME, $title, $title, Capabilities::PUBLISH_SOME_INFO_PAGES, self::PAGE, array( self::class, 'render' ) );
		if ( false !== $hook ) {
			add_action( "load-$hook", array( self::class, 'load' ) );
		}
	}

	/**
	 * Returns a text from the address.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the parameter.
	 * @return string
	 */
	private static function asked( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- It only says what is shown, and is cleaned in the next step.
		$value = $_GET[ $name ] ?? '';

		return is_string( $value ) ? sanitize_text_field( wp_unslash( $value ) ) : '';
	}

	/**
	 * Makes the pages that were chosen or loads the list, before anything is sent.
	 *
	 * @since 0.1.0
	 */
	public static function load(): void {
		self::$choices = Sender_Choices::of( get_current_user_id(), Module::Info_Pages );
		self::$table   = null;
		self::$error   = '';
		self::$result  = array(
			'created' => array_values( wp_parse_id_list( self::asked( 'created' ) ) ),
			'skipped' => array_values( wp_parse_id_list( self::asked( 'skipped' ) ) ),
		);

		$screen = get_current_screen();
		if ( null !== $screen ) {
			self::add_help( $screen );
		}
		$key  = self::asked( 'area' );
		$only = self::$choices instanceof Sender_Choices ? self::$choices->only : '';
		$area = Sender_Choices::chosen( '' === $key ? $only : $key, self::asked( 'place' ) );

		self::$area = $area;
		if ( null === $area ) {
			self::$error = '' === $key ? '' : __( 'You are not allowed to create info pages for this area.', 'intrapress' );
			return;
		}
		$refusal = Creation::refusal( $area );
		if ( null !== $refusal ) {
			// The first list has a department also for whoever may write for it at some locations only.
			$is_at_some  = self::$choices instanceof Sender_Choices && Scope_Type::Department === $area->type && null !== self::$choices->values( $area ) && array() !== self::$choices->places && ! Capabilities::may_write_as( Module::Info_Pages )( $area, array() );
			self::$error = $is_at_some ? __( 'Choose a location of the department as well. You are not allowed to create info pages for all of them.', 'intrapress' ) : $refusal->get_error_message();
			return;
		}
		$chosen      = self::create( $area );
		self::$table = new Suggestions_List_Table( $area, self::NAME, $chosen );
		self::$table->prepare_items();
	}

	/**
	 * Makes the pages if the form was sent. If nothing went wrong, it goes to the address of the list, so that nobody sends the form again when they load it once more.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area Area.
	 * @return array<string, list<int>> IDs of the pages the form knew of for each suggestion that was chosen.
	 */
	private static function create( Scope $area ): array {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Checked in the next step.
		if ( ! isset( $_POST[ self::NAME ] ) ) {
			return array();
		}
		check_admin_referer( self::nonce( $area ) );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- What it names is only compared with what there is.
		$sent   = wp_unslash( $_POST[ self::NAME ] );
		$texts  = static fn ( string $name ): array => is_array( $sent ) && is_array( $sent[ $name ] ?? null ) ? array_values( array_filter( $sent[ $name ], 'is_string' ) ) : array();
		$chosen = $texts( 'chosen' );
		if ( array() === $chosen ) {
			self::$error = __( 'Select at least one page.', 'intrapress' );

			return array();
		}
		$known = array();
		foreach ( $texts( 'known' ) as $value ) {
			$parts = explode( ' ', $value, 2 );
			// A key can have spaces, an ID cannot.
			$known[ $parts[1] ?? '' ][] = (int) $parts[0];
		}
		$creation     = Creation::run( $area, $chosen, $known );
		self::$result = array(
			'created' => $creation->created,
			'skipped' => $creation->skipped,
		);
		if ( null === $creation->error ) {
			wp_safe_redirect( self::url( $area, array_filter( array_map( static fn ( array $ids ): string => implode( ',', $ids ), self::$result ) ) ) );
			exit;
		}
		self::$error = $creation->error->get_error_message();

		return array_replace( array_fill_keys( $chosen, array() ), array_intersect_key( $known, array_flip( $chosen ) ) );
	}

	/**
	 * Returns the name of the nonce for an area.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope $area Area.
	 * @return string
	 */
	private static function nonce( Scope $area ): string {
		return self::PAGE . '-' . Senders::key( $area );
	}

	/**
	 * Shows the screen.
	 *
	 * @since 0.1.0
	 */
	public static function render(): void {
		echo '<div class="wrap"><h1>' . esc_html( get_admin_page_title() ) . '</h1>';
		self::show_result();
		$choices = self::$choices;
		if ( $choices instanceof WP_Error ) {
			wp_admin_notice( esc_html( $choices->get_error_message() ), array( 'type' => 'error' ) );
		} elseif ( null !== $choices ) {
			echo '<p>' . esc_html__( 'Choose an area, select the pages it needs, and create them as drafts. Each page contains headings and questions for you to answer.', 'intrapress' ) . '</p>';
			self::show_areas( $choices );
			self::show_suggestions();
		}
		echo '</div>';
	}

	/**
	 * Says what came of it. The IDs come from the address, so only pages count that whoever is logged in sees, of an area they may make pages for.
	 *
	 * @since 0.1.0
	 */
	private static function show_result(): void {
		$pages = null === self::$area || null === self::$table || array() === array_filter( self::$result ) ? array() : array_column( Places::pages( self::$area ), null, 'ID' );
		$links = array_map(
			static fn ( array $ids ): array => array_map(
				static fn ( WP_Post $page ): string => Suggestions_List_Table::page( $page, Places::title( $page ) ),
				array_values( array_intersect_key( $pages, array_flip( $ids ) ) )
			),
			self::$result
		);
		$texts = array(
			/* translators: 1: number of pages, 2: area, such as "Sales", 3: titles of the pages, such as "Overview, Tasks". */
			'success' => self::sentence( _n( '%1$s draft created for “%2$s”: %3$s. Answer the questions in it, and publish it.', '%1$s drafts created for “%2$s”: %3$s. Answer the questions in them, and publish them.', count( $links['created'] ), 'intrapress' ), $links['created'] ),
			/* translators: 1: number of pages, 2: area, such as "Sales", 3: titles of the pages, such as "Overview, Tasks". */
			'warning' => self::sentence( _n( '%1$s page was not created for “%2$s”, because it already exists: %3$s. Select it again if you want another one.', '%1$s pages were not created for “%2$s”, because they already exist: %3$s. Select them again if you want another one of each.', count( $links['skipped'] ), 'intrapress' ), $links['skipped'] ),
			'error'   => esc_html( self::$error ),
		);
		foreach ( array_filter( $texts ) as $type => $html ) {
			wp_admin_notice(
				$html,
				array(
					'type'        => $type,
					'dismissible' => 'error' !== $type,
				)
			);
		}
	}

	/**
	 * Returns a sentence with a number of pages, their area and links to them.
	 *
	 * @since 0.1.0
	 *
	 * @param string   $text  Sentence, with places for the number, the area and the links.
	 * @param string[] $links Links, as HTML.
	 * @return string HTML. Empty without a page.
	 */
	private static function sentence( string $text, array $links ): string {
		return null === self::$area || array() === $links ? '' : sprintf( esc_html( $text ), esc_html( number_format_i18n( count( $links ) ) ), esc_html( Senders::name( self::$area ) ), implode( esc_html( wp_get_list_item_separator() ), $links ) );
	}

	/**
	 * Shows the choice of the area.
	 *
	 * @since 0.1.0
	 *
	 * @param Sender_Choices $choices What can be chosen.
	 */
	private static function show_areas( Sender_Choices $choices ): void {
		$values = ( null === self::$area ? null : $choices->values( self::$area ) ) ?? array( '', '' );
		echo '<form method="get" action="' . esc_url( admin_url( 'edit.php' ) ) . '"><input type="hidden" name="post_type" value="' . esc_attr( Post_Type::NAME ) . '" /><input type="hidden" name="page" value="' . esc_attr( self::PAGE ) . '" />';
		echo '<table class="form-table" role="presentation">';
		self::show_list( 'area', __( 'Area', 'intrapress' ), Choices::option( '', __( '— Select —', 'intrapress' ), $values[0] ) . $choices->areas( $values[0] ) );
		if ( array() !== $choices->departments && array() !== $choices->places ) {
			$help = array() === $choices->whole && array() === $choices->locations ? '' : __( 'It counts for a department only.', 'intrapress' );
			self::show_list( 'place', __( 'Location of the department', 'intrapress' ), $choices->places( $values[1] ), $help );
		}
		echo '</table>';
		submit_button( __( 'Show Suggestions', 'intrapress' ), 'secondary', '', true, array( 'id' => self::NAME . '-show' ) );
		echo '</form>';
	}

	/**
	 * Shows a row with a list.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name    Name of the field.
	 * @param string $label   Label.
	 * @param string $options Options, escaped.
	 * @param string $help    What has to be known about it, or empty.
	 */
	private static function show_list( string $name, string $label, string $options, string $help = '' ): void {
		$id = self::NAME . "-$name";
		printf( '<tr><th scope="row"><label for="%1$s">%2$s</label></th><td>', esc_attr( $id ), esc_html( $label ) );
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- `Choices::option()` escapes the options.
		printf( '<select name="%1$s" id="%2$s"%3$s>%4$s</select>', esc_attr( $name ), esc_attr( $id ), '' === $help ? '' : sprintf( ' aria-describedby="%s-help"', esc_attr( $id ) ), $options );
		if ( '' !== $help ) {
			printf( '<p class="description" id="%1$s-help">%2$s</p>', esc_attr( $id ), esc_html( $help ) );
		}
		echo '</td></tr>';
	}

	/**
	 * Shows the pages an area can begin with, and what each gets.
	 *
	 * @since 0.1.0
	 */
	private static function show_suggestions(): void {
		if ( null === self::$area || null === self::$table ) {
			return;
		}
		/* translators: %s: name of an area, such as "Sales, Hamburg". */
		echo '<h2>' . esc_html( sprintf( __( 'Suggestions for “%s”', 'intrapress' ), Senders::name( self::$area ) ) ) . '</h2>';
		$rules = New_Page::audience( self::$area, 0 );
		$names = is_array( $rules ) ? array_map( static fn ( Rule $rule ): string => $rule->label(), $rules ) : array();
		$given = Details::of( 0 )->filled();
		/* translators: 1: audience, such as "Sales with sub-departments", 2: date. */
		$text = 0 === $given->responsible ? __( 'Each page gets the audience “%1$s” and the review date %2$s. It has no responsible person, since you do not belong to this site. You can change all of this before you publish.', 'intrapress' ) : __( 'Each page gets the audience “%1$s”, you as the responsible person, and the review date %2$s. You can change all of this before you publish.', 'intrapress' );
		echo '<p>' . esc_html__( 'Each page you select is created as a draft at the top level of this area. Until you publish it, only you and others who may edit pages of this area see it.', 'intrapress' ) . '</p>';
		echo '<p>' . esc_html( sprintf( $text, array() === $names ? __( 'Nobody', 'intrapress' ) : implode( wp_get_list_item_separator(), $names ), Days::text( $given->review_date ) ) ) . '</p>';
		echo '<form method="post" action="' . esc_url( self::url( self::$area ) ) . '">';
		wp_nonce_field( self::nonce( self::$area ) );
		// It is there also if nothing is selected.
		echo '<input type="hidden" name="' . esc_attr( self::NAME ) . '[sent]" value="1" />';
		self::$table->display();
		if ( self::$table->has_items() ) {
			submit_button( __( 'Create Drafts', 'intrapress' ) );
		}
		echo '</form>';
	}

	/**
	 * Adds the help.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Screen $screen Screen.
	 */
	private static function add_help( WP_Screen $screen ): void {
		$screen->add_help_tab(
			array(
				'id'      => 'overview',
				'title'   => __( 'Overview', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Here you create the first pages of an area. Choose the area, select the pages you need, and create them. Only you and those who may edit pages of this area see the drafts.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'The questions are placeholders for your answers. Readers do not see them, even if you publish a page without answering them.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'All pages are created at the top level of the area. You can put one below another one when you edit it.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'existing',
				'title'   => __( 'Already There', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Below each suggestion are the pages of the area that were created from it or have the same title, if you may see them. You can still create another one.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'own',
				'title'   => __( 'Own Suggestions', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Create a pattern under Appearance > Patterns and give it one of the categories “Info Pages of the Organization”, “Info Pages of a Location” or “Info Pages of a Department”. Its name becomes the title of the page.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Only patterns of accounts that may edit the posts of others are suggested. A page gets a copy of the text, so later changes of the pattern do not change the page.', 'intrapress' ) . '</p>',
			)
		);
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'For more information:', 'intrapress' ) . '</strong></p>'
			. '<p><a href="' . esc_url( 'https://github.com/RamonKaes/intrapress/blob/main/docs/info-pages.md' ) . '">' . esc_html__( 'Documentation on info pages', 'intrapress' ) . '</a></p>'
		);
		$screen->set_screen_reader_content( array( 'heading_list' => __( 'Suggested info pages list', 'intrapress' ) ) );
	}
}
