<?php
/**
 * Info pages for the tests.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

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
		// Sender, audience and status are stored for every content in the same way.
		return News::add( $sender, $rules, array( 'post_type' => Post_Type::NAME ) + $post + array( 'post_title' => 'Info page' ) );
	}
}
