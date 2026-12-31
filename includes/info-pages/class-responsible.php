<?php
/**
 * Who can be responsible for an info page.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Info_Pages;

use IntraPress\Assignments\Assignment;
use IntraPress\Assignments\Assignments;
use IntraPress\Audience\Membership;
use IntraPress\Audience\Rule;
use IntraPress\Capabilities;
use IntraPress\Database\Network;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Says who can be chosen, and forgets whoever has no account on the site any more.
 *
 * Being responsible gives no right: rights come from roles only. An ID means somebody else on another site, so it neither leaves with an export of WordPress nor comes with an import.
 *
 * @since 0.1.0
 */
final class Responsible {

	/**
	 * Registers the hooks.
	 *
	 * @since 0.1.0
	 */
	public static function register(): void {
		add_action( 'deleted_user', array( self::class, 'account_deleted' ) );
		add_action( 'deleted_user_meta', array( self::class, 'membership_deleted' ), 10, 3 );
		add_filter( 'wxr_export_skip_postmeta', array( self::class, 'leave_out_of_export' ), 10, 2 );
		add_filter( 'wp_import_post_meta', array( self::class, 'leave_out_of_import' ) );
	}

	/**
	 * Tells whether whoever is logged in can choose somebody: themselves, or a person of whom they see an assignment. Otherwise everybody who writes pages could find out who has an account.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the account.
	 * @return bool
	 */
	public static function can_be_chosen( int $user_id ): bool {
		if ( $user_id < 1 || ! is_user_member_of_blog( $user_id ) ) {
			return false;
		}
		if ( get_current_user_id() === $user_id || current_user_can( Capabilities::READ_ASSIGNMENTS, $user_id ) ) {
			return true;
		}
		// A head sees those in their department, wherever else the person works.
		$all = Assignments::of( $user_id );

		return ! $all instanceof WP_Error && array() !== array_filter( $all, static fn ( Assignment $assignment ): bool => current_user_can( Capabilities::READ_ASSIGNMENTS, $assignment ) );
	}

	/**
	 * Finds somebody by username or email address, as WordPress does to add a user to a site.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Username or email address.
	 * @return int ID, or 0 if there is nobody. Whoever asks says the same for somebody who cannot be chosen.
	 */
	public static function named( string $name ): int {
		$user = is_email( $name ) ? get_user_by( 'email', $name ) : get_user_by( 'login', $name );

		return $user instanceof WP_User ? $user->ID : 0;
	}

	/**
	 * Tells whether somebody belongs to an audience. Being responsible for a page does not let anybody see it.
	 *
	 * @since 0.1.0
	 *
	 * @param int    $user_id ID of the account.
	 * @param Rule[] $rules   Rules.
	 * @return bool|null Null if whoever asks may not see all assignments of this person, or if they cannot be read: the answer would tell of others. The same for an account of another site of the network.
	 *
	 * @phpstan-param list<Rule> $rules
	 */
	public static function belongs_to( int $user_id, array $rules ): ?bool {
		$reasons = is_user_member_of_blog( $user_id ) && current_user_can( Capabilities::READ_ASSIGNMENTS, $user_id ) ? Membership::reasons( $user_id, $rules ) : null;

		return is_array( $reasons ) ? array() !== $reasons : null;
	}

	/**
	 * Takes a person from all pages of the site.
	 *
	 * @since 0.1.0
	 *
	 * @param int $user_id ID of the account.
	 * @return bool Whether there were any.
	 */
	public static function remove( int $user_id ): bool {
		return delete_metadata( 'post', 0, Field::Responsible->key(), (string) $user_id, true );
	}

	/**
	 * Takes a deleted account from the pages. On a network the site is left first, see `membership_deleted()`.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $user_id ID of the account.
	 */
	public static function account_deleted( mixed $user_id = 0 ): void {
		if ( ! is_multisite() && is_numeric( $user_id ) ) {
			self::remove( (int) $user_id );
		}
	}

	/**
	 * Takes somebody from the pages of a site of the network they are no longer a member of.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $meta_ids Not used.
	 * @param mixed $user_id  ID of the account.
	 * @param mixed $key      Key of the meta. The one with the capabilities says who is a member.
	 */
	public static function membership_deleted( mixed $meta_ids = array(), mixed $user_id = 0, mixed $key = '' ): void {
		$site_id = is_multisite() && is_string( $key ) && is_numeric( $user_id ) ? Network::site_of_roles( $key ) : null;
		if ( null === $site_id ) {
			return;
		}
		switch_to_blog( $site_id );
		self::remove( (int) $user_id );
		restore_current_blog();
	}

	/**
	 * Leaves the account out of an export of WordPress.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $is_left_out Whether the field is left out already.
	 * @param mixed $key         Name of the field.
	 * @return mixed
	 */
	public static function leave_out_of_export( mixed $is_left_out, mixed $key = '' ): mixed {
		return Field::Responsible->key() === $key ? true : $is_left_out;
	}

	/**
	 * Leaves the account out when the importer of WordPress adds a page.
	 *
	 * @since 0.1.0
	 *
	 * @param mixed $metas Fields of the page, each with its key and its value.
	 * @return mixed
	 */
	public static function leave_out_of_import( mixed $metas ): mixed {
		return is_array( $metas ) ? array_values( array_filter( $metas, static fn ( mixed $meta ): bool => ! is_array( $meta ) || Field::Responsible->key() !== ( $meta['key'] ?? null ) ) ) : $metas;
	}
}
