<?php
/**
 * Granted roles in the privacy tools.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Permissions;

use IntraPress\Assignments\Days;
use IntraPress\Assignments\Labels;
use IntraPress\Assignments\Status;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the granted roles to the tools of WordPress to export and erase personal data.
 *
 * Those that are over can be erased. What holds now or later stays: it is what the person may do, and the last administrator could get lost.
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
	private const ID = 'intrapress-grants';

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
				'exporter_friendly_name' => __( 'IntraPress roles', 'intrapress' ),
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
				'eraser_friendly_name' => __( 'IntraPress roles', 'intrapress' ),
				'callback'             => array( self::class, 'erase' ),
			);
		}

		return $erasers;
	}

	/**
	 * Returns the grants of the person with an email address, as they are in the database.
	 *
	 * @since 0.1.0
	 *
	 * @param string $email Email address.
	 * @return list<Grant>|WP_Error
	 */
	private static function of( string $email ): array|WP_Error {
		$user = get_user_by( 'email', $email );

		return $user instanceof WP_User ? Grants::read( $user->ID ) : array();
	}

	/**
	 * Exports all roles of a person. They have few, so there is one page.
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
		$data = array();
		foreach ( $all as $grant ) {
			$scope  = $grant->scope;
			$has    = static fn ( Scope_Type ...$types ): bool => null !== $scope && in_array( $scope->type, $types, true );
			$values = array(
				__( 'Role', 'intrapress' )       => Roles::label( $grant->role ),
				__( 'Area', 'intrapress' )       => (string) $scope?->type->label(),
				__( 'Department', 'intrapress' ) => $has( Scope_Type::Department, Scope_Type::Team ) ? Labels::department( (int) $scope?->id ) : '',
				__( 'Location', 'intrapress' )   => $has( Scope_Type::Location, Scope_Type::Team ) ? Labels::location( (int) $scope?->location_id ) : '',
				__( 'First day', 'intrapress' )  => Days::text( $grant->first_day ),
				__( 'Last day', 'intrapress' )   => null === $grant->last_day ? __( 'Open', 'intrapress' ) : Days::text( $grant->last_day ),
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
				'group_label'       => __( 'Intranet roles', 'intrapress' ),
				'group_description' => __( 'Roles that give the person rights in the intranet, or gave them.', 'intrapress' ),
				'item_id'           => self::ID . '-' . $grant->id,
				'data'              => $lines,
			);
		}

		return array(
			'data' => $data,
			'done' => true,
		);
	}

	/**
	 * Erases the roles of a person that are over.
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
		foreach ( $all as $grant ) {
			if ( Status::Ended !== $grant->status( time() ) ) {
				++$kept;
				continue;
			}
			$deleted = Editor::delete( $grant->id );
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
					/* translators: %s: number of roles. */
					_n(
						'%s role in IntraPress was kept, because it gives rights now or later. It is deleted with the account.',
						'%s roles in IntraPress were kept, because they give rights now or later. They are deleted with the account.',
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
		$text = '<p class="privacy-policy-tutorial">' . esc_html__( 'IntraPress stores who has which role in which area of the intranet, from when to when, and who granted it. Ended roles stay as long as the account exists, so that you can say later who was allowed to do what. If you have to delete them earlier, use the tool to erase personal data.', 'intrapress' ) . '</p>'
			. '<p><strong class="privacy-policy-tutorial">' . esc_html__( 'Suggested text:', 'intrapress' ) . ' </strong>'
			. esc_html__( 'We store which roles you have and have had in the intranet, for which department or location, with the first and the last day and the person who granted them. They decide what you can do in the intranet. They are deleted together with your account.', 'intrapress' )
			. '</p>';

		wp_add_privacy_policy_content( __( 'IntraPress: Roles', 'intrapress' ), $text );
	}
}
