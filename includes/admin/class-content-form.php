<?php
/**
 * What the form of the classic editor stores about a content.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use Closure;
use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Exchange;
use IntraPress\Audience\Publication;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Capabilities;
use IntraPress\Permissions\Scope;
use IntraPress\Visibility\Tree_Changes;
use WP_Error;
use WP_Post;
use WP_Screen;

defined( 'ABSPATH' ) || exit;

/**
 * Stores sender and audience from `Audience_Box`, and lets a content out after that.
 *
 * WordPress stores the text with its status first and asks the boxes after it. So a content that goes live or gets another status is a draft until all boxes have stored what is theirs. One that is out and stays so loses the rules that go before
 * its new text is stored.
 *
 * If sender or audience are refused, a content that is not out is saved without them and stays as it is. One that is out is changed as a whole or not at all, since those who should no longer get it would read the new text. A form cannot
 * give back what was typed, so the text becomes an autosave, and WordPress offers it on the next page.
 *
 * @since 0.1.0
 */
final class Content_Form {

	/**
	 * Parameter of the address that names the rules and the sender that were refused.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const AUDIENCE = 'intrapress_audience_refused';

	/**
	 * Parameter of the address that says what else was not done.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const REFUSED = 'intrapress_refused';

	/**
	 * Start of the key of a sender in the first parameter, since a rule can have the same key.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const SENDER = 'sender.';

	/**
	 * Boxes with the fields a type has of its own, by the type.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, class-string<Own_Fields>>
	 */
	private static array $fields = array();

	/**
	 * What was sent for the contents of this request, by their ID:
	 *
	 * - `sender`, `added`, `gone`: sender, and rules that come and go
	 * - `is_given`, `is_taken`, `order`: whether the audience comes by itself or is taken over, and the place a new content gets, see `Own_Fields::fill()`
	 * - `error`: why they were refused
	 * - `is_stopped`: whether nothing at all is stored because of that
	 * - `is_incomplete`: whether something else of the form could not be stored
	 * - `may_edit`: whether they might edit the content before
	 * - `was`, `before`: status it had, and the content as it was
	 * - `status`: the one that is held back until everything is stored
	 * - `is_out`: whether it would be out then
	 * - `data`: what WordPress is about to store
	 * - `is_begun`: whether it stores it now, or has
	 * - `is_stored`: whether sender and audience had their turn after that
	 * - `is_held`: whether it does not go live because fields of its own were refused
	 * - `exchange`: change of the audience
	 * - `level`: level of the hooks in which WordPress saves it, see `Exchange::level()`
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, array{sender: Scope|null, added: list<Rule>, gone: list<string>, is_given: bool, is_taken: bool, order?: int, error: WP_Error|null, is_stopped: bool, is_incomplete: bool, may_edit: bool, was: string, before: WP_Post, status: string|null, is_out: bool, data: mixed[], is_begun: bool, is_stored: bool, is_held: bool, exchange: Exchange, level: int}>
	 */
	private static array $sent = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'wp_insert_post_empty_content', array( self::class, 'check' ), PHP_INT_MAX, 2 );
		// The last step before `Publication::guard()`.
		add_filter( 'wp_insert_post_data', array( self::class, 'hold' ), PHP_INT_MAX - 1, 2 );
		add_action( 'pre_post_update', array( self::class, 'begin' ), PHP_INT_MAX, 2 );
		// The first hook after the text is stored in which a content can be saved. Whoever stores fields of a box asks later whether somebody may edit the content.
		add_action( 'post_updated', array( self::class, 'store' ), PHP_INT_MIN );
		add_action( 'wp_after_insert_post', array( self::class, 'finish' ), PHP_INT_MAX );
		add_filter( 'redirect_post_location', array( self::class, 'add_refused' ), 10, 2 );
		add_filter( 'removable_query_args', array( self::class, 'add_removable' ) );
		add_action( 'admin_notices', array( self::class, 'show_refused' ) );
		add_filter( 'default_hidden_meta_boxes', array( self::class, 'hide_boxes' ), 10, 2 );
	}

	/**
	 * Hides the box with the custom fields until somebody asks for it in the screen options, as WordPress does for posts and pages, but not for the types of plugins.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $boxes  IDs of the boxes; another plugin may have made something else of them.
	 * @param mixed $screen Screen.
	 * @return mixed
	 */
	public static function hide_boxes( mixed $boxes, mixed $screen = null ): mixed {
		if ( ! is_array( $boxes ) || ! $screen instanceof WP_Screen || null === self::fields( $screen->post_type ) ) {
			return $boxes;
		}
		return array( ...$boxes, 'postcustom' );
	}

	/**
	 * Shows the label of a field in a box, as WordPress does it in the box "Page Attributes".
	 *
	 * @since 0.1.0
	 *
	 * @param string $field_id ID of the field.
	 * @param string $text     Label.
	 */
	public static function show_label( string $field_id, string $text ): void {
		printf( '<p class="post-attributes-label-wrapper"><label class="post-attributes-label" for="%1$s">%2$s</label></p>', esc_attr( $field_id ), esc_html( $text ) );
	}

	/**
	 * Shows the title of a group of fields in a box, in line with the labels. A `legend` stands further right and closer to what is above it, and the plugin has no styles of its own.
	 *
	 * @since 0.1.0
	 *
	 * @param string $title_id ID of the title. The group names it with `aria-labelledby`.
	 * @param string $text     Title.
	 */
	public static function show_title( string $title_id, string $text ): void {
		printf( '<p class="post-attributes-label-wrapper"><span class="post-attributes-label" id="%1$s">%2$s</span></p>', esc_attr( $title_id ), esc_html( $text ) );
	}

	/**
	 * Has the fields of a type stored together with sender and audience. The content does not go live before, nor if they could not be stored. One that is there already for those it is meant for stays.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type   Post type.
	 * @param string $fields Class of the box.
	 *
	 * @phpstan-param class-string<Own_Fields> $fields
	 */
	public static function add_fields( string $type, string $fields ): void {
		self::$fields[ $type ] = $fields;
	}

	/**
	 * Returns the box with the fields a type has of its own.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Post type.
	 * @return class-string<Own_Fields>|null
	 */
	public static function fields( string $type ): ?string {
		return self::$fields[ $type ] ?? null;
	}

	/**
	 * Checks what was sent before anything is stored, and stops WordPress if a content that is out would reach people it is not meant for.
	 *
	 * Only the form hands over `post_ID`. Other plugins save the content as well while its fields are there, and so does WordPress itself for links to files.
	 *
	 * This is the only place at which WordPress can be stopped before it writes. It would store the picture and the terms even if the text was the old one. From here on nobody else changes the audience until it is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $is_empty Whether WordPress stores nothing.
	 * @param mixed $postarr  Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public static function check( mixed $is_empty, mixed $postarr ): mixed {
		$id   = is_array( $postarr ) && is_numeric( $postarr['ID'] ?? null ) ? (int) $postarr['ID'] : 0;
		$post = $id > 0 ? get_post( $id ) : null;
		$open = self::$sent[ $id ] ?? null;
		if ( ! is_array( $postarr ) || null === $post || ! isset( $postarr['post_ID'] ) ) {
			if ( null !== $open && Exchange::level() === $open['level'] ) {
				// WordPress is done with the form, whether it could store it or not. Now it saves the content once more by itself, for the links to files in it.
				$open['exchange']->end( false );
				self::$sent[ $id ]['is_begun'] = false;
				self::$sent[ $id ]['data']     = array();
				self::$sent[ $id ]['status']   = null;
			}

			return $is_empty;
		}
		// WordPress tries it once more without the characters the database did not take.
		( $open['exchange'] ?? null )?->end( $open['is_stored'] ?? false );
		unset( self::$sent[ $id ] );
		$sent    = (bool) $is_empty ? null : Audience_Box::sent( $id, $post->post_type );
		$nothing = array(
			'sender'   => null,
			'added'    => array(),
			'gone'     => array(),
			'is_given' => false,
			'is_taken' => false,
		);
		// The block editor stores the content with the REST API first, and sends the boxes of other plugins after it in a form that says nothing about the content.
		$is_whole = 'editpost' === ( $postarr['action'] ?? '' ) && ! isset( $_GET['meta-box-loader'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WordPress has checked the nonce of the form.
		if ( null === $sent && ! (bool) $is_empty && $is_whole && in_array( $post->post_type, Audiences::types(), true ) ) {
			// Another plugin has taken the box away. The rest of the form is stored in the same order.
			$sent = $nothing;
		}
		if ( null === $sent ) {
			return $is_empty;
		}
		if ( 'dopreview' === ( $postarr['wp-preview'] ?? '' ) ) {
			// For a preview WordPress saves the whole form of one's own draft, and the form stays open. Sender and audience wait until somebody saves: a page would move, and whoever takes a choice back in that form would seem to have changed nothing.
			$sent = $nothing;
		}
		$exchange = new Exchange( $id );
		$changes  = null !== $sent['sender'] || null !== self::rules( $sent ) || $sent['is_taken'];
		$status   = is_string( $postarr['post_status'] ?? null ) ? $postarr['post_status'] : 'draft';
		$own      = self::fields( $post->post_type );
		$error    = $changes ? $exchange->begin() : null;
		if ( $changes && null === $error ) {
			$filled = null === $own ? $sent : $own::fill( $id, $sent, $postarr );
			$error  = $filled instanceof WP_Error ? $filled : self::refusal( $id, $filled, $status );
			$sent   = $filled instanceof WP_Error ? $sent : $filled;
			if ( null === $sent['sender'] && null === self::rules( $sent ) ) {
				// What was to be taken over is what the content has.
				$exchange->release();
			}
		}
		$is_stopped = null !== $error && Publication::is_out( $post->post_status ) && Publication::is_out( $status );
		if ( null !== $error ) {
			$exchange->release();
		}
		if ( null !== $sent['sender'] ) {
			Tree_Changes::await_area( $id );
		}
		self::$sent[ $id ] = $sent + array(
			'error'         => $error,
			'is_stopped'    => $is_stopped,
			'is_incomplete' => false,
			// Asked before the audience changes. Without the old one a colleague of the author can lose the right by what they do here.
			'may_edit'      => current_user_can( 'edit_post', $id ),
			'was'           => $post->post_status,
			'before'        => $post,
			'status'        => null,
			'is_out'        => false,
			'data'          => array(),
			'is_begun'      => false,
			'is_stored'     => false,
			'is_held'       => false,
			'exchange'      => $exchange,
			'level'         => Exchange::level(),
		);
		if ( $is_stopped ) {
			self::keep_text( $post, $postarr );
		}

		return $is_stopped ? true : $is_empty;
	}

	/**
	 * Keeps what somebody has written as an autosave. WordPress offers it on the next page.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post    Content as it is stored.
	 * @param mixed[] $postarr Slashed data with the new text.
	 */
	private static function keep_text( WP_Post $post, array $postarr ): void {
		wp_create_post_autosave(
			array(
				'post_ID'   => $post->ID,
				'post_type' => $post->post_type,
			) + array_intersect_key( $postarr, array_flip( array( 'post_title', 'post_content', 'post_excerpt' ) ) )
		);
	}

	/**
	 * Holds the status back until everything about the content is stored, also that of one that is scheduled: its end is stored after its date. If it is out and stays so, the rules that go are taken away here.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data    Slashed data of the post; another plugin may have made something else of it.
	 * @param mixed $postarr Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public static function hold( mixed $data, mixed $postarr ): mixed {
		$id   = is_array( $postarr ) && is_numeric( $postarr['ID'] ?? null ) ? (int) $postarr['ID'] : 0;
		$sent = self::$sent[ $id ] ?? null;
		$post = is_array( $postarr ) && isset( $postarr['post_ID'] ) ? get_post( $id ) : null;
		if ( ! is_array( $data ) || null === $sent || null === $post || ! is_string( $data['post_status'] ?? null ) ) {
			return $data;
		}
		if ( Publication::refuses_type( $post, $data['post_type'] ?? null ) ) {
			// Nothing is stored.
			$sent['exchange']->end( false );
			unset( self::$sent[ $id ] );
			return $data;
		}
		if ( null === $sent['error'] && isset( $sent['order'] ) ) {
			$data['menu_order'] = $sent['order'];
		}
		self::$sent[ $id ]['data']  = $data;
		self::$sent[ $id ]['level'] = Exchange::level();
		$was                        = $post->post_status;
		$wanted                     = $data['post_status'];
		if ( 'trash' === $wanted && ! current_user_can( 'delete_post', $id ) ) {
			// `Publication` leaves it where it is.
			$wanted = $was;
		}
		if ( ! Publication::is_out( $wanted ) ) {
			return $data;
		}
		self::$sent[ $id ]['is_out'] = true;
		if ( $wanted === $was && 'future' !== $was ) {
			// If it was to become a draft, another plugin can keep it out here although its audience was refused.
			// Or it was to become a draft for nobody, and stays out.
			$error = $sent['error'] ?? self::refusal( $id, $sent ) ?? $sent['exchange']->take( $sent['gone'] );
			if ( null !== $error ) {
				self::$sent[ $id ]['error'] = $error;
				$data['post_status']        = 'draft';
			}

			return $data;
		}
		self::$sent[ $id ]['status'] = $wanted;
		if ( ! Publication::is_out( $was ) ) {
			return Publication::with_status( $data, $postarr, $post );
		}
		$data['post_status'] = 'draft';

		return $data;
	}

	/**
	 * Notes that WordPress stores the text of the form now: nothing comes in between any more.
	 *
	 * If another plugin saves the content right before, it does so in a hook of its own, and with something else. Both are asked, since a plugin that has caught an exception raises the level, and another one can change the text at the last moment.
	 *
	 * @since 0.1.0
	 *
	 * @param int   $post_id ID of the content.
	 * @param mixed $data    What is stored. Another plugin can fire the hook without it.
	 */
	public static function begin( int $post_id, mixed $data = null ): void {
		$sent = self::$sent[ $post_id ] ?? null;
		if ( null === $sent || array() === $sent['data'] || ! is_array( $data ) ) {
			return;
		}
		$texts = Publication::texts( wp_unslash( $sent['data'] ) );
		if ( Publication::has_kept_title( $post_id ) ) {
			unset( $texts['post_title'] );
		}
		if ( Exchange::level() === $sent['level'] || array() === array_diff_assoc( $texts, Publication::texts( $data ) ) ) {
			self::$sent[ $post_id ]['is_begun'] = true;
		}
	}

	/**
	 * Says why what was sent cannot be stored.
	 *
	 * @since 0.1.0
	 *
	 * @param int         $post_id ID of the content.
	 * @param mixed[]     $sent    What was sent.
	 * @param string|null $status  Status it gets, or null if it stays.
	 * @return WP_Error|null
	 *
	 * @phpstan-param array{sender: Scope|null, added: list<Rule>, gone: list<string>, ...} $sent
	 */
	private static function refusal( int $post_id, array $sent, ?string $status = null ): ?WP_Error {
		$rules = self::rules( $sent );

		return null === $sent['sender'] && null === $rules ? null : Editor::refusal( $post_id, $sent['sender'], $rules, Capabilities::may_send_as( $post_id ), $status );
	}

	/**
	 * Returns what the content is meant for then.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed[] $sent What was sent.
	 * @return Closure(string[]): list<Rule>|null Null if nothing of it changes.
	 *
	 * @phpstan-param array{added: list<Rule>, gone: list<string>, ...} $sent
	 */
	private static function rules( array $sent ): ?Closure {
		return array() === $sent['added'] && array() === $sent['gone'] ? null : Audiences::chosen( $sent['added'], $sent['gone'] );
	}

	/**
	 * Stores sender and audience right after the text, and has others store their fields. It does nothing the second time.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 */
	public static function store( int $post_id ): void {
		$sent = self::$sent[ $post_id ] ?? null;
		// If the request died right after the text was stored, the content is taken back with what it had.
		if ( null === $sent || $sent['is_stored'] || ! $sent['is_begun'] || Publication::is_withdrawn( $post_id ) ) {
			return;
		}
		self::$sent[ $post_id ]['is_stored'] = true;
		$rules                               = self::rules( $sent );
		if ( null === $sent['error'] && ( null !== $sent['sender'] || null !== $rules ) ) {
			$error                           = Editor::address( $post_id, $sent['sender'], $rules, Capabilities::may_send_as( $post_id ) );
			self::$sent[ $post_id ]['error'] = $error;
			if ( null === $error ) {
				$sent['exchange']->release();
			}
		}
		$own                                     = self::fields( (string) get_post_type( $post_id ) );
		self::$sent[ $post_id ]['is_incomplete'] = null !== $own && ! ( $sent['may_edit'] && $own::save( $post_id, $sent['is_out'] && Publication::is_out( $sent['was'] ) ) );
	}

	/**
	 * Gives the content its status after everybody else has stored what belongs to it.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 */
	public static function finish( int $post_id ): void {
		if ( Exchange::level() === ( self::$sent[ $post_id ]['level'] ?? null ) ) {
			self::end( $post_id );
		}
	}

	/**
	 * Ends the change of a content. It does nothing the second time.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 */
	private static function end( int $post_id ): void {
		$sent = self::$sent[ $post_id ] ?? null;
		if ( null === $sent ) {
			return;
		}
		self::$sent[ $post_id ]['status'] = null;
		$is_lost                          = ! $sent['is_stored'] && ! $sent['is_stopped'] && $sent['exchange']->has_new_text();
		// Also if WordPress has not stored the text at all: it does not say so.
		self::$sent[ $post_id ]['is_incomplete'] = $sent['is_incomplete'] || ( ! $sent['is_stored'] && ! $sent['is_stopped'] );
		// If WordPress could not store the text at all, the audience is that of before again.
		$sent['exchange']->end( $sent['is_stored'] || $is_lost );
		if ( null === $sent['status'] || null !== $sent['error'] || ! $sent['is_stored'] ) {
			return;
		}
		$was_out = Publication::is_out( $sent['was'] );
		// One that is there already still has what it needs. A refused field is no reason to take it offline.
		if ( ! $sent['is_incomplete'] || ( $was_out && ! Publication::goes_live( $sent['was'], $sent['status'] ) ) ) {
			Publication::finish( $post_id, $sent['status'], $sent['was'], Publication::planned( $sent['before'] ) );
			return;
		}
		self::$sent[ $post_id ]['is_held'] = true;
		if ( $was_out ) {
			Publication::restore( $sent['before'] );
		}
	}

	/**
	 * Hands on to the next page what was refused.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $location Address.
	 * @param int   $post_id  ID of the content that was saved.
	 * @return mixed
	 */
	public static function add_refused( mixed $location, int $post_id ): mixed {
		if ( ! is_string( $location ) ) {
			return $location;
		}
		self::end( $post_id );
		$sent = self::$sent[ $post_id ] ?? null;
		$text = Publication::text_with_other_type( $post_id );
		$post = get_post( $post_id );
		if ( null !== $text && null !== $post && array() !== $text ) {
			self::keep_text( $post, $text );
		}
		if ( null !== ( $sent['error'] ?? null ) ) {
			// Of the rules that go only these can be refused, or that none is left.
			$closed = Audiences::rules( array_filter( $sent['gone'], array( Rule::class, 'is_closed' ) ) );
			$tokens = array_map( static fn ( Rule $rule ): string => $rule->key(), array( ...$closed, ...$sent['added'] ) );
			// In front, since only some of them are read again.
			array_unshift( $tokens, null === $sent['sender'] ? '' : self::SENDER . Senders::key( $sent['sender'] ) );
			$location = add_query_arg( self::AUDIENCE, implode( ',', array( '0', ...array_filter( $tokens ) ) ), $location );
		}
		$own     = null === $sent || null === $post || ! $sent['is_stored'] ? null : self::fields( $post->post_type );
		$other   = null === $own ? array() : $own::refused( $post_id );
		$refused = array_keys(
			array_filter(
				array(
					'text'    => $sent['is_stopped'] ?? false,
					'publish' => null !== Publication::refusal_of( $post_id ),
					'title'   => Publication::has_kept_title( $post_id ),
					'type'    => null !== $text,
					'fields'  => ( $sent['is_incomplete'] ?? false ) && array() === $other,
					'draft'   => ( $sent['is_out'] ?? false ) && Publication::is_out( $sent['was'] ) && null !== $post && ! Publication::is_out( $post->post_status ),
				)
			)
		);

		if ( false === ( $sent['is_stored'] ?? true ) || null !== $text ) {
			// WordPress would say that it was updated.
			$location = remove_query_arg( 'message', $location );
		}

		$is_out = null !== $post && Publication::is_out( $post->post_status );
		// If sender or audience is refused, a draft stays one.
		$is_held = ( $sent['is_held'] ?? false ) || ( null !== ( $sent['error'] ?? null ) && $sent['is_out'] && ! Publication::is_out( $sent['was'] ) );
		// A refusal says so already, and of a draft the sentence for all fields does.
		$is_told = in_array( 'publish', $refused, true ) || ( in_array( 'fields', $refused, true ) && ! $is_out );
		$refused = array( ...$refused, ...$other, ...$is_held && ! $is_told ? array( 'held' ) : array() );

		return array() === $refused ? $location : add_query_arg( self::REFUSED, implode( ',', $refused ), $location );
	}

	/**
	 * Lets WordPress take the parameters out of the address after they were shown.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $names Names of parameters.
	 * @return mixed
	 */
	public static function add_removable( mixed $names ): mixed {
		return is_array( $names ) ? array( ...$names, self::AUDIENCE, self::REFUSED ) : $names;
	}

	/**
	 * Says what was not done, and why. The reasons are worked out again, so that nobody can make the page say something else with an address.
	 *
	 * @since 0.1.0
	 */
	public static function show_refused(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended, WordPress.Security.ValidatedSanitizedInput -- Nothing is changed; only known names and keys count.
		$keys  = $_GET[ self::AUDIENCE ] ?? null;
		$names = $_GET[ self::REFUSED ] ?? null;
		// phpcs:enable
		$post = get_post();
		if ( ( ! is_string( $keys ) && ! is_string( $names ) ) || 'post' !== get_current_screen()?->base || ! $post instanceof WP_Post || ( ! in_array( $post->post_type, Audiences::types(), true ) && 'type' !== $names ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$own   = self::fields( $post->post_type );
		$texts = is_string( $keys ) ? array( self::audience_text( $post, array_slice( explode( ',', $keys ), 0, Audiences::LIMIT + 2 ) ) ) : array();
		foreach ( array_unique( explode( ',', is_string( $names ) ? $names : '' ) ) as $name ) {
			$texts[] = match ( $name ) {
				'text'    => __( 'It is published, so nothing else was changed either: the new text would have reached the wrong people. What you have written is kept as an autosave.', 'intrapress' ),
				'publish' => self::publication_text( $post ),
				'title'   => __( 'What is published needs a title. The old one was kept.', 'intrapress' ),
				'fields'  => Publication::is_out( $post->post_status ) ? __( 'Not everything could be stored. Please look at what is here now.', 'intrapress' ) : __( 'Not everything could be stored. Please look at what is here now before you publish it.', 'intrapress' ),
				'type'    => __( 'The type was not changed, and nothing else was either: an audience belongs to the type, and without one everybody could read the text. What you have written is kept as an autosave.', 'intrapress' ),
				'held'    => Publication::goes_live( $post->post_status, 'publish' ) ? __( 'It was not published.', 'intrapress' ) : '',
				'draft'   => __( 'It is a draft now. Nobody it is meant for sees it until you publish it again.', 'intrapress' ),
				default   => null === $own ? '' : $own::explain( $name ),
			};
		}
		$texts = array_filter( $texts );
		if ( array() !== $texts ) {
			wp_admin_notice(
				'<p>' . implode( '</p><p>', array_map( 'esc_html', $texts ) ) . '</p>',
				array(
					'type'           => 'error',
					'paragraph_wrap' => false,
				)
			);
		}
	}

	/**
	 * Says why sender and audience were not changed.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post  $post Content.
	 * @param string[] $keys Keys of rules, and of the sender. A rule the content has was to be removed.
	 * @return string
	 */
	private static function audience_text( WP_Post $post, array $keys ): string {
		$before = Audiences::keys( $post->ID );
		$error  = $before instanceof WP_Error ? $before : null;
		if ( is_array( $before ) ) {
			$rules  = array_map( static fn ( Rule $rule ): string => $rule->key(), Audiences::rules( $keys ) );
			$sender = array_values( array_filter( $keys, static fn ( string $key ): bool => str_starts_with( $key, self::SENDER ) ) );
			$sender = array() === $sender ? null : Senders::from_key( substr( $sender[0], strlen( self::SENDER ) ) );
			$error  = self::refusal(
				$post->ID,
				array(
					'sender' => $sender,
					'added'  => Audiences::rules( array_diff( $rules, $before ) ),
					'gone'   => array_values( array_intersect( $rules, $before ) ),
				)
			);
		}
		$reason = null === $error ? __( 'Please try again.', 'intrapress' ) : self::reason( $error );

		return in_array( $post->post_type, Senders::types(), true )
			? sprintf( Senders::label( $post->post_type, 'sender_kept' ), $reason )
			/* translators: %s: reason, a whole sentence. */
			: sprintf( __( 'The audience was not changed. %s', 'intrapress' ), $reason );
	}

	/**
	 * Says why the content did not go live.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Content.
	 * @return string
	 */
	private static function publication_text( WP_Post $post ): string {
		if ( Publication::is_out( $post->post_status ) ) {
			return __( 'The status and the date were not changed.', 'intrapress' );
		}
		$error = Publication::obstacle( $post );

		/* translators: %s: reason, a whole sentence. */
		return sprintf( __( 'It was not published. %s', 'intrapress' ), null === $error ? __( 'Please try again.', 'intrapress' ) : self::reason( $error ) );
	}

	/**
	 * Returns the reason of a refusal without the place it has in a request to the REST API.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Error $error Refusal.
	 * @return string
	 */
	private static function reason( WP_Error $error ): string {
		$data   = $error->get_error_data();
		$params = is_array( $data ) && is_array( $data['params'] ?? null ) ? $data['params'] : array();
		$first  = reset( $params );

		return is_string( $first ) ? $first : $error->get_error_message();
	}
}
