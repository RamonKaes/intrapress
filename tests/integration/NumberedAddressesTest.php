<?php
/**
 * Tests for addresses with the ID of a content.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Audience\Numbered_Addresses;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Notices;
use WP_Query;
use WP_UnitTestCase;

/**
 * Holds that an address names neither a title nor what stands above a content, and that no address tells where a hidden one stands. For news see `NewsTest`.
 *
 * @covers \IntraPress\Audience\Numbered_Addresses
 */
final class NumberedAddressesTest extends WP_UnitTestCase {

	/**
	 * IDs: `top`, below it `hidden`, below that `last`, and `other` at the top.
	 *
	 * @var array<string, int>
	 */
	private array $ids = array();

	public function set_up(): void {
		parent::set_up();
		$this->use_addresses( '/%postname%/' );
		$sales  = Departments::add( 'Sales' );
		$reader = Grants::person();
		Assignments::add( $reader, array( 'department' => Departments::add( 'IT' ) ) );
		$this->ids['top']    = Notices::add( array( 'organization' ), array( 'post_title' => 'Canteen' ) );
		$this->ids['hidden'] = Notices::add( array( "departments-$sales" ), $this->below( 'top' ) );
		$this->ids['last']   = Notices::add( array( 'organization' ), $this->below( 'hidden' ) );
		$this->ids['other']  = Notices::add( array( 'organization' ), array( 'post_title' => 'Canteen' ) );
		wp_set_current_user( $reader );
	}

	public function tear_down(): void {
		Notices::unregister();
		parent::tear_down();
	}

	/**
	 * Sets the kind of addresses, as at the beginning of a request.
	 *
	 * @param string $structure Structure, or empty for plain ones.
	 */
	private function use_addresses( string $structure ): void {
		$this->set_permalink_structure( $structure );
		create_initial_taxonomies();
		Notices::register( true, true );
		flush_rewrite_rules();
	}

	/**
	 * Returns data for a content below another one, with the title of that.
	 *
	 * @param string $name Name of the one above.
	 * @return array<string, mixed>
	 */
	private function below( string $name ): array {
		return array(
			'post_title'  => 'Canteen',
			'post_name'   => 'canteen',
			'post_parent' => $this->ids[ $name ],
		);
	}

	/**
	 * Returns what WordPress shows at an address.
	 *
	 * @param string $address Address with everything after the host.
	 * @return array{bool, int, string|null} Whether it is not found, what is shown, and where WordPress sends somebody on.
	 */
	private function open( string $address ): array {
		$this->go_to( home_url( $address ) );

		return array( is_404(), get_queried_object_id(), redirect_canonical( home_url( $address ), false ) );
	}

	public function test_the_address_has_the_id_wherever_a_content_stands(): void {
		$base = '/' . Notices::TYPE . '/';
		foreach ( array( 'top', 'last', 'other' ) as $name ) {
			$id = $this->ids[ $name ];
			$this->assertSame( home_url( "$base$id/" ), get_permalink( $id ), $name );
			$this->assertSame( (string) $id, get_page_uri( $id ), $name );
			$this->assertSame( (string) $id, get_post( $id )->post_name, $name );
			$this->assertSame( array( false, $id, null ), $this->open( "$base$id/" ), $name );
			wp_update_post( array( 'ID' => $id, 'post_name' => 'secret', 'post_title' => 'Secret' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One step.
			$this->assertSame( home_url( "$base$id/" ), get_permalink( $id ), $name );
		}
		$hidden = $this->ids['hidden'];
		$this->assertSame( home_url( "/?p=$hidden" ), get_permalink( $hidden ) );
		$this->assertSame( '', get_page_uri( $hidden ) );
		foreach ( array( $hidden, 999999 ) as $id ) {
			$this->assertSame( array( true, 0, null ), $this->open( "$base$id/" ) );
		}
		$this->assertSame( array( true, 0, null ), $this->open( "{$base}canteen/" ) );
		// WordPress would take the last number for a page of the text, and the one before it for the content.
		$this->assertSame( array( true, 0, null ), $this->open( "$base{$this->ids['top']}/{$this->ids['last']}/{$this->ids['other']}/" ) );

		$this->use_addresses( '' );
		foreach ( array( 'top', 'last' ) as $name ) {
			$id = $this->ids[ $name ];
			$this->assertSame( home_url( '/?' . Notices::TYPE . "=$id" ), get_permalink( $id ), $name );
			$this->assertSame( array( false, $id ), array_slice( $this->open( '/?' . Notices::TYPE . "=$id" ), 0, 2 ), $name );
		}
	}

	/**
	 * WordPress looks for the way down to a page. An answer that depends on it would tell whether 6 stands between 5 and 7, and a single number whether a content stands at the top.
	 */
	public function test_no_path_tells_where_a_content_stands(): void {
		list( 'top' => $top, 'hidden' => $hidden, 'last' => $last, 'other' => $other ) = $this->ids;
		$type  = Notices::TYPE;
		$paths = array(
			$last   => array( "$top/$hidden/$last", "$top/$last", "$other/$hidden/$last", "$last" ),
			$other  => array( "$other", "$top/$other", "$hidden/$other" ),
			$hidden => array( "$top/$hidden", "$other/$hidden", "$hidden" ),
			999999  => array( "$top/999999", "$other/999999", '999999' ),
		);
		foreach ( array( '/%postname%/', '' ) as $structure ) {
			$this->use_addresses( $structure );
			foreach ( array( "/?post_type=$type&pagename=", "/?$type=", "/?post_type[]=$type&post_type[]=page&pagename=" ) as $start ) {
				$answers = array();
				foreach ( $paths as $id => $ways ) {
					foreach ( $ways as $path ) {
						$found = $this->open( $start . $path );
						$this->assertSame( array( ! in_array( $id, array( $last, $other ), true ), in_array( $id, array( $last, $other ), true ) ? $id : 0 ), array_slice( $found, 0, 2 ), $start . $path );
						$answers[ $id ][] = $found[2];
					}
					$this->assertCount( 1, array_unique( $answers[ $id ] ), "WordPress sends everybody to the same place from $start with $id." );
				}
				$this->assertSame( $answers[ $hidden ], $answers[999999] );
			}
		}
		foreach ( array( 'canteen', '0', "$top/0" ) as $path ) {
			$this->assertSame( array( true, 0, null ), $this->open( "/?post_type=$type&pagename=$path" ), $path );
		}
	}

	public function test_the_path_of_a_page_stays_what_it_is(): void {
		$above = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'about' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$page  = self::factory()->post->create( array( 'post_type' => 'page', 'post_name' => 'us', 'post_parent' => $above ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		$ask   = static fn ( mixed $type, string $path ): array => wp_list_pluck( ( new WP_Query( array( 'post_type' => $type, 'pagename' => $path ) ) )->posts, 'ID' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( false, $page, null ), $this->open( '/about/us/' ) );
		foreach ( array( 'page', array( Notices::TYPE, 'page' ) ) as $type ) {
			$this->assertSame( array( $page ), $ask( $type, 'about/us' ) );
			$this->assertSame( array(), $ask( $type, 'us' ) );
		}

		// Another plugin lets a page have a number as slug, and WordPress takes the page for what was asked for.
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_name' => (string) $this->ids['last'] ), array( 'ID' => $above ) );
		clean_post_cache( $above );
		$query = new WP_Query( array( 'post_type' => Notices::TYPE, 'pagename' => (string) $this->ids['last'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( $this->ids['last'], $this->ids['last'] ), array( $query->posts[0]->ID, $query->get_queried_object_id() ) );
	}

	public function test_no_editor_offers_to_change_the_address(): void {
		require_once ABSPATH . 'wp-admin/includes/admin.php';
		foreach ( array( 'top', 'last' ) as $name ) {
			$id = $this->ids[ $name ];
			$this->assertSame( array( home_url( '/' . Notices::TYPE . "/$id/" ), (string) $id ), get_sample_permalink( $id, 'Secret' ) );
		}
		$this->assertSame( 'kept', apply_filters( 'get_sample_permalink', 'kept', $this->ids['top'] ), 'Other plugins ask with fewer values.' );
		$this->assertSame( '', wp_unique_post_slug( 'canteen', null, null, Notices::TYPE, null ), 'Or with none.' );
	}

	public function test_a_type_that_does_not_say_so_keeps_its_titles(): void {
		Notices::register( true );
		flush_rewrite_rules();
		$this->assertFalse( Numbered_Addresses::has( Notices::TYPE ) );
		$first  = Notices::add( array( 'organization' ), array( 'post_title' => 'Menu' ) );
		$second = Notices::add( array( 'organization' ), array( 'post_title' => 'Week', 'post_parent' => $first ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( home_url( '/' . Notices::TYPE . '/menu/week/' ), get_permalink( $second ) );
		$this->assertSame( array( false, $second, null ), $this->open( '/' . Notices::TYPE . '/menu/week/' ) );
		$this->assertTrue( $this->open( '/?post_type=' . Notices::TYPE . '&pagename=week' )[0] );
	}
}
