<?php
/**
 * Info pages for the tests.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Info_Pages\Field;
use IntraPress\Info_Pages\Post_Type;

/**
 * Writes info pages the way the plugin does: everything about a page is stored before it goes live.
 */
final class Info_Pages {

	/**
	 * Adds a page, whoever is logged in.
	 *
	 * @param string               $sender Key of the area, or empty for none.
	 * @param string[]             $rules  Keys of the rules.
	 * @param array<string, mixed> $post   Data of the post. It is published if it says nothing else.
	 * @return int ID.
	 */
	public static function add( string $sender = 'organization', array $rules = array( 'organization' ), array $post = array() ): int {
		// What it needs to go live. A page without an area gets it by itself with the first one.
		$metas = '' === $sender ? array() : array(
			Field::Responsible->key() => '1',
			Field::Review->key()      => '2030-12-31',
		);

		// Sender, audience and status are stored for every content in the same way.
		return News::add( $sender, $rules, array( 'post_type' => Post_Type::NAME ) + $post + array( 'post_title' => 'Info page', 'meta_input' => $metas ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
	}
}
