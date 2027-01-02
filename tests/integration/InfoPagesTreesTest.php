<?php
/**
 * Tests for saving info pages in a tree with pages somebody does not see.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Audiences;
use IntraPress\Audience\Editor;
use IntraPress\Audience\Senders;
use IntraPress\Database\Lock;
use IntraPress\Options;
use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Info_Pages;
use IntraPress\Tests\Support\Log_Data;
use IntraPress\Tests\Support\News;
use IntraPress\Visibility\Tree;
use IntraPress\Visibility\Tree_Changes;
use WP_REST_Request;
use WP_UnitTestCase;

/**
 * Compares a tree that has hidden pages with the same tree without them. Whoever saves a page must find everything in the same place in both, or the change would tell of a page they do not see.
 *
 * A tree is written as a line, such as `S S0 hI1 S2`. Each part is a page: `h` if whoever saves does not see it, its area, and the number of the page above it, counted from 0. The areas are `S` for Sales, `I` for IT, `N` for none, `B` for both and `X` for one this version does not know. `tS` is in the Trash.
 * What is saved is written as `save 0`, `area 0 I`, `move 3 0` and `move 3 top`. A program does it with `update 0` and `give 0 I`.
 *
 * Pages of two areas below each other are what a request leaves behind that died, or a program that writes the tables.
 *
 * @covers \IntraPress\Info_Pages\Place
 * @covers \IntraPress\Visibility\Tree_Changes
 * @covers \IntraPress\Visibility\Tree_Places
 */
final class InfoPagesTreesTest extends WP_UnitTestCase {

	/**
	 * Keys of the areas by their letter.
	 *
	 * @var array<string, string[]>
	 */
	private array $areas;

	/**
	 * Pages that are there already, by their number in the line and what they are, so that not each tree needs new ones.
	 *
	 * @var array<string, int>
	 */
	private array $pages = array();

	public function set_up(): void {
		parent::set_up();
		$sales       = 'department-' . Departments::add( 'Sales' );
		$it          = 'department-' . Departments::add( 'IT' );
		$this->areas = array(
			'S' => array( $sales ),
			'I' => array( $it ),
			'N' => array(),
			'B' => array( $sales, $it ),
			'X' => array( 'project_group-4' ),
		);

		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test does not know the type.
	}

	/**
	 * Logs in somebody who works in Sales.
	 *
	 * @param string|null $role Key of the role they have for Sales, or null for an administrator.
	 */
	private function log_in( ?string $role = null ): void {
		$department_id = (int) substr( $this->areas['S'][0], strlen( 'department-' ) );
		$user_id       = null === $role ? Grants::administrator() : Grants::person( $role, Scope::department( $department_id ) );
		Assignments::add( $user_id, array( 'department' => $department_id ) );
		wp_set_current_user( $user_id );
	}

	/**
	 * Takes a line apart.
	 *
	 * @param string $tree Tree.
	 * @return array{array<int, bool>, array<int, string>, array<int, int|null>} By the numbers of the pages: whether it is hidden, the letter of its area, and the number of the one above.
	 */
	private static function read( string $tree ): array {
		$parts = array_map( static fn ( string $part ): array => sscanf( ltrim( $part, 'ht' ), '%[A-Z]%d' ), explode( ' ', $tree ) );

		return array( array_map( static fn ( string $part ): bool => 'h' === $part[0], explode( ' ', $tree ) ), array_column( $parts, 0 ), array_column( $parts, 1 ) );
	}

	/**
	 * Plants a tree, past everything that would put it right at once.
	 *
	 * @param string $tree       Tree.
	 * @param bool   $has_hidden Whether the hidden pages are part of it. What stands below one has moved up otherwise.
	 * @return int[] IDs of the pages by their numbers.
	 */
	private function plant( string $tree, bool $has_hidden = true ): array {
		global $wpdb;
		list( $hidden, $areas, $above ) = self::read( $tree );
		$ids                            = array();
		foreach ( $areas as $number => $area ) {
			$key = $number . $area . (int) $hidden[ $number ];
			if ( ! isset( $this->pages[ $key ] ) ) {
				$id = Info_Pages::add( $this->areas['S'][0], $this->areas['S'], array( 'post_title' => "Page $number" ) );
				wp_set_object_terms( $id, $this->areas[ $area ], Senders::TAXONOMY );
				if ( $hidden[ $number ] ) {
					// There are no committees yet, so nobody is in this one.
					wp_set_object_terms( $id, 'committee-4', Audiences::TAXONOMY );
					$this->assertFalse( current_user_can( 'read_post', $id ) );
				}
				$this->pages[ $key ] = $id;
			}
			if ( $has_hidden || ! $hidden[ $number ] ) {
				$ids[ $number ] = $this->pages[ $key ];
			}
		}
		// Those of an earlier tree would hang below them.
		foreach ( array_diff( $this->pages, $ids ) as $id ) {
			$wpdb->update( $wpdb->posts, array( 'post_parent' => 0 ), array( 'ID' => $id ) );
			clean_post_cache( $id );
		}
		foreach ( $ids as $number => $id ) {
			$next = $above[ $number ];
			while ( null !== $next && ! isset( $ids[ $next ] ) ) {
				$next = $above[ $next ];
			}
			$status = 1 === preg_match( '/^h?t/', explode( ' ', $tree )[ $number ] ) ? 'trash' : 'publish';
			$wpdb->update( $wpdb->posts, array( 'post_parent' => null === $next ? 0 : $ids[ $next ], 'post_status' => $status ), array( 'ID' => $id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One statement.
		}
		array_map( 'clean_post_cache', $ids );

		return $ids;
	}

	/**
	 * Sends a change.
	 *
	 * @param int[]  $ids    IDs of the pages by their numbers.
	 * @param string $change What is saved.
	 * @return array{int, array<string, mixed>} Status and answer, without the time.
	 */
	private function send( array $ids, string $change ): array {
		list( $what, $number, $value ) = array( ...explode( ' ', $change ), '' );
		if ( 'update' === $what ) {
			return array( 200, array( wp_update_post( array( 'ID' => $ids[ $number ], 'post_title' => 'Saved' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One page.
		}
		if ( 'give' === $what ) {
			return array( 200, array( Editor::send_as( $ids[ $number ], Senders::from_key( $this->areas[ $value ][0] ) ) ) );
		}
		$request = new WP_REST_Request( 'POST', '/intrapress/v1/info-pages/' . $ids[ $number ] );
		$request->set_param( 'title', 'Saved' );
		if ( 'area' === $what ) {
			$request->set_param( 'sender', $this->areas[ $value ][0] );
		} elseif ( 'move' === $what ) {
			$request->set_param( 'parent', 'top' === $value ? 0 : $ids[ $value ] );
		}
		$answer = rest_do_request( $request );

		return array( $answer->get_status(), array_diff_key( $answer->get_data(), array_flip( array( 'modified', 'modified_gmt' ) ) ) );
	}

	/**
	 * Returns what somebody sees above each page they see.
	 *
	 * @param int[] $ids IDs of the pages by their numbers.
	 * @return array<int, string> Number of the one above, or `top`, by the number of each.
	 */
	private static function shown( array $ids ): array {
		$seen = array_filter( $ids, static fn ( int $id ): bool => current_user_can( 'read_post', $id ) );

		return array_map( static fn ( int $id ): string => self::written( (int) Tree::above( get_post( $id ) ), $ids ), $seen );
	}

	/**
	 * Returns what the database has above each page.
	 *
	 * @param int[] $ids IDs of the pages by their numbers.
	 * @return array<int, string>
	 */
	private static function stored( array $ids ): array {
		global $wpdb;

		return array_map( static fn ( int $id ): string => self::written( (int) $wpdb->get_var( $wpdb->prepare( 'SELECT post_parent FROM %i WHERE ID = %d', $wpdb->posts, $id ) ), $ids ), $ids );
	}

	/**
	 * Returns a page as it is written in a line.
	 *
	 * @param int   $id  ID of the page, 0 for the top.
	 * @param int[] $ids IDs of the pages by their numbers.
	 * @return string
	 */
	private static function written( int $id, array $ids ): string {
		return 0 === $id ? 'top' : (string) array_search( $id, $ids, true );
	}

	/**
	 * Saves in a tree and holds what is true after every change, whoever makes it.
	 *
	 * @param string $tree   Tree.
	 * @param int[]  $ids    IDs of its pages by their numbers.
	 * @param string $change What is saved.
	 * @return array{before: array<int, string>, after: array<int, string>, answer: array{int, array<string, mixed>}, log: array<int, array<string, string>>} Everything whoever saves could learn from it.
	 */
	private function save( string $tree, array $ids, string $change ): array {
		$text                          = "$tree, $change";
		$areas                         = self::read( $tree )[1];
		list( $what, $number, $value ) = array( ...explode( ' ', $change ), '' );
		$before                        = self::stored( $ids );
		$contents                      = array_map( array( News::class, 'stored' ), $ids );
		$shown                         = self::shown( $ids );
		$count                         = count( Log_Data::rows() );
		$answer                        = $this->send( $ids, $change );
		$log                           = array_slice( Log_Data::rows(), $count );
		$stored                        = self::stored( $ids );
		$after                         = self::shown( $ids );
		$is_fitting                    = in_array( $what, array( 'save', 'update' ), true );
		foreach ( $ids as $one => $id ) {
			$way  = array();
			$next = $before[ $one ];
			while ( 'top' !== $next && ! in_array( $next, $way, true ) ) {
				$way[] = $next;
				$next  = $before[ $next ];
			}
			$is_fitting = $is_fitting && ! in_array( (string) $one, $way, true ) && ( array() === $way || $areas[ $one ] === $areas[ $way[0] ] || 1 === preg_match( '/[NBX]/', $areas[ $one ] . $areas[ $way[0] ] ) );
			$next       = $stored[ $one ];
			$passed     = array();
			while ( 'top' !== $next ) {
				$this->assertArrayHasKey( $next, $ids, "$text: something else is above $one" );
				$this->assertNotContains( $next, $passed, "$text: $one is in a circle" );
				$passed[] = $next;
				$next     = $stored[ $next ];
			}
			if ( (int) $number !== $one ) {
				$this->assertSame( $contents[ $one ], News::stored( $id ), "$text: area or audience of $one" );
				// Another page stays, or moves up if it is below the one that was saved.
				$this->assertContains( $stored[ $one ], in_array( $number, $way, true ) ? array( ...$way, 'top' ) : array( $before[ $one ] ), "$text: place of $one" );
			}
		}
		if ( $is_fitting || 200 !== $answer[0] ) {
			$this->assertSame( $before, $stored, "$text: everything fits, or it was refused" );
		}
		if ( 200 === $answer[0] ) {
			$this->send( $ids, is_user_logged_in() ? "save $number" : "update $number" );
			$this->assertSame( $stored, self::stored( $ids ), "$text: once more" );
		}
		// The next tree needs it as it was.
		wp_set_object_terms( $ids[ $number ], $this->areas[ $areas[ $number ] ], Senders::TAXONOMY );

		return array(
			'before' => $shown,
			'after'  => $after,
			'answer' => $answer,
			'log'    => $log,
		);
	}

	/**
	 * Saves in a tree, then in the same one without the hidden pages, and compares everything whoever saves could learn.
	 *
	 * @param string $tree   Tree.
	 * @param string $change What is saved.
	 */
	private function compare( string $tree, string $change ): void {
		$this->assertSame( $this->save( $tree, $this->plant( $tree, false ), $change ), $this->save( $tree, $this->plant( $tree ), $change ), "$tree, $change" );
	}

	/**
	 * Does the same with pages that WordPress deletes, which looks at what has moved up then.
	 *
	 * A page without an area, or with two, keeps what stands above and below it together, so pages of two areas can stand below each other there. The lower one moves as soon as that page is deleted. Where that is so, the two trees are not the same before the change, and nothing is compared.
	 *
	 * @param string $tree   Tree.
	 * @param string $change What is saved.
	 */
	private function compare_deleted( string $tree, string $change ): void {
		$with = $this->save( $tree, $this->plant( $tree ), $change );
		$ids  = $this->plant( $tree );
		foreach ( array_keys( self::read( $tree )[0], true, true ) as $number ) {
			wp_delete_post( $ids[ $number ], true );
			$this->pages = array_diff( $this->pages, array( $ids[ $number ] ) );
			unset( $ids[ $number ] );
		}
		if ( self::shown( $ids ) === $with['before'] ) {
			$this->assertSame( $this->save( $tree, $ids, $change ), $with, "$tree, $change" );
		}
	}

	/**
	 * Returns everything that can be changed in a tree by somebody who does not see the hidden pages.
	 *
	 * @param string $tree Tree.
	 * @return string[]
	 */
	private static function changes( string $tree ): array {
		list( $hidden, $areas ) = self::read( $tree );
		$seen                   = array_keys( $hidden, false, true );
		$changes                = array();
		foreach ( $seen as $number ) {
			array_push( $changes, "save $number", "area $number " . ( 'I' === $areas[ $number ] ? 'S' : 'I' ), "move $number top" );
			foreach ( array_diff( $seen, array( $number ) ) as $other ) {
				$changes[] = "move $number $other";
			}
		}

		return $changes;
	}

	/**
	 * All chains of three pages with one or two hidden ones, and every change of each.
	 */
	public function test_a_hidden_page_in_a_chain_changes_nothing(): void {
		$this->log_in();
		$kinds = array( 'S', 'hS', 'I', 'hI' );
		// With IT at the top it is the same the other way round.
		foreach ( array( 'S', 'hS' ) as $first ) {
			foreach ( $kinds as $second ) {
				foreach ( $kinds as $third ) {
					$tree = "$first {$second}0 {$third}1";
					if ( str_contains( $tree, 'h' ) ) {
						foreach ( self::changes( $tree ) as $change ) {
							$this->compare( $tree, $change );
						}
					}
				}
			}
		}
	}

	/**
	 * Longer ways and branches. The first one is a defect of the first attempt to put this right.
	 *
	 * @testWith ["S S0 hI1 S2"]
	 *           ["I S0 S1 hI2 S3"]
	 *           ["S hI0 hI1 S2"]
	 *           ["S hI0 hS1 I2 S3"]
	 *           ["S hI0 S1 S2"]
	 *           ["hS I0 hI1 S2"]
	 *           ["hI hS0 S1 I2"]
	 *           ["S hI0 S1 I1 hS0 I4"]
	 *           ["S hN0 S1"]
	 *           ["S hB0 S1 S2"]
	 *           ["S S0 S1 hX1"]
	 *           ["S I0 hX1"]
	 *           ["S I0 hX0 S2"]
	 *           ["S hX0 S1"]
	 *           ["tS hI0 I1"]
	 *           ["tI htS0 S1 I2"]
	 *
	 * @param string $tree Tree.
	 */
	public function test_hidden_pages_change_nothing_in_a_larger_tree( string $tree ): void {
		$this->log_in();
		foreach ( self::changes( $tree ) as $change ) {
			$this->compare( $tree, $change );
		}
	}

	/**
	 * Somebody who may change the pages of Sales only saves one that has pages of IT and hidden ones around it.
	 */
	public function test_somebody_with_fewer_rights_learns_nothing_either(): void {
		$this->log_in( 'head_of_department' );
		foreach ( array( 'S S0 hI1 S2', 'S hI0 S1 I2', 'hS I0 S1' ) as $tree ) {
			foreach ( self::changes( $tree ) as $change ) {
				$this->compare( $tree, $change );
			}
		}
	}

	/**
	 * Whoever sees the hidden page finds the others where they would be if only the saved one had been deleted, and a page with another area below no page that was not there before.
	 *
	 * @testWith ["S hS0 S1 S2", "area 2 I", "top 0 top 1"]
	 *           ["S hI0 hS1 I2 S3", "save 4", "top 0 1 2 2"]
	 *           ["S hI0 hS1 S2", "save 0", "top top 0 2"]
	 *           ["S hI0 hI1 S2", "save 0", "top top 1 0"]
	 *           ["I S0 hN1 I2", "save 0", "top top 1 2"]
	 *           ["S hN0 I1", "save 0", "top 0 1"]
	 *           ["S hB0 I1", "save 0", "top 0 1"]
	 *           ["hI S0 S1", "area 2 I", "top 0 top"]
	 *           ["hI hI0 S1 S2", "area 3 I", "top 0 1 top"]
	 *           ["hI S0", "area 1 I", "top 0"]
	 *           ["hS S0 S1", "area 1 I", "top top 0"]
	 *           ["S hI0 N1", "update 1", "top top 0"]
	 *
	 * @param string $tree     Tree.
	 * @param string $change   What is saved.
	 * @param string $expected What the database has above each page then.
	 */
	public function test_a_page_stays_below_a_hidden_one_that_fits( string $tree, string $change, string $expected ): void {
		$this->log_in();
		$ids = $this->plant( $tree );
		$this->save( $tree, $ids, $change );
		$this->assertSame( explode( ' ', $expected ), self::stored( $ids ) );
	}

	/**
	 * Deletes a page and returns where the others are shown then.
	 *
	 * @param int[] $ids    IDs of the pages by their numbers.
	 * @param int   $number Number of the page.
	 * @return array<int, string>
	 */
	private function shown_without( array $ids, int $number ): array {
		wp_delete_post( $ids[ $number ], true );
		$this->pages = array_diff( $this->pages, array( $ids[ $number ] ) );
		unset( $ids[ $number ] );

		return self::shown( $ids );
	}

	/**
	 * After a page was deleted the one above it is looked at, and that can be another one than the one that is stored.
	 *
	 * @testWith ["S hI0 N1 S1"]
	 *           ["S I0 I1 hS1 S3"]
	 *           ["hS I0 S1 N0"]
	 *           ["hI N0 S1"]
	 *
	 * @param string $tree Tree.
	 */
	public function test_deleting_a_page_tells_of_no_hidden_one( string $tree ): void {
		$this->log_in();
		foreach ( array_keys( self::read( $tree )[0], false, true ) as $number ) {
			$expected = $this->shown_without( $this->plant( $tree, false ), $number );
			$this->assertSame( $expected, $this->shown_without( $this->plant( $tree ), $number ), "$tree, delete $number" );
		}
	}

	/**
	 * Without a person everything counts, so a page that WordPress deletes by itself leaves nothing behind.
	 */
	public function test_deleting_by_itself_puts_everything_right(): void {
		$ids = $this->plant( 'S N0 I1' );
		wp_delete_post( $ids[1], true );
		unset( $ids[1] );
		$this->assertSame( array( 0 => 'top', 2 => 'top' ), self::stored( $ids ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One tree.
	}

	/**
	 * A request dies after it has moved what stands below the page, or that is not stored. After the page is saved again everything stands where the first one would have put it. A page whose own area was new goes to the next one above that fits then, and not to the top, as nobody knows any more that it was new.
	 *
	 * @testWith ["S I0 S1 I2 S3", "save 0", 1]
	 *           ["S S0 S1 I2 S3", "give 1 I", 1]
	 *           ["S S0 S1 I2 S3", "give 1 I", 2]
	 *
	 * @param string $tree   Tree.
	 * @param string $change What is saved.
	 * @param int    $last   Number of the statement that does not come any more.
	 */
	public function test_saving_again_ends_what_a_dead_request_began( string $tree, string $change, int $last ): void {
		$this->log_in();
		$ids = $this->plant( $tree );
		$this->save( $tree, $ids, $change );
		$expected = self::stored( $ids );
		foreach ( array( true, false ) as $is_dead ) {
			$ids    = $this->plant( $tree );
			$before = self::stored( $ids );
			$count  = 0;
			$break  = static function ( string $query ) use ( &$count, $last, $is_dead ): string {
				if ( 1 !== preg_match( '/^UPDATE \S+ SET post_parent = CASE/', $query ) || ++$count !== $last ) {
					return $query;
				}
				return $is_dead ? throw new \RuntimeException( 'Dead.' ) : 'UPDATE NOTHING';
			};
			add_filter( 'query', $break );
			$quiet = $GLOBALS['wpdb']->suppress_errors();
			try {
				$this->send( $ids, $change );
				$this->assertFalse( $is_dead );
			} catch ( \RuntimeException $exception ) {
				$this->assertSame( 'Dead.', $exception->getMessage() );
			} finally {
				$GLOBALS['wpdb']->suppress_errors( $quiet );
				remove_filter( 'query', $break );
			}
			$this->assertSame( $last, $count, 'Nothing moves after that.' );
			array_map( 'clean_post_cache', $ids );
			$this->assertSame( 1 === $last, self::stored( $ids ) === $before );
			$this->send( $ids, 'save ' . explode( ' ', $change )[1] );
			$this->assertSame( $expected, self::stored( $ids ) );
			wp_set_object_terms( $ids[ (int) explode( ' ', $change )[1] ], $this->areas['S'], Senders::TAXONOMY );
		}
	}

	/**
	 * Trees nobody has thought of. They are the same in every run.
	 */
	public function test_hidden_pages_change_nothing_in_any_tree(): void {
		$this->log_in();
		mt_srand( 20270102 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_seeding_mt_srand -- The same trees each time.
		for ( $round = 0; $round < 60; $round++ ) {
			do {
				$parts = array();
				for ( $number = 0; $number < 6; $number++ ) {
					$parts[] = ( mt_rand( 0, 9 ) > 5 ? 'h' : '' ) . ( mt_rand( 0, 9 ) > 5 ? 'I' : 'S' ) . ( $number > 0 && mt_rand( 0, 9 ) > 0 ? mt_rand( max( 0, $number - 2 ), $number - 1 ) : '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- As above.
				}
				$tree    = implode( ' ', $parts );
				$changes = self::changes( $tree );
			} while ( ! str_contains( $tree, 'h' ) || array() === $changes );
			$this->compare( $tree, $changes[ mt_rand( 0, count( $changes ) - 1 ) ] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.rand_mt_rand -- As above.
			if ( 0 === $round % 3 ) {
				$number = (int) array_search( false, self::read( $tree )[0], true );
				$this->assertSame( $this->shown_without( $this->plant( $tree, false ), $number ), $this->shown_without( $this->plant( $tree ), $number ), "$tree, delete $number" );
			}
		}
	}

	/**
	 * All chains of three with a page that has no area or two, and one change of each, in turns.
	 */
	public function test_a_hidden_page_changes_nothing_beside_one_without_an_area_or_with_two(): void {
		$this->log_in();
		$kinds = array( 'S', 'hS', 'I', 'hI', 'N', 'hN', 'B', 'hB' );
		$turn  = 0;
		foreach ( $kinds as $first ) {
			foreach ( $kinds as $second ) {
				foreach ( $kinds as $third ) {
					$tree    = "$first {$second}0 {$third}1";
					$changes = self::changes( $tree );
					if ( array() === $changes || ! str_contains( $tree, 'h' ) || 0 === preg_match( '/[NB]/', $tree ) ) {
						continue;
					}
					$change = $changes[ $turn % count( $changes ) ];
					++$turn;
					if ( 0 === preg_match( '/h[NB]/', $tree ) ) {
						$this->compare( $tree, $change );
					} elseif ( 0 === preg_match( '/S0 h?I|I0 h?S|S h?I0|I h?S0/', $tree ) ) {
						$this->compare_deleted( $tree, $change );
					} else {
						// A deletion puts right what was left behind, so there is nothing to compare it with.
						$this->save( $tree, $this->plant( $tree ), $change );
					}
				}
			}
		}
	}

	/**
	 * Somebody who sees everything, somebody who may change the pages of one area only, and a program nobody is logged in for.
	 *
	 * @testWith ["S I0 S1 I2", "save 0", "top top 0 1"]
	 *           ["I S0 S1 I2 S3", "save 1", "top top 1 0 2"]
	 *           ["S I0 S1", "save 2", "top 0 0"]
	 *           ["S I0 I0 S1 S2 I3", "save 0", "top top top 0 0 1"]
	 *           ["S N0 I1 S2", "save 0", "top 0 1 1"]
	 *           ["B S0 I1 S2", "update 0", "top 0 1 2"]
	 *           ["B S0 I1", "save 1", "top 0 top"]
	 *           ["S S0 I1 S2", "area 0 I", "top top 0 1"]
	 *           ["S S0 S1", "area 1 I", "top top 0"]
	 *           ["I S0 S1", "area 2 I", "top 0 top"]
	 *
	 * @param string $tree     Tree.
	 * @param string $change   What is saved.
	 * @param string $expected What is above each page then.
	 */
	public function test_everybody_puts_right_what_was_left_behind( string $tree, string $change, string $expected ): void {
		foreach ( array( 'administrator', 'head_of_department', 'nobody' ) as $who ) {
			if ( 'nobody' !== $who ) {
				$this->log_in( 'administrator' === $who ? null : $who );
			} else {
				wp_set_current_user( 0 );
				$change = str_replace( array( 'save', 'area' ), array( 'update', 'give' ), $change );
			}
			$ids    = $this->plant( $tree );
			$before = self::stored( $ids );
			$answer = $this->save( $tree, $ids, $change )['answer'];
			// Nobody gives a page to an area they may not write for.
			$is_refused = 'head_of_department' === $who && str_starts_with( $change, 'area' );
			$this->assertSame( array( $is_refused ? 403 : 200, $is_refused ? $before : explode( ' ', $expected ) ), array( $answer[0], self::stored( $ids ) ), $who );
		}
	}

	/**
	 * Two requests at once can have made a circle, and WordPress opens it only if a page is saved as a post.
	 */
	public function test_a_circle_is_opened(): void {
		// Without a person, and for somebody who sees none of them.
		foreach ( array( 'S1 S0', 'S1 N0', 'S2 S0 S1', 'hS1 hS0', 'hS1 hS0 S1' ) as $tree ) {
			foreach ( array( 'update 0', 'give 0 I', 'give 0 S' ) as $change ) {
				wp_set_current_user( 0 );
				if ( str_contains( $tree, 'h' ) ) {
					$this->log_in();
				}
				$this->save( $tree, $this->plant( $tree ), $change );
			}
		}
		foreach ( array( 'S1 S0', 'S1 I0', 'S1 hI0', 'S2 S0 S1', 'S2 I0 S1', 'S2 hI0 hS1', 'S2 S0 I1 S0 hI3 S4' ) as $tree ) {
			foreach ( array( 'save 0', 'area 0 I', 'update 0', 'give 0 I', 'give 0 S' ) as $change ) {
				$this->save( $tree, $this->plant( $tree ), $change );
			}
		}
	}

	/**
	 * What fits is asked once for all pages of the same area, and WordPress reads the pages that move at once.
	 */
	public function test_more_pages_below_need_no_more_queries(): void {
		$this->log_in();
		$counts = array();
		foreach ( array( 'S S0 S0 I0 I0 I3', 'S S0 S0 S0 S0 S0 S0 I0 I0 I0 I0 I7 I8 I9' ) as $tree ) {
			foreach ( array( 'save 0', 'area 0 I', 'save 0' ) as $change ) {
				$ids = $this->plant( $tree );
				$this->send( $ids, 'save 0' );
				$this->plant( $tree );
				wp_cache_flush();
				$count = $GLOBALS['wpdb']->num_queries;
				$this->send( $ids, $change );
				$counts[ $tree ][] = $GLOBALS['wpdb']->num_queries - $count;
				wp_set_object_terms( $ids[0], $this->areas['S'], Senders::TAXONOMY );
			}
		}
		$this->assertSame( ...array_values( $counts ) );
	}

	/**
	 * Without an answer nobody knows where a page belongs, and one that was moved to the top would stay there.
	 */
	public function test_nothing_moves_if_the_database_does_not_answer(): void {
		$this->log_in();
		$tree  = 'S hI0 S1 I2';
		$quiet = $GLOBALS['wpdb']->suppress_errors();
		foreach ( array( 'save' => array( Tree_Changes::class, 'repair' ), 'area' => fn ( int $id ): mixed => Editor::send_as( $id, Senders::from_key( $this->areas['S'][0] ) ) ) as $what => $change ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- Two ways.
			$results = array();
			$failed  = array();
			$broken  = 0;
			do {
				$ids    = $this->plant( $tree );
				$before = self::stored( $ids );
				$count  = 0;
				$break  = static function ( string $query ) use ( &$count, &$failed, $broken ): string {
					$count += (int) str_starts_with( $query, 'SELECT' );
					if ( ! str_starts_with( $query, 'SELECT' ) || $count !== $broken + 1 ) {
						return $query;
					}
					$failed[ $broken ] = $query;
					return 'SELECT NOTHING FROM';
				};
				add_filter( 'query', $break );
				$change( $ids[2] );
				remove_filter( 'query', $break );
				$results[] = self::stored( $ids );
				++$broken;
			} while ( $count >= $broken );
			$right = array_pop( $results );
			$this->assertSame( array( 'top', '0', '0', 'top' ), $right, $what );
			$this->assertContains( $before, $results, $what );
			// Some answers are not needed, such as those WordPress keeps. And if it is not known what somebody may see, they see nothing: what stands below the page goes by everything above it then, as for anybody who does not see it.
			$possible = array( $before, $right, array( 'top', '0', '0', '1' ) );
			foreach ( $results as $number => $result ) {
				$this->assertContains( $result, $possible, "$what, statement $number" );
			}
			$this->assertSame( 'area' === $what, in_array( $possible[2], $results, true ), $what );
			if ( 'area' === $what ) {
				$number = array_key_last( preg_grep( '/ AS is_seen /', $failed ) );
				$this->assertSame( $before, $results[ $number ], 'It is not known what they see.' );
			}
		}
		$GLOBALS['wpdb']->suppress_errors( $quiet );
	}

	public function test_nothing_is_put_right_while_somebody_else_has_the_lock(): void {
		$this->log_in();
		$ids    = $this->plant( 'S I0' );
		$before = self::stored( $ids );
		update_option( Options::ORGANIZATION_LOCK, ( time() + MINUTE_IN_SECONDS ) . ' another', false );
		$this->assertSame( 200, $this->send( $ids, 'save 0' )[0] );
		$this->assertSame( $before, self::stored( $ids ) );
		update_option( Options::ORGANIZATION_LOCK, '0', false );
		$this->send( $ids, 'save 0' );
		$this->assertSame( array( 'top', 'top' ), self::stored( $ids ) );
	}

	public function test_an_exception_while_putting_right_leaves_no_lock_and_nothing_old(): void {
		$this->log_in();
		$ids = $this->plant( 'S I0 I0' );
		array_map( 'get_post', $ids );
		$throw = static function ( mixed $post_id ) use ( $ids ): void {
			if ( $ids[1] === $post_id ) {
				throw new \RuntimeException( 'Of another plugin.' );
			}
		};
		add_action( 'clean_post_cache', $throw );
		try {
			Tree_Changes::repair( $ids[0] );
			$this->fail( 'The exception was swallowed.' );
		} catch ( \RuntimeException $exception ) {
			$this->assertSame( 'Of another plugin.', $exception->getMessage() );
		} finally {
			remove_action( 'clean_post_cache', $throw );
		}
		$this->assertSame( array(), array_filter( array_column( ( new \ReflectionClass( Lock::class ) )->getStaticPropertyValue( 'held' ), 'depth' ) ) );
		$this->assertSame( array( 0, 0 ), array( get_post( $ids[1] )->post_parent, get_post( $ids[2] )->post_parent ), 'What WordPress keeps of them.' );
	}
}
