<?php
/**
 * A site with what everybody sees and one hidden content.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\News\Post_Type;
use WP_Query;

/**
 * Asks queries on it, for tests in which another plugin changes them.
 */
trait Queried_Site {

	/**
	 * Contents everybody sees, comments on them, and posts of WordPress.
	 *
	 * @var array<string, list<int>>
	 */
	private array $visible = array();

	/**
	 * Hidden content.
	 *
	 * @var Secret
	 */
	private Secret $secret;

	/**
	 * Sets up what everybody sees, and one content for others.
	 *
	 * @param string $type Content type.
	 */
	private function site( string $type ): void {
		$author = self::factory()->user->create( array( 'role' => 'editor' ) );
		$other  = self::factory()->user->create( array( 'role' => 'editor' ) );
		foreach ( array( '2024-02-01', '2024-03-02', '2024-03-20', '2024-04-01' ) as $day ) {
			$post = array(
				'post_date'      => "$day 12:00:00",
				'post_author'    => $author,
				'comment_status' => 'open',
				'post_content'   => 'Common words',
				'meta_input'     => array( 'mark' => 'one' ),
			);

			$this->visible['contents'][] = Post_Type::NAME === $type ? News::add( post: $post ) : Notices::add( array( 'organization' ), $post );
			$this->visible['posts'][]    = self::factory()->post->create( array( 'post_date' => "$day 11:00:00" ) + $post );
			foreach ( $this->visible as $hour => $ids ) {
				// Without a date of its own the database puts them in any order, as the posts.
				self::factory()->comment->create( array( 'comment_post_ID' => end( $ids ), 'comment_date' => $day . ( 'posts' === $hour ? ' 13:00:00' : ' 14:00:00' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			}
		}
		$this->secret = new Secret( $type, 'departments-' . Departments::add( 'Sales' ), $other );
		// It is what somebody looks for as well, so WordPress finds it with the half of the conditions that stands before an OR.
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_excerpt' => 'Common words' ), array( 'ID' => Secret::CONTENT ) );
		clean_post_cache( Secret::CONTENT );
		update_post_meta( Secret::CONTENT, 'mark', 'one' );
		$reader = Grants::person();
		Assignments::add( $reader, array( 'department' => Departments::add( 'IT' ) ) );
		wp_set_current_user( $reader );
	}

	/**
	 * Has WordPress answer without the plugin.
	 *
	 * @param callable $ask Asks.
	 * @return mixed What it returns.
	 */
	private static function without_plugin( callable $ask ): mixed {
		$hooks = array_map( static fn ( \WP_Hook $hook ): \WP_Hook => clone $hook, $GLOBALS['wp_filter'] );
		foreach ( $hooks as $name => $hook ) {
			foreach ( $hook->callbacks as $priority => $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$class = is_array( $callback['function'] ) ? $callback['function'][0] : '';
					if ( str_starts_with( is_object( $class ) ? $class::class : $class, 'IntraPress\\' ) && 'Register' !== $callback['function'][1] ) {
						remove_filter( $name, $callback['function'], $priority );
					}
				}
			}
		}
		wp_cache_flush();
		$found                = $ask();
		$GLOBALS['wp_filter'] = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
		wp_cache_flush();

		return $found;
	}

	/**
	 * Returns what is sent to the database.
	 *
	 * @param callable $ask Asks.
	 * @return list<string>
	 */
	private static function sent( callable $ask ): array {
		$statements = array();
		$note       = static function ( string $sql ) use ( &$statements ): string {
			$statements[] = $sql;

			return $sql;
		};
		wp_cache_flush();
		wp_load_alloptions();
		add_filter( 'query', $note );
		$ask();
		remove_filter( 'query', $note );

		return $statements;
	}

	/**
	 * Asks for posts while another plugin changes one part of the statement.
	 *
	 * @param string               $hook      Hook it uses.
	 * @param callable             $change    What it does there.
	 * @param array<string, mixed> $arguments Arguments of the query.
	 * @return array{list<int>, int} IDs and the total.
	 */
	private static function found_while( string $hook, callable $change, array $arguments ): array {
		add_filter( $hook, $change, PHP_INT_MAX, 2 );
		wp_cache_flush();
		$query = new WP_Query( $arguments );
		remove_filter( $hook, $change, PHP_INT_MAX );

		return array( array_map( static fn ( mixed $post ): int => is_object( $post ) ? (int) $post->ID : $post, $query->posts ), $query->found_posts );
	}
}
