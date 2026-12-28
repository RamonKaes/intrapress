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
use IntraPress\Audience\Authors;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Publication;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Capabilities;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Stores sender and audience from `Audience_Box`, and lets a content out after that.
 *
 * WordPress stores the text with its status first and asks the boxes after it. So the status is held back until all boxes have stored what is theirs. A content that is out already loses the rules that go before its new text is stored.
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
	 * What was sent for the contents of this request, by their ID: sender and rules, why they were refused, whether nothing at all is stored because of that, the status that is held back, whether sender and rules are stored, and how often
	 * the content is being saved right now. Other plugins save it once more while it is saved, and that is no new form.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, array{sender: Scope|null, added: list<Rule>, gone: list<string>, error: WP_Error|null, is_stopped: bool, status: string|null, is_stored: bool, depth: int}>
	 */
	private static array $sent = array();

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'wp_insert_post_empty_content', array( self::class, 'check' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( self::class, 'hold' ), 10, 2 );
		add_action( 'save_post', array( self::class, 'store' ) );
		add_action( 'wp_after_insert_post', array( self::class, 'finish' ), PHP_INT_MAX );
		add_action( 'add_meta_boxes', array( self::class, 'remove_author' ), PHP_INT_MAX );
		add_filter( 'redirect_post_location', array( self::class, 'add_refused' ), 10, 2 );
		add_filter( 'removable_query_args', array( self::class, 'add_removable' ) );
		add_action( 'admin_notices', array( self::class, 'show_refused' ) );
	}

	/**
	 * Takes the box for the author away from whoever may not choose another one.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Name of the post type.
	 */
	public static function remove_author( string $type ): void {
		if ( ! Authors::may_choose( $type ) ) {
			remove_meta_box( 'authordiv', $type, 'normal' );
		}
	}

	/**
	 * Checks what was sent before anything is stored, and stops WordPress if a content that is out would reach people it is not meant for.
	 *
	 * This is the only place at which WordPress can be stopped before it writes. It would store the picture and the terms even if the text was the old one.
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
		if ( ! is_array( $postarr ) || null === $post || ( self::$sent[ $id ]['depth'] ?? 0 ) > 0 ) {
			return $is_empty;
		}
		unset( self::$sent[ $id ] );
		$sent = Audience_Box::sent( $id, $post->post_type );
		if ( null === $sent ) {
			return $is_empty;
		}
		$error      = self::refusal( $id, $sent );
		$is_stopped = false;
		if ( Publication::is_out( $post->post_status ) && is_string( $postarr['post_status'] ?? null ) && Publication::is_out( $postarr['post_status'] ) ) {
			if ( null === $error && array() !== $sent['gone'] ) {
				$error = Editor::withhold( $id, $sent['gone'], Capabilities::may_send_as( $id ) );
			}
			$is_stopped = null !== $error;
		}
		self::$sent[ $id ] = $sent + array(
			'error'      => $error,
			'is_stopped' => $is_stopped,
			'status'     => null,
			'is_stored'  => false,
			'depth'      => 0,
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
		$text   = array_filter( array_intersect_key( $postarr, _wp_post_revision_fields( $post ) ), 'is_string' );
		$stored = $post->to_array();
		if ( array() !== array_filter( $text, static fn ( string $value, string $name ): bool => wp_unslash( $value ) !== $stored[ $name ], ARRAY_FILTER_USE_BOTH ) ) {
			wp_create_post_autosave(
				array(
					'post_ID'   => $post->ID,
					'post_type' => $post->post_type,
				) + $text
			);
		}
	}

	/**
	 * Holds the status back until everything about the content is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data    Slashed data of the post; another plugin may have made something else of it.
	 * @param mixed $postarr Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public static function hold( mixed $data, mixed $postarr ): mixed {
		$id   = is_array( $postarr ) && is_numeric( $postarr['ID'] ?? null ) ? (int) $postarr['ID'] : 0;
		$post = isset( self::$sent[ $id ] ) ? get_post( $id ) : null;
		if ( ! is_array( $data ) || ! is_array( $postarr ) || null === $post ) {
			return $data;
		}
		if ( 1 !== ++self::$sent[ $id ]['depth'] || ! is_string( $data['post_status'] ?? null ) ) {
			return $data;
		}
		$was    = $post->post_status;
		$wanted = $data['post_status'];
		// Whoever makes it private or schedules it takes it away from its readers. Only that need not wait.
		$is_less = Publication::is_live( $was ) && in_array( $wanted, array( 'private', 'future' ), true );
		if ( $wanted === $was || $is_less || ! Publication::is_out( $wanted ) ) {
			return $data;
		}
		self::$sent[ $id ]['status'] = $wanted;
		if ( ! Publication::is_out( $was ) ) {
			return Publication::with_status( $data, $postarr, $post );
		}
		$data['post_status'] = Publication::is_live( $was ) ? $was : 'draft';

		return $data;
	}

	/**
	 * Says why what was sent cannot be stored.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id ID of the content.
	 * @param mixed[] $sent    What was sent.
	 * @return WP_Error|null
	 *
	 * @phpstan-param array{sender: Scope|null, added: list<Rule>, gone: list<string>, ...} $sent
	 */
	private static function refusal( int $post_id, array $sent ): ?WP_Error {
		$rules = self::rules( $sent );

		return null === $sent['sender'] && null === $rules ? null : Editor::refusal( $post_id, $sent['sender'], $rules, Capabilities::may_send_as( $post_id ) );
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
	 * Stores sender and audience.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 */
	public static function store( int $post_id ): void {
		$sent = self::$sent[ $post_id ] ?? null;
		if ( null === $sent || $sent['is_stored'] ) {
			return;
		}
		self::$sent[ $post_id ]['is_stored'] = true;
		$rules                               = self::rules( $sent );
		if ( null === $sent['error'] && ( null !== $sent['sender'] || null !== $rules ) ) {
			self::$sent[ $post_id ]['error'] = Editor::address( $post_id, $sent['sender'], $rules, Capabilities::may_send_as( $post_id ) );
		}
	}

	/**
	 * Gives the content its status after everybody else has stored what belongs to it.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 */
	public static function finish( int $post_id ): void {
		if ( ( self::$sent[ $post_id ]['depth'] ?? 0 ) < 1 || --self::$sent[ $post_id ]['depth'] > 0 ) {
			return;
		}
		$sent = self::$sent[ $post_id ];
		if ( null !== $sent['status'] && null === $sent['error'] ) {
			self::$sent[ $post_id ]['depth'] = 1;
			Publication::finish( $post_id, $sent['status'] );
			self::$sent[ $post_id ]['depth'] = 0;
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
		$sent = self::$sent[ $post_id ] ?? null;
		if ( null !== ( $sent['error'] ?? null ) ) {
			// Of the rules that go only these can be refused, or that none is left.
			$closed   = Audiences::rules( array_filter( $sent['gone'], array( Rule::class, 'is_closed' ) ) );
			$tokens   = array_map( static fn ( Rule $rule ): string => $rule->key(), array( ...$closed, ...$sent['added'] ) );
			$tokens[] = null === $sent['sender'] ? '' : self::SENDER . Senders::key( $sent['sender'] );
			$location = add_query_arg( self::AUDIENCE, implode( ',', array( '0', ...array_filter( $tokens ) ) ), $location );
		}
		$refused = array_keys(
			array_filter(
				array(
					'text'    => $sent['is_stopped'] ?? false,
					'publish' => null !== Publication::refusal_of( $post_id ),
					'title'   => Publication::has_kept_title( $post_id ),
				)
			)
		);

		if ( $sent['is_stopped'] ?? false ) {
			// WordPress would say that it was updated.
			$location = remove_query_arg( 'message', $location );
		}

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
		if ( ( ! is_string( $keys ) && ! is_string( $names ) ) || 'post' !== get_current_screen()?->base || ! $post instanceof WP_Post || ! in_array( $post->post_type, Audiences::types(), true ) || ! current_user_can( 'edit_post', $post->ID ) ) {
			return;
		}
		$texts = is_string( $keys ) ? array( self::audience_text( $post, array_slice( explode( ',', $keys ), 0, 5 ) ) ) : array();
		foreach ( array_unique( explode( ',', is_string( $names ) ? $names : '' ) ) as $name ) {
			$texts[] = match ( $name ) {
				'text'    => __( 'It is published, so nothing else was changed either: the new text would have reached the wrong people. What you have written is kept as an autosave.', 'intrapress' ),
				'publish' => self::publication_text( $post ),
				'title'   => __( 'What is published needs a title. The old one was kept.', 'intrapress' ),
				default   => '',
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
			/* translators: %s: reason, a whole sentence. */
			? sprintf( __( 'Sender and audience were not changed. %s', 'intrapress' ), $reason )
			/* translators: %s: reason, a whole sentence. */
			: sprintf( __( 'The audience was not changed. %s', 'intrapress' ), $reason );
	}

	/**
	 * Says why the content did not go live.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Content.
	 * @return string Empty if it is out.
	 */
	private static function publication_text( WP_Post $post ): string {
		if ( Publication::is_out( $post->post_status ) ) {
			return '';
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
