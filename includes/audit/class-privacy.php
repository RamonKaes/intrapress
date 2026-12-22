<?php
/**
 * Privacy tools for the audit log.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Audit;

use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the audit log to the privacy tools of WordPress.
 *
 * @since 0.1.0
 */
final class Privacy {

	/**
	 * Name of the exporter and the eraser, and of the group in the export.
	 *
	 * @since 0.1.0
	 *
	 * @var string
	 */
	private const ID = 'intrapress-audit-log';

	/**
	 * Entries per step of an export.
	 *
	 * @since 0.1.0
	 *
	 * @var int
	 */
	private const PER_PAGE = 100;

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
	 * @param mixed $exporters Exporters; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function add_exporter( mixed $exporters ): mixed {
		if ( is_array( $exporters ) ) {
			$exporters[ self::ID ] = array(
				'exporter_friendly_name' => __( 'IntraPress audit log', 'intrapress' ),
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
	 * @param mixed $erasers Erasers; another plugin may have made something else of them.
	 * @return mixed
	 */
	public static function add_eraser( mixed $erasers ): mixed {
		if ( is_array( $erasers ) ) {
			$erasers[ self::ID ] = array(
				'eraser_friendly_name' => __( 'IntraPress audit log', 'intrapress' ),
				'callback'             => array( self::class, 'erase' ),
			);
		}

		return $erasers;
	}

	/**
	 * Returns the entries of a person: the changes they made and those about them.
	 *
	 * @since 0.1.0
	 *
	 * @param WP_User $user User.
	 * @param int     $page Page.
	 * @return array{entries: Entry[], total: int}|WP_Error
	 */
	private static function entries( WP_User $user, int $page ): array|WP_Error {
		// Older entries with this ID are about a deleted user, see People::find().
		return Query::find(
			array(
				'people' => array( $user->ID ),
				'from'   => $user->user_registered,
			),
			$page,
			self::PER_PAGE,
			false
		);
	}

	/**
	 * Exports the entries of a person. Whoever else is in them is not named: their data is theirs.
	 *
	 * @since 0.1.0
	 *
	 * @param string $email Email address.
	 * @param int    $page  Page.
	 * @return array{data: array<int, array<string, mixed>>, done: bool}|WP_Error
	 */
	public static function export( string $email, int $page = 1 ): array|WP_Error {
		$data = array();
		$user = get_user_by( 'email', $email );
		if ( ! $user instanceof WP_User ) {
			return array(
				'data' => $data,
				'done' => true,
			);
		}

		$found = self::entries( $user, $page );
		if ( $found instanceof WP_Error ) {
			return $found;
		}

		foreach ( $found['entries'] as $entry ) {
			$part = $entry->user_id === $user->ID ? __( 'The change is about this person', 'intrapress' ) : __( 'This person made the change', 'intrapress' );
			if ( $entry->user_id === $entry->actor_id ) {
				$part = __( 'This person made the change, and it is about them', 'intrapress' );
			}
			$data[] = array(
				'group_id'          => self::ID,
				'group_label'       => __( 'Audit log', 'intrapress' ),
				'group_description' => __( 'Changes of rights and settings.', 'intrapress' ),
				'item_id'           => self::ID . '-' . $entry->id,
				'data'              => array(
					array(
						'name'  => __( 'Date', 'intrapress' ),
						'value' => get_date_from_gmt( $entry->created_at ),
					),
					array(
						'name'  => __( 'Change', 'intrapress' ),
						'value' => $entry->action_label(),
					),
					array(
						'name'  => __( 'Details', 'intrapress' ),
						'value' => esc_html( implode( "\n", $entry->descriptions() ) ),
					),
					array(
						'name'  => __( 'Part of the person', 'intrapress' ),
						'value' => $part,
					),
				),
			);
		}

		return array(
			'data' => $data,
			'done' => $page * self::PER_PAGE >= $found['total'],
		);
	}

	/**
	 * Says why the entries of a person stay.
	 *
	 * Otherwise whoever may erase data could also erase the traces of what they did. The entries hold
	 * the ID only, lose the name with the account, and are deleted when their time is over.
	 *
	 * @since 0.1.0
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: string[], done: bool}|WP_Error
	 */
	public static function erase( string $email ): array|WP_Error {
		$user  = get_user_by( 'email', $email );
		$found = $user instanceof WP_User ? self::entries( $user, 1 ) : array( 'total' => 0 );
		if ( $found instanceof WP_Error ) {
			return $found;
		}
		$total = $found['total'];

		return array(
			'items_removed'  => false,
			'items_retained' => $total > 0,
			'messages'       => 0 === $total ? array() : array(
				sprintf(
					/* translators: 1: number of entries, 2: number of days. */
					_n(
						'%1$s entry of the IntraPress audit log was kept, as proof of who changed rights. It holds the user ID only: once the account is deleted, it no longer shows a name. Entries are deleted after %2$s days.',
						'%1$s entries of the IntraPress audit log were kept, as proof of who changed rights. They hold the user ID only: once the account is deleted, they no longer show a name. Entries are deleted after %2$s days.',
						$total,
						'intrapress'
					),
					number_format_i18n( $total ),
					number_format_i18n( Retention::days() )
				),
			),
			'done'           => true,
		);
	}

	/**
	 * Suggests a text for the privacy policy.
	 *
	 * @since 0.1.0
	 */
	public static function add_policy_text(): void {
		$text = '<p class="privacy-policy-tutorial">' . esc_html__( 'IntraPress records changes of rights and of its own settings in an audit log. Depending on your country, you may have to agree on it with the representatives of the employees.', 'intrapress' ) . '</p>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'intrapress' ) . ' </strong>'
			. esc_html(
				sprintf(
					/* translators: %s: number of days. */
					__( 'When rights on this site change, we record the time, who made the change, whom it is about, and the values before and after, so that we can prove who had which rights and why. We do not record what anyone reads, nor IP addresses or browsers. The entries are deleted after %s days. If an account is deleted, the entries about it stay until then, without the name.', 'intrapress' ),
					number_format_i18n( Retention::days() )
				)
			)
			. '</p>';

		wp_add_privacy_policy_content( 'IntraPress', $text );
	}
}
