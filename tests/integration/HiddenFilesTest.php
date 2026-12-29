<?php
/**
 * Tests for files that belonged to a content or are made from one of its files.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Integration;

use IntraPress\Permissions\Scope;
use IntraPress\Tests\Support\Assignments;
use IntraPress\Tests\Support\Departments;
use IntraPress\Tests\Support\Grants;
use IntraPress\Tests\Support\Notices;
use IntraPress\Visibility\Comments;
use IntraPress\Visibility\Files;
use IntraPress\Visibility\Reader;
use WP_Query;
use WP_REST_Request;
use WP_UnitTestCase;
use wp_xmlrpc_server;

/**
 * A file is hidden as long as it is attached to a hidden content. WordPress detaches files when it deletes a content, and attaches some of those it makes itself to nothing.
 *
 * @covers \IntraPress\Visibility\Files
 * @covers \IntraPress\Visibility\Reader
 * @covers \IntraPress\Visibility\References
 */
final class HiddenFilesTest extends WP_UnitTestCase {

	/**
	 * Key of the rule for a department.
	 *
	 * @var string
	 */
	private string $rule = '';

	/**
	 * People by what they are.
	 *
	 * @var array<string, int>
	 */
	private array $people = array();

	public function set_up(): void {
		parent::set_up();
		Notices::register();
		require_once ABSPATH . 'wp-admin/includes/image.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/post.php';
		require_once ABSPATH . WPINC . '/class-IXR.php';
		require_once ABSPATH . WPINC . '/class-wp-xmlrpc-server.php';
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- One of another test has lost its hooks.

		$sales        = Departments::add( 'Sales' );
		$this->rule   = "departments-$sales";
		$this->people = array(
			'visitor'                       => 0,
			'member'                        => Grants::person(),
			'head'                          => Grants::person( 'head_of_department', Scope::department( $sales ) ),
			'uploader'                      => Grants::person( '', null, array( 'role' => 'author' ) ),
			'administrator of WordPress'    => Grants::person( '', null, array( 'role' => 'administrator' ) ),
			'administrator of the intranet' => Grants::administrator(),
		);
		Assignments::add( $this->people['member'], array( 'department' => $sales ) );
	}

	public function tear_down(): void {
		Notices::unregister();
		$GLOBALS['wp_rest_server'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
		$this->remove_added_uploads();
		parent::tear_down();
	}

	/**
	 * Adds a file.
	 *
	 * @param int                  $parent_id ID of the post it is attached to, 0 for none.
	 * @param array<string, mixed> $post      Values of the post.
	 * @return int ID.
	 */
	private function file( int $parent_id, array $post = array() ): int {
		$name = 'layoffs-' . wp_generate_password( 8, false ) . '.jpg';
		$path = wp_upload_dir()['path'] . "/$name";
		copy( DIR_TESTDATA . '/images/canola.jpg', $path );
		$id = self::factory()->attachment->create_object(
			$path,
			$parent_id,
			$post + array(
				'post_title'     => 'Layoffs',
				'post_excerpt'   => 'All of them',
				'post_mime_type' => 'image/jpeg',
				'post_author'    => $this->people['uploader'],
			)
		);
		wp_update_attachment_metadata( $id, wp_generate_attachment_metadata( $id, $path ) );

		return $id;
	}

	/**
	 * Returns who sees a file, and checks that each way says the same.
	 *
	 * @param int $file ID.
	 * @return string[] What they are.
	 */
	private function who_sees( int $file ): array {
		$found = array();
		foreach ( $this->people as $name => $person ) {
			wp_set_current_user( $person );
			$query  = new WP_Query( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'fields' => 'ids', 'posts_per_page' => -1 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$listed = array_column( (array) rest_get_server()->dispatch( new WP_REST_Request( 'GET', '/wp/v2/media' ) )->get_data(), 'id' );
			$said   = array(
				'a list'                 => in_array( $file, $query->posts, true ),
				'the REST API, list'     => in_array( $file, $listed, true ),
				'the REST API'           => 200 === rest_get_server()->dispatch( new WP_REST_Request( 'GET', "/wp/v2/media/$file" ) )->get_status(),
				'the excerpt'            => get_post( $file )->post_excerpt === get_the_excerpt( $file ),
				'the address'            => false !== wp_get_attachment_url( $file ) && '' !== wp_get_attachment_url( $file ),
				'the one place'          => Reader::of( $person )->may_read( get_post( $file ) ),
				'the number of comments' => 0 < get_comments( array( 'post_id' => $file, 'count' => true ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			);
			if ( '' === get_post( $file )->post_excerpt ) {
				// A cover has none.
				unset( $said['the excerpt'] );
			}
			$this->assertCount( 1, array_unique( $said ), "$name: " . wp_json_encode( $said ) );
			if ( ! $said['a list'] ) {
				$this->assertFalse( current_user_can( 'edit_post', $file ), $name );
			}
			if ( $said['a list'] ) {
				$found[] = $name;
			}
		}
		wp_set_current_user( 0 );

		return $found;
	}

	/**
	 * WordPress attaches the files to nothing when it deletes a content, and everybody would find them from then on: after 30 days in the Trash even without anybody doing something.
	 */
	public function test_a_file_stays_closed_when_its_content_is_deleted(): void {
		$everybody = array_keys( $this->people );
		$of_sales  = array( 'member', 'head', 'administrator of the intranet' );
		foreach ( array(
			array( array( $this->rule ), 'publish', $of_sales, array( 'uploader', 'administrator of the intranet' ) ),
			array( array(), 'auto-draft', array( 'administrator of the intranet' ), array( 'uploader', 'administrator of the intranet' ) ),
			array( array( 'committee-4' ), 'publish', array(), array( 'uploader' ) ),
			array( array( $this->rule ), 'draft', array(), array( 'uploader' ), 'committee-4' ),
			array( array( $this->rule ), 'draft', array(), array( 'uploader' ), 'future-7' ),
			array( array( $this->rule ), 'draft', array( 'administrator of the intranet' ), array( 'uploader', 'administrator of the intranet' ), 'human_resources' ),
			array( array( $this->rule, 'future-7' ), 'publish', array( 'member' ), array( 'uploader' ) ),
		) as $case ) {
			list( $rules, $status, $before, $after ) = $case;

			$content = Notices::send_as( Notices::add( array(), array( 'post_status' => $status ) ), $case[4] ?? '' );
			array_map( static fn ( string $rule ) => Notices::force( $content, $rule ), $rules );
			$file = $this->file( $content );
			self::factory()->comment->create( array( 'comment_post_ID' => $file ) );
			$this->assertSame( $before, $this->who_sees( $file ) );
			$this->assertInstanceOf( \WP_Post::class, wp_delete_post( $content, true ) );
			$this->assertSame( $after, $this->who_sees( $file ), 'WordPress leaves the old values in the object cache.' );
			clean_post_cache( $file );
			$this->assertSame( 0, get_post( $file )->post_parent, 'WordPress attaches it to nothing.' );
			$this->assertSame( $after, $this->who_sees( $file ), wp_json_encode( $case ) );
		}
		$this->assertSame( array(), Comments::limit_recipients( array( get_option( 'admin_email' ) ), self::factory()->comment->create( array( 'comment_post_ID' => $file ) ) ), 'Nor does a mail tell of it.' );

		// WordPress looks for the addresses of files in the text of a post that comes through XML-RPC. Whoever knows the address could take the file over like that.
		$server = new wp_xmlrpc_server();
		$post   = self::factory()->post->create( array( 'post_author' => $this->people['uploader'] ) );
		$server->attach_uploads( $post, 'All of it: ' . get_post( $file )->guid );
		clean_post_cache( $file );
		$this->assertSame( array( $post, array( 'uploader' ) ), array( get_post( $file )->post_parent, $this->who_sees( $file ) ), 'Nobody has decided to open it.' );
		wp_update_post( array( 'ID' => $file, 'post_title' => 'More layoffs' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( 'uploader' ), $this->who_sees( $file ), 'Nor has somebody who changes its title.' );
		wp_update_post( array( 'ID' => $file, 'post_parent' => 0 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		$this->assertSame( array( 'uploader' ), $this->who_sees( $file ) );
		$again = Notices::add( array( $this->rule ) );
		$server->attach_uploads( $again, get_post( $file )->guid );
		clean_post_cache( $file );
		$this->assertSame( array(), $this->who_sees( $file ), 'Both decide, and whoever uploaded it does not see that content.' );
		$this->assertInstanceOf( \WP_Post::class, wp_delete_post( $again, true ) );
		$this->assertSame( array( 'uploader' ), $this->who_sees( $file ), 'It stays as closed as it was.' );

		// Somebody who sees it attaches it to something else, and it follows that.
		$post = self::factory()->post->create();
		$move = static function ( int $parent_id ) use ( $file ): void {
			wp_update_post( array( 'ID' => $file, 'post_parent' => $parent_id ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		};
		$move( $post );
		$this->assertSame( $everybody, $this->who_sees( $file ) );
		$move( Notices::add( array( $this->rule ) ) );
		$this->assertSame( $of_sales, $this->who_sees( $file ) );
		$move( 0 );
		$this->assertSame( $everybody, $this->who_sees( $file ), 'Taken away by hand, as from every post.' );
	}

	/**
	 * The media library has a statement of its own for it.
	 */
	public function test_the_media_library_attaches_a_file_as_well(): void {
		$content = Notices::add( array( $this->rule ) );
		$file    = $this->file( $content );
		self::factory()->comment->create( array( 'comment_post_ID' => $file ) );
		wp_delete_post( $content, true );
		$click = function ( string $action, int $parent_id ) use ( $file ): void {
			wp_set_current_user( $this->people['administrator of the intranet'] );
			get_userdata( get_current_user_id() )->add_role( 'administrator' );
			$_REQUEST['media'] = array( $file );
			$leave             = static fn () => throw new \RuntimeException( 'Done.' );
			add_filter( 'wp_redirect', $leave );
			try {
				wp_media_attach_action( $parent_id, $action );
				$this->fail( 'WordPress leads back to the list.' );
			} catch ( \RuntimeException $done ) {
				$this->assertSame( 'Done.', $done->getMessage() );
			} finally {
				remove_filter( 'wp_redirect', $leave );
				unset( $_REQUEST['media'] );
				clean_post_cache( $file );
			}
		};
		$post  = self::factory()->post->create();
		$click( 'detach', $post );
		$this->assertSame( array( 'uploader', 'administrator of the intranet' ), $this->who_sees( $file ) );
		$click( 'attach', $post );
		$this->assertSame( array_keys( $this->people ), $this->who_sees( $file ) );
	}

	/**
	 * Whoever deletes an account and takes over what it wrote is the author from then on. That does not open what was for a committee.
	 */
	public function test_who_takes_over_the_files_of_an_account_does_not_see_those_of_a_committee(): void {
		$closed = Notices::add();
		$open   = Notices::add( array( $this->rule ) );
		Notices::force( $closed, 'committee-4' );
		$files = array( $this->file( $closed ), $this->file( $closed, array( 'post_author' => 0 ) ), $this->file( $open ) );
		foreach ( $files as $file ) {
			self::factory()->comment->create( array( 'comment_post_ID' => $file ) );
		}
		wp_delete_post( $closed, true );
		wp_delete_post( $open, true );
		require_once ABSPATH . 'wp-admin/includes/user.php';
		$this->assertSame( array( array( 'uploader' ), array() ), array( $this->who_sees( $files[0] ), $this->who_sees( $files[1] ) ) );
		$uploader = $this->people['uploader'];
		unset( $this->people['uploader'] );
		is_multisite() ? remove_user_from_blog( $uploader, get_current_blog_id(), $this->people['administrator of WordPress'] ) : wp_delete_user( $uploader, $this->people['administrator of WordPress'] );
		array_map( 'clean_post_cache', $files );
		$this->assertSame( $this->people['administrator of WordPress'], (int) get_post( $files[0] )->post_author );
		$this->assertSame( array( array(), array(), array( 'administrator of WordPress', 'administrator of the intranet' ) ), array_map( array( $this, 'who_sees' ), $files ) );
	}

	/**
	 * Some plugins delete the files together with a post, and ask for them at the last moment before that.
	 */
	public function test_other_plugins_find_the_files_before_the_content_is_deleted(): void {
		$content = Notices::add( array( $this->rule ) );
		$file    = $this->file( $content );
		$found   = array();
		add_action(
			'before_delete_post',
			static function ( int $id ) use ( &$found ): void {
				$found = array_keys( get_children( array( 'post_parent' => $id, 'post_type' => 'attachment' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			}
		);
		wp_set_current_user( $this->people['head'] );
		wp_delete_post( $content, true );
		$this->assertSame( array( $file ), $found );
	}

	/**
	 * XML-RPC attaches the files whose address is in the text with a statement of its own, and leaves the old values in the object cache.
	 */
	public function test_a_file_that_is_attached_through_xml_rpc_is_hidden_at_once(): void {
		$author  = get_userdata( $this->people['uploader'] );
		$content = Notices::add( array( $this->rule ), array( 'post_author' => $author->ID ) );
		wp_set_password( 'secret', $author->ID );
		$server = new wp_xmlrpc_server();
		foreach ( array(
			'wp_newPost'  => static fn ( string $text ): array => array( 1, $author->user_login, 'secret', array( 'post_type' => Notices::TYPE, 'post_status' => 'draft', 'post_content' => $text ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'wp_editPost' => static fn ( string $text ): array => array( 1, $author->user_login, 'secret', $content, array( 'post_content' => $text ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		) as $method => $arguments ) {
			$file = $this->file( 0 );
			self::factory()->comment->create( array( 'comment_post_ID' => $file ) );
			$this->assertSame( array_keys( $this->people ), $this->who_sees( $file ) );
			$answer = call_user_func( array( $server, $method ), $arguments( 'See ' . get_post( $file )->guid ) );
			$this->assertTrue( true === $answer || is_numeric( $answer ), $method . wp_json_encode( $answer ) );
			$this->assertNotContains( 'visitor', $this->who_sees( $file ), $method );
			$this->assertSame( Notices::TYPE, get_post_type( get_post( $file )->post_parent ), $method );
		}
	}

	public function test_a_file_is_not_open_to_those_who_see_the_content_above(): void {
		Notices::register( true );
		$above   = Notices::add( array( 'organization' ) );
		$content = Notices::add( array(), array( 'post_parent' => $above ) );
		Notices::force( $content, 'committee-4' );
		$file = $this->file( $content );
		self::factory()->comment->create( array( 'comment_post_ID' => $file ) );
		wp_delete_post( $content, true );
		clean_post_cache( $file );
		$this->assertSame( $above, get_post( $file )->post_parent, 'WordPress attaches it there.' );
		$this->assertSame( array(), $this->who_sees( $file ), 'Those who see the one above did not see this one, and the other way round.' );
		Assignments::add( $this->people['uploader'], array( 'department' => Departments::add( 'Purchasing' ) ) );
		$this->assertSame( array( 'uploader' ), $this->who_sees( $file ), 'Somebody who sees both.' );
	}

	public function test_a_file_of_another_post_is_as_open_as_before(): void {
		$post = self::factory()->post->create();
		$file = $this->file( $post );
		self::factory()->comment->create( array( 'comment_post_ID' => $file ) );
		wp_delete_post( $post, true );
		$this->assertSame( array_keys( $this->people ), $this->who_sees( $file ) );
		$this->assertFalse( metadata_exists( 'post', $file, Files::MARK ) );
	}

	/**
	 * A content that stays in the Trash can be deleted again later. A file that is open cannot be closed again for those who have seen it.
	 */
	public function test_a_content_whose_files_cannot_be_closed_is_not_deleted(): void {
		global $wpdb;
		$content = Notices::add( array( $this->rule ) );
		$file    = $this->file( $content );
		$second  = $this->file( $content );
		self::factory()->comment->create( array( 'comment_post_ID' => $file ) );
		add_filter( 'pre_delete_post', '__return_false' );
		$this->assertFalse( wp_delete_post( $content, true ) );
		remove_filter( 'pre_delete_post', '__return_false' );
		$this->assertSame( $content, get_post( $file )->post_parent, 'Another plugin keeps the content, and so it keeps its file.' );
		$errors = $wpdb->suppress_errors();
		foreach ( array( "SELECT ID FROM `$wpdb->posts` WHERE post_parent" => '', "SELECT * FROM $wpdb->posts WHERE ID = $file " => '', "INSERT INTO `$wpdb->postmeta`" => "($second," ) as $start => $part ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$broken = 0;
			$break  = static function ( string $sql ) use ( $start, $part, &$broken ): string {
				if ( ! str_starts_with( $sql, $start ) || ( '' !== $part && ! str_contains( str_replace( ' ', '', $sql ), $part ) ) ) {
					return $sql;
				}
				++$broken;
				return 'SELECT nothing FROM nowhere';
			};
			clean_post_cache( $file );
			add_filter( 'query', $break );
			$this->assertFalse( wp_delete_post( $content, true ), $start );
			remove_filter( 'query', $break );
			$this->assertSame( 1, $broken, $start );
			$this->assertInstanceOf( \WP_Post::class, get_post( $content ) );
			$this->assertSame( array( 'member', 'head', 'administrator of the intranet' ), $this->who_sees( $file ), 'The content is still there, and so are those who see its files.' );
		}
		$break = static fn ( string $sql ): string => str_contains( $sql, $wpdb->postmeta ) ? 'SELECT nothing FROM nowhere' : $sql;
		wp_cache_flush();
		add_filter( 'query', $break );
		$this->assertFalse( wp_delete_post( $content, true ), 'Nobody knows whether the file is closed already.' );
		remove_filter( 'query', $break );
		wp_cache_flush();
		$mark = static fn (): array => array( Files::close( null, get_post( $content ) ), get_post_meta( $file, Files::MARK, true ) );
		$this->assertSame( array( null, "$content:" . Notices::TYPE ), $mark() );
		$this->assertSame( array( null, "$content:" . Notices::TYPE ), $mark(), 'It has that mark already.' );
		$break = static fn ( string $sql ): string => str_contains( $sql, $wpdb->term_relationships ) ? 'SELECT nothing FROM nowhere' : $sql;
		wp_cache_flush();
		add_filter( 'query', $break );
		$this->assertSame( array( null, "$content:" . Files::of_uploader( $this->people['uploader'] ) ), $mark(), 'Nobody knows whom it was for.' );
		remove_filter( 'query', $break );
		wp_cache_flush();
		$mark();
		$break = static fn ( string $sql ): string => str_contains( $sql, $wpdb->postmeta ) ? 'SELECT nothing FROM nowhere' : $sql;
		Notices::force( $content, 'committee-4' );
		wp_delete_post( $content, true );
		$this->assertSame( array( 'uploader' ), $this->who_sees( $file ), 'The audience has changed since the first attempt.' );
		clean_post_cache( $file );
		add_filter( 'query', $break );
		$this->assertFalse( Reader::of( $this->people['administrator of WordPress'] )->may_read( get_post( $file ) ), 'The database does not say whether it is closed.' );
		remove_filter( 'query', $break );
		$this->assertFalse( Reader::of( $this->people['administrator of WordPress'] )->may_read( get_post( $file ) ), 'And that was not kept.' );
		$wpdb->suppress_errors( $errors );
		$plain = self::factory()->post->create( array( 'post_type' => 'attachment' ) );
		$this->assertSame( array(), get_post_meta( $plain ) );
		$this->assertTrue( Reader::nobody()->may_read( get_post( $plain ) ), 'A file without a single field.' );
	}

	/**
	 * WordPress makes a new file of a picture that is cropped or turned in the editor, with the title of the old one, and attaches it to nothing.
	 */
	public function test_a_cropped_picture_belongs_to_the_same_content(): void {
		$crop    = function ( int $file, array $values = array() ): int {
			wp_set_current_user( $this->people['uploader'] );
			$request = new WP_REST_Request( 'POST', "/wp/v2/media/$file/edit" );
			$request->set_body_params(
				$values + array(
					'src'       => wp_get_attachment_image_url( $file, 'full' ),
					'modifiers' => array(
						array(
							'type' => 'crop',
							'args' => array( 'left' => 10, 'top' => 10, 'width' => 50, 'height' => 50 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
						),
					),
				)
			);
			$answer = rest_get_server()->dispatch( $request );
			$this->assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
			$new = $answer->get_data()['id'];
			$this->assertNotSame( $file, $new );
			self::factory()->comment->create( array( 'comment_post_ID' => $new ) );
			return $new;
		};
		$content = Notices::add( array( $this->rule ), array( 'post_author' => $this->people['uploader'] ) );
		$file    = $this->file( $content );
		$new     = $crop( $file );
		$free    = $this->file( 0 );
		$this->assertSame( array( $content, 0 ), array( get_post( $new )->post_parent, get_post( $free )->post_parent ), 'The next file has nothing to do with it.' );
		$this->assertSame( array( 'member', 'head', 'uploader', 'administrator of the intranet' ), $this->who_sees( $new ) );
		if ( is_wp_version_compatible( '6.9' ) ) {
			$post = self::factory()->post->create( array( 'post_author' => $this->people['uploader'] ) );
			$this->assertSame( $post, get_post( $crop( $file, array( 'post' => $post ) ) )->post_parent, 'Whoever crops it can say where it goes.' );
		}
		wp_delete_post( $content, true );
		$this->assertSame( array( 'uploader', 'administrator of the intranet' ), $this->who_sees( $crop( $file ) ), 'One whose content was deleted.' );

		$other = $crop( $this->file( self::factory()->post->create( array( 'post_author' => $this->people['uploader'] ) ) ) );
		$this->assertSame( 0, get_post( $other )->post_parent, 'WordPress decides about its own posts.' );
		$this->assertSame( array_keys( $this->people ), $this->who_sees( $other ) );
	}

	/**
	 * WordPress takes the cover out of a sound or a video, makes a file of it with the name of the other one, and attaches it to nothing.
	 */
	public function test_the_cover_of_a_sound_belongs_to_the_same_content(): void {
		$sound   = function ( int $parent_id, string $color, bool $has_another = false ): int {
			$image = imagecreatetruecolor( 8, 8 );
			imagefill( $image, 0, 0, (int) hexdec( $color ) );
			ob_start();
			imagepng( $image );
			// Version 2.3 of ID3: the frame `APIC` with the type of the picture, an empty description and the picture. Its length has 7 bits in each byte. Some frames of silence follow.
			$picture = "\0image/png\0\3\0" . ob_get_clean();
			$frame   = 'APIC' . pack( 'N', strlen( $picture ) ) . "\0\0$picture";
			$length  = implode( '', array_map( static fn ( int $bits ): string => chr( ( strlen( $frame ) >> $bits ) & 127 ), array( 21, 14, 7, 0 ) ) );
			$path    = wp_upload_dir()['path'] . "/speech-$color.mp3";
			file_put_contents( $path, "ID3\3\0\0$length$frame" . str_repeat( "\xFF\xFB\x90\0" . str_repeat( "\0", 413 ), 40 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file for the test.
			$file = self::factory()->attachment->create_object( $path, $parent_id, array( 'post_mime_type' => 'audio/mpeg', 'post_author' => $this->people['uploader'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			if ( $has_another ) {
				add_post_meta( $file, '_thumbnail_id', self::factory()->attachment->create() );
			}
			wp_set_current_user( $this->people['uploader'] );
			wp_update_attachment_metadata( $file, wp_generate_attachment_metadata( $file, $path ) );
			$cover = (int) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT meta_value FROM %i WHERE post_id = %d AND meta_key = %s', $GLOBALS['wpdb']->postmeta, $file, '_thumbnail_id' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Past the hook.
			$this->assertStringContainsString( "speech-$color-mp3-image", (string) get_attached_file( $cover ) );
			$kept = get_post( $cover )->post_parent;
			clean_post_cache( $cover );
			$this->assertSame( get_post( $cover )->post_parent, $kept, 'What is kept is what the database has.' );
			self::factory()->comment->create( array( 'comment_post_ID' => $cover ) );
			return $cover;
		};
		$content = Notices::add( array( $this->rule ) );
		$cover   = $sound( $content, 'aa0000' );
		$this->assertSame( $content, get_post( $cover )->post_parent );
		$this->assertSame( array( 'member', 'head', 'administrator of the intranet' ), $this->who_sees( $cover ) );
		$this->assertSame( $content, get_post( $sound( $content, '0000aa', true ) )->post_parent, 'The sound had another cover before.' );
		foreach ( array( 'the media library' => 0, 'a post' => self::factory()->post->create() ) as $place => $parent_id ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$cover = $sound( $parent_id, dechex( 0x00bb00 + 0x110000 * ( 1 + min( 1, $parent_id ) ) ) );
			$this->assertSame( 0, get_post( $cover )->post_parent, $place );
			$this->assertSame( array_keys( $this->people ), $this->who_sees( $cover ), $place );
			$this->assertFalse( metadata_exists( 'post', $cover, Files::MARK ), $place );
		}
	}

	/**
	 * Whoever may write a post can name any ID in it, and would read the size of the picture in the preview.
	 */
	public function test_a_block_says_nothing_about_a_hidden_file(): void {
		$file = $this->file( Notices::add( array( $this->rule ) ) );
		$path = wp_get_upload_dir()['baseurl'] . '/' . get_post_meta( $file, '_wp_attached_file', true );
		$show = static function ( int $id ) use ( $path ): string {
			$image = "<!-- wp:image {\"id\":$id,\"lightbox\":{\"enabled\":true}} --><figure><img src=\"x.png\"/></figure><!-- /wp:image -->";
			$menu  = self::factory()->post->create( array( 'post_type' => 'wp_navigation', 'post_content' => $image ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One menu.
			$sizes = array();
			// Menus and groups of widgets render the blocks in them without the hook for their data.
			foreach ( array( $image, "<!-- wp:group --><div>$image</div><!-- /wp:group -->", "<!-- wp:widget-group -->$image<!-- /wp:widget-group -->", "<!-- wp:navigation {\"ref\":$menu} /-->" ) as $blocks ) {
				do_blocks( $blocks );
				$states  = wp_interactivity_state( 'core/image' )['metadata'];
				$sizes[] = array( count( $states ), end( $states ) );
			}
			$sizes = array_map( static fn ( array $size ): array => array( $size[0] - $sizes[0][0], $size[1] ), $sizes );
			$parts = array(
				$sizes,
				do_blocks( "<!-- wp:video {\"id\":$id} --><figure><video src=\"x.mp4\"></video></figure><!-- /wp:video -->" ),
				wp_filter_content_tags( "<img src=\"$path\" class=\"wp-image-$id\"/>" ),
				(string) wp_get_attachment_caption( $id ),
			);
			return str_replace( "wp-image-$id", 'wp-image-ID', (string) wp_json_encode( $parts, JSON_UNESCAPED_SLASHES ) );
		};
		wp_set_current_user( $this->people['uploader'] );
		$this->assertSame( $show( 987654321 ), $show( $file ) );
		wp_set_current_user( $this->people['member'] );
		$seen = $show( $file );
		foreach ( array( '"targetWidth":640', 'srcset', 'width=', 'All of them' ) as $part ) {
			$this->assertStringContainsString( $part, $seen, 'Whoever sees it gets all of it.' );
		}
	}
}
