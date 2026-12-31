<?php
/**
 * Content that is hidden from somebody.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use IntraPress\Audience\Rule;
use IntraPress\Audience\Term_Store;
use IntraPress\News\Channels;
use IntraPress\News\Details;
use IntraPress\News\Post_Type;
use IntraPress\Visibility\Files;

/**
 * A content with everything WordPress hangs on one: a draft next to it, an attachment, revisions, comments, a menu item. Each text is a word that stands nowhere else, and each ID a
 * number nothing else has.
 *
 * `remove()` takes all of it out of the database, past WordPress, so that a test can ask the same question on a site that never had it.
 */
final class Secret {

	/**
	 * ID of the content. The others follow it.
	 */
	public const CONTENT = 918273001;

	/**
	 * ID of a second one that is not published.
	 */
	public const DRAFT = 918273002;

	/**
	 * ID of a file on the content.
	 */
	public const ATTACHMENT = 918273003;

	/**
	 * ID of a revision.
	 */
	public const REVISION = 918273004;

	/**
	 * ID of a file whose content was deleted.
	 */
	public const LEFT = 918273005;

	/**
	 * ID of one at the top that has another content below it, see `stand_among()`. It is added last, and the database gives the next ID after the highest one to something else.
	 */
	public const TOP = 918273000;

	/**
	 * ID of an approved comment.
	 */
	public const COMMENT = 817263011;

	/**
	 * ID of a comment that waits for approval.
	 */
	public const HELD_COMMENT = 817263012;

	/**
	 * Words by the place they stand in.
	 *
	 * @var array<string, string>
	 */
	public array $words = array();

	/**
	 * Key of the sender: those it is for have written it.
	 *
	 * @var string
	 */
	public readonly string $sender;

	/**
	 * Adds the content.
	 *
	 * @param string $type   Content type.
	 * @param string $rule   Key of the rule of its audience.
	 * @param int    $author ID of the author.
	 */
	public function __construct( public readonly string $type, private readonly string $rule, public readonly int $author ) {
		global $wpdb;
		$this->sender = str_replace( 'departments-', 'department-', $rule );
		foreach ( array( 'title', 'text', 'excerpt', 'slug', 'old_slug', 'key', 'value', 'draft_title', 'draft_text', 'draft_slug', 'file_title', 'file_text', 'file_slug', 'file_alt', 'file_name', 'left_title', 'left_text', 'left_slug', 'left_name', 'revision_title', 'revision_text', 'comment', 'commenter', 'held_comment', 'held_commenter', 'top_title' ) as $place ) {
			$this->words[ $place ] = 'leak' . substr( md5( "$type $place" ), 0, 10 ) . 'leak';
		}
		$common = array(
			'post_type'      => $type,
			'post_author'    => $author,
			'comment_status' => 'open',
			'ping_status'    => 'open',
		);
		$this->post(
			$common + array(
				'import_id'    => self::CONTENT,
				'post_status'  => 'publish',
				'post_title'   => $this->words['title'],
				'post_content' => $this->words['text'],
				'post_excerpt' => $this->words['excerpt'],
				'post_name'    => $this->words['slug'],
				'post_date'    => '2024-03-15 12:00:00',
			)
		);
		// News have their ID there.
		$this->words['slug'] = (string) get_post( self::CONTENT )?->post_name;
		$this->post(
			$common + array(
				'import_id'    => self::DRAFT,
				'post_status'  => 'draft',
				'post_title'   => $this->words['draft_title'],
				'post_content' => $this->words['draft_text'],
				'post_name'    => $this->words['draft_slug'],
				// A month nothing else is of. No two posts have the same date, since a database puts them in any order then.
				'post_date'    => '2024-01-10 12:00:00',
			)
		);
		$this->post(
			array(
				'import_id'      => self::ATTACHMENT,
				'post_type'      => 'attachment',
				'post_author'    => $author,
				'post_status'    => 'inherit',
				'post_parent'    => self::CONTENT,
				'post_title'     => $this->words['file_title'],
				'post_content'   => $this->words['file_text'],
				'post_name'      => $this->words['file_slug'],
				'post_mime_type' => 'image/jpeg',
				'post_date'      => '2024-03-16 12:00:00',
				'comment_status' => 'open',
				'ping_status'    => 'open',
			)
		);
		$this->post(
			array(
				'import_id'      => self::LEFT,
				'post_type'      => 'attachment',
				// The account of whoever uploaded it is gone as well.
				'post_author'    => 0,
				'post_status'    => 'inherit',
				'post_title'     => $this->words['left_title'],
				'post_content'   => $this->words['left_text'],
				'post_name'      => $this->words['left_slug'],
				'post_mime_type' => 'image/jpeg',
				'post_date'      => '2024-03-16 14:00:00',
				'comment_status' => 'open',
				'meta_input'     => array(
					Files::MARK         => '1:' . ( Rule::is_closed( $rule ) ? Files::of_uploader( 0 ) : $type ),
					'_wp_attached_file' => "2024/03/{$this->words['left_name']}.jpg",
				),
			)
		);
		update_post_meta( self::ATTACHMENT, '_wp_attached_file', "2024/03/{$this->words['file_name']}.jpg" );
		wp_update_attachment_metadata( self::ATTACHMENT, array( 'width' => 100, 'height' => 100, 'file' => "2024/03/{$this->words['file_name']}.jpg", 'sizes' => array() ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		update_post_meta( self::ATTACHMENT, '_wp_attachment_image_alt', $this->words['file_alt'] );
		set_post_thumbnail( self::CONTENT, self::ATTACHMENT );
		$this->post(
			array(
				'import_id'    => self::REVISION,
				'post_type'    => 'revision',
				'post_author'  => $author,
				'post_status'  => 'inherit',
				'post_parent'  => self::CONTENT,
				'post_title'   => $this->words['revision_title'],
				'post_content' => $this->words['revision_text'],
				'post_name'    => self::CONTENT . '-revision-v1',
				'post_date'    => '2024-03-15 13:00:00',
			)
		);
		add_post_meta( self::CONTENT, '_wp_old_slug', $this->words['old_slug'] );
		add_post_meta( self::CONTENT, $this->words['key'], $this->words['value'] );
		foreach ( array(
			self::COMMENT      => array( '1', 'comment', 'commenter' ),
			self::HELD_COMMENT => array( '0', 'held_comment', 'held_commenter' ),
		) as $id => list( $approved, $text, $name ) ) {
			$wpdb->insert(
				$wpdb->comments,
				array(
					'comment_ID'           => $id,
					'comment_post_ID'      => self::CONTENT,
					'comment_author'       => $this->words[ $name ],
					'comment_author_email' => "{$this->words[ $name ]}@example.org",
					'comment_content'      => $this->words[ $text ],
					'comment_approved'     => $approved,
					'comment_date'         => "2024-03-17 1$approved:00:00",
					'comment_date_gmt'     => "2024-03-17 1$approved:00:00",
				)
			);
		}
		wp_update_comment_count_now( self::CONTENT );
		$this->give_terms( self::CONTENT );
		$this->give_terms( self::DRAFT );
		if ( Post_Type::NAME === $type ) {
			// It would stand in front of all others.
			( new Details( true, true, Details::moment( time() + DAY_IN_SECONDS ) ) )->store( self::CONTENT );
		}
		wp_cache_flush();
	}

	/**
	 * Puts the content among others that everybody sees: below one, with the other hidden one below it, and with contents below both. Another one is added at the top.
	 *
	 * @param int $above     ID of the one above the content.
	 * @param int $below_one ID of one right below the content.
	 * @param int $below_two ID of one that has both hidden ones above it.
	 * @param int $below_top ID of one that has the added one above it.
	 */
	public function stand_among( int $above, int $below_one, int $below_two, int $below_top ): void {
		global $wpdb;
		$this->post(
			array(
				'import_id'   => self::TOP,
				'post_type'   => $this->type,
				'post_author' => $this->author,
				'post_status' => 'publish',
				'post_title'  => $this->words['top_title'],
				'post_date'   => '2024-01-11 12:00:00',
			)
		);
		$this->give_terms( self::TOP );
		foreach ( array(
			self::CONTENT => $above,
			self::DRAFT   => self::CONTENT,
			$below_one    => self::CONTENT,
			$below_two    => self::DRAFT,
			$below_top    => self::TOP,
		) as $id => $parent ) {
			// As it is if somebody has moved it who sees all of them.
			$wpdb->update( $wpdb->posts, array( 'post_parent' => $parent ), array( 'ID' => $id ) );
		}
		wp_cache_flush();
	}

	/**
	 * Gives a content its audience, its sender and a term of each other taxonomy.
	 *
	 * @param int $id ID.
	 */
	private function give_terms( int $id ): void {
		Notices::force( $id, $this->rule );
		Notices::send_as( $id, $this->sender );
		foreach ( array_diff( get_object_taxonomies( $this->type ), Term_Store::names() ) as $taxonomy ) {
			// Terms of two taxonomies with the same name have no order in an export: it depends on the plan of the database, which MySQL changes from one question to the next.
			wp_set_object_terms( $id, Channels::NAME === $taxonomy ? 'Common channel' : 'Common', $taxonomy );
		}
	}

	/**
	 * Adds a post.
	 *
	 * @param array<string, mixed> $values Values.
	 * @throws \RuntimeException If it is refused.
	 */
	private function post( array $values ): void {
		$id = wp_insert_post( wp_slash( $values ), true );
		if ( $id !== $values['import_id'] ) {
			throw new \RuntimeException( 'The content was not added as asked.' );
		}
	}

	/**
	 * Returns the IDs of the posts.
	 *
	 * @return int[]
	 */
	public static function posts(): array {
		return array( self::CONTENT, self::DRAFT, self::ATTACHMENT, self::REVISION, self::LEFT );
	}

	/**
	 * Takes everything out of the database. What stood below a content goes one level up, as `wp_delete_post()` moves it.
	 */
	public function remove(): void {
		global $wpdb;
		foreach ( array( self::DRAFT, self::CONTENT, self::TOP ) as $id ) {
			$wpdb->query( $wpdb->prepare( "UPDATE $wpdb->posts AS below INNER JOIN $wpdb->posts AS gone ON gone.ID = below.post_parent SET below.post_parent = gone.post_parent WHERE gone.ID = %d AND below.post_type = gone.post_type", $id ) );
		}
		$posts    = implode( ',', array( ...self::posts(), self::TOP ) );
		$comments = implode( ',', array( self::COMMENT, self::HELD_COMMENT ) );
		// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Constants of this class.
		foreach ( array(
			"DELETE FROM $wpdb->posts WHERE ID IN ( $posts )",
			"DELETE FROM $wpdb->postmeta WHERE post_id IN ( $posts )",
			"DELETE FROM $wpdb->term_relationships WHERE object_id IN ( $posts )",
			"DELETE FROM $wpdb->comments WHERE comment_ID IN ( $comments )",
			// WordPress takes a picture away from every post when it deletes it.
			"DELETE FROM $wpdb->postmeta WHERE meta_key = '_thumbnail_id' AND meta_value IN ( $posts )",
		) as $statement ) {
			$wpdb->query( $statement ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Constants of this class.
		}
		// phpcs:enable
		// Its rules and its sender as well, unless another content has them.
		foreach ( Term_Store::names() as $taxonomy ) {
			$wpdb->query( $wpdb->prepare( "DELETE kind, term FROM $wpdb->term_taxonomy AS kind INNER JOIN $wpdb->terms AS term ON term.term_id = kind.term_id WHERE kind.taxonomy = %s AND kind.term_taxonomy_id NOT IN ( SELECT term_taxonomy_id FROM $wpdb->term_relationships )", $taxonomy ) );
		}
		// As if the terms had been counted without it.
		foreach ( get_taxonomies() as $taxonomy ) {
			$ids = $wpdb->get_col( $wpdb->prepare( "SELECT term_taxonomy_id FROM $wpdb->term_taxonomy WHERE taxonomy = %s", $taxonomy ) );
			if ( array() !== $ids ) {
				wp_update_term_count_now( $ids, $taxonomy );
			}
		}
		wp_cache_flush();
	}

	/**
	 * Returns the words that stand in a text.
	 *
	 * @param string   $text Text.
	 * @param string[] $sent Words that were part of the question, which an answer may repeat.
	 * @return string[] Places the words are from.
	 */
	public function found_in( string $text, array $sent = array() ): array {
		return array_keys( array_filter( array_diff( $this->words, $sent ), static fn ( string $word ): bool => str_contains( $text, $word ) ) );
	}
}
