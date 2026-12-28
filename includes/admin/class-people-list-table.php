<?php
/**
 * What the lists about people have in common.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Organization\Departments;
use IntraPress\Permissions\Access;
use IntraPress\Permissions\Module;
use IntraPress\Permissions\Right;
use IntraPress\Permissions\Scope;
use IntraPress\Permissions\Scope_Type;
use WP_Error;
use WP_List_Table;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Shows who has something and from when to when, as WordPress shows posts: views by status, filters, search and links in each row.
 *
 * @since 0.1.0
 */
abstract class People_List_Table extends WP_List_Table {

	/**
	 * What the address asks for, by parameter. Null or an empty text for all.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, int|string|null>
	 */
	private array $asked = array();

	/**
	 * Reason why there is no list, or an empty text.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private string $error = '';

	/**
	 * Number of rows by status.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, int>
	 */
	private array $counts = array();

	/**
	 * Areas the list has.
	 *
	 * @since 0.1.0
	 *
	 * @var list<Scope>|WP_Error
	 */
	protected array|WP_Error $areas = array();

	/**
	 * What the filters offer.
	 *
	 * @since 0.1.0
	 *
	 * @var Own_Areas|WP_Error|null
	 */
	private Own_Areas|WP_Error|null $choice = null;

	/**
	 * Limits the list to the areas in which the user may read something. It has each of them completely and nothing else.
	 *
	 * @since 0.1.0
	 *
	 * @param Module $module Module of what the list has.
	 */
	protected function limit_to_areas( Module $module ): void {
		$this->areas  = Access::areas( get_current_user_id(), $module, Right::Read );
		$this->choice = $this->areas instanceof WP_Error ? $this->areas : Own_Areas::of( $this->areas );
	}

	/**
	 * Returns the areas of the list if it does not have everything outside of the protected areas.
	 *
	 * @since 0.1.0
	 *
	 * @return list<Scope>
	 */
	protected function limited_to(): array {
		return $this->areas instanceof WP_Error || $this->has_everybody() ? array() : $this->areas;
	}

	/**
	 * Returns what the filters offer.
	 *
	 * @since 0.1.0
	 *
	 * @return Own_Areas|null Null if it could not be read.
	 */
	protected function own_areas(): ?Own_Areas {
		return $this->choice instanceof Own_Areas ? $this->choice : null;
	}

	/**
	 * Returns an address of the screen.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, int|string> $parameters Parameters.
	 * @return string
	 */
	abstract protected function address( array $parameters ): string;

	/**
	 * Returns the statuses above the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string> Key to name.
	 */
	abstract protected function statuses(): array;

	/**
	 * Returns the filters above the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, array{string, string}> Name of the parameter to its label and the options, escaped.
	 */
	abstract protected function filters(): array;

	/**
	 * Says of whom the list is if it is about one person.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the person.
	 * @return string
	 */
	abstract protected function of_person( string $name ): string;

	/**
	 * Returns the text of the link that ends all filters.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	abstract protected function show_all_text(): string;

	/**
	 * Reads what the address asks for: a search, a person, a status and further IDs.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, int> $ids Further parameters with the smallest ID.
	 */
	protected function ask( array $ids ): void {
		$status      = self::parameter( 'status' );
		$this->asked = array( 's' => trim( self::parameter( 's' ) ) );
		foreach ( array( 'user' => 1 ) + $ids as $name => $min ) {
			$this->asked[ $name ] = self::id( $name, $min );
		}
		$this->asked['status'] = isset( $this->statuses()[ $status ] ) ? $status : null;
	}

	/**
	 * Notes a further text the address asks for.
	 *
	 * @since 0.1.0
	 *
	 * @param string   $name    Name of the parameter.
	 * @param string[] $allowed What it can be.
	 */
	protected function ask_for_text( string $name, array $allowed ): void {
		$value                = self::parameter( $name );
		$this->asked[ $name ] = in_array( $value, $allowed, true ) ? $value : null;
	}

	/**
	 * Returns an ID the address asks for.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the parameter.
	 * @return int|null
	 */
	protected function asked_id( string $name ): ?int {
		$value = $this->asked[ $name ] ?? null;

		return is_int( $value ) ? $value : null;
	}

	/**
	 * Returns a text the address asks for.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the parameter.
	 * @return string Empty for none.
	 */
	protected function asked_text( string $name ): string {
		$value = $this->asked[ $name ] ?? null;

		return is_string( $value ) ? $value : '';
	}

	/**
	 * Returns what limits the list to people and places, for a query.
	 *
	 * @since 0.1.0
	 *
	 * @return array{search: string, user?: int, departments?: list<int>, location?: int}
	 */
	protected function limits(): array {
		$limits = array( 'search' => $this->asked_text( 's' ) );
		foreach ( array( 'user', 'location' ) as $name ) {
			$id = $this->asked_id( $name );
			if ( null !== $id ) {
				$limits[ $name ] = $id;
			}
		}
		$department_id = $this->asked_id( 'department' );
		if ( null !== $department_id ) {
			// As the list of posts does for a category.
			$below                 = 0 === $department_id ? array() : get_term_children( $department_id, Departments::NAME );
			$limits['departments'] = array( $department_id, ...array_values( array_filter( is_array( $below ) ? $below : array(), 'is_int' ) ) );
		}

		return $limits;
	}

	/**
	 * Returns how the list is sorted.
	 *
	 * @since 0.1.0
	 *
	 * @return array{string, bool} `person` or `first_day`, and whether the first in the order come first.
	 */
	protected static function sorting(): array {
		return array( 'first_day' === self::parameter( 'orderby' ) ? 'first_day' : 'person', 'desc' !== self::parameter( 'order' ) );
	}

	/**
	 * Takes the rows, or notes why there are none.
	 *
	 * @since 0.1.0
	 *
	 * @template T
	 *
	 * @param array|WP_Error $found Rows.
	 * @return array The rows.
	 *
	 * @phpstan-param list<T>|WP_Error $found
	 * @phpstan-return list<T>
	 */
	protected function take( array|WP_Error $found ): array {
		if ( $found instanceof WP_Error ) {
			$this->fail( $found );

			return array();
		}
		$this->items = $found;

		return $found;
	}

	/**
	 * Notes why there is no list.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Error $error Reason.
	 */
	protected function fail( WP_Error $error ): void {
		$this->error = $error->get_error_message();
		$this->items = array();
	}

	/**
	 * Notes the numbers of a page of the list.
	 *
	 * @since 0.1.0
	 *
	 * @param int                         $total    Number of all rows.
	 * @param int                         $per_page Rows per page.
	 * @param array<string, int>|WP_Error $counts   Numbers by status.
	 */
	protected function take_numbers( int $total, int $per_page, array|WP_Error $counts ): void {
		$this->counts = $counts instanceof WP_Error ? array() : $counts;
		$this->set_pagination_args(
			array(
				'total_items' => $total,
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Reads a parameter of the address.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @return string Empty if it is missing or no text.
	 */
	protected static function parameter( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; sanitized below.
		$value = wp_unslash( $_GET[ $name ] ?? '' );

		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}

	/**
	 * Reads an ID of the address.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @param int    $min  Smallest ID.
	 * @return int|null
	 */
	private static function id( string $name, int $min = 0 ): ?int {
		$id = filter_var( self::parameter( $name ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => $min ) ) );

		return false === $id ? null : $id;
	}

	/**
	 * Returns the reason why there is no list.
	 *
	 * @since 0.1.0
	 *
	 * @return string Empty if there is one.
	 */
	public function error(): string {
		return $this->error;
	}

	/**
	 * Returns the ID of the person the list is limited to.
	 *
	 * @since 0.1.0
	 *
	 * @return int 0 for everybody.
	 */
	public function user_id(): int {
		return $this->asked_id( 'user' ) ?? 0;
	}

	/**
	 * Says what the list is limited to.
	 *
	 * @since 0.1.0
	 *
	 * @return string
	 */
	public function subtitle(): string {
		$parts = array();
		if ( '' !== $this->asked_text( 's' ) ) {
			/* translators: %s: search terms. */
			$parts[] = sprintf( __( 'Search results for: %s', 'intrapress' ), $this->asked_text( 's' ) );
		}
		if ( 0 !== $this->user_id() ) {
			$is_listed = array() !== $this->items || 0 < array_sum( $this->counts );
			$parts[]   = $this->of_person( self::name( $this->user_id(), $is_listed || ( $this->has_everybody() && is_user_member_of_blog( $this->user_id() ) ) ) );
		}

		return implode( wp_get_list_item_separator(), $parts );
	}

	/**
	 * Tells whether the list has everybody. Otherwise it does not tell the name of somebody who is not in it.
	 *
	 * @since 0.1.0
	 *
	 * @return bool
	 */
	private function has_everybody(): bool {
		return ! $this->areas instanceof WP_Error && in_array( Scope_Type::Organization, array_column( $this->areas, 'type' ), true );
	}

	/**
	 * Returns the name of a person.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $user_id ID.
	 * @param bool $is_told Whether the user may learn it.
	 * @return string
	 */
	public static function name( int $user_id, bool $is_told = true ): string {
		$user = get_userdata( $user_id );
		if ( $user instanceof WP_User && $is_told ) {
			return $user->display_name;
		}

		/* translators: %d: user ID. */
		return sprintf( __( 'Unknown person (ID %d)', 'intrapress' ), $user_id );
	}

	/**
	 * Returns the columns the list can be sorted by.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, array{string, bool, string, string, string}|array{string, bool, string, string}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'person' => array( 'person', false, __( 'Person', 'intrapress' ), __( 'Table ordered by Person.', 'intrapress' ), 'asc' ),
			'period' => array( 'first_day', false, __( 'First day', 'intrapress' ), __( 'Table ordered by first day.', 'intrapress' ) ),
		);
	}

	/**
	 * Returns the links to the statuses above the list.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, string>
	 */
	protected function get_views(): array {
		$links  = array();
		$others = array();
		foreach ( array_diff_key( $this->asked, array( 'status' => true ) ) as $name => $value ) {
			if ( '' !== (string) $value ) {
				$others[ $name ] = rawurlencode( (string) $value );
			}
		}
		$chosen = $this->asked_text( 'status' );
		foreach ( array( 'all' => _x( 'All', 'list of people', 'intrapress' ) ) + $this->statuses() as $key => $label ) {
			$links[ $key ] = array(
				'url'     => esc_url( $this->address( ( 'all' === $key ? array() : array( 'status' => $key ) ) + $others ) ),
				/* translators: 1: status, such as "Current", 2: number of rows. */
				'label'   => sprintf( __( '%1$s <span class="count">(%2$s)</span>', 'intrapress' ), esc_html( $label ), number_format_i18n( 'all' === $key ? array_sum( $this->counts ) : $this->counts[ $key ] ?? 0 ) ),
				'current' => ( '' === $chosen ? 'all' : $chosen ) === $key,
			);
		}

		return array() === $this->counts ? array() : $this->get_views_links( $links );
	}

	/**
	 * Shows the filters.
	 *
	 * @since 0.1.0
	 *
	 * @param string $which `top` or `bottom`.
	 */
	protected function extra_tablenav( $which ): void {
		if ( 'top' !== $which ) {
			return;
		}
		// Without the class `actions`, with which WordPress hides the filters on narrow screens.
		echo '<div class="alignleft">';
		foreach ( array( 'user', 'status' ) as $name ) {
			$value = (string) ( $this->asked[ $name ] ?? '' );
			if ( '' !== $value ) {
				printf( '<input type="hidden" name="%1$s" value="%2$s" />', esc_attr( $name ), esc_attr( $value ) );
			}
		}
		foreach ( $this->filters() as $name => list( $label, $options ) ) {
			printf( '<label for="intrapress-%1$s" class="screen-reader-text">%2$s</label><select name="%1$s" id="intrapress-%1$s">', esc_attr( $name ), esc_html( $label ) );
			echo $options . '</select>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Choices escapes every option.
		}
		submit_button( __( 'Filter', 'intrapress' ), '', 'filter_action', false );
		if ( array() !== array_filter( $this->asked, static fn ( mixed $value ): bool => null !== $value && '' !== $value ) ) {
			printf( ' <a href="%1$s">%2$s</a>', esc_url( $this->address( array() ) ), esc_html( $this->show_all_text() ) );
		}
		echo '</div>';
	}

	/**
	 * Returns the cell with a person.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the person.
	 * @return string
	 */
	protected function person( int $user_id ): string {
		return sprintf( '<strong><a href="%1$s">%2$s</a></strong>', esc_url( $this->address( array( 'user' => $user_id ) ) ), esc_html( self::name( $user_id ) ) );
	}

	/**
	 * Returns a link of a row.
	 *
	 * @since 0.1.0
	 *
	 * @param string $address Address.
	 * @param string $label   What the link does, such as "Transfer".
	 * @param string $person  Name of the person.
	 * @param string $what    What the row is about, for screen readers.
	 * @return string
	 */
	protected static function row_link( string $address, string $label, string $person, string $what ): string {
		return sprintf(
			'<a href="%1$s" aria-label="%2$s">%3$s</a>',
			esc_url( $address ),
			/* translators: 1: what the link does, such as "Transfer", 2: name of the person, 3: what it is about, such as "Sales, Hamburg". */
			esc_attr( sprintf( __( '%1$s: %2$s, %3$s', 'intrapress' ), $label, $person, $what ) ),
			esc_html( $label )
		);
	}

	/**
	 * Returns the cell for something somebody does not have.
	 *
	 * @since 0.1.0
	 *
	 * @param string $text What screen readers say.
	 * @return string
	 */
	protected static function nothing( string $text ): string {
		return '<span aria-hidden="true">&#8212;</span><span class="screen-reader-text">' . esc_html( $text ) . '</span>';
	}
}
