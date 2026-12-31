<?php
/**
 * List of the pages an area can begin with.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Info_Pages\Creation;
use IntraPress\Info_Pages\Page_Set;
use IntraPress\Info_Pages\Places;
use IntraPress\Info_Pages\Suggestion;
use IntraPress\Info_Pages\Suggestions;
use IntraPress\Permissions\Scope;
use WP_List_Table;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Shows the suggestions for an area with a box in front of each, and which pages are there already.
 *
 * @since 0.1.0
 */
final class Suggestions_List_Table extends WP_List_Table {

	/**
	 * Pages that are there already, by the key of the suggestion.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, list<WP_Post>>
	 */
	private array $existing = array();

	/**
	 * Sets up the list.
	 *
	 * @since 0.1.0
	 *
	 * @param Scope    $area   Area.
	 * @param string   $name   Name of the fields.
	 * @param string[] $chosen Keys of the suggestions whose box has a mark.
	 */
	public function __construct( private Scope $area, private string $name, private array $chosen = array() ) {
		parent::__construct(
			array(
				'singular' => 'intrapress-suggestion',
				'plural'   => 'intrapress-suggestions',
			)
		);
	}

	/**
	 * Loads the rows.
	 *
	 * @since 0.1.0
	 */
	public function prepare_items(): void {
		$set            = Page_Set::of( $this->area );
		$suggestions    = null === $set ? array() : Suggestions::of( $set );
		$this->items    = $suggestions;
		$this->existing = Creation::existing( $this->area, $suggestions );
	}

	/**
	 * Returns the columns.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	public function get_columns(): array {
		return array(
			'cb'          => '<input type="checkbox" />',
			'title'       => __( 'Page', 'intrapress' ),
			'description' => __( 'Description', 'intrapress' ),
		);
	}

	/**
	 * Says that there is nothing to choose.
	 *
	 * @since 0.1.0
	 */
	public function no_items(): void {
		esc_html_e( 'No pages are suggested for this area.', 'intrapress' );
	}

	/**
	 * Shows nothing above and below the list: there are no actions, and all rows are on one page.
	 *
	 * @since 0.1.0
	 *
	 * @param string $which Not used.
	 */
	protected function display_tablenav( $which ): void {}

	/**
	 * Returns the box of a suggestion, with the pages this form knows of.
	 *
	 * @since 0.1.0
	 *
	 * @param Suggestion $item Suggestion.
	 * @return string
	 */
	protected function column_cb( $item ): string {
		$id    = $this->id( $item );
		$pages = $this->existing[ $item->key ] ?? array();
		$known = '';
		foreach ( $pages as $page ) {
			$known .= sprintf( '<input type="hidden" name="%1$s[known][]" value="%2$d %3$s" />', esc_attr( $this->name ), $page->ID, esc_attr( $item->key ) );
		}

		return sprintf(
			'<input type="checkbox" name="%1$s[chosen][]" id="%2$s" value="%3$s"%4$s%5$s />%6$s',
			esc_attr( $this->name ),
			esc_attr( $id ),
			esc_attr( $item->key ),
			checked( in_array( $item->key, $this->chosen, true ), true, false ),
			array() === $pages ? '' : sprintf( ' aria-describedby="%s-existing"', esc_attr( $id ) ),
			$known
		);
	}

	/**
	 * Returns the ID of the box of a suggestion. Its key can have characters that are not allowed there.
	 *
	 * @since 0.1.0
	 *
	 * @param Suggestion $item Suggestion.
	 * @return string
	 */
	private function id( Suggestion $item ): string {
		return $this->name . '-' . md5( $item->key );
	}

	/**
	 * Returns the title, which is the label of the box as well, and the pages that are there already.
	 *
	 * They stand here since a narrow screen shows no other column at first, and somebody could choose without having seen them.
	 *
	 * @since 0.1.0
	 *
	 * @param Suggestion $item Suggestion.
	 * @return string
	 */
	protected function column_title( $item ): string {
		$id    = $this->id( $item );
		$title = sprintf( '<strong><label for="%1$s">%2$s</label></strong>', esc_attr( $id ), esc_html( $item->title ) );
		$pages = array_map( array( self::class, 'page' ), $this->existing[ $item->key ] ?? array() );
		if ( array() === $pages ) {
			return $title;
		}

		/* translators: %s: titles of pages, such as "Overview (Draft)". */
		return $title . sprintf( '<p id="%1$s-existing">%2$s</p>', esc_attr( $id ), sprintf( esc_html__( 'Already there: %s', 'intrapress' ), implode( esc_html( wp_get_list_item_separator() ), $pages ) ) );
	}

	/**
	 * Returns the title of a page, with a link for whoever may edit or read it.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $page Page.
	 * @return string
	 */
	private static function page( WP_Post $page ): string {
		$title   = Places::title_with_state( $page );
		$address = get_edit_post_link( $page->ID, 'raw' ) ?? ( 'publish' === $page->post_status ? get_permalink( $page ) : null );

		return is_string( $address ) ? sprintf( '<a href="%1$s">%2$s</a>', esc_url( $address ), $title ) : $title;
	}

	/**
	 * Returns the description.
	 *
	 * @since 0.1.0
	 *
	 * @param Suggestion $item Suggestion.
	 * @return string
	 */
	protected function column_description( $item ): string {
		return '' === $item->description ? '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html__( 'None', 'intrapress' ) . '</span>' : esc_html( $item->description );
	}
}
