<?php
/**
 * List of the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Assignments\Labels;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Audit\Action;
use IntraPress\Audit\Entry;
use IntraPress\Audit\Field;
use IntraPress\Audit\Object_Type;
use IntraPress\Audit\Origin;
use IntraPress\Audit\People;
use IntraPress\Audit\Query;
use IntraPress\Capabilities;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Positions;
use IntraPress\User_Options;
use WP_Error;
use WP_List_Table;
use WP_Post;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Lists the entries of the audit log, in the way of `WP_Comments_List_Table`, without anything to do to them.
 *
 * @since 0.1.0
 */
final class Audit_Log_List_Table extends WP_List_Table {

	/**
	 * Right to see the names of a taxonomy.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, string>
	 */
	private const READ = array(
		Departments::NAME => Capabilities::READ_DEPARTMENTS,
		Positions::NAME   => Capabilities::READ_POSITIONS,
		Post_Type::REGION => Capabilities::READ_LOCATIONS,
	);

	/**
	 * What the address asks for.
	 *
	 * @since 0.1.0
	 *
	 * @var array{s: string, change: ?Action, from: string, to: string, by: ?int, about: ?int}
	 */
	private array $asked;

	/**
	 * Why the list has no entries, if the reason is not that there are none.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private string $error = '';

	/**
	 * Locations of the page that still exist.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, WP_Post> ID to location.
	 */
	private array $locations = array();

	/**
	 * Assignments the entries of the page are about, by ID.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, Assignment>
	 */
	private array $assignments = array();

	/**
	 * Departments, positions and regions of the page that still exist and may be seen.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, array<int, WP_Term>> Taxonomy to ID to term.
	 */
	private array $terms = array();

	/**
	 * Audiences of the page as text, for those who may see everything they can name.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int|string, string> By the value in the log.
	 */
	private array $audiences = array();

	/**
	 * Senders of the page as text, for the same people.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, string>
	 */
	private array $senders = array();

	/**
	 * Sets up the list.
	 *
	 * @since 0.1.0
	 */
	public function __construct() {
		parent::__construct(
			array(
				'singular' => 'intrapress-audit-log-entry',
				'plural'   => 'intrapress-audit-log-entries',
			)
		);

		$this->asked = array(
			's'      => trim( self::parameter( 's' ) ),
			'change' => Action::tryFrom( self::parameter( 'change' ) ),
			'from'   => self::day( 'from' ),
			'to'     => self::day( 'to' ),
			'by'     => self::id( 'by' ),
			'about'  => self::id( 'about' ),
		);
	}

	/**
	 * Reads a parameter of the address.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name.
	 * @return string Empty if there is none, or something else than text.
	 */
	private static function parameter( string $name ): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; sanitized below.
		$value = wp_unslash( $_GET[ $name ] ?? '' );

		return is_string( $value ) ? sanitize_text_field( $value ) : '';
	}

	/**
	 * Reads a day.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the parameter.
	 * @return string `Y-m-d`, or empty.
	 */
	private static function day( string $name ): string {
		$value = self::parameter( $name );

		return 1 === preg_match( '/^(\d{4})-(\d\d)-(\d\d)$/', $value, $part ) && checkdate( (int) $part[2], (int) $part[3], (int) $part[1] ) ? $value : '';
	}

	/**
	 * Reads a user ID.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name of the parameter.
	 * @return ?int
	 */
	private static function id( string $name ): ?int {
		$id = filter_var( self::parameter( $name ), FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );

		return false === $id ? null : $id;
	}

	/**
	 * Loads the entries of the page.
	 *
	 * @since 0.1.0
	 */
	public function prepare_items(): void {
		$filters = array();
		if ( null !== $this->asked['change'] ) {
			$filters['action'] = $this->asked['change']->value;
		}
		if ( null !== $this->asked['by'] ) {
			$filters['actor_id'] = $this->asked['by'];
		}
		if ( null !== $this->asked['about'] ) {
			$filters['user_id'] = $this->asked['about'];
		}
		// Days are those of the site, and the last one belongs to the period.
		if ( '' !== $this->asked['from'] ) {
			$filters['from'] = get_gmt_from_date( $this->asked['from'] . ' 00:00:00' );
		}
		if ( '' !== $this->asked['to'] ) {
			$next = gmdate( 'Y-m-d', (int) strtotime( $this->asked['to'] . ' UTC' ) + DAY_IN_SECONDS );
			// No date can be read after the year 9999, and there is nothing to leave out.
			if ( 10 === strlen( $next ) ) {
				$filters['until'] = get_gmt_from_date( $next . ' 00:00:00' );
			}
		}
		if ( '' !== $this->asked['s'] ) {
			$people            = People::search( $this->asked['s'] );
			$filters['people'] = $people ?? array();
			if ( null === $people ) {
				/* translators: %s: number of people. */
				$this->error = sprintf( __( 'The search matches more than %s people. Please enter more of the name.', 'intrapress' ), number_format_i18n( People::SEARCH_LIMIT ) );
			}
		}

		$per_page = $this->get_items_per_page( User_Options::AUDIT_LOG_PER_PAGE );
		$oldest   = 'asc' === self::parameter( 'order' );
		$found    = Query::find( $filters, $this->get_pagenum(), $per_page, ! $oldest );
		if ( $found instanceof WP_Error ) {
			$this->error = $found->get_error_message();
			$found       = array(
				'entries' => array(),
				'total'   => 0,
			);
		}
		$this->items = $found['entries'];
		People::prime( $found['entries'] );
		$this->load_locations( $found['entries'] );
		$this->load_terms( $found['entries'] );
		$this->load_assignments( $found['entries'] );
		$this->load_audiences( $found['entries'] );
		$this->set_pagination_args(
			array(
				'total_items' => $found['total'],
				'per_page'    => $per_page,
			)
		);
	}

	/**
	 * Loads the locations of the page at once.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry[] $entries Entries.
	 */
	private function load_locations( array $entries ): void {
		$ids = array();
		foreach ( $entries as $entry ) {
			if ( Object_Type::Location->value === $entry->object_type ) {
				$ids[ $entry->object_id ] = $entry->object_id;
			}
			foreach ( self::ids( $entry, Field::Location ) as $id ) {
				$ids[ $id ] = $id;
			}
		}
		$found = array() === $ids ? array() : get_posts(
			array(
				'post_type'              => Post_Type::NAME,
				'post__in'               => $ids,
				'post_status'            => array( 'publish', 'draft', 'trash' ),
				'posts_per_page'         => count( $ids ),
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$this->locations = array_column( $found, null, 'ID' );
	}

	/**
	 * Loads the departments, positions and regions of the page at once, also those that are only a value.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry[] $entries Entries.
	 */
	private function load_terms( array $entries ): void {
		$ids = array();
		foreach ( $entries as $entry ) {
			$ids[] = null === self::taxonomy( $entry ) ? 0 : $entry->object_id;
			array_push( $ids, ...self::ids( $entry, Field::Parent_Department ), ...self::ids( $entry, Field::Department ), ...self::ids( $entry, Field::Position ), ...self::ids( $entry, Field::Region ), ...self::ids( $entry, Field::Parent_Region ) );
		}
		$ids         = array_unique( array_filter( $ids ) );
		$found       = array() === $ids ? array() : get_terms(
			array(
				'taxonomy'               => array_keys( self::READ ),
				'include'                => $ids,
				'hide_empty'             => false,
				'update_term_meta_cache' => false,
			)
		);
		$this->terms = array();
		foreach ( is_array( $found ) ? $found : array() as $term ) {
			if ( $term instanceof WP_Term && current_user_can( self::READ[ $term->taxonomy ] ?? 'do_not_allow' ) ) {
				$this->terms[ $term->taxonomy ][ $term->term_id ] = $term;
			}
		}
	}

	/**
	 * Returns the IDs a field had before and after.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry $entry Entry.
	 * @param Field $field Field that holds an ID.
	 * @return list<int>
	 */
	private static function ids( Entry $entry, Field $field ): array {
		return array_values( array_filter( array( (int) ( $entry->before[ $field->value ] ?? 0 ), (int) ( $entry->after[ $field->value ] ?? 0 ) ) ) );
	}

	/**
	 * Loads the assignments of the page at once, as far as they still exist.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry[] $entries Entries.
	 */
	private function load_assignments( array $entries ): void {
		$ids = array();
		foreach ( $entries as $entry ) {
			if ( Object_Type::Assignment->value === $entry->object_type ) {
				$ids[] = $entry->object_id;
			}
		}
		// Without them the ID is shown, so an error of the database hides nothing.
		$found             = array() === $ids || ! current_user_can( Capabilities::READ_ASSIGNMENTS ) ? array() : Assignments::with_ids( $ids );
		$found             = is_array( $found ) ? $found : array();
		$this->assignments = array_column( $found, null, 'id' );
		Labels::prime( $found );
	}

	/**
	 * Loads the contents of the page and what their audiences and senders name at once.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry[] $entries Entries.
	 */
	private function load_audiences( array $entries ): void {
		$this->audiences = array();
		$contents        = array();
		$values          = array();
		$this->senders   = array();
		$senders         = array();
		foreach ( $entries as $entry ) {
			if ( Object_Type::Content->value === $entry->object_type ) {
				$contents[] = $entry->object_id;
				array_push( $senders, $entry->before[ Field::Sender->value ] ?? '', $entry->after[ Field::Sender->value ] ?? '' );
				array_push( $values, $entry->before[ Field::Audience->value ] ?? '', $entry->after[ Field::Audience->value ] ?? '' );
			}
		}
		if ( array() === $contents ) {
			return;
		}
		_prime_post_caches( $contents, true, false );
		foreach ( self::READ as $capability ) {
			if ( ! current_user_can( $capability ) ) {
				return;
			}
		}

		$lists = array();
		$parts = array();
		foreach ( array_unique( array_filter( $values, 'is_string' ) ) as $value ) {
			$lists[ $value ] = array_map( static fn ( string $key ): Rule|string => Rule::from_key( $key ) ?? $key, array_filter( explode( ', ', $value ) ) );
			foreach ( $lists[ $value ] as $rule ) {
				$parts[] = $rule instanceof Rule ? $rule->parts() : array();
			}
		}
		$named  = array();
		$scopes = array();
		foreach ( array_unique( array_filter( $senders, 'is_string' ) ) as $value ) {
			// Several are there if a request has left two, see `Senders::all()`.
			$named[ $value ] = array_filter( explode( ', ', $value ) );
			foreach ( $named[ $value ] as $key ) {
				$scopes[ $key ] = Senders::from_key( $key );
			}
		}
		$scopes = array_filter( $scopes );
		Labels::load( array( ...array_column( $parts, 'department' ), ...array_column( $scopes, 'id' ) ), array( ...array_column( $parts, 'location' ), ...array_column( $scopes, 'location_id' ) ), array( ...array_column( $parts, 'position' ), ...array_column( $parts, 'region' ) ) );
		$names         = array_map( array( Labels::class, 'area' ), $scopes );
		$this->senders = array_map( static fn ( array $keys ): string => implode( '; ', array_map( static fn ( string $key ): string => $names[ $key ] ?? $key, $keys ) ), array_filter( $named ) );
		foreach ( array_filter( $lists ) as $value => $rules ) {
			$this->audiences[ $value ] = implode( ' ' . _x( 'or', 'between the rules of an audience', 'intrapress' ) . ' ', array_map( static fn ( Rule|string $rule ): string => $rule instanceof Rule ? $rule->label() : $rule, $rules ) );
		}
	}

	/**
	 * Returns the names of what the values refer to, as far as the reader may see them.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, array<int|string, string>> Names by field and ID.
	 */
	private function names(): array {
		$of_terms    = static fn( WP_Term $term ): string => $term->name;
		$departments = array_map( $of_terms, $this->terms[ Departments::NAME ] ?? array() );
		$regions     = array_map( $of_terms, $this->terms[ Post_Type::REGION ] ?? array() );

		return array(
			Field::Parent_Department->value => $departments,
			Field::Department->value        => $departments,
			Field::Region->value            => $regions,
			Field::Parent_Region->value     => $regions,
			Field::Audience->value          => $this->audiences,
			Field::Sender->value            => $this->senders,
			Field::Position->value          => array_map( $of_terms, $this->terms[ Positions::NAME ] ?? array() ),
			Field::Location->value          => current_user_can( Capabilities::READ_LOCATIONS ) ? array_map( static fn( WP_Post $post ): string => Labels::location( $post->ID ), $this->locations ) : array(),
		);
	}

	/**
	 * Returns the taxonomy a change is about.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry $entry Entry.
	 * @return ?string Null for none.
	 */
	private static function taxonomy( Entry $entry ): ?string {
		return match ( $entry->object_type ) {
			Object_Type::Department->value => Departments::NAME,
			Object_Type::Position->value   => Positions::NAME,
			Object_Type::Region->value     => Post_Type::REGION,
			default                        => null,
		};
	}

	/**
	 * Returns a department, position or region with a link, for those who may see it.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry $entry Entry.
	 * @return ?string HTML, null if there is none or it may not be seen.
	 */
	private function term( Entry $entry ): ?string {
		$taxonomy = (string) self::taxonomy( $entry );
		$term     = $this->terms[ $taxonomy ][ $entry->object_id ] ?? null;
		if ( null === $term ) {
			return null;
		}
		$link = get_edit_term_link( $term, $taxonomy, Post_Type::NAME );

		return null === $link ? esc_html( $term->name ) : sprintf( '<a href="%1$s">%2$s</a>', esc_url( $link ), esc_html( $term->name ) );
	}

	/**
	 * Returns a content with a link, for those who may edit it. Whoever reads the log need not belong to its audience, and its title can say a lot.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry $entry Entry.
	 * @return ?string HTML, null if there is none or it may not be seen.
	 */
	private function content( Entry $entry ): ?string {
		$post = Object_Type::Content->value === $entry->object_type ? get_post( $entry->object_id ) : null;
		if ( ! $post instanceof WP_Post || ! in_array( $post->post_type, Audiences::types(), true ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return null;
		}
		$name = '' === $post->post_title ? __( '(no title)', 'intrapress' ) : $post->post_title;
		$link = 'trash' === $post->post_status ? null : get_edit_post_link( $post, 'raw' );

		return null === $link ? esc_html( $name ) : sprintf( '<a href="%1$s">%2$s</a>', esc_url( $link ), esc_html( $name ) );
	}

	/**
	 * Returns what a change is about, if it is not a person. Locations, departments, positions and regions have their name of
	 * today, for those who may see it.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry $entry Entry.
	 * @return string HTML.
	 */
	private function object( Entry $entry ): string {
		$label    = $entry->object_label();
		$location = Object_Type::Location->value === $entry->object_type ? $this->locations[ $entry->object_id ] ?? null : null;
		if ( null !== $location && current_user_can( 'read_post', $location->ID ) ) {
			$name = '' === $location->post_title ? __( '(no name)', 'intrapress' ) : $location->post_title;
			$link = 'trash' === $location->post_status ? null : get_edit_post_link( $location, 'raw' );
			$name = null === $link ? esc_html( $name ) : sprintf( '<a href="%1$s">%2$s</a>', esc_url( $link ), esc_html( $name ) );
		} else {
			$assignment = Object_Type::Assignment->value === $entry->object_type ? $this->assignments[ $entry->object_id ] ?? null : null;
			$name       = null === $assignment ? $this->term( $entry ) ?? $this->content( $entry ) : esc_html( Labels::text( $assignment ) );
		}
		if ( null !== $name ) {
			/* translators: 1: kind of object, such as "Location", 2: its name. */
			return sprintf( esc_html__( '%1$s: %2$s', 'intrapress' ), esc_html( $label ), $name );
		}

		/* translators: 1: kind of object, 2: its ID. */
		return esc_html( 0 === $entry->object_id ? $label : sprintf( __( '%1$s (ID %2$d)', 'intrapress' ), $label, $entry->object_id ) );
	}

	/**
	 * Says for whom the list is limited.
	 *
	 * @since 0.1.0
	 *
	 * @return string Empty if it is not.
	 */
	public function subtitle(): string {
		$parts = array();
		if ( '' !== $this->asked['s'] ) {
			/* translators: %s: search terms. */
			$parts[] = sprintf( __( 'Search results for: %s', 'intrapress' ), $this->asked['s'] );
		}
		// By name only if somebody has the ID now, whoever had it before.
		$is_in_log = array() !== $this->items;
		if ( null !== $this->asked['by'] ) {
			/* translators: %s: name of a user. */
			$parts[] = sprintf( __( 'Changes made by: %s', 'intrapress' ), People::name_of_id( $this->asked['by'], $is_in_log ) );
		}
		if ( null !== $this->asked['about'] ) {
			/* translators: %s: name of a user. */
			$parts[] = sprintf( __( 'Changes about: %s', 'intrapress' ), People::name_of_id( $this->asked['about'], $is_in_log ) );
		}

		return implode( wp_get_list_item_separator(), $parts );
	}

	/**
	 * Says why the entries cannot be shown.
	 *
	 * @since 0.1.0
	 *
	 * @return string Empty if all is well.
	 */
	public function error(): string {
		return $this->error;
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
			'change' => __( 'Change', 'intrapress' ),
			'about'  => __( 'About', 'intrapress' ),
			'by'     => __( 'Made by', 'intrapress' ),
			'date'   => __( 'Date', 'intrapress' ),
		);
	}

	/**
	 * Returns the sortable columns. The newest entry comes first until somebody asks otherwise.
	 *
	 * @since 0.1.0
	 *
	 * @return array<string, array{0: string, 1: bool, 2: string, 3: string, 4: string}>
	 */
	protected function get_sortable_columns(): array {
		return array(
			'date' => array( 'date', false, __( 'Date', 'intrapress' ), __( 'Table ordered by Date.', 'intrapress' ), 'desc' ),
		);
	}

	/**
	 * Says that there is nothing to show, or why nothing can be shown.
	 *
	 * @since 0.1.0
	 */
	public function no_items(): void {
		echo esc_html( '' === $this->error ? __( 'No entries found.', 'intrapress' ) : $this->error );
	}

	/**
	 * Shows the filters above the list.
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
		// The person whose name was clicked stays chosen with the other filters.
		foreach ( array( 'by', 'about' ) as $name ) {
			if ( null !== $this->asked[ $name ] ) {
				printf( '<input type="hidden" name="%1$s" value="%2$d" />', esc_attr( $name ), (int) $this->asked[ $name ] );
			}
		}

		echo '<label for="intrapress-change" class="screen-reader-text">' . esc_html__( 'Filter by change', 'intrapress' ) . '</label><select name="change" id="intrapress-change">';
		echo '<option value="">' . esc_html__( 'All changes', 'intrapress' ) . '</option>';
		foreach ( Action::cases() as $action ) {
			printf( '<option value="%1$s"%2$s>%3$s</option>', esc_attr( $action->value ), selected( $this->asked['change']?->value, $action->value, false ), esc_html( $action->label() ) );
		}
		echo '</select>';

		foreach ( array(
			'from' => __( 'From', 'intrapress' ),
			'to'   => __( 'To', 'intrapress' ),
		) as $name => $label ) {
			printf( ' <span class="no-break"><label for="intrapress-%1$s">%2$s</label> <input type="date" name="%1$s" id="intrapress-%1$s" value="%3$s" /></span>', esc_attr( $name ), esc_html( $label ), esc_attr( $this->asked[ $name ] ) );
		}

		submit_button( __( 'Filter', 'intrapress' ), '', 'filter_action', false );
		if ( array() !== array_filter( $this->asked ) ) {
			printf( ' <a href="%1$s">%2$s</a>', esc_url( Audit_Log_Screen::url() ), esc_html__( 'Show all entries', 'intrapress' ) );
		}
		echo '</div>';
	}

	/**
	 * Returns the name of a row for screen readers: the change and what it is about, without the button in the cell.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry $item Entry.
	 * @return string
	 */
	protected function get_primary_column_aria_label( $item ): string {
		/* translators: 1: name of a field, such as "Role", or what was done, 2: its value, or what it is about. */
		return sprintf( __( '%1$s: %2$s', 'intrapress' ), $item->action_label(), 0 === $item->user_id ? $item->object_label() : People::name( $item->user_id, $item->created_at ) );
	}

	/**
	 * Returns what was done, with the values. On narrow screens a row shows only this until it is opened.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry $entry Entry.
	 * @return string
	 */
	protected function column_change( Entry $entry ): string {
		$texts = $entry->descriptions( $this->names() );
		if ( array() === $texts && array() !== Action::tryFrom( $entry->action )?->fields() ) {
			$texts = array( __( 'Not recorded, because this is a protected area.', 'intrapress' ) );
		}

		return '<strong>' . esc_html( $entry->action_label() ) . '</strong><br />' . implode( '<br />', array_map( 'esc_html', $texts ) );
	}

	/**
	 * Returns what the change is about.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry $entry Entry.
	 * @return string
	 */
	protected function column_about( Entry $entry ): string {
		$lines = array();
		if ( 0 !== $entry->user_id ) {
			$lines[] = self::person( 'about', $entry->user_id, $entry->created_at );
		}
		if ( Object_Type::User->value !== $entry->object_type ) {
			$lines[] = $this->object( $entry );
		}

		return implode( '<br />', $lines );
	}

	/**
	 * Returns who made the change, and how if it was not on the site.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry $entry Entry.
	 * @return string
	 */
	protected function column_by( Entry $entry ): string {
		$lines = array();
		if ( 0 !== $entry->actor_id ) {
			$lines[] = self::person( 'by', $entry->actor_id, $entry->created_at );
		}
		if ( 0 === $entry->actor_id || Origin::Web->value !== $entry->origin ) {
			$lines[] = esc_html( Origin::tryFrom( $entry->origin )?->label() ?? $entry->origin );
		}

		return implode( '<br />', $lines );
	}

	/**
	 * Returns when the change was made.
	 *
	 * @since 0.1.0
	 *
	 * @param Entry $entry Entry.
	 * @return string
	 */
	protected function column_date( Entry $entry ): string {
		$time = (int) strtotime( $entry->created_at . ' UTC' );

		return sprintf(
			'<time datetime="%1$s">%2$s</time>',
			esc_attr( gmdate( 'c', $time ) ),
			esc_html(
				/* translators: 1: date, 2: time. */
				sprintf( __( '%1$s at %2$s', 'intrapress' ), (string) wp_date( Audit_Log_Screen::format( 'date_format' ), $time ), (string) wp_date( Audit_Log_Screen::format( 'time_format' ), $time ) )
			)
		);
	}

	/**
	 * Returns the name of a person, with a link to their entries.
	 *
	 * @since 0.1.0
	 *
	 * @param string $filter     Parameter of the link.
	 * @param int    $user_id    User ID.
	 * @param string $created_at Time of the entry.
	 * @return string
	 */
	private static function person( string $filter, int $user_id, string $created_at ): string {
		return sprintf( '<a href="%1$s">%2$s</a>', esc_url( Audit_Log_Screen::url( array( $filter => $user_id ) ) ), esc_html( People::name( $user_id, $created_at ) ) );
	}
}
