<?php
/**
 * What a content needs to go live.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audience;

use Closure;
use IntraPress\Capabilities;
use IntraPress\Permissions\Scope;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

/**
 * Holds that nothing goes live without a title, a sender, an audience and the right for all of them, on every way WordPress saves a post.
 *
 * What counts is what is stored at that moment. So whoever saves sender and audience together with the content stores all of it while it still is a draft, and changes the status last, with
 * `finish()`. Otherwise other plugins would hear that something was published which nobody may see yet, and if the request died in between, it would be out without an end, or for the wrong people.
 *
 * What is refused stays as it was, or is a draft if it is new. `wp_update_post()` can give no reason, so `refusal_of()` does.
 *
 * Changes without a person, such as those of cron or WP-CLI without `--user`, are not asked, as everywhere in the plugin.
 *
 * @since 0.1.0
 */
final class Publication {

	/**
	 * Argument of `register_post_type()`. Its value is a function that says what else a content of this type needs. It gets the ID of the content, the moment at which it goes live, or null if it is
	 * out already and only gets another status, and whether it was scheduled for that moment before. It returns a `WP_Error` or null.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	public const ARGUMENT = 'intrapress_publication';

	/**
	 * Statuses in which nobody but those who write it see a content. Every other one counts as out, also one of another plugin.
	 *
	 * @since 0.1.0
	 *
	 * @var list<string>
	 */
	private const NOT_OUT = array( 'new', 'auto-draft', 'draft', 'pending', 'trash' );

	/**
	 * Why a content was not saved with the status somebody wanted, by its ID.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, WP_Error>
	 */
	private static array $refused = array();

	/**
	 * Contents that keep their old title in this request, since they are out and would have none, by their ID.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, true>
	 */
	private static array $kept_title = array();

	/**
	 * Contents that keep their type in this request, since they would lose their audience with it, by their ID.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, array<string, string>> With the new text, slashed, as it was handed to WordPress.
	 */
	private static array $kept_type = array();

	/**
	 * Status the contents had that are a draft only while they are saved, by their ID.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, string>
	 */
	private static array $before = array();

	/**
	 * Moments for which contents were scheduled that are a draft only while they are saved, in UTC, by their ID.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, string>
	 */
	private static array $planned = array();

	/**
	 * Contents that `withdraw()` takes back right now, by their ID.
	 *
	 * @since 0.1.0
	 *
	 * @var array<int, true>
	 */
	private static array $withdrawn = array();

	/**
	 * Registers the hooks. That for the data comes last, so that nobody changes the status after it was checked.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'wp_insert_post_empty_content', array( self::class, 'refuse_type' ), 10, 2 );
		add_filter( 'wp_insert_post_data', array( self::class, 'guard' ), PHP_INT_MAX, 2 );
		add_action( 'save_post', array( self::class, 'name_refused' ), PHP_INT_MIN, 3 );
	}

	/**
	 * Tells whether contents of a type are checked before they go live.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Name of the post type.
	 * @return bool
	 */
	public static function concerns( string $type ): bool {
		return null !== self::check_of( $type );
	}

	/**
	 * Returns the function a type has named.
	 *
	 * @since 0.1.0
	 *
	 * @param string $type Name of the post type.
	 * @return Closure|null
	 */
	private static function check_of( string $type ): ?Closure {
		$check = get_object_vars( get_post_type_object( $type ) ?? new \stdClass() )[ self::ARGUMENT ] ?? null;

		return is_callable( $check ) ? Closure::fromCallable( $check ) : null;
	}

	/**
	 * Tells whether a content with a status is out, or will be by itself.
	 *
	 * @since 0.1.0
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	public static function is_out( string $status ): bool {
		return ! in_array( $status, self::NOT_OUT, true );
	}

	/**
	 * Tells whether a content with a status is there already for those it is meant for. One that is scheduled is not yet.
	 *
	 * @since 0.1.0
	 *
	 * @param string $status Status.
	 * @return bool
	 */
	public static function is_live( string $status ): bool {
		return self::is_out( $status ) && 'future' !== $status;
	}

	/**
	 * Tells whether another status lets a content out to those it is meant for, now or by itself later. A private one is not there for them yet, and one that was scheduled would go out later only.
	 *
	 * @since 0.1.0
	 *
	 * @param string $was    Status it has.
	 * @param string $status Status it gets.
	 * @return bool
	 */
	public static function goes_live( string $was, string $status ): bool {
		return self::is_out( $status ) && 'private' !== $status && ( ! self::is_out( $was ) || 'private' === $was || ( 'future' === $was && 'future' !== $status ) );
	}

	/**
	 * Tells whether a content must not lose its last rule: it is out and would be there for nobody.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return bool
	 */
	public static function needs_audience( int $post_id ): bool {
		$post = get_post( $post_id );

		return null !== $post && self::concerns( $post->post_type ) && self::is_out( $post->post_status );
	}

	/**
	 * Says what is missing for a content to go live, or who may not let it out.
	 *
	 * @since 0.1.0
	 *
	 * @param string              $type   Name of the post type.
	 * @param string              $title  Title.
	 * @param Scope|WP_Error|null $sender Sender, null if there is none, or why it is not known.
	 * @param Scope[]|WP_Error    $areas  Areas it is meant for, or why they are not known.
	 * @return WP_Error|null Null if whoever is logged in may publish it.
	 *
	 * @phpstan-param list<Scope>|WP_Error $areas
	 */
	public static function refusal( string $type, string $title, Scope|WP_Error|null $sender, array|WP_Error $areas ): ?WP_Error {
		return match ( true ) {
			! self::is_title( $title )  => self::missing( 'title', __( 'Add a title before you publish. Lists and links show nothing else.', 'intrapress' ) ),
			$sender instanceof WP_Error => $sender,
			null === $sender            => self::missing( 'sender', Senders::label( $type, 'sender_missing' ) ),
			$areas instanceof WP_Error  => $areas,
			array() === $areas          => self::missing( 'audience', __( 'Choose for whom it is meant before you publish. Without an audience nobody sees it.', 'intrapress' ) ),
			! Capabilities::may_address( Audiences::module( $type ), $sender )( $areas ) => new WP_Error( 'intrapress_cannot_publish', __( 'Sorry, you are not allowed to publish this in the name of its area for everybody it is meant for.', 'intrapress' ), array( 'status' => rest_authorization_required_code() ) ),
			default                     => null,
		};
	}

	/**
	 * Tells whether a text is a title: something is left without tags and spaces.
	 *
	 * @since 0.1.0
	 *
	 * @param string $title Text.
	 * @return bool
	 */
	private static function is_title( string $title ): bool {
		return '' !== trim( html_entity_decode( wp_strip_all_tags( $title ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), " \n\r\t\v\0\u{A0}\u{200B}" );
	}

	/**
	 * Returns the refusal of a content that lacks something.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name   Name of the field in the REST API.
	 * @param string $reason Reason, a whole sentence.
	 * @return WP_Error
	 */
	public static function missing( string $name, string $reason ): WP_Error {
		return new WP_Error(
			'intrapress_cannot_publish',
			$reason,
			array(
				'status' => 400,
				'params' => array( $name => $reason ),
			)
		);
	}

	/**
	 * Stores nothing at all if a content would get another type and one of the two is checked here.
	 *
	 * It would be open to everybody with a type without an audience, and would have come out without this check the other way round.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $is_empty Whether WordPress stores nothing.
	 * @param mixed $postarr  Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public static function refuse_type( mixed $is_empty, mixed $postarr ): mixed {
		$postarr = is_array( $postarr ) ? $postarr : array();
		$old     = is_numeric( $postarr['ID'] ?? null ) && (int) $postarr['ID'] > 0 ? get_post( (int) $postarr['ID'] ) : null;
		if ( null === $old || ! self::refuses_type( $old, $postarr['post_type'] ?? null ) ) {
			return $is_empty;
		}
		self::$kept_type[ $old->ID ] = self::texts( $postarr );

		return true;
	}

	/**
	 * Tells whether somebody gives a content another type, and one of the two is checked here. Then it stays as it is.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $old  Content as it is stored.
	 * @param mixed   $type New type.
	 * @return bool
	 */
	public static function refuses_type( WP_Post $old, mixed $type ): bool {
		return is_string( $type ) && $old->post_type !== $type && is_user_logged_in() && ( self::concerns( $type ) || self::concerns( $old->post_type ) );
	}

	/**
	 * Returns the texts of a content.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed[] $data Data of the post.
	 * @return array<string, string> By their columns.
	 */
	public static function texts( array $data ): array {
		return array_filter( array_intersect_key( $data, array_flip( array( 'post_title', 'post_content', 'post_excerpt' ) ) ), 'is_string' );
	}

	/**
	 * Checks a change of the status with what is stored about the content, and another date of one that is scheduled.
	 *
	 * WordPress asks its callers for the right to publish, but not to withdraw what is published. It does not ask either who writes the Trash into a form as status. That needs the right to delete, as
	 * the way out of it does.
	 *
	 * A plugin can give a content another type here, after `refuse_type()`. Then it stays as it is.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $data    Slashed data of the post; another plugin may have made something else of it.
	 * @param mixed $postarr Slashed data as it was handed to WordPress.
	 * @return mixed
	 */
	public static function guard( mixed $data, mixed $postarr ): mixed {
		if ( ! is_array( $data ) || ! is_user_logged_in() ) {
			return $data;
		}
		$postarr = is_array( $postarr ) ? $postarr : array();
		$id      = is_numeric( $postarr['ID'] ?? null ) ? (int) $postarr['ID'] : 0;
		$old     = $id > 0 ? get_post( $id ) : null;
		$type    = is_string( $data['post_type'] ?? null ) ? $data['post_type'] : '';
		if ( null !== $old && self::refuses_type( $old, $type ) ) {
			self::$kept_type[ $id ] = self::texts( $data );

			return array_intersect_key( (array) wp_slash( $old->to_array() ), $data ) + $data;
		}
		if ( ! self::concerns( $type ) ) {
			return $data;
		}
		$was   = $old->post_status ?? 'new';
		$new   = is_string( $data['post_status'] ?? null ) ? $data['post_status'] : '';
		$title = is_string( $data['post_title'] ?? null ) ? wp_unslash( $data['post_title'] ) : '';
		$date  = self::date( $data['post_date'] ?? null, $data['post_date_gmt'] ?? null );
		// If another plugin saves it once more and asks for nothing, the last answer stays.
		if ( self::is_title( $title ) && $title !== $old?->post_title ) {
			unset( self::$kept_title[ $id ] );
		}
		if ( $was !== $new || ( 'future' === $new && null !== $old && self::date( $old->post_date, $old->post_date_gmt ) !== $date ) ) {
			unset( self::$refused[ $id ] );
			// What is due in less than a minute, or was due already, is published by WordPress at once. It looks at the date in UTC only, and the other one can be later.
			$is_due     = 'publish' === $new && strtotime( "$date UTC" ) - time() < MINUTE_IN_SECONDS;
			$is_planned = ( 'future' === $new || $is_due ) && ( self::$planned[ $id ] ?? '' ) === $date;
			$error      = self::check( $old, $type, $title, $was, $new, self::start( self::$before[ $id ] ?? $was, $new, $date ), $is_planned );
			if ( null !== $error ) {
				self::$refused[ $id ] = $error;
				$data                 = self::with_status( $data, $postarr, $old );
				$new                  = $data['post_status'];
			}
		}
		if ( null !== $old && is_string( $new ) && self::is_out( $new ) && ! self::is_title( $title ) && self::is_title( $old->post_title ) ) {
			$data['post_title']      = wp_slash( $old->post_title );
			self::$kept_title[ $id ] = true;
		}

		return $data;
	}

	/**
	 * Returns the later one of the two dates of a content. WordPress shows a scheduled one by its date in UTC, but lets it out by the other one, and code can change one of them alone.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $local Date in the time of the site.
	 * @param mixed $utc   Date in UTC.
	 * @return string In UTC.
	 */
	private static function date( mixed $local, mixed $utc ): string {
		return max( is_string( $utc ) ? $utc : '', is_string( $local ) && '' !== $local ? get_gmt_from_date( $local ) : '' );
	}

	/**
	 * Returns the moment at which a content goes live. A private one is not there yet for those it is meant for.
	 *
	 * @since 0.1.0
	 *
	 * @param string $was    Status it has.
	 * @param string $status Status it gets.
	 * @param string $date   Date it gets, in UTC.
	 * @return int|null Unix time, now if there is no date or it is over. Null if it is there already and stays.
	 */
	public static function start( string $was, string $status, string $date ): ?int {
		$is_there = self::is_live( $was ) && 'future' !== $status && ( 'private' !== $was || 'private' === $status );

		return $is_there ? null : max( time(), (int) strtotime( "$date UTC" ) );
	}

	/**
	 * Says why a content may not get another status.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post|null $old    Content as it is stored, or null for a new one.
	 * @param string       $type   Name of the post type.
	 * @param string       $title  Title it will have.
	 * @param string       $was    Status it has.
	 * @param string       $status Status it would get.
	 * @param int|null     $start  Moment at which it goes live, or null if it is there already.
	 * @param bool         $is_planned Whether it was scheduled for that moment before.
	 * @return WP_Error|null
	 */
	private static function check( ?WP_Post $old, string $type, string $title, string $was, string $status, ?int $start, bool $is_planned ): ?WP_Error {
		$id = $old->ID ?? 0;
		if ( $id > 0 && in_array( 'trash', array( $was, $status ), true ) && ! current_user_can( 'delete_post', $id ) ) {
			return self::not_allowed( __( 'Sorry, you are not allowed to move this to the Trash or out of it.', 'intrapress' ) );
		}
		if ( ! self::is_out( $status ) ) {
			return 0 === $id || ! self::is_out( $was ) || 'trash' === $status || self::is_withdrawn( $id ) || current_user_can( 'edit_post', $id ) ? null : self::not_allowed( __( 'Sorry, you are not allowed to withdraw this.', 'intrapress' ) );
		}
		$error = self::refusal( $type, $title, $id > 0 ? Senders::of( $id, true ) : null, $id > 0 ? Areas::of_content( $id ) : array() );
		if ( null !== $error ) {
			return $error;
		}
		$more = self::check_of( $type )?->__invoke( $id, $start, $is_planned );

		return $more instanceof WP_Error ? $more : null;
	}

	/**
	 * Returns the refusal of somebody without the right.
	 *
	 * @since 0.1.0
	 *
	 * @param string $reason Reason, a whole sentence.
	 * @return WP_Error
	 */
	private static function not_allowed( string $reason ): WP_Error {
		return new WP_Error( 'intrapress_cannot_change_status', $reason, array( 'status' => rest_authorization_required_code() ) );
	}

	/**
	 * Returns the data with the status the content had, and with a draft instead of a new one. One that whoever is logged in may take out of the Trash comes out as a draft, since WordPress has deleted by then what it was before.
	 *
	 * The date goes back with it. A draft has none until it is published, and WordPress has filled in that of now; a content that is scheduled would go live at once with it.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed[]      $data    Slashed data of the post.
	 * @param mixed[]      $postarr Slashed data as it was handed to WordPress.
	 * @param WP_Post|null $old     Content as it is stored, or null for a new one.
	 * @return mixed[]
	 */
	public static function with_status( array $data, array $postarr, ?WP_Post $old ): array {
		$is_new              = null === $old || 'auto-draft' === $old->post_status || ( 'trash' === $old->post_status && current_user_can( 'delete_post', $old->ID ) );
		$data['post_status'] = $is_new ? 'draft' : $old->post_status;
		if ( ! $is_new && self::is_out( $old->post_status ) ) {
			$data['post_date']     = $old->post_date;
			$data['post_date_gmt'] = $old->post_date_gmt;
		} elseif ( empty( $postarr['edit_date'] ) && ( null === $old ? empty( $postarr['post_date'] ) && empty( $postarr['post_date_gmt'] ) : '0000-00-00 00:00:00' === $old->post_date_gmt ) ) {
			$data['post_date_gmt'] = '0000-00-00 00:00:00';
		}

		return $data;
	}

	/**
	 * Notes a refusal for a new content by its ID. It had none before it was stored.
	 *
	 * @since 0.1.0
	 *
	 * @param int   $post_id   ID of the content.
	 * @param mixed $post      Content. Another plugin can fire the hook without it.
	 * @param mixed $is_update Whether it was there before.
	 */
	public static function name_refused( int $post_id, mixed $post = null, mixed $is_update = true ): void {
		if ( false === $is_update && $post instanceof WP_Post && isset( self::$refused[0] ) && self::concerns( $post->post_type ) ) {
			self::$refused[ $post_id ] = self::$refused[0];
			unset( self::$refused[0] );
		}
	}

	/**
	 * Says why the last change of the status of a content was refused in this request.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return WP_Error|null Null if it was not.
	 */
	public static function refusal_of( int $post_id ): ?WP_Error {
		return self::$refused[ $post_id ] ?? null;
	}

	/**
	 * Tells whether a content keeps its old title in this request, since it is out and somebody wanted to take it away.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return bool
	 */
	public static function has_kept_title( int $post_id ): bool {
		return isset( self::$kept_title[ $post_id ] );
	}

	/**
	 * Tells whether a content stays as it was in this request, since somebody wanted to give it another type.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return array<string, string>|null The new text that was not stored, slashed, by its columns, or null.
	 */
	public static function text_with_other_type( int $post_id ): ?array {
		return self::$kept_type[ $post_id ] ?? null;
	}

	/**
	 * Says why whoever is logged in may not let a content out as it is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Content.
	 * @return WP_Error|null Null if they may.
	 */
	public static function obstacle( WP_Post $post ): ?WP_Error {
		return self::check( $post, $post->post_type, $post->post_title, $post->post_status, 'publish', self::start( $post->post_status, 'publish', $post->post_date_gmt ), false );
	}

	/**
	 * Tells whether `withdraw()` takes a content back right now.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return bool
	 */
	public static function is_withdrawn( int $post_id ): bool {
		return isset( self::$withdrawn[ $post_id ] );
	}

	/**
	 * Makes a draft of a content that is out, since its new audience could not be stored and the old one must not see the new text. Whoever saved it was allowed to change it before, but now it can have nobody whose right could be asked.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 */
	public static function withdraw( int $post_id ): void {
		self::$withdrawn[ $post_id ] = true;
		try {
			wp_update_post(
				array(
					'ID'          => $post_id,
					'post_status' => 'draft',
				)
			);
		} finally {
			unset( self::$withdrawn[ $post_id ] );
		}
	}

	/**
	 * Lets a content out after everything about it is stored. It is the last step of whoever saves it.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $post_id ID of the content, which is a draft now.
	 * @param string $status  Status it gets.
	 * @param string $was     Status it had before it was saved. One that was live already may have an end that is over.
	 * @param string $planned Moment for which it was scheduled before, see `planned()`. Not needed if it is another one now.
	 * @return WP_Error|null Null if it is out.
	 */
	public static function finish( int $post_id, string $status, string $was, string $planned = '' ): ?WP_Error {
		return self::let_out( array( 'post_status' => $status ), $post_id, $was, $planned );
	}

	/**
	 * Gives a content the status and the date it had before it was saved. What else was stored stays.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $before Content as it was, private or scheduled.
	 * @return WP_Error|null Null if it is as before.
	 */
	public static function restore( WP_Post $before ): ?WP_Error {
		$data = array(
			'post_status'   => $before->post_status,
			'post_date'     => $before->post_date,
			'post_date_gmt' => $before->post_date_gmt,
			'edit_date'     => true,
		);

		return self::let_out( $data, $before->ID, $before->post_status, self::planned( $before ) );
	}

	/**
	 * Returns the moment for which a content is scheduled.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_Post $post Content.
	 * @return string In UTC, empty if it is not scheduled.
	 */
	public static function planned( WP_Post $post ): string {
		return 'future' === $post->post_status ? self::date( $post->post_date, $post->post_date_gmt ) : '';
	}

	/**
	 * Stores the status of a content that is a draft only while it is saved.
	 *
	 * @since 0.1.0
	 *
	 * @param array<string, mixed> $data    Status, and the date if it changes.
	 * @param int                  $post_id ID of the content.
	 * @param string               $was     Status it had before.
	 * @param string               $planned Moment for which it was scheduled before, empty if it was not.
	 * @return WP_Error|null Null if it is out.
	 *
	 * @phpstan-param array{post_status: string, post_date?: string, post_date_gmt?: string, edit_date?: true} $data
	 */
	private static function let_out( array $data, int $post_id, string $was, string $planned ): ?WP_Error {
		self::$before[ $post_id ]  = $was;
		self::$planned[ $post_id ] = $planned;
		unset( self::$refused[ $post_id ] );
		try {
			// If the template of a content is gone, WordPress would store the status and stop before it tells anybody.
			$saved = wp_update_post(
				$data + array(
					'ID'            => $post_id,
					'page_template' => '',
				),
				true
			);
		} finally {
			unset( self::$before[ $post_id ], self::$planned[ $post_id ] );
		}

		return $saved instanceof WP_Error ? $saved : self::refusal_of( $post_id );
	}
}
