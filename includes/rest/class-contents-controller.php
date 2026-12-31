<?php
/**
 * REST API for the contents that are checked before they go live.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Audience\Exchange;
use IntraPress\Audience\Field;
use IntraPress\Audience\Numbered_Addresses;
use IntraPress\Audience\Publication;
use IntraPress\Database\Lock;
use IntraPress\Visibility\Tree_Changes;
use stdClass;
use WP_Error;
use WP_Post;
use WP_REST_Request;
use WP_REST_Response;

defined( 'ABSPATH' ) || exit;

/**
 * The controller of WordPress, in another order: a content goes live last.
 *
 * WordPress stores the text with its status first, and sender, audience and other fields after it. Here the content as it will be is checked before anything is stored. If it goes live or gets another status, everything is stored while it
 * is a draft, and the status comes at the end. If it is out and stays so, it loses the rules that go before its new text is stored, and gets new ones after it. So at no moment does somebody see a text that is not meant for them.
 *
 * @since 0.1.0
 */
abstract class Contents_Controller extends Posts_Controller {

	/**
	 * Name of a value that goes through WordPress with the data of a request, and is not stored. Another plugin can save the same or another content in between, and that has none.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const MARK = 'intrapress_request';

	/**
	 * Texts of a content by the column: name of the field, and the longest text in characters, 0 for any. A column for texts takes 65,535 bytes, and a character has up to four.
	 *
	 * @since 0.1.0
	 *
	 * @var array<string, array{string, int}>
	 */
	private const TEXTS = array(
		'post_title'    => array( 'title', 16383 ),
		'post_content'  => array( 'content', 0 ),
		'post_excerpt'  => array( 'excerpt', 16383 ),
		'post_password' => array( 'password', 255 ),
	);

	/**
	 * Request that saves a content right now, or null while none does. The controller for autosaves uses this one as well, and saves no content.
	 *
	 * @since 0.1.0
	 *
	 * @var Content_Save|null
	 */
	private ?Content_Save $save = null;

	/**
	 * Says what a content lacks to be out, besides title, sender and audience.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request    Request.
	 * @param int             $post_id    ID of the content, or 0 for a new one.
	 * @param int|null        $start      Moment at which it goes live, as Unix time, or null if it is out already.
	 * @param bool            $is_planned Whether it was scheduled for that moment before.
	 * @return WP_Error|null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	abstract protected function missing( WP_REST_Request $request, int $post_id, ?int $start, bool $is_planned ): ?WP_Error;

	/**
	 * Stores the fields the type has of its own.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the content.
	 * @return WP_Error|null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	abstract protected function store( WP_REST_Request $request, int $post_id ): ?WP_Error;

	/**
	 * Returns what a content gets if a request does not say so. It counts as if it had been sent, so it is checked and stored like that.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param WP_Post|null    $before  Content as it is, or null for a new one.
	 * @return array<string, mixed>|WP_Error Values by the name of the parameter, or why it cannot be saved.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function defaults( WP_REST_Request $request, ?WP_Post $before ): array|WP_Error {
		return array();
	}

	/**
	 * Adds a content.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_item( $request ) {
		return $this->save( $request, null );
	}

	/**
	 * Changes a content.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_item( $request ) {
		$before = $this->get_post( is_numeric( $request['id'] ) ? (int) $request['id'] : 0 );

		return $before instanceof WP_Error ? $before : $this->save( $request, clone $before );
	}

	/**
	 * Saves a content with what it gets by itself. That goes into a copy, so the request stays as it was sent.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param WP_Post|null    $before  Content as it is, or null for a new one.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function save( WP_REST_Request $request, ?WP_Post $before ): WP_REST_Response|WP_Error {
		$is_filled = $this->has_defaults( $request, $before );
		if ( ! $is_filled ) {
			return $this->save_as_sent( $request, $before );
		}
		// Until the content is stored nobody else changes what they come from.
		if ( ! Lock::take() ) {
			return Lock::refusal();
		}
		$post_id    = $before->ID ?? 0;
		$is_awaited = Tree_Changes::is_awaited( $post_id );
		$sent       = $request->get_params();
		$defaults   = array();
		try {
			$defaults = $this->defaults( $request, $before );
			if ( $defaults instanceof WP_Error ) {
				return $defaults;
			}
			foreach ( $defaults as $name => $value ) {
				$request->set_param( $name, $value );
			}

			return $this->save_as_sent( $request, $before );
		} finally {
			// For whoever looks at the request afterwards, it is the one that was sent, with what other plugins have added.
			foreach ( is_array( $defaults ) ? array_keys( $defaults ) : array() as $name ) {
				if ( array_key_exists( $name, $sent ) ) {
					$request->set_param( $name, $sent[ $name ] );
				} else {
					unset( $request[ $name ] );
				}
			}
			if ( ! $is_awaited ) {
				Tree_Changes::forget_area( $post_id );
			}
			Lock::release();
		}
	}

	/**
	 * Tells whether `defaults()` has something to say about a request.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param WP_Post|null    $before  Content as it is, or null for a new one.
	 * @return bool
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	protected function has_defaults( WP_REST_Request $request, ?WP_Post $before ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter -- For the types that have some.
		return false;
	}

	/**
	 * Saves a content, and lets it out at the end.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param WP_Post|null    $before  Content as it is, or null for a new one.
	 * @return WP_REST_Response|WP_Error
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function save_as_sent( WP_REST_Request $request, ?WP_Post $before ): WP_REST_Response|WP_Error {
		$was    = $before->post_status ?? 'new';
		$wanted = $this->status_after( $request, $before );
		// With another date, what is scheduled is checked with the new end, which is stored later.
		$is_moved = 'future' === $was && ! self::is_planned( $request, $before );
		$is_held  = Publication::is_out( $wanted ) && ( $wanted !== $was || $is_moved );
		$id       = $before->ID ?? 0;
		$save     = new Content_Save( $request, $id, $wanted, $is_held, new Exchange( $id ) );
		$response = $this->write( $save, $before );
		if ( $response instanceof WP_Error ) {
			$is_told = $save->is_stored && ( $is_held || Publication::is_out( $was ) );

			return $is_told ? $this->explain( $response, get_post( $save->post_id ) ) : $response;
		}
		if ( ! $is_held ) {
			return $response;
		}

		$error = Publication::finish( $save->post_id, $wanted, $was, null === $before ? '' : Publication::planned( $before ) );
		$post  = get_post( $save->post_id );
		if ( null !== $error || ! $post instanceof WP_Post ) {
			return $this->explain( $error ?? new WP_Error( 'rest_post_invalid_id', __( 'The content is gone.', 'intrapress' ), array( 'status' => 404 ) ), $post );
		}
		// WordPress has made its answer before the content went live. As there, another plugin can have made something else of it.
		$answer = rest_ensure_response( $this->prepare_item_for_response( $post, $request ) );
		if ( $answer instanceof WP_Error ) {
			return $answer;
		}
		$answer->set_status( $response->get_status() );
		$answer->set_headers( $response->get_headers() );

		return $answer;
	}

	/**
	 * Has WordPress store a content, as a draft if it goes out or gets another status. Another plugin can send a request of its own in between, and WordPress has one controller for both.
	 *
	 * @since 0.1.0
	 *
	 * @param Content_Save $save   State of the request.
	 * @param WP_Post|null $before Content as it is, or null for a new one.
	 * @return WP_REST_Response|WP_Error
	 */
	private function write( Content_Save $save, ?WP_Post $before ): WP_REST_Response|WP_Error {
		$request    = $save->request;
		$outer      = $this->save;
		$this->save = $save;
		$status     = $request['status'];
		if ( $save->is_held ) {
			$request->set_param( 'status', 'pending' === $before?->post_status ? 'pending' : 'draft' );
		}
		add_filter( 'wp_insert_post_empty_content', array( $this, 'begin' ), PHP_INT_MAX, 2 );
		// The last step before `Publication::guard()`.
		add_filter( 'wp_insert_post_data', array( $this, 'hold' ), PHP_INT_MAX - 1, 2 );
		add_action( "save_post_$this->post_type", array( $this, 'store_early' ), PHP_INT_MIN, 2 );
		add_action( "rest_insert_$this->post_type", array( $this, 'store_fields' ), PHP_INT_MIN, 2 );
		try {
			$response = null === $before ? parent::create_item( $request ) : parent::update_item( $request );
		} finally {
			if ( null === $outer ) {
				remove_filter( 'wp_insert_post_empty_content', array( $this, 'begin' ), PHP_INT_MAX );
				remove_filter( 'wp_insert_post_data', array( $this, 'hold' ), PHP_INT_MAX - 1 );
				remove_action( "save_post_$this->post_type", array( $this, 'store_early' ), PHP_INT_MIN );
				remove_action( "rest_insert_$this->post_type", array( $this, 'store_fields' ), PHP_INT_MIN );
			}
			$this->save = $outer;
			$save->exchange->end( $save->is_stored );
			if ( $save->is_held ) {
				$request->set_param( 'status', $status );
			}
		}

		// If the text was not stored because of the audience, WordPress knows only that it was not.
		return $response instanceof WP_Error && ! $save->is_stored && null !== $save->failure ? $save->failure : $response;
	}

	/**
	 * Keeps others from changing the audience, and takes back what is out from those who should no longer get it. It is the last moment at which WordPress can be stopped before it stores the text.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $is_empty Whether WordPress stores nothing.
	 * @param mixed $postarr  Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public function begin( mixed $is_empty, mixed $postarr ): mixed {
		$save = $this->save;
		if ( (bool) $is_empty || null === $save || ! is_array( $postarr ) || ! isset( $postarr[ self::MARK ] ) ) {
			return $is_empty;
		}
		$save->level = Exchange::level();
		if ( ! isset( $save->request[ Field::NAME ] ) && ! isset( $save->request[ Field::SENDER ] ) ) {
			return $is_empty;
		}
		$save->failure = $save->exchange->begin();
		if ( null === $save->failure && Publication::is_out( $save->wanted ) && ! $save->is_held ) {
			$gone          = Field::gone( $save->request, $save->post_id );
			$save->failure = $gone instanceof WP_Error ? $gone : $save->exchange->take( $gone );
		}

		return null === $save->failure ? $is_empty : true;
	}

	/**
	 * Holds the status back if another plugin lets the content out here, before its new audience is stored. If it changes the type, nothing is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data    Slashed data of the post; another plugin may have made something else of it.
	 * @param mixed $postarr Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public function hold( mixed $data, mixed $postarr ): mixed {
		$save = $this->save;
		if ( null === $save || ! is_array( $data ) || ! is_array( $postarr ) || ! isset( $postarr[ self::MARK ] ) ) {
			return $data;
		}
		$post = $save->post_id > 0 ? get_post( $save->post_id ) : null;
		if ( null !== $post && Publication::refuses_type( $post, $data['post_type'] ?? null ) ) {
			$save->failure = new WP_Error( 'intrapress_type_kept', __( 'The type was not changed, and nothing else was either: an audience belongs to the type, and without one everybody could read the text.', 'intrapress' ), array( 'status' => 400 ) );
			// WordPress goes on with the picture and the custom fields.
			$request = $save->request;
			foreach ( array_diff( array_keys( $request->get_params() ), array( 'id', 'context' ) ) as $name ) {
				unset( $request[ $name ] );
			}

			return $data;
		}
		$is_out = is_string( $data['post_status'] ?? null ) && Publication::is_out( $data['post_status'] );
		if ( $is_out && ( $save->is_held || ! Publication::is_out( $save->wanted ) ) ) {
			$data['post_status'] = 'pending' === $post?->post_status ? 'pending' : 'draft';
		}

		return $data;
	}

	/**
	 * Adds to a refusal what has become of the content. Its text is saved, and a later step failed.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Error     $error Refusal.
	 * @param WP_Post|null $post  Content as it is stored now.
	 * @return WP_Error
	 */
	private function explain( WP_Error $error, ?WP_Post $post ): WP_Error {
		if ( null === $post || Publication::is_out( $post->post_status ) ) {
			return $error;
		}

		/* translators: %s: reason, a whole sentence. */
		return new WP_Error( $error->get_error_code(), sprintf( __( '%s It is saved as a draft.', 'intrapress' ), $error->get_error_message() ), $error->get_error_data() );
	}

	/**
	 * Returns the status a content will have, as WordPress works it out from status and date.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param WP_Post|null    $before  Content as it is, or null for a new one.
	 * @return string
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function status_after( WP_REST_Request $request, ?WP_Post $before ): string {
		$status = $request['status'] ?? $before->post_status ?? 'draft';
		if ( ! is_string( $status ) || null === get_post_status_object( $status ) ) {
			return 'draft';
		}
		if ( ! in_array( $status, array( 'publish', 'future' ), true ) ) {
			return $status;
		}

		return self::start( $request, $before ) - time() >= MINUTE_IN_SECONDS ? 'future' : 'publish';
	}

	/**
	 * Returns the moment at which a content goes live.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param WP_Post|null    $before  Content as it is, or null for a new one.
	 * @return int Unix time, now if there is no date.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function start( WP_REST_Request $request, ?WP_Post $before ): int {
		foreach ( array(
			'date'     => false,
			'date_gmt' => true,
		) as $name => $is_utc ) {
			$date = $request[ $name ];
			if ( is_string( $date ) && '' !== $date ) {
				$dates = rest_get_date_with_gmt( $date, $is_utc );

				return is_array( $dates ) ? (int) strtotime( "$dates[1] UTC" ) : time();
			}
		}
		// Without one, a content that has none gets that of the moment at which it is published.
		$has_none = null === $before || '0000-00-00 00:00:00' === $before->post_date_gmt || $request->has_param( 'date' ) || $request->has_param( 'date_gmt' );

		return $has_none ? time() : (int) strtotime( "$before->post_date_gmt UTC" );
	}

	/**
	 * Tells whether a content goes live at the moment for which it was scheduled before.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param WP_Post|null    $before  Content as it is, or null for a new one.
	 * @return bool
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private static function is_planned( WP_REST_Request $request, ?WP_Post $before ): bool {
		return 'future' === $before?->post_status && self::start( $request, $before ) === (int) strtotime( "$before->post_date_gmt UTC" );
	}

	/**
	 * Checks a content before it is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return stdClass|WP_Error
	 */
	protected function prepare_item_for_database( $request ) {
		$post = parent::prepare_item_for_database( $request );
		if ( $post instanceof WP_Error ) {
			return $post;
		}
		if ( Numbered_Addresses::has( $this->post_type ) ) {
			// The address has the ID. WordPress would look for a free slug for a new draft, with an ID it does not have yet.
			unset( $post->post_name );
		}
		$id    = isset( $post->ID ) && is_numeric( $post->ID ) ? (int) $post->ID : 0;
		$title = isset( $post->post_title ) && is_string( $post->post_title ) ? $post->post_title : null;
		foreach ( self::TEXTS as $column => list( $name, $limit ) ) {
			$text    = get_object_vars( $post )[ $column ] ?? '';
			$refusal = self::text_refusal( is_string( $text ) ? $text : '', $limit );
			if ( '' !== $refusal ) {
				return self::invalid( $name, $refusal );
			}
		}

		if ( $request !== $this->save?->request ) {
			// An autosave can come from another plugin while a content is saved.
			return $post;
		}
		$post->{ self::MARK } = '1';

		return $this->check( $request, $id, $title, $this->save->wanted ) ?? $post;
	}

	/**
	 * Checks a content as it will be.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the content, or 0 for a new one.
	 * @param string|null     $title   New title, or null if it stays.
	 * @param string          $wanted  Status it will have.
	 * @return WP_Error|null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	private function check( WP_REST_Request $request, int $post_id, ?string $title, string $wanted ): ?WP_Error {
		$before = $post_id > 0 ? get_post( $post_id ) : null;
		$was    = $before->post_status ?? 'new';
		if ( ( 'trash' === $was ) !== ( 'trash' === $wanted ) && ! current_user_can( 'delete_post', $post_id ) ) {
			return new WP_Error( 'rest_cannot_delete', __( 'Sorry, you are not allowed to move this to the Trash or out of it.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) );
		}
		if ( ! Publication::is_out( $wanted ) ) {
			return null;
		}
		list( $sender, $areas ) = Field::after( $request, $post_id );

		$start      = Publication::start( $was, $wanted, gmdate( 'Y-m-d H:i:s', self::start( $request, $before ) ) );
		$is_planned = 'private' !== $wanted && self::is_planned( $request, $before );

		return Publication::refusal( $this->post_type, $title ?? $before->post_title ?? '', $sender, $areas ) ?? $this->missing( $request, $post_id, $start, $is_planned );
	}

	/**
	 * Stores the fields right after the text, before another plugin asks whether somebody may edit the content.
	 *
	 * @since 0.1.0
	 *
	 * @param int     $post_id ID of the content.
	 * @param WP_Post $post    Content.
	 */
	public function store_early( int $post_id, WP_Post $post ): void {
		// Another plugin can save a content in between.
		if ( null !== $this->save && Exchange::level() === $this->save->level && in_array( $this->save->post_id, array( 0, $post_id ), true ) ) {
			$this->store_fields( $post, $this->save->request );
		}
	}

	/**
	 * Stores the fields of the type, sender and audience. WordPress stores custom fields after this and stops if one of them is refused; a content that is out would be left without its audience.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post         $post    Content.
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function store_fields( WP_Post $post, WP_REST_Request $request ): void {
		$save = $this->save;
		if ( null === $save || $save->is_stored || null !== $save->failure || $request !== $save->request ) {
			return;
		}
		$save->is_stored = true;
		$save->post_id   = $post->ID;
		$failure         = $this->store( $request, $post->ID );
		$error           = Field::store( $request, $post );
		$save->failure   = $error ?? $failure;
		if ( null === $error ) {
			$save->exchange->release();
		}
	}

	/**
	 * Says what could not be stored, and has the fields of other plugins stored.
	 *
	 * @since 0.1.0
	 *
	 * @param object          $data_object Content.
	 * @param WP_REST_Request $request     Request.
	 * @return true|WP_Error
	 */
	protected function update_additional_fields_for_object( $data_object, $request ) {
		if ( ! $data_object instanceof WP_Post ) {
			return true;
		}
		$rest = clone $request;
		unset( $rest[ Field::NAME ], $rest[ Field::SENDER ] );

		return $this->save->failure ?? parent::update_additional_fields_for_object( $data_object, $rest );
	}

	/**
	 * Checks the name of a template. WordPress stops with an error of PHP if it is no text.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed           $template Name.
	 * @param WP_REST_Request $request  Request.
	 * @return true|WP_Error
	 */
	public function check_template( $template, $request ) {
		return is_string( $template ) ? parent::check_template( $template, $request ) : self::invalid( 'template', __( 'The name of a template is a text.', 'intrapress' ) );
	}

	/**
	 * Prepares a content for the answer.
	 *
	 * WordPress adds one to the length of the excerpt, and stops with an error of PHP if it is no number then. It looks at it in lists as well, where it checks it nowhere.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post         $item    Content.
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function prepare_item_for_response( $item, $request ) {
		$length = $request['excerpt_length'];
		if ( null !== $length && ( ! is_int( $length ) || PHP_INT_MAX === $length ) ) {
			unset( $request['excerpt_length'] );
		}

		$response = parent::prepare_item_for_response( $item, $request );
		// In a list WordPress takes whatever another plugin makes of an answer.
		$data = $response instanceof WP_REST_Response ? $response->get_data() : null;
		if ( is_array( $data ) && isset( $data['slug'] ) && Numbered_Addresses::has( $this->post_type ) ) {
			// A content that was only opened has none yet, and the block editor would show one made from the title.
			$data['slug'] = (string) $item->ID;
			$response->set_data( $data );
		}

		return $response;
	}
}
