<?php
/**
 * Screens of the departments.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Capabilities;
use IntraPress\Locations\Headquarters;
use IntraPress\Locations\Post_Type;
use IntraPress\Organization\Archive;
use IntraPress\Organization\Department_Field;
use IntraPress\Organization\Departments;
use IntraPress\Organization\Term_Deletion;
use IntraPress\Permissions\Scope;
use WP_Post;
use WP_Screen;
use WP_Taxonomy;
use WP_Term;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the fields of a department to the screens of WordPress for terms: to add one, to edit it, and the list.
 *
 * There is no script of our own. The one of WordPress sends the form to add a department with all its fields.
 *
 * @since 0.1.0
 */
final class Departments_Screen {

	/**
	 * Name of the nonce, and start of the names of the fields.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const FORM = 'intrapress_department';

	/**
	 * Parameter of the address that names what was refused after saving.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const REFUSED = 'intrapress_refused';

	/**
	 * What was refused in this request: names of fields, `parent`, or `lock` if somebody else kept the lock.
	 *
	 * @since 0.1.0
	 *
	 * @var string[]
	 */
	private static array $refused = array();

	/**
	 * Department whose form is being saved, for the first question of `wp-admin/edit-tags.php`.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private static int $saved = 0;

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		$name = Departments::NAME;
		add_action( 'admin_menu', array( self::class, 'add_to_menu' ) );
		add_action( "{$name}_add_form_fields", array( self::class, 'show_new_fields' ) );
		add_action( "{$name}_edit_form_fields", array( self::class, 'show_fields' ) );
		add_action( "{$name}_edit_form", array( self::class, 'explain_obstacle' ) );
		add_action( "created_$name", array( self::class, 'save' ) );
		add_action( "edited_$name", array( self::class, 'save' ) );
		add_filter( 'redirect_term_location', array( self::class, 'add_refused' ), 10, 2 );
		add_filter( 'removable_query_args', array( self::class, 'add_removable' ) );
		add_action( 'admin_notices', array( self::class, 'show_refused' ) );
		add_filter( "manage_edit-{$name}_columns", array( self::class, 'columns' ) );
		add_filter( "manage_edit-{$name}_sortable_columns", array( self::class, 'sortable_columns' ) );
		add_filter( "manage_{$name}_custom_column", array( self::class, 'show_column' ), 10, 3 );
		add_filter( "{$name}_row_actions", array( self::class, 'row_actions' ), 10, 2 );
		add_action( "after-{$name}-table", array( Term_Deletion::class, 'forget' ) );
		add_filter( 'term_updated_messages', array( self::class, 'add_messages' ) );
		add_filter( 'taxonomy_parent_dropdown_args', array( self::class, 'limit_parents' ), 10, 3 );
		add_action( 'load-edit-tags.php', array( self::class, 'load_list' ) );
		add_action( 'load-term.php', array( self::class, 'load_form' ) );
		add_action( 'admin_action_editedtag', array( self::class, 'let_form_through' ) );
	}

	/**
	 * Adds the list to the menu "Organization". WordPress does that only for taxonomies with a post type.
	 *
	 * @since 0.1.0
	 */
	public static function add_to_menu(): void {
		add_submenu_page( 'edit.php?post_type=' . Post_Type::NAME, __( 'Departments', 'intrapress' ), __( 'Departments', 'intrapress' ), Capabilities::EDIT_DEPARTMENTS, self::address( Departments::NAME ) );
	}

	/**
	 * Returns the address of a list of terms in the form in which WordPress compares it to find the current entry of
	 * the menu.
	 *
	 * @since 0.1.0
	 *
	 * @param string $taxonomy Taxonomy.
	 * @return non-falsy-string
	 */
	public static function address( string $taxonomy ): string {
		return "edit-tags.php?taxonomy=$taxonomy&amp;post_type=" . Post_Type::NAME;
	}

	/**
	 * Shows the fields in the form to add a department.
	 *
	 * @since 0.1.0
	 */
	public static function show_new_fields(): void {
		self::show_nonce( 0 );
		echo '<div class="form-field">';
		self::show_locations( array() );
		echo '</div><div class="form-field">';
		self::show_inheritance( true );
		echo '</div>';
	}

	/**
	 * Shows the fields in the form to edit a department.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Term $term Department.
	 */
	public static function show_fields( WP_Term $term ): void {
		echo '<tr><th scope="row">' . esc_html( Department_Field::Locations->label() ) . '</th><td>';
		self::show_nonce( $term->term_id );
		self::show_locations( Department_Field::Locations->of( $term->term_id ) );
		echo '</td></tr><tr><th scope="row">' . esc_html( Department_Field::Inheritance->label() ) . '</th><td>';
		self::show_inheritance( Department_Field::Inheritance->of( $term->term_id ) );
		echo '</td></tr>';
	}

	/**
	 * Shows the nonce that says that the fields come from this form.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the department, 0 for a new one.
	 */
	private static function show_nonce( int $term_id ): void {
		wp_nonce_field( self::FORM . "_$term_id", self::FORM . '_nonce', false );
	}

	/**
	 * Shows the locations to choose from: all active ones, and those that are chosen already.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $chosen Chosen locations.
	 */
	private static function show_locations( array $chosen ): void {
		$choices = array( Department_Field::ALL => __( 'All locations, also future ones', 'intrapress' ) );
		foreach ( Headquarters::first( self::locations() ) as $location ) {
			if ( 'publish' === $location->post_status || in_array( $location->ID, $chosen, true ) ) {
				$choices[ $location->ID ] = self::name( $location );
			}
		}

		printf( '<fieldset aria-describedby="%1$s-locations-description"><legend%2$s>%3$s</legend>', esc_attr( self::FORM ), doing_action( Departments::NAME . '_add_form_fields' ) ? '' : ' class="screen-reader-text"', esc_html( Department_Field::Locations->label() ) );
		// The list of WordPress to choose categories from, which scrolls if it is long.
		echo '<div class="wp-tab-panel"><ul>';
		foreach ( $choices as $id => $name ) {
			printf(
				'<li><label for="%1$s-location-%2$d"><input type="checkbox" name="%1$s[locations][]" id="%1$s-location-%2$d" value="%2$d"%3$s /> %4$s</label></li>',
				esc_attr( self::FORM ),
				(int) $id,
				checked( in_array( $id, $chosen, true ), true, false ),
				esc_html( $name )
			);
		}
		printf( '</ul></div></fieldset><p class="description" id="%1$s-locations-description">%2$s</p>', esc_attr( self::FORM ), esc_html__( 'Where this department exists: at one location, such as a warehouse, at several or at all. Leave all boxes empty if you do not know it yet.', 'intrapress' ) );
	}

	/**
	 * Shows the switch for the inheritance.
	 *
	 * @since 0.1.0
	 *
	 * @param bool $is_on Whether it is on.
	 */
	private static function show_inheritance( bool $is_on ): void {
		printf(
			'<label for="%1$s-inheritance"><input type="checkbox" name="%1$s[inheritance]" id="%1$s-inheritance" value="1" aria-describedby="%1$s-inheritance-description"%2$s%5$s /> %3$s</label><p class="description" id="%1$s-inheritance-description">%4$s</p>',
			esc_attr( self::FORM ),
			checked( $is_on, true, false ),
			esc_html__( 'Rights also hold for sub-departments', 'intrapress' ),
			esc_html__( 'Whoever leads the department then leads its sub-departments as well. If you switch it off, no right reaches them from here, also not from the departments above this one. This department itself still gets what comes from above. Who gets a content does not depend on it: that is chosen for each content.', 'intrapress' ),
			disabled( current_user_can( Capabilities::MANAGE_DEPARTMENTS ), false, false )
		);
	}

	/**
	 * Returns all locations by name, whatever their status.
	 *
	 * @since 0.1.0
	 *
	 * @return WP_Post[]
	 */
	private static function locations(): array {
		return get_posts(
			array(
				'post_type'              => Post_Type::NAME,
				'post_status'            => array( 'publish', 'draft', 'trash' ),
				'posts_per_page'         => -1,
				'orderby'                => 'title',
				'order'                  => 'ASC',
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);
	}

	/**
	 * Returns the name of a location, with its status if it is not active.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $location Location.
	 * @return string
	 */
	private static function name( WP_Post $location ): string {
		$name = '' === $location->post_title ? __( '(no name)', 'intrapress' ) : $location->post_title;

		return match ( $location->post_status ) {
			/* translators: %s: name of a location. */
			'draft' => sprintf( __( '%s (Draft)', 'intrapress' ), $name ),
			/* translators: %s: name of a location. */
			'trash' => sprintf( __( '%s (Trash)', 'intrapress' ), $name ),
			default => Headquarters::with_mark( $location->ID, $name ),
		};
	}

	/**
	 * Stores the fields of the form. A value that is refused leaves the old one as it is.
	 *
	 * WordPress has checked its own nonce and the right to edit before. This one says that the fields come from this
	 * form, since Quick Edit and code fire the same hook.
	 *
	 * @since 0.1.0
	 *
	 * @param int $term_id ID of the department.
	 */
	public static function save( int $term_id ): void {
		$nonce  = sanitize_key( wp_unslash( $_POST[ self::FORM . '_nonce' ] ?? '' ) );
		$is_new = doing_action( 'created_' . Departments::NAME );
		if ( false === wp_verify_nonce( $nonce, self::FORM . '_' . ( $is_new ? 0 : $term_id ) ) || ! current_user_can( 'edit_term', $term_id ) ) {
			return;
		}

		self::$refused = array();
		$may_move      = current_user_can( Capabilities::MANAGE_DEPARTMENTS );
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared as a number.
		$parent = wp_unslash( $_POST['parent'] ?? 0 );
		$term   = get_term( $term_id, Departments::NAME );
		if ( is_numeric( $parent ) && $term instanceof WP_Term && max( 0, (int) $parent ) !== $term->parent ) {
			self::$refused[] = $may_move ? ( Departments::is_possible_parent( max( 0, (int) $parent ), $term_id ) ? 'lock' : 'parent' ) : 'right';
		}
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Each value is checked and brought into its form below.
		$values = wp_unslash( $_POST[ self::FORM ] ?? array() );
		$values = is_array( $values ) ? $values : array();
		foreach ( Department_Field::cases() as $field ) {
			if ( Department_Field::Inheritance === $field && ! $may_move ) {
				continue;
			}
			// A browser sends nothing for empty boxes.
			$value = $field->normalize( $values[ $field->value ] ?? ( Department_Field::Locations === $field ? array() : false ) );
			if ( null === $value ) {
				self::$refused[] = $field->value;
			} else {
				update_term_meta( $term_id, $field->key(), $value );
			}
		}
	}

	/**
	 * Lets somebody save the form of a department who may edit this one, but not see the list.
	 *
	 * WordPress shows the form in `term.php` to whoever may edit the term, but saves it in `edit-tags.php`, the file of the list. That one asks first for the right to
	 * manage the taxonomy, without a term, and only then for the right to edit the term. So for this request the first question gets the answer to the second one.
	 *
	 * It runs right before that question. WordPress asks the list what to do, so it is asked here as well: with a filter in the request it would show the list and save
	 * nothing. `alias_of` is in no form, but `wp_update_term()` would write to another department because of it.
	 *
	 * @since 0.1.0
	 */
	public static function let_form_through(): void {
		$screen = get_current_screen();
		// phpcs:disable WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed here, and WordPress checks its nonce before it saves. Only compared as a number.
		$term_id = $_POST['tag_ID'] ?? 0;
		if ( null === $screen || 'edit-tags' !== $screen->base || Departments::NAME !== $screen->taxonomy || ! is_numeric( $term_id ) || isset( $_POST['alias_of'] ) ) {
			return;
		}
		// phpcs:enable
		$list = _get_list_table( 'WP_Terms_List_Table' );
		if ( false !== $list && 'editedtag' === $list->current_action() && get_term( (int) $term_id, Departments::NAME ) instanceof WP_Term ) {
			self::$saved = (int) $term_id;
			add_filter( 'map_meta_cap', array( self::class, 'answer_for_form' ), 10, 4 );
		}
	}

	/**
	 * Answers the question for the right to edit departments without saying which with the right to edit the one that is being saved. This is done once: whoever asks
	 * later in the request gets the usual answer.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $caps    Capabilities needed so far; another plugin may have made something else of them.
	 * @param string $cap     Capability that was asked for.
	 * @param int    $user_id ID of the user it is about.
	 * @param mixed  $args    What was given along with it.
	 * @return mixed
	 */
	public static function answer_for_form( mixed $caps, string $cap = '', int $user_id = 0, mixed $args = array() ): mixed {
		if ( Capabilities::EDIT_DEPARTMENTS !== $cap || array() !== $args ) {
			return $caps;
		}
		remove_filter( 'map_meta_cap', array( self::class, 'answer_for_form' ) );

		return map_meta_cap( 'edit_term', $user_id, self::$saved );
	}

	/**
	 * Hands on to the next page what was refused.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed       $location Address.
	 * @param WP_Taxonomy $taxonomy Taxonomy.
	 * @return mixed
	 */
	public static function add_refused( mixed $location, WP_Taxonomy $taxonomy ): mixed {
		if ( ! is_string( $location ) || Departments::NAME !== $taxonomy->name ) {
			return $location;
		}
		$location = remove_query_arg( self::REFUSED, $location );

		return array() === self::$refused ? $location : add_query_arg( self::REFUSED, implode( ',', self::$refused ), $location );
	}

	/**
	 * Lets WordPress take the parameter out of the address after it was shown.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $names Names of parameters.
	 * @return mixed
	 */
	public static function add_removable( mixed $names ): mixed {
		return is_array( $names ) ? array( ...$names, self::REFUSED ) : $names;
	}

	/**
	 * Says what was not saved, and why.
	 *
	 * @since 0.1.0
	 */
	public static function show_refused(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; only known names count.
		$names = $_GET[ self::REFUSED ] ?? '';
		if ( ! is_string( $names ) || 'edit-' . Departments::NAME !== get_current_screen()?->id ) {
			return;
		}
		foreach ( array_unique( explode( ',', $names ) ) as $name ) {
			$reason = match ( $name ) {
				'parent' => Departments::parent_refusal(),
				'lock'   => Departments::lock_refusal(),
				'right'  => Departments::right_refusal(),
				default  => Department_Field::tryFrom( $name )?->refusal(),
			};
			if ( null !== $reason ) {
				/* translators: %s: reason, a whole sentence. */
				wp_admin_notice( esc_html( sprintf( __( '%s The old value was kept.', 'intrapress' ), $reason ) ), array( 'type' => 'error' ) );
			}
		}
	}

	/**
	 * Returns the columns of the list. WordPress counts posts, and the slug stands nowhere.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $columns Columns; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function columns( mixed $columns ): mixed {
		if ( ! is_array( $columns ) ) {
			return $columns;
		}
		unset( $columns['slug'], $columns['posts'] );
		foreach ( Department_Field::cases() as $field ) {
			$columns[ self::FORM . '_' . $field->value ] = $field->label();
		}

		return $columns;
	}

	/**
	 * Leaves name and description to sort by.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $columns Sortable columns.
	 * @return mixed
	 */
	public static function sortable_columns( mixed $columns ): mixed {
		if ( is_array( $columns ) ) {
			unset( $columns['slug'], $columns['posts'], $columns['links'] );
		}

		return $columns;
	}

	/**
	 * Returns a cell of our columns.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $html    HTML so far.
	 * @param string $column  Column.
	 * @param int    $term_id ID of the department.
	 * @return mixed
	 */
	public static function show_column( mixed $html, string $column, int $term_id ): mixed {
		return match ( $column ) {
			self::FORM . '_locations'   => esc_html( self::locations_text( Department_Field::Locations->of( $term_id ) ) ),
			self::FORM . '_inheritance' => esc_html( Department_Field::Inheritance->of( $term_id ) ? __( 'On', 'intrapress' ) : __( 'Off', 'intrapress' ) ),
			default                     => $html,
		};
	}

	/**
	 * Offers no other parent to somebody who may edit a department, but not move it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed  $args     Arguments of `wp_dropdown_categories()`.
	 * @param string $taxonomy Taxonomy.
	 * @param string $context  `new` or `edit`.
	 * @return mixed
	 */
	public static function limit_parents( mixed $args, string $taxonomy, string $context ): mixed {
		if ( ! is_array( $args ) || Departments::NAME !== $taxonomy || 'edit' !== $context || current_user_can( Capabilities::MANAGE_DEPARTMENTS ) ) {
			return $args;
		}
		$parent = is_numeric( $args['selected'] ?? null ) ? (int) $args['selected'] : 0;

		// Without a parent, the ID of no term leaves only the choice for none.
		return array( 'include' => 0 === $parent ? array( -1 ) : array( $parent ) ) + ( 0 === $parent ? array() : array( 'show_option_none' => '' ) ) + $args;
	}

	/**
	 * Returns the locations of a department as text.
	 *
	 * @since 0.1.0
	 *
	 * @param int[] $ids IDs.
	 * @return string
	 */
	private static function locations_text( array $ids ): string {
		if ( array() === $ids ) {
			return __( 'Not stated yet', 'intrapress' );
		}
		if ( array( Department_Field::ALL ) === $ids ) {
			return __( 'All locations', 'intrapress' );
		}
		_prime_post_caches( $ids, false, false );
		$names = array();
		foreach ( $ids as $id ) {
			$location = get_post( $id );
			/* translators: %d: ID of a location. */
			$names[] = $location instanceof WP_Post ? self::name( $location ) : sprintf( __( 'Deleted location (ID %d)', 'intrapress' ), $id );
		}

		return implode( wp_get_list_item_separator(), $names );
	}

	/**
	 * Says in the list why a department or position has no link to delete it, and adds the one for the pages of a department.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed   $actions Links.
	 * @param WP_Term $term    Term.
	 * @return mixed
	 */
	public static function row_actions( mixed $actions, WP_Term $term ): mixed {
		$obstacle = is_array( $actions ) && ! isset( $actions['delete'] ) ? Term_Deletion::obstacle( $term->term_id, $term->taxonomy ) : null;
		if ( null !== $obstacle && is_array( $actions ) ) {
			$actions['intrapress_kept'] = esc_html( $obstacle->label() );
		}
		$link = is_array( $actions ) && Departments::NAME === $term->taxonomy && ! Archive::has( $term->term_id ) ? Suggested_Info_Pages_Screen::link( Scope::department( $term->term_id ), $term->name ) : '';
		if ( '' !== $link && is_array( $actions ) ) {
			$actions['intrapress_pages'] = $link;
		}

		return $actions;
	}

	/**
	 * Says in the form why there is no link to delete it.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Term $term Term.
	 */
	public static function explain_obstacle( WP_Term $term ): void {
		$obstacle = Term_Deletion::obstacle( $term->term_id, $term->taxonomy );
		if ( null !== $obstacle ) {
			echo '<p class="description">' . esc_html( $obstacle->refusal( $term->taxonomy ) ) . '</p>';
		}
	}

	/**
	 * Adds the messages after saving. Those of WordPress speak of items.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $messages Messages by taxonomy.
	 * @return mixed
	 */
	public static function add_messages( mixed $messages ): mixed {
		if ( is_array( $messages ) ) {
			$messages[ Departments::NAME ] = array(
				0 => '',
				1 => __( 'Department added.', 'intrapress' ),
				2 => __( 'Department deleted.', 'intrapress' ),
				3 => __( 'Department updated.', 'intrapress' ),
				4 => __( 'Department not added. It needs a name that no other department with the same parent has. If it has one, somebody else was changing the organization in that moment: please try again.', 'intrapress' ),
				5 => __( 'Department not updated. It needs a name, and a slug that no other department has.', 'intrapress' ),
				6 => __( 'Departments deleted.', 'intrapress' ),
			);
		}

		return $messages;
	}

	/**
	 * Prepares the list.
	 *
	 * @since 0.1.0
	 */
	public static function load_list(): void {
		$screen = get_current_screen();
		if ( null === $screen || Departments::NAME !== $screen->taxonomy ) {
			return;
		}

		// Everything a row asks for is loaded at once: the tree, the locations, and what cannot be deleted.
		get_terms(
			array(
				'taxonomy'   => Departments::NAME,
				'hide_empty' => false,
			)
		);
		self::locations();
		Term_Deletion::prime( Departments::NAME );
		self::add_help( $screen );
	}

	/**
	 * Prepares the form.
	 *
	 * The address of the form in the list names the list, so that WordPress can link to it after saving. Whoever got that address from somebody else and may not see the
	 * list would be led to a refusal, so the form forgets where it was opened from.
	 *
	 * @since 0.1.0
	 */
	public static function load_form(): void {
		$screen = get_current_screen();
		if ( null === $screen || Departments::NAME !== $screen->taxonomy ) {
			return;
		}
		self::add_help( $screen );
		if ( ! current_user_can( Capabilities::EDIT_DEPARTMENTS ) ) {
			unset( $_REQUEST['wp_http_referer'] );
		}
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
				'content' => '<p>' . esc_html__( 'Departments are the divisions of your organization by the work they do, such as Sales or IT. Only intranet administrators see this list.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'A department can exist at one location, at several or at all. Sales in Hamburg and Sales in Munich are not two departments: people are assigned to Sales and to a location, and that is the local team.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Sub-departments are for real divisions of the work only, such as Inside Sales and Field Sales in Sales.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'After you add a department, its parent, locations and inheritance stay chosen for the next one.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'inheritance',
				'title'   => __( 'Inheritance', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'With inheritance, the rights for a department also hold for its sub-departments. Switch it off for a department whose sub-departments work on their own.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Then no right reaches the sub-departments from there, also none that comes from the departments above. The department itself still gets those, and so do its local teams.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Who gets a content does not depend on the inheritance. Its author chooses for each department whether the sub-departments belong to the audience, also those that are added later.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'So moving a department can change who may do what in it, and which contents its people get. The audit log records moves and switched inheritance.', 'intrapress' ) . '</p>',
			)
		);
		$screen->add_help_tab(
			array(
				'id'      => 'deletion',
				'title'   => __( 'Deletion', 'intrapress' ),
				'content' => '<p>' . esc_html__( 'Departments have no Trash. One with sub-departments cannot be deleted: move or delete them first. One to which people are or were assigned, or for which somebody has or had a role, cannot be deleted either, so that it can still be said later who worked where and who was allowed to do what. The same holds as long as a content is meant for it.', 'intrapress' ) . '</p>'
					. '<p>' . esc_html__( 'Such a department has no link to delete it and no box to select it. If it no longer exists, archive it in its form: then it is not offered for new assignments and contents, and the history stays.', 'intrapress' ) . '</p>',
			)
		);
		self::add_help_sidebar( $screen );
	}

	/**
	 * Adds the link to the documentation.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Screen $screen Screen.
	 */
	public static function add_help_sidebar( WP_Screen $screen ): void {
		$screen->set_help_sidebar(
			'<p><strong>' . esc_html__( 'For more information:', 'intrapress' ) . '</strong></p>'
			. '<p><a href="https://github.com/RamonKaes/intrapress/blob/main/docs/departments.md">' . esc_html__( 'Documentation on departments and positions', 'intrapress' ) . '</a></p>'
		);
	}
}
