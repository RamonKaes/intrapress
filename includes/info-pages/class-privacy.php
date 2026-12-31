<?php
/**
 * Privacy tools for info pages.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Assignments\Days;
use IntraPress\Database\DB;
use IntraPress\Visibility\Reader;
use WP_Error;
use WP_Post;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the pages somebody is responsible for to the tools of WordPress that export and erase personal data, and a text to the privacy policy guide.
 *
 * @since 0.1.0
 */
final class Privacy {

	/**
	 * Name of the exporter, the eraser and the group in the export.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const ID = 'intrapress-info-pages';

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_filter( 'wp_privacy_personal_data_exporters', array( self::class, 'add_exporter' ) );
		add_filter( 'wp_privacy_personal_data_erasers', array( self::class, 'add_eraser' ) );
		add_action( 'admin_init', array( self::class, 'add_policy_text' ) );
	}

	/**
	 * Adds the exporter.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $exporters Exporters.
	 * @return mixed
	 */
	public static function add_exporter( mixed $exporters ): mixed {
		if ( is_array( $exporters ) ) {
			$exporters[ self::ID ] = array(
				'exporter_friendly_name' => __( 'IntraPress info pages', 'intrapress' ),
				'callback'               => array( self::class, 'export' ),
			);
		}

		return $exporters;
	}

	/**
	 * Adds the eraser.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $erasers Erasers.
	 * @return mixed
	 */
	public static function add_eraser( mixed $erasers ): mixed {
		if ( is_array( $erasers ) ) {
			$erasers[ self::ID ] = array(
				'eraser_friendly_name' => __( 'IntraPress info pages', 'intrapress' ),
				'callback'             => array( self::class, 'erase' ),
			);
		}

		return $erasers;
	}

	/**
	 * Exports the pages a person is responsible for. One that whoever runs the export does not see is there without its title: the person learns that it is stored, and nobody else which one it is.
	 *
	 * @since 0.1.0
	 *
	 * @param string $email Email address.
	 * @return array{data: list<array<string, mixed>>, done: bool}|WP_Error
	 */
	public static function export( string $email ): array|WP_Error {
		$user = get_user_by( 'email', $email );
		$wpdb = DB::wpdb();
		$rows = $user instanceof WP_User ? DB::rows( (string) $wpdb->prepare( 'SELECT DISTINCT post_id FROM %i WHERE meta_key = %s AND meta_value = %s ORDER BY post_id', $wpdb->postmeta, Field::Responsible->key(), (string) $user->ID ) ) : array();
		if ( null === $rows ) {
			return new WP_Error( 'intrapress_info_pages_unreadable', __( 'The info pages could not be read. Please try again.', 'intrapress' ) );
		}
		$reader = Reader::of( get_current_user_id() );
		$data   = array();
		$hidden = array();
		foreach ( array_map( 'intval', array_filter( array_column( $rows, 'post_id' ), 'is_numeric' ) ) as $id ) {
			$post = get_post( $id );
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$is_seen = $reader->may_read( $post );
			$date    = $is_seen ? Details::of( $id )->review_date : '';
			$lines   = array(
				array(
					'name'  => __( 'Title', 'intrapress' ),
					'value' => $is_seen ? esc_html( $post->post_title ) : esc_html__( 'A page that whoever has made this export does not see', 'intrapress' ),
				),
			);
			if ( '' !== $date ) {
				$lines[] = array(
					'name'  => Field::Review->label(),
					'value' => esc_html( Days::text( $date ) ),
				);
			}
			$item = array(
				'group_id'          => self::ID,
				'group_label'       => __( 'Info pages', 'intrapress' ),
				'group_description' => __( 'Pages the person is responsible for.', 'intrapress' ),
				'item_id'           => self::ID . '-' . ( $is_seen ? $id : 'hidden-' . count( $hidden ) ),
				'data'              => $lines,
			);
			if ( $is_seen ) {
				$data[] = $item;
			} else {
				$hidden[] = $item;
			}
		}

		return array(
			// The others last, since the pages before and after one would tell when it was written.
			'data' => array_merge( $data, $hidden ),
			'done' => true,
		);
	}

	/**
	 * Takes a person from the pages they are responsible for. The pages stay.
	 *
	 * @since 0.1.0
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}
	 */
	public static function erase( string $email ): array {
		$user = get_user_by( 'email', $email );

		return array(
			'items_removed'  => $user instanceof WP_User && Responsible::remove( $user->ID ),
			'items_retained' => false,
			'messages'       => array(),
			'done'           => true,
		);
	}

	/**
	 * Suggests a text for the privacy policy.
	 *
	 * @since 0.1.0
	 */
	public static function add_policy_text(): void {
		$text = '<p class="privacy-policy-tutorial">' . esc_html__( 'IntraPress stores who is responsible for an info page. Everybody who can read the page sees the name.', 'intrapress' ) . '</p>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'intrapress' ) . ' </strong>'
			. esc_html__( 'If you are responsible for a page in the intranet, your name stands on it for everybody who can read the page, so that they know whom to tell about a mistake. It is removed together with your account.', 'intrapress' )
			. '</p>';

		wp_add_privacy_policy_content( __( 'IntraPress: Info pages', 'intrapress' ), $text );
	}
}
