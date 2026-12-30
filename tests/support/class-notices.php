<?php
/**
 * Content type with an audience for tests.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Rule;
use IntraPress\Audience\Senders;
use IntraPress\Audience\Term_Store;
use RuntimeException;
use WP_Error;

/**
 * Stands for news and other contents, as long as the plugin has none. It is connected as docs/audiences.md says.
 *
 * Its rights are those of posts, so it shows nothing about who may write what.
 */
final class Notices {

	/**
	 * Name of the type. It has not the prefix of the plugin, since it is no part of it.
	 */
	public const TYPE = 'test_notice';

	/**
	 * Registers the type.
	 *
	 * @param bool $is_hierarchical Whether one can stand below another one, as pages do.
	 * @param bool $is_numbered     Whether the address has the ID in place of the title.
	 */
	public static function register( bool $is_hierarchical = false, bool $is_numbered = false ): void {
		register_post_type(
			self::TYPE,
			array(
				'labels'                        => array(
					'name'          => 'Notices',
					'singular_name' => 'Notice',
				),
				'public'                        => true,
				'hierarchical'                  => $is_hierarchical,
				'intrapress_module'             => 'news',
				'intrapress_numbered_addresses' => $is_numbered,
				'show_in_rest'                  => true,
				'show_in_abilities'             => true,
				'rest_base'                     => 'notices',
				'supports'                      => array( 'title', 'editor', 'author', 'revisions', 'thumbnail', 'page-attributes' ),
				'taxonomies'                    => Term_Store::names(),
			)
		);
	}

	/**
	 * Takes the type away.
	 */
	public static function unregister(): void {
		if ( post_type_exists( self::TYPE ) ) {
			unregister_post_type( self::TYPE );
		}
	}

	/**
	 * Does something on a site without any type that has an audience.
	 *
	 * @param callable $what What is done.
	 * @return mixed What it returns.
	 */
	public static function without_types( callable $what ): mixed {
		$types = Audiences::types();
		foreach ( $types as $type ) {
			unregister_taxonomy_for_object_type( Audiences::TAXONOMY, $type );
		}
		try {
			return $what();
		} finally {
			foreach ( $types as $type ) {
				register_taxonomy_for_object_type( Audiences::TAXONOMY, $type );
			}
		}
	}

	/**
	 * Adds a content.
	 *
	 * @param array<string|Rule>   $rules Rules or their keys.
	 * @param array<string, mixed> $post  Data of the post.
	 * @return int ID.
	 * @throws RuntimeException If the audience is refused.
	 */
	public static function add( array $rules = array(), array $post = array() ): int {
		$post_id = wp_insert_post(
			$post + array(
				'post_type'   => self::TYPE,
				'post_title'  => 'Notice',
				'post_status' => 'publish',
			)
		);
		$stored  = Editor::set( $post_id, array_map( static fn ( string|Rule $rule ): Rule => $rule instanceof Rule ? $rule : Rule::from_key( $rule ), $rules ) );
		if ( $stored instanceof WP_Error ) {
			throw new RuntimeException( $stored->get_error_message() ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read by developers only.
		}

		return $post_id;
	}

	/**
	 * Stores a rule past the code under test, such as one that names something that is gone or that a later version knows.
	 *
	 * @param int    $post_id ID of the content.
	 * @param string $key     Key.
	 */
	public static function force( int $post_id, string $key ): void {
		wp_set_object_terms( $post_id, $key, Audiences::TAXONOMY, true );
	}

	/**
	 * Stores a sender past the code under test.
	 *
	 * @param int    $post_id ID of the content.
	 * @param string $key     Key, or empty for none.
	 * @return int The content.
	 */
	public static function send_as( int $post_id, string $key ): int {
		wp_set_object_terms( $post_id, '' === $key ? array() : $key, Senders::TAXONOMY );

		return $post_id;
	}

	/**
	 * Returns the keys of the rules a content has.
	 *
	 * @param int $post_id ID of the content.
	 * @return string[]
	 */
	public static function keys( int $post_id ): array {
		$keys = Audiences::keys( $post_id );
		natsort( $keys );

		return array_values( $keys );
	}
}
