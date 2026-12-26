<?php
/**
 * Assignments in the privacy tools.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Assignments;

use IntraPress\Permissions\Role_By_Position;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the assignments to the tools of WordPress to export and erase personal data.
 *
 * The history of a person can be erased on request. What holds now or later stays, since the person would lose access to
 * the intranet: whoever leaves gets an end, or the account is deleted, and all assignments go with it.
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
	private const ID = 'intrapress-assignments';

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
				'exporter_friendly_name' => __( 'IntraPress assignments', 'intrapress' ),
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
				'eraser_friendly_name' => __( 'IntraPress assignments', 'intrapress' ),
				'callback'             => array( self::class, 'erase' ),
			);
		}

		return $erasers;
	}

	/**
	 * Returns the assignments of the person with an email address, as they are in the database.
	 *
	 * @since 0.1.0
	 *
	 * @param string $email Email address.
	 * @return list<Assignment>|WP_Error
	 */
	private static function of( string $email ): array|WP_Error {
		$user = get_user_by( 'email', $email );

		return $user instanceof WP_User ? Assignments::read( array( $user->ID ) ) : array();
	}

	/**
	 * Exports all assignments of a person. They have few, so there is one page.
	 *
	 * @since 0.1.0
	 *
	 * @param string $email Email address.
	 * @return array{data: list<array<string, mixed>>, done: bool}|WP_Error
	 */
	public static function export( string $email ): array|WP_Error {
		$all = self::of( $email );
		if ( $all instanceof WP_Error ) {
			return $all;
		}
		Labels::prime( $all );
		$data = array();
		foreach ( $all as $assignment ) {
			$role = Role_By_Position::of( $assignment );
			if ( $role instanceof WP_Error ) {
				return $role;
			}
			$values = array(
				__( 'Department', 'intrapress' ) => Labels::department( $assignment->department_id ),
				__( 'Location', 'intrapress' )   => Labels::location( $assignment->location_id ),
				__( 'Position', 'intrapress' )   => Labels::position( $assignment->position_id ),
				__( 'Role', 'intrapress' )       => null === $role ? '' : $role->text(),
				__( 'Main task', 'intrapress' )  => $assignment->is_primary ? __( 'Yes', 'intrapress' ) : '',
				__( 'First day', 'intrapress' )  => Days::text( $assignment->first_day ),
				__( 'Last day', 'intrapress' )   => null === $assignment->last_day ? __( 'Open', 'intrapress' ) : Days::text( $assignment->last_day ),
			);
			$lines  = array();
			foreach ( array_filter( $values ) as $name => $value ) {
				$lines[] = array(
					'name'  => $name,
					'value' => esc_html( $value ),
				);
			}
			$data[] = array(
				'group_id'          => self::ID,
				'group_label'       => __( 'Assignments', 'intrapress' ),
				'group_description' => __( 'Departments, locations and positions in which the person works or worked.', 'intrapress' ),
				'item_id'           => self::ID . '-' . $assignment->id,
				'data'              => $lines,
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Erases the assignments of a person that are over.
	 *
	 * @since 0.1.0
	 *
	 * @param string $email Email address.
	 * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}|WP_Error
	 */
	public static function erase( string $email ): array|WP_Error {
		$all = self::of( $email );
		if ( $all instanceof WP_Error ) {
			return $all;
		}
		$removed = 0;
		$kept    = 0;
		foreach ( $all as $assignment ) {
			if ( Status::Ended !== $assignment->status( time() ) ) {
				++$kept;
				continue;
			}
			$deleted = Editor::delete( $assignment->id, $assignment->state() );
			if ( $deleted instanceof WP_Error ) {
				return $deleted;
			}
			++$removed;
		}

		return array(
			'items_removed'  => $removed > 0,
			'items_retained' => $kept > 0,
			'messages'       => 0 === $kept ? array() : array(
				sprintf(
					/* translators: %s: number of assignments. */
					_n(
						'%s assignment in IntraPress was kept, because it holds now or later and gives access to the intranet. It is deleted with the account.',
						'%s assignments in IntraPress were kept, because they hold now or later and give access to the intranet. They are deleted with the account.',
						$kept,
						'intrapress'
					),
					number_format_i18n( $kept )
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
		$text = '<p class="privacy-policy-tutorial">' . esc_html__( 'IntraPress stores in which department, at which location and in which position somebody works, and from when to when. Ended assignments stay as long as the account exists, so that you can say later who worked where. If you have to delete them earlier, delete them in the list of assignments or with the tool to erase personal data.', 'intrapress' ) . '</p>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'intrapress' ) . ' </strong>'
			. esc_html__( 'We store in which departments, at which locations and in which positions you work and have worked, with the first and the last day. This decides what you can see in the intranet. You can see your assignments in your profile. They are deleted together with your account.', 'intrapress' )
			. '</p>';

		wp_add_privacy_policy_content( __( 'IntraPress: Assignments', 'intrapress' ), $text );
	}
}
