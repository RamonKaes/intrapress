<?php
/**
 * What the form of the classic editor asks about the fields a content type has of its own.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\Admin;

use IntraPress\Audience\Rule;
use IntraPress\Permissions\Scope;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The box of a content type with an audience. `Content_Form` stores all boxes in one order and knows only this.
 *
 * @since 0.1.0
 *
 * @phpstan-type Sent array{sender: Scope|null, added: list<Rule>, gone: list<string>, is_given: bool, is_taken: bool, order?: int}
 */
interface Own_Fields {

	/**
	 * Tells whether a content gets an audience by itself with its first sender. The box for the audience offers that then.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return bool
	 */
	public static function gives_audience( int $post_id ): bool;

	/**
	 * Returns another audience the content can take over, for a choice below its own one.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return array{label: string, help: string}|null Label and explanation of the choice, or null for none.
	 */
	public static function offered_audience( int $post_id ): ?array;

	/**
	 * Adds to what was sent about sender and audience what a new content gets by itself, or what is taken over. It is asked under the lock, before anything is checked.
	 *
	 * @since 0.1.0
	 *
	 * @param int          $post_id ID of the content.
	 * @param array        $sent    What was sent. `is_given` says that the audience is to come by itself, `is_taken` that the offered one was chosen, and `order` can be added as the place of the content.
	 * @param array<mixed> $postarr Slashed data as it was handed to WordPress.
	 * @return array|WP_Error
	 *
	 * @phpstan-param Sent $sent
	 * @phpstan-return Sent|WP_Error
	 */
	public static function fill( int $post_id, array $sent, array $postarr ): array|WP_Error;

	/**
	 * Stores what the form has sent. It is asked only for somebody who might edit the content before it was changed.
	 *
	 * @since 0.1.0
	 *
	 * @param int  $post_id   ID of the content.
	 * @param bool $stays_out Whether it was published, scheduled or private before the form was sent, and still is after it. While it is stored, it can be a draft.
	 * @return bool Whether all of it is stored. If not, the content does not go live, unless it is there already.
	 */
	public static function save( int $post_id, bool $stays_out ): bool;

	/**
	 * Says what was not done as the form wanted it, after everything is stored.
	 *
	 * @since 0.1.0
	 *
	 * @param int $post_id ID of the content.
	 * @return list<string> Names for `explain()`. They stand in the address of the next page.
	 */
	public static function refused( int $post_id ): array;

	/**
	 * Returns the sentences for such a name.
	 *
	 * @since 0.1.0
	 *
	 * @param string $name Name, which anybody can have put into the address.
	 * @return string Empty if there is no such name.
	 */
	public static function explain( string $name ): string;
}
