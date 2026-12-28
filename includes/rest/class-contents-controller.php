<?php
/**
 * REST API for the contents that are checked before they go live.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\REST;

use IntraPress\Audience\Field;
use IntraPress\Audience\Publication;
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
	 * Status the content gets that is being saved, or null while none is. The controller for autosaves uses this one as well, and saves no content.
	 *
	 * @since 0.1.0
	 *
	 * @var string|null
	 */
	private ?string $wanted = null;

	/**
	 * Whether the content that is being saved is a draft until everything is stored.
	 *
	 * @since 0.1.0
	 *
	 * @var bool
	 */
	private bool $is_held = false;

	/**
	 * ID of the content whose text was stored last, or 0 if none was in this request.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private int $saved = 0;

	/**
	 * Why its fields could not be stored.
	 *
	 * @since 0.1.0
	 *
	 * @var WP_Error|null
	 */
	private ?WP_Error $failure = null;

	/**
	 * Says what a content lacks to be out, besides title, sender and audience.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @param int             $post_id ID of the content, or 0 for a new one.
	 * @param int|null        $start   Moment at which it goes live, as Unix time, or null if it is out already.
	 * @return WP_Error|null
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	abstract protected function missing( WP_REST_Request $request, int $post_id, ?int $start ): ?WP_Error;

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
	private function save( WP_REST_Request $request, ?WP_Post $before ): WP_REST_Response|WP_Error {
		// Another plugin can send a request of its own while this one is carried out, and WordPress has one controller for both.
		$outer        = array( $this->wanted, $this->is_held, $this->saved, $this->failure );
		$is_outer     = false === has_action( "rest_insert_$this->post_type", array( $this, 'store_fields' ) );
		$was          = $before->post_status ?? 'new';
		$this->wanted = $this->status_after( $request, $before );
		// With another date, what is scheduled is checked with the new end, which is stored later.
		$is_moved      = 'future' === $was && null !== $before && self::start( $request, $before ) !== (int) strtotime( "$before->post_date_gmt UTC" );
		$last          = Publication::is_out( $this->wanted ) && ( $this->wanted !== $was || $is_moved ) ? $this->wanted : null;
		$sent          = $request['status'];
		$this->is_held = null !== $last;
		$this->saved   = 0;
		$this->failure = null;
		if ( null !== $last ) {
			$request->set_param( 'status', 'pending' === $was ? $was : 'draft' );
		}
		add_action( "rest_insert_$this->post_type", array( $this, 'store_fields' ), PHP_INT_MIN, 2 );
		try {
			$response = null === $before ? parent::create_item( $request ) : parent::update_item( $request );
		} finally {
			if ( $is_outer ) {
				remove_action( "rest_insert_$this->post_type", array( $this, 'store_fields' ), PHP_INT_MIN );
			}
			$saved = $this->saved;
			list( $this->wanted, $this->is_held, $this->saved, $this->failure ) = $outer;
			if ( null !== $last ) {
				$request->set_param( 'status', $sent );
			}
		}
		if ( null === $last ) {
			return $response;
		}
		if ( $response instanceof WP_Error ) {
			return $saved > 0 ? $this->explain( $response, get_post( $saved ) ) : $response;
		}

		$error = Publication::finish( $saved, $last, $was );
		$post  = get_post( $saved );
		if ( null !== $error || ! $post instanceof WP_Post ) {
			return $this->explain( $error ?? new WP_Error( 'rest_post_invalid_id', __( 'The content is gone.', 'intrapress' ), array( 'status' => 404 ) ), $post );
		}
		// WordPress has made its answer before the content went live.
		$answer = $this->prepare_item_for_response( $post, $request );
		$answer->set_status( $response->get_status() );
		$answer->set_headers( $response->get_headers() );

		return $answer;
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
		$id    = isset( $post->ID ) && is_numeric( $post->ID ) ? (int) $post->ID : 0;
		$title = isset( $post->post_title ) && is_string( $post->post_title ) ? $post->post_title : null;
		foreach ( self::TEXTS as $column => list( $name, $limit ) ) {
			$text    = get_object_vars( $post )[ $column ] ?? '';
			$refusal = self::text_refusal( is_string( $text ) ? $text : '', $limit );
			if ( '' !== $refusal ) {
				return self::invalid( $name, $refusal );
			}
		}

		return null === $this->wanted ? $post : $this->check( $request, $id, $title, $this->wanted ) ?? $post;
	}

	/**
	 * Checks a content as it will be, and takes back what is out from those who should no longer get it. It is the last step before the text is stored.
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

		return Publication::refusal( $this->post_type, $title ?? $before->post_title ?? '', $sender, $areas )
			?? $this->missing( $request, $post_id, Publication::start( $was, $wanted, gmdate( 'Y-m-d H:i:s', self::start( $request, $before ) ) ) )
			?? ( Publication::is_out( $was ) && ! $this->is_held ? Field::withhold( $request, $post_id ) : null );
	}

	/**
	 * Stores the fields of the type, sender and audience right after the text. WordPress stores custom fields next and stops if one of them is refused; a content that is out would be left without its audience.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post         $post    Content.
	 * @param WP_REST_Request $request Request.
	 *
	 * @phpstan-param WP_REST_Request<array<string, mixed>> $request
	 */
	public function store_fields( WP_Post $post, WP_REST_Request $request ): void {
		if ( null === $this->wanted || $this->saved > 0 ) {
			// Another plugin saves one more content in between.
			return;
		}
		$this->saved   = $post->ID;
		$this->failure = $this->store( $request, $post->ID ) ?? Field::store( $request, $post );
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

		return $this->failure ?? parent::update_additional_fields_for_object( $data_object, $rest );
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

		return parent::prepare_item_for_response( $item, $request );
	}
}
