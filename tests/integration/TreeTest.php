<?php
/**
 * Tests for contents below hidden ones.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Info_Pages\Post_Type as Info_Pages;
use IntraPress\Options;
use IntraPress\Tests\Support\Notice_Tree;
use IntraPress\Tests\Support\Notices;
use IntraPress\Tests\Support\Query_Count;
use IntraPress\Tests\Support\Table_Audit;
use IntraPress\Visibility\Tree;
use IntraPress\Visibility\Tree_Queries;
use WP_Comment_Query;
use WP_Post;
use WP_Query;
use WP_UnitTestCase;

/**
 * Holds that a hidden content looks to somebody as if it had been deleted, where the ways of `LeakTest` do not come: longer chains, one person after the other, and data that should not be there.
 *
 * @covers \IntraPress\Visibility\Tree
 * @covers \IntraPress\Visibility\Tree_Queries
 */
final class TreeTest extends WP_UnitTestCase {

	use Notice_Tree;

	public function set_up(): void {
		parent::set_up();
		Notices::register( true, true );
		$this->plant();
		wp_set_current_user( $this->reader );
	}

	public function tear_down(): void {
		Notices::unregister();
		Info_Pages::register_type();
		parent::tear_down();
	}

	/**
	 * Returns what a query finds, each with what it is shown below.
	 *
	 * @param array<string, mixed> $arguments Arguments of `WP_Query`.
	 * @return array<string, string> Name to name, empty for the top.
	 */
	private function found( array $arguments = array() ): array {
		$names = array_flip( $this->ids ) + array( 0 => '' );
		$query = new WP_Query( $arguments + array( 'post_type' => Notices::TYPE, 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$found = array();
		foreach ( $query->posts as $post ) {
			$found[ $names[ $post->ID ] ] = $names[ $post->post_parent ] ?? "$post->post_parent";
		}

		return $found;
	}

	public function test_what_stands_below_hidden_contents_moves_up(): void {
		$tree = array( 'alpha' => '', 'child' => 'alpha', 'grandchild' => 'child', 'deep' => 'alpha', 'sibling' => 'alpha', 'echo' => '' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( array( '', 'id=>parent' ) as $fields ) {
			$this->assertSame( $tree, $this->found( array( 'fields' => $fields ) ) );
			$this->assertSame( array( 'child' => 'alpha', 'deep' => 'alpha', 'sibling' => 'alpha' ), $this->found( array( 'fields' => $fields, 'post_parent' => $this->ids['alpha'] ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( array( 'alpha' => '', 'echo' => '' ), $this->found( array( 'fields' => $fields, 'post_parent' => 0 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( array( 'grandchild' => 'child' ), $this->found( array( 'fields' => $fields, 'post_parent__not_in' => array( 0, $this->ids['alpha'] ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertSame( array(), $this->found( array( 'fields' => $fields, 'post_parent__in' => array( $this->ids['hidden'], $this->ids['lowest'] ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$this->assertSame( $tree, $this->found( array( 'fields' => $fields, 'post_parent__not_in' => array( $this->ids['top'] ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
		$this->assertSame( array( $this->ids['child'], $this->ids['alpha'] ), Tree::all_above( get_post( $this->ids['grandchild'] ) ) );
		$this->assertSame( array( $this->ids['alpha'] ), Tree::all_above( get_post( $this->ids['deep'] ) ) );
		$this->assertSame( array(), Tree::all_above( get_post( $this->ids['echo'] ) ) );

		$this->assertSame( array( '<li>alpha', '<li>child', '<li>grandchild', '<li>deep', '<li>sibling', '<li>echo' ), explode( "\n", trim( (string) preg_replace( array( '/<ul[^>]*>|<\/ul>|<\/li>|<a[^>]*>|<\/a>/', '/<li[^>]*>/', '/\s+/' ), array( '', '<li>', "\n" ), wp_list_pages( array( 'post_type' => Notices::TYPE, 'sort_column' => 'ID', 'title_li' => '', 'echo' => false ) ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
	}

	/**
	 * WordPress keeps posts, results and parents for everybody.
	 */
	public function test_one_person_after_the_other_gets_their_own_tree(): void {
		$all  = array_merge( $this->ids, array( 'alpha' => '', 'hidden' => 'alpha', 'child' => 'hidden', 'grandchild' => 'child', 'lower' => 'hidden', 'lowest' => 'lower', 'deep' => 'lowest', 'sibling' => 'alpha', 'top' => '', 'echo' => 'top' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$some = array( 'alpha' => '', 'child' => 'alpha', 'grandchild' => 'child', 'deep' => 'alpha', 'sibling' => 'alpha', 'echo' => '' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		foreach ( array( 'id=>parent', '', 'id=>parent' ) as $fields ) {
			foreach ( array( $this->reader, $this->insider, $this->reader ) as $person ) {
				wp_set_current_user( $person );
				$this->assertSame( $this->reader === $person ? $some : $all, $this->found( array( 'fields' => $fields ) ) );
			}
		}
		foreach ( $all as $name => $above ) {
			$this->assertSame( $this->ids[ $above ] ?? 0, wp_get_post_parent_id( $this->ids[ $name ] ), 'The true place stays in the cache.' );
			$cached = wp_cache_get( "post_parent:{$this->ids[ $name ]}", 'posts' );
			$this->assertSame( $this->ids[ $above ] ?? 0, (int) $cached );
			$this->assertFalse( isset( get_post( $this->ids[ $name ] )->{ Tree_Queries::SHOWN } ) );
		}

		// Nobody has saved a post in between, only its audience.
		wp_set_current_user( $this->reader );
		$this->found();
		Notices::force( $this->ids['lower'], 'organization' );
		$this->assertSame( 'lower', $this->found()['deep'] );
		$this->assertSame( 'alpha', $this->found()['lower'] );
		$this->put( 'lower', $this->ids['child'] );
		$this->assertSame( 'child', $this->found()['lower'] );
		$this->put( 'lowest', $this->ids['child'] );
		$this->assertSame( 'child', $this->found()['deep'], 'One that is hidden has moved.' );
	}

	/**
	 * Some plugins go through the people with the same object.
	 */
	public function test_a_result_of_one_person_is_right_for_another_one(): void {
		$result = ( new WP_Query( array( 'post_type' => Notices::TYPE, 'p' => $this->ids['deep'] ) ) )->posts[0]; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( $this->ids['alpha'], $result->post_parent );
		wp_set_current_user( $this->insider );
		$this->assertSame( $this->ids['lowest'], Tree::above( $result ) );
		$this->assertSame( array( $this->ids['lowest'], $this->ids['lower'], $this->ids['hidden'], $this->ids['alpha'] ), Tree::all_above( $result ) );
	}

	/**
	 * WordPress puts the posts it has read in one go into its cache after the last hook.
	 */
	public function test_nothing_of_it_gets_into_the_cache(): void {
		wp_cache_flush();
		add_filter( 'split_the_query', '__return_false', PHP_INT_MAX );
		$this->assertSame( 'alpha', $this->found()['deep'] );
		remove_filter( 'split_the_query', '__return_false', PHP_INT_MAX );
		$post = get_post( $this->ids['deep'] );
		$this->assertSame( $this->ids['lowest'], $post->post_parent );
		$this->assertFalse( isset( $post->{ Tree_Queries::SHOWN } ) );
	}

	public function test_every_result_says_what_it_was_shown_below(): void {
		foreach ( ( new WP_Query( array( 'post_type' => Notices::TYPE ) ) )->posts as $post ) {
			$this->assertSame( $post->post_parent, $post->{ Tree_Queries::SHOWN } ?? null, 'Also if nothing is hidden above it.' );
		}
		$page = self::factory()->post->create_and_get( array( 'post_type' => 'page' ) );
		foreach ( ( new WP_Query( array( 'post_type' => 'page' ) ) )->posts as $post ) {
			$this->assertEquals( $page, $post );
		}
		$odd = new WP_Post( (object) array( 'ID' => $page->ID, 'post_type' => Notices::TYPE, 'post_parent' => null ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$this->assertSame( array( 0, 0 ), array( Tree_Queries::show( array( $odd ) )[0]->post_parent, Tree::above( $odd ) ), 'Another plugin can put anything into a result.' );
	}

	/**
	 * WordPress counts the posts after it has them. The number is kept for other queries as well.
	 */
	public function test_the_total_is_right_and_stays_right(): void {
		$ask = static function ( string $fields, int $page ): array {
			$query = new WP_Query( array( 'post_type' => Notices::TYPE, 'fields' => $fields, 'posts_per_page' => 2, 'paged' => $page, 'orderby' => 'ID', 'order' => 'ASC' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			return array( $query->post_count, $query->found_posts, $query->max_num_pages );
		};
		foreach ( array( 1, 3, 4 ) as $page ) {
			foreach ( array( 'id=>parent', 'ids', '', 'id=>parent' ) as $fields ) {
				$this->assertSame( array( $page < 4 ? 2 : 0, $page < 4 ? 6 : 0, $page < 4 ? 3 : 0 ), $ask( $fields, $page ), "$fields on page $page" );
			}
		}
	}

	public function test_the_question_stays_as_it_was_asked(): void {
		$questions = array(
			array( 'post_parent' => $this->ids['alpha'] ),
			array( 'post_parent' => (string) $this->ids['hidden'] ),
			array( 'post_parent__in' => array( $this->ids['alpha'], $this->ids['hidden'] ) ),
			array( 'post_parent__not_in' => array( $this->ids['alpha'] ) ),
		);
		foreach ( $questions as $question ) {
			$query = new WP_Query( array( 'post_type' => Notices::TYPE ) + $question );
			$first = wp_list_pluck( $query->posts, 'ID' );
			foreach ( array( 'post_parent' => '', 'post_parent__in' => array(), 'post_parent__not_in' => array() ) as $name => $none ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
				$this->assertSame( $question[ $name ] ?? $none, $query->get( $name ) );
			}
			$this->assertSame( $first, wp_list_pluck( $query->get_posts(), 'ID' ), 'The same object can ask again.' );
			$query->query( array( 'post_type' => 'page' ) );
			$this->assertSame( array( '', array(), array() ), array( $query->get( 'post_parent' ), $query->get( 'post_parent__in' ), $query->get( 'post_parent__not_in' ) ), 'And for something else.' );
		}
		// Another plugin asks for something else at the last moment, or for nothing.
		foreach ( array( $this->ids['child'], '' ) as $value ) {
			$last = static function ( WP_Query $query ) use ( $value ): void {
				$query->set( 'post_parent', $value );
				$query->set( 'post_parent__in', '' === $value ? array() : $query->get( 'post_parent__in' ) );
			};
			add_action( 'pre_get_posts', $last, PHP_INT_MAX - 1 );
			$query = new WP_Query( array( 'post_type' => Notices::TYPE, 'post_parent' => $this->ids['alpha'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			remove_action( 'pre_get_posts', $last, PHP_INT_MAX - 1 );
			$this->assertSame( array( $value, array() ), array( $query->get( 'post_parent' ), $query->get( 'post_parent__in' ) ) );
			$this->assertCount( '' === $value ? 6 : 1, $query->posts );
		}
		// WordPress reads a negative number as such here, and without the sign in a list.
		$this->assertSame( array(), $this->found( array( 'post_parent' => -$this->ids['alpha'] ) ) );
		$this->assertCount( 3, $this->found( array( 'post_parent__in' => array( -$this->ids['alpha'] ) ) ) );
	}

	/**
	 * The ID of a hidden content is higher than that of an older one. Sorted by it, somebody could tell where it stands.
	 */
	public function test_the_order_does_not_tell_the_parent(): void {
		$this->put( 'child', $this->ids['top'] );
		$ids = array_values( array_intersect_key( $this->ids, $this->found() ) );
		foreach ( array( 'parent', array( 'parent' => 'ASC' ), 'parent menu_order' ) as $order ) {
			$query = new WP_Query( array( 'post_type' => Notices::TYPE, 'orderby' => $order, 'order' => 'ASC' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$this->assertSame( $ids, wp_list_pluck( $query->posts, 'ID' ) );
		}
		$add = static fn ( array $clauses ): array => array( 'orderby' => "`{$GLOBALS['wpdb']->posts}`.`post_parent` ASC, post_parent" ) + $clauses;
		add_filter( 'posts_clauses_request', $add );
		$this->assertSame( $ids, wp_list_pluck( ( new WP_Query( array( 'post_type' => Notices::TYPE ) ) )->posts, 'ID' ), 'Another plugin sorts by it.' );
		remove_filter( 'posts_clauses_request', $add );

		// What is the same in everything else has an order as well.
		$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->posts} SET post_date = '2024-01-01 10:00:00'" );
		wp_cache_flush();
		$ask = static fn ( array $arguments ): array => wp_list_pluck( ( new WP_Query( $arguments + array( 'post_type' => Notices::TYPE ) ) )->posts, 'ID' );
		$this->assertSame( array_reverse( $ids ), $ask( array() ) );
		$this->assertSame( $ids, $ask( array( 'order' => 'ASC' ) ) );

		// A slug somebody asks for is no column.
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_name' => 'post_parent' ), array( 'ID' => $this->ids['echo'] ) );
		$this->assertSame( array( $this->ids['echo'] ), $ask( array( 'post_name__in' => array( 'post_parent' ), 'orderby' => 'post_name__in' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
	}

	/**
	 * Then nobody but its author sees it, or nobody at all.
	 */
	public function test_what_is_above_can_change_its_status(): void {
		foreach ( array( 'draft', 'future', 'private', 'trash', 'publish' ) as $status ) {
			$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => $status ), array( 'ID' => $this->ids['child'] ) );
			clean_post_cache( $this->ids['child'] );
			$this->assertSame( 'publish' === $status ? 'child' : 'alpha', $this->found( array( 'post_status' => 'publish' ) )['grandchild'], $status );
			$this->assertSame( 'publish' !== $status, array_key_exists( 'grandchild', $this->found( array( 'post_status' => 'publish', 'post_parent' => $this->ids['alpha'] ) ) ), $status ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		}
		wp_delete_post( $this->ids['child'], true );
		$this->assertSame( 'alpha', $this->found()['grandchild'] );
	}

	/**
	 * Other posts keep the place and the order WordPress gives them, also next to contents.
	 */
	public function test_other_posts_stay_as_they_are(): void {
		$page              = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$below             = self::factory()->post->create( array( 'post_type' => 'page', 'post_parent' => $page ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$lost              = self::factory()->post->create( array( 'post_type' => 'page' ) );
		$file              = self::factory()->attachment->create( array( 'post_parent' => $page, 'post_title' => 'file' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->ids['lost'] = $lost;
		$this->put( 'lost', 999999999 );
		foreach ( array( 'any', array( Notices::TYPE, 'page', 'attachment' ) ) as $types ) {
			$ask = static fn ( array $arguments ): array => ( new WP_Query( $arguments + array( 'post_type' => $types, 'post_status' => array( 'publish', 'inherit' ), 'posts_per_page' => -1, 'orderby' => 'ID', 'order' => 'ASC' ) ) )->posts; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			foreach ( array( '', 'id=>parent' ) as $fields ) {
				$parents = wp_list_pluck( $ask( array( 'fields' => $fields ) ), 'post_parent', 'ID' );
				$this->assertSame( array( $page => 0, $below => $page, $lost => 999999999, $file => $page ), array_intersect_key( $parents, array_flip( array( $page, $below, $lost, $file ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
				$this->assertSame( $this->ids['alpha'], $parents[ $this->ids['deep'] ] );
			}
			$this->assertSame( array( $below, $file ), wp_list_pluck( $ask( array( 'post_parent' => $page ) ), 'ID' ) );
			$this->assertSame( array( $lost ), wp_list_pluck( $ask( array( 'post_parent' => 999999999 ) ), 'ID' ) );
		}
		$posts = new WP_Query( array( 'orderby' => 'date' ) );
		$this->assertStringEndsWith( 'post_date DESC', trim( explode( 'LIMIT', $posts->request )[0] ), 'A query for ordinary posts sorts as before.' );
		$this->assertSame( array( $lost, $below, $file, $page ), wp_list_pluck( ( new WP_Query( array( 'post_type' => array( Notices::TYPE, 'page', 'attachment' ), 'post__in' => array( $page, $below, $lost, $file ), 'post_status' => array( 'publish', 'inherit' ), 'orderby' => array( 'parent' => 'DESC', 'ID' => 'ASC' ) ) ) )->posts, 'ID' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
	}

	/**
	 * WordPress keeps the tree in order, but two requests at once can leave what should not be there.
	 */
	public function test_a_circle_and_a_parent_that_is_gone_end_the_way_up(): void {
		$this->put( 'echo', 999999999 );
		$this->assertSame( '', $this->found()['echo'] );
		$this->assertSame( array( 'alpha', 'echo' ), array_keys( $this->found( array( 'post_parent' => 0 ) ) ) );
		$this->put( 'top', 999999999 );
		$this->put( 'echo', $this->ids['top'] );
		$this->assertSame( array( 'alpha', 'echo' ), array_keys( $this->found( array( 'post_parent' => 0 ) ) ), 'Below a hidden one whose parent is gone.' );
		$this->put( 'alpha', 999999999 );
		$this->assertSame( array( 'alpha', 'echo' ), array_keys( $this->found( array( 'post_parent' => 0 ) ) ), 'What stands below alpha stays there.' );

		$this->put( 'hidden', $this->ids['lowest'] );
		$found = $this->found();
		$this->assertSame( array( '', '' ), array( $found['child'], $found['deep'] ), 'Below a circle of hidden ones.' );
		$this->assertSame( array( 'sibling' ), array_keys( $this->found( array( 'post_parent' => $this->ids['alpha'] ) ) ) );
		$this->put( 'hidden', $this->ids['child'] );
		$this->assertSame( '', $this->found()['child'], 'Not below itself.' );
		$this->put( 'alpha', $this->ids['alpha'] );
		$this->assertSame( 0, Tree::above( get_post( $this->ids['alpha'] ) ) );
		$this->put( 'alpha', $this->ids['sibling'] );
		$this->assertSame( array( $this->ids['alpha'] ), Tree::all_above( get_post( $this->ids['sibling'] ) ) );
		$this->put( 'echo', $this->ids['sibling'] );
		$this->assertSame( array( $this->ids['sibling'], $this->ids['alpha'] ), Tree::all_above( get_post( $this->ids['echo'] ) ), 'Below a circle, each of them once.' );

		// The request has read that somebody sees one of them, and a colleague hides it now.
		$this->put( 'hidden', $this->ids['child'] );
		$this->assertSame( 0, Tree::above( get_post( $this->ids['child'] ) ) );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => 'draft' ), array( 'ID' => $this->ids['child'] ) );
		$this->assertEqualSets( array( $this->ids['child'], $this->ids['hidden'], $this->ids['lower'], $this->ids['lowest'] ), Tree::stored_parents( array( $this->ids['child'] ) ), 'A circle ends the way down as well.' );
	}

	/**
	 * A list must not ask for each content, nor twice for the same.
	 */
	public function test_more_contents_need_no_more_statements(): void {
		$measure   = fn ( array $arguments = array() ): array => Query_Count::of( fn () => $this->found( $arguments ) );
		$total     = static fn ( array $count ): int => (int) array_sum( $count );
		$below     = fn (): array => $measure( array( 'post_parent__in' => array_values( $this->ids ) ) );
		$below();
		$below_few = $below();
		foreach ( array( array(), array( 'fields' => 'id=>parent' ), array( 'post_parent' => $this->ids['alpha'] ) ) as $round => $question ) {
			$measure( $question );
			$few = $measure( $question );
			foreach ( range( 1, 5 ) as $number ) {
				$this->add( "h$round$number", 'alpha', true );
				$this->add( "c$round$number", "h$round$number" );
				$this->add( "d$round$number", "h$round$number" );
			}
			$this->assertSame( array(), Query_Count::grown( $few, $measure( $question ) ) );
		}
		$this->assertSame( array(), Query_Count::grown( $below_few, $below() ), 'However many somebody asks for.' );
		// One more statement for each level that is hidden.
		$few = $total( $measure() );
		$top = $total( $measure( array( 'post_parent' => 0 ) ) );
		$this->add( 'lower still', 'lowest', true );
		$this->add( 'at the bottom', 'lower still', true );
		$this->put( 'deep', $this->ids['at the bottom'] );
		$this->assertSame( $few + 2, $total( $measure() ) );
		$this->assertSame( $top, $total( $measure( array( 'post_parent' => 0 ) ) ), 'For the top the hidden ones are read at once.' );
		$this->assertSame( 'alpha', $this->found()['deep'] );

		foreach ( array( $this->reader, $this->insider ) as $person ) {
			wp_set_current_user( $person );
			foreach ( array( array(), array( 'fields' => 'id=>parent' ), array( 'post_parent' => $this->ids['alpha'] ) ) as $question ) {
				$log = array();
				$see = static function ( string $sql ) use ( &$log ): string {
					$log[] = $sql;
					return $sql;
				};
				wp_cache_flush();
				add_filter( 'query', $see );
				$this->found( $question );
				remove_filter( 'query', $see );
				$this->assertSame( array_unique( $log ), $log, 'Nothing is asked twice.' );
				$this->assertCount( isset( $question['fields'] ) ? 0 : 1, preg_grep( '/SELECT\s+(SQL_CALC_FOUND_ROWS\s+)?wp\w*posts\.\*/', $log ), 'The posts themselves are read once.' );
				if ( $person === $this->insider ) {
					$this->assertCount( isset( $question['post_parent'] ) ? 1 : 0, preg_grep( '/ AS is_seen /', $log ), 'What is found is seen.' );
				}
			}
		}

		// The reader is a new object each time for a visitor, and after a second for everybody.
		wp_set_current_user( 0 );
		$child = get_post( $this->ids['child'] );
		$this->assertSame( 0, Tree::above( $child ) );
		$asked = $GLOBALS['wpdb']->num_queries;
		$this->assertSame( array( 0, $asked ), array( Tree::above( $child ), $GLOBALS['wpdb']->num_queries ) );
	}

	public function test_comments_below_a_content_are_those_somebody_sees_there(): void {
		$comments = array();
		foreach ( array( 'child', 'deep', 'sibling', 'grandchild', 'hidden' ) as $name ) {
			$comments[ $name ] = self::factory()->comment->create( array( 'comment_post_ID' => $this->ids[ $name ] ) );
		}
		$ask = fn ( mixed $above, array $more = array() ): array => array_keys( array_intersect( $comments, get_comments( $more + array( 'post_parent' => $above, 'fields' => 'ids' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		foreach ( array( $this->reader, $this->insider, $this->reader ) as $person ) {
			wp_set_current_user( $person );
			$is_reader = $this->reader === $person;
			$this->assertSame( $is_reader ? array( 'child', 'deep', 'sibling' ) : array( 'sibling', 'hidden' ), $ask( $this->ids['alpha'] ) );
			$this->assertSame( $is_reader ? array() : array( 'child' ), $ask( (string) $this->ids['hidden'] ) );
			$this->assertSame( $is_reader ? array( 'grandchild' ) : array( 'child', 'grandchild' ), $ask( array( $this->ids['hidden'], $this->ids['child'] ) ) );
			$this->assertSame( array( 'grandchild' ), $ask( $this->ids['child'], array( 'post_type' => Notices::TYPE ) ) );
		}
		$this->assertCount( 5 - 1, $ask( '' ) );
		// WordPress leaves it to the database which of two comments of the same second comes first.
		$query = new WP_Comment_Query( array( 'post_parent' => $this->ids['alpha'], 'number' => 7 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertMatchesRegularExpression( '/comment_date_gmt DESC, \w+\.comment_ID DESC/', $query->request );
		$this->assertSame( 'comment_ID', ( new WP_Comment_Query( array( 'post_parent' => $this->ids['alpha'], 'orderby' => 'comment_ID' ) ) )->query_vars['orderby'] ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
	}

	/**
	 * Without an answer nobody can tell what is hidden, so a content stands at the top.
	 */
	public function test_if_the_database_does_not_answer_nothing_is_told(): void {
		$deep  = get_post( $this->ids['deep'] );
		$child = get_post( $this->ids['grandchild'] );
		$GLOBALS['wpdb']->suppress_errors();
		$GLOBALS['wpdb']->query( 'SELECT 1' );
		wp_cache_set_posts_last_changed();
		add_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		$this->assertSame( array( 0, 0 ), array( Tree::above( $deep ), Tree::above( $child ) ) );
		$this->assertSame( array(), Tree::stored_parents( array( $this->ids['alpha'] ) ), 'Nobody sees anything then.' );
		remove_filter( 'query', array( Table_Audit::class, 'break_reading' ) );
		// Or only then, which is no answer.
		$break = static fn ( string $sql ): string => str_contains( $sql, ' AS is_seen ' ) ? 'SELECT NOTHING FROM' : $sql;
		add_filter( 'query', $break );
		$this->assertSame( array( null, null ), array( Tree::above( $deep ), Tree::above( $child ) ) );
		$this->assertSame( array( '', '' ), array( $this->found()['deep'] ?? '', Tree::all_above( $deep )[0] ?? '' ) );
		remove_filter( 'query', $break );
		foreach ( array( 0, $this->ids['alpha'] ) as $above ) {
			$this->assertGreaterThan( 1, count( Tree::stored_parents( array( $above ) ) ) );
			$break = static fn ( string $sql ): string => preg_match( '/ AS is_hidden,|\.post_parent IN \(/', $sql ) ? 'SELECT NOTHING FROM' : $sql;
			add_filter( 'query', $break );
			$this->assertSame( array( $above ), Tree::stored_parents( array( $above ) ), 'What stands below a hidden one is missing then.' );
			remove_filter( 'query', $break );
		}
		$GLOBALS['wpdb']->suppress_errors( false );
		$this->assertSame( array( $this->ids['alpha'], $this->ids['child'] ), array( Tree::above( $deep ), Tree::above( $child ) ), 'It is not kept.' );
	}

	public function test_a_site_without_such_a_type_is_left_alone(): void {
		Notices::register();
		$this->assertSame( array( true, true, true ), array( Tree::concerns( array() ), Tree::concerns( array( 'any' ) ), Tree::concerns( array( Info_Pages::NAME ) ) ) );
		// While the module is off, nothing of it is found.
		update_option( Options::MODULE_INFO_PAGES, '0' );
		$this->assertSame( array( false, false, false ), array( Tree::concerns( array() ), Tree::concerns( array( 'any' ) ), Tree::concerns( array( Info_Pages::NAME ) ) ) );
		$this->assertSame( array( Info_Pages::NAME ), Tree::types(), 'What is stored is still kept.' );
		// Another plugin can ask for posts while it answers for a setting.
		$count = 0;
		$ask   = static function ( mixed $value ) use ( &$count ): mixed {
			++$count;
			return $value;
		};
		add_filter( 'pre_option_' . Options::MODULE_INFO_PAGES, $ask );
		add_filter( 'pre_option_' . Options::MODULE_NEWS, $ask );
		$this->assertFalse( Tree::concerns( array( 'post', 'page' ) ) );
		$this->assertSame( 0, $count );
		$this->assertFalse( Tree::concerns( array( 'any' ) ) );
		$this->assertGreaterThan( 0, $count );
		delete_option( Options::MODULE_INFO_PAGES );
		unregister_post_type( Info_Pages::NAME );
		$this->assertSame( array(), Tree::types() );
		$this->assertFalse( Tree::concerns( array() ) );
		$this->assertSame( '1 = 0', Tree::is_content( 'posts' ) );
		$see = static fn ( array $clauses ): array => array( 'orderby' => 'seen' ) + $clauses;
		$this->assertSame( array( 'orderby' => "{$GLOBALS['wpdb']->posts}.post_parent" ), Tree_Queries::sort( array( 'orderby' => "{$GLOBALS['wpdb']->posts}.post_parent" ), new WP_Query() ) );
		$this->assertSame( $see( array() ), Tree_Queries::sort( $see( array() ) ), 'Other plugins ask with fewer values.' );
	}
}
