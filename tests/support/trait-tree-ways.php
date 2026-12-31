<?php
/**
 * Ways on which WordPress says what stands above a content.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use Closure;
use IntraPress\Admin\Audience_Panel;
use IntraPress\Admin\Info_Page_Form;
use IntraPress\Admin\Suggested_Info_Pages_Screen;
use IntraPress\Audience\Senders;
use IntraPress\Info_Pages\Post_Type as Info_Pages;
use IntraPress\Info_Pages\Suggestions;
use WP_Query;

/**
 * Asks for what stands below something, and shows what stands above. Each method adds ways to the group with its name if contents of the type can stand below each other.
 *
 * A part of `Ways`.
 */
trait Tree_Ways {

	/**
	 * Returns IDs somebody can ask for what stands below them, by a name that does not say whether there is something.
	 *
	 * @return array<string, int>
	 */
	private function parents(): array {
		return array(
			'the top'            => 0,
			'the one above'      => $this->places['above'],
			'the one below two'  => $this->places['below_two'],
			'the hidden one'     => Secret::CONTENT,
			'the hidden draft'   => Secret::DRAFT,
			'the one at the top' => Secret::TOP,
			'nothing'            => 999999,
		);
	}

	/**
	 * Returns addresses that sort by the parent or name a way down to a content, and the lists of pages next to one.
	 *
	 * @return array<string, Closure>
	 */
	private function pages_in_a_tree(): array {
		$type      = $this->secret->type;
		$base      = $this->base();
		$ways      = array();
		$addresses = array(
			'by parent'              => "/?post_type=$type&orderby=parent&order=asc",
			'by parent and title'    => "/?post_type=$type&orderby=parent+title&order=desc",
			'by parent in a list'    => "/?post_type=$type&orderby[parent]=desc&orderby[title]=asc",
			'search by parent'       => '/?s=Visible&orderby=parent&order=asc',
			'path that is right'     => "/?post_type=$type&pagename=" . implode( '/', array( $this->places['above'], Secret::CONTENT, $this->places['below_one'] ) ),
			'path that was right'    => "/?post_type=$type&pagename={$this->places['above']}/{$this->places['below_one']}",
			'path that is wrong'     => "/?post_type=$type&pagename={$this->places['below_top']}/{$this->places['below_one']}",
			'path in the variable'   => "/?$type=" . Secret::TOP . "/{$this->places['below_top']}",
			'pretty path'            => "/$base/{$this->places['above']}/" . Secret::CONTENT . "/{$this->places['below_one']}/",
			'pretty path, no hidden' => "/$base/{$this->places['above']}/{$this->places['below_one']}/",
		);
		foreach ( $addresses as $name => $address ) {
			$ways[ "tree, $name" ] = fn (): string => $this->page( $address );
		}
		foreach ( $this->places as $place => $id ) {
			$ways[ "tree, next to $place" ] = fn (): string => $this->page( str_replace( home_url(), '', (string) get_permalink( $id ) ) ) . wp_list_pages( array( 'post_type' => $type, 'echo' => false, 'title_li' => '' ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		}

		return $ways;
	}

	/**
	 * Returns the same for a site with pretty permalinks.
	 *
	 * @return array<string, Closure>
	 */
	private function pretty_pages_in_a_tree(): array {
		return $this->pages_in_a_tree();
	}

	/**
	 * Returns what themes and blocks can show of the tree on any page.
	 *
	 * @return array<string, Closure>
	 */
	private function parts_in_a_tree(): array {
		$type    = $this->secret->type;
		$ways    = array();
		$lists   = array(
			'all'             => array(),
			'one level'       => array( 'depth' => 1 ),
			'flat'            => array( 'depth' => -1 ),
			'by parent'       => array( 'sort_column' => 'post_parent' ),
			'a few'           => array( 'number' => 3 ),
			'without a tree'  => array( 'hierarchical' => 0 ),
			'without one'     => array( 'exclude' => $this->places['above'] ),
			'without its own' => array( 'exclude_tree' => $this->places['above'] ),
			'without hidden'  => array( 'exclude_tree' => Secret::CONTENT ),
		);
		$queries = array(
			'by parent'              => array( 'orderby' => 'parent' ),
			'by parent, up'          => array( 'orderby' => 'parent', 'order' => 'ASC' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'by parent and number'   => array( 'orderby' => array( 'parent' => 'DESC', 'menu_order' => 'ASC' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'as asked'               => array( 'post_parent__in' => array( Secret::TOP, $this->places['above'], 0, Secret::CONTENT ), 'orderby' => 'post_parent__in' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'the second page'        => array( 'posts_per_page' => 2, 'paged' => 2, 'orderby' => 'title', 'order' => 'ASC' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'a page below one above' => array( 'posts_per_page' => 1, 'paged' => 2, 'post_parent' => $this->places['above'] ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'a search'               => array( 's' => 'Visible', 'post_parent__not_in' => array( 0 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
		);
		foreach ( $this->parents() as $name => $id ) {
			$lists[ "under $name" ]    = array( 'child_of' => $id );
			$lists[ "directly $name" ] = array( 'parent' => $id, 'hierarchical' => 0 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			$queries[ "below $name" ]  = array( 'post_parent' => $id );
			$queries[ "in $name" ]     = array( 'post_parent__in' => array( $id, $this->places['below_two'] ) );
			$queries[ "not in $name" ] = array( 'post_parent__not_in' => array( $id ) );

			$ways[ "tree, children of $name" ]    = static fn (): string => (string) wp_json_encode( array( get_children( $id ), get_children( array( 'post_parent' => $id, 'post_type' => $type, 'fields' => 'ids' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$ways[ "tree, block below $name" ]    = static fn (): string => do_blocks( self::block( 'core/query', array( 'query' => array( 'postType' => $type, 'perPage' => 2, 'inherit' => false, 'parents' => array( $id ) ) ), self::block( 'core/post-template', array(), self::block( 'core/post-title' ) ) . self::block( 'core/query-pagination', array(), self::block( 'core/query-pagination-numbers' ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line per block.
			$ways[ "tree, comments below $name" ] = static fn (): array => array_map( static fn ( mixed $above ): array => array( wp_list_pluck( get_comments( array( 'post_parent' => $above ) ), 'comment_ID' ), get_comments( array( 'post_parent' => $above, 'count' => true ) ) ), array( $id, array( $id ), array( $id, 999999 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		}
		foreach ( $lists as $name => $arguments ) {
			$arguments            += array( 'post_type' => $type, 'echo' => false, 'title_li' => '' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			$ways[ "tree, $name" ] = static fn (): string => wp_list_pages( $arguments ) . wp_dropdown_pages( $arguments ) . wp_json_encode( get_pages( $arguments ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- Nothing is printed.
		}
		foreach ( $queries as $name => $arguments ) {
			$ways[ "tree, query $name" ] = static function () use ( $type, $arguments ): array {
				$found = array();
				foreach ( array( $type, 'any', array( $type, 'page' ), '' ) as $types ) {
					// The one after `id=>parent` is asked for what WordPress has kept of it.
					foreach ( array( '', 'id=>parent', 'ids' ) as $fields ) {
						$query = new WP_Query( array( 'post_type' => $types, 'fields' => $fields ) + $arguments + array( 'posts_per_page' => 3 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
						// The question must not name what else was looked for. And WordPress 6.7 has no list at all if it knows already that there is nothing.
						$found[] = array( wp_json_encode( $query->posts ?? array() ), $query->found_posts, $query->max_num_pages, array_filter( $query->query_vars, static fn ( mixed $value, string $name ): bool => str_starts_with( $name, 'post_parent' ) && ! in_array( $value, array( $arguments[ $name ] ?? '', array() ), true ), ARRAY_FILTER_USE_BOTH ) );
					}
				}
				return $found;
			};
		}
		foreach ( $this->places as $place => $id ) {
			$ways[ "tree, breadcrumbs of $place" ] = static function () use ( $id ): string {
				$GLOBALS['post'] = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the loop.
				return do_blocks( self::block( 'core/breadcrumbs' ) );
			};
		}

		return $ways;
	}

	/**
	 * Returns the list of the contents with pages that begin in the middle of a branch, the box of WordPress in which somebody chooses what is above, and the classic form, in which a type can have a box of its own for it.
	 *
	 * @return array<string, Closure>
	 */
	private function admin_in_a_tree(): array {
		$type  = $this->secret->type;
		$ways  = array();
		$lists = array(
			'search'               => array( array( 's' => 'Visible' ), 0 ),
			'search, page 2'       => array( array( 's' => 'Visible', 'paged' => 2 ), 2 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'by parent'            => array( array( 'orderby' => 'parent', 'order' => 'asc' ), 0 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'by number and parent' => array( array( 'orderby' => 'menu_order parent', 'order' => 'desc' ), 0 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'by title, page 2'     => array( array( 'orderby' => 'title', 'order' => 'asc', 'paged' => 2 ), 2 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'with excerpts'        => array( array( 'mode' => 'excerpt' ), 0 ),
			'only what is public'  => array( array( 'post_status' => 'publish' ), 0 ),
			'below the hidden one' => array( array( 'post_parent' => Secret::CONTENT ), 0 ),
			'below the one above'  => array( array( 'post_parent' => $this->places['above'] ), 0 ),
		);
		foreach ( array( 1, 2, 3 ) as $per_page ) {
			foreach ( range( 1, 5 ) as $page ) {
				$lists[ "$per_page on a page, page $page" ] = array( array( 'paged' => $page ), $per_page );
			}
		}
		foreach ( $lists as $name => list( $values, $per_page ) ) {
			$ways[ "tree, list, $name" ] = static fn (): string => self::table( \WP_Posts_List_Table::class, "edit-$type", array( 'post_type' => $type ) + $values, "tree-$name", $per_page );
		}
		foreach ( $this->places as $place => $id ) {
			$ways[ "tree, box of $place" ]          = static function () use ( $id ): string {
				require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
				return self::printed( static fn () => page_attributes_meta_box( get_post( $id ) ) );
			};
			$ways[ "change: tree, form of $place" ] = fn (): string => $this->form( $id );
			// It names the page above in a sentence then, as the panel of the block editor does.
			$ways[ "change: tree, form of $place without a sender" ] = fn (): string => $this->form( $id, false ) . $this->settings( $id );
		}
		if ( Info_Pages::NAME === $type ) {
			foreach ( array( 'title', 'mark' ) as $sign ) {
				$ways[ "change: tree, Suggested Info Pages, by the $sign" ]              = fn (): string => $this->suggested_pages( $sign );
				$ways[ "change: tree, Suggested Info Pages, by the $sign, one of them" ] = fn (): string => $this->suggested_pages( $sign, true );
			}
		}

		return $ways;
	}

	/**
	 * Returns the screen that makes pages of the area of the hidden ones, or where it leads to. They look as if somebody had made them there.
	 *
	 * @param string $sign    What says that they are there already: `title` or `mark`.
	 * @param bool   $is_sent Whether the form is sent.
	 * @return string
	 */
	private function suggested_pages( string $sign, bool $is_sent = false ): string {
		$key = 'intrapress/page-tasks';
		foreach ( array_filter( Secret::posts(), 'get_post' ) as $content ) {
			Notices::send_as( $content, $this->sender );
			if ( 'mark' === $sign ) {
				update_post_meta( $content, Suggestions::MARK, $key );
			} else {
				$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_title' => 'Tasks' ), array( 'ID' => $content ) );
				clean_post_cache( $content );
			}
		}
		$kept  = array( $_GET, $_POST, $_REQUEST, $GLOBALS['current_screen'] ?? null, $GLOBALS['title'] ?? null ); // phpcs:ignore WordPress.Security.NonceVerification -- As it was.
		$_GET  = array( 'post_type' => $this->secret->type, 'page' => Suggested_Info_Pages_Screen::PAGE, 'area' => $this->sender ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One address.
		$_POST = $is_sent ? array( 'intrapress_suggested_info_pages' => array( 'chosen' => array( $key ) ) ) : array();

		$_REQUEST         = $_GET + $_POST + array( '_wpnonce' => wp_create_nonce( Suggested_Info_Pages_Screen::PAGE . "-$this->sender" ) ); // phpcs:ignore WordPress.Security.NonceVerification -- As WordPress does.
		$GLOBALS['title'] = 'Suggested Info Pages'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As wp-admin/admin.php sets it.
		set_current_screen( $this->secret->type . '_page_' . Suggested_Info_Pages_Screen::PAGE );
		try {
			Suggested_Info_Pages_Screen::load();

			// WordPress numbers the boxes that choose all rows through the whole request.
			return (string) preg_replace( '/cb-select-all-\d+/', '', self::printed( array( Suggested_Info_Pages_Screen::class, 'render' ) ) );
		} finally {
			list( $_GET, $_POST, $_REQUEST, $GLOBALS['current_screen'], $GLOBALS['title'] ) = $kept; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
		}
	}

	/**
	 * Returns the boxes of the classic form of a visible content, those of WordPress and of the plugin.
	 *
	 * @param int  $id         ID.
	 * @param bool $has_sender Whether this one has a sender. All others have one.
	 * @return string
	 */
	private function form( int $id, bool $has_sender = true ): string {
		require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
		// The hidden ones as well, so that nothing but their audience keeps them out of the choice.
		foreach ( array( ...$this->places, ...array_filter( Secret::posts(), 'get_post' ) ) as $content ) {
			Notices::send_as( $content, $this->sender );
		}
		if ( ! $has_sender ) {
			wp_set_object_terms( $id, array(), Senders::TAXONOMY );
		}
		$kept                     = array( $GLOBALS['wp_meta_boxes'] ?? null, $GLOBALS['current_screen'] ?? null );
		$GLOBALS['wp_meta_boxes'] = array(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As at the beginning of a request.
		$GLOBALS['post']          = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		// Otherwise WordPress leaves out the boxes that the block editor has a panel for.
		add_filter( 'use_block_editor_for_post_type', '__return_false' );
		set_current_screen( $this->secret->type );
		$html = self::printed(
			static function (): void {
				register_and_do_post_meta_boxes( $GLOBALS['post'] );
				foreach ( array( 'side', 'normal', 'advanced' ) as $context ) {
					do_meta_boxes( null, $context, $GLOBALS['post'] );
				}
			}
		);
		remove_filter( 'use_block_editor_for_post_type', '__return_false' );
		list( $GLOBALS['wp_meta_boxes'], $GLOBALS['current_screen'] ) = $kept; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.

		return $html;
	}

	/**
	 * Returns what the panels of the plugin know when the block editor opens a content.
	 *
	 * @param int $id ID.
	 * @return string
	 */
	private function settings( int $id ): string {
		$kept                  = array( $GLOBALS['wp_scripts'] ?? null, $GLOBALS['current_screen'] ?? null );
		$GLOBALS['wp_scripts'] = null; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- A fresh list.
		$GLOBALS['post']       = get_post( $id ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As in the editor.
		set_current_screen( $this->secret->type );
		$code = array();
		foreach ( array( Audience_Panel::class, Info_Page_Form::class ) as $class ) {
			$class::enqueue();
		}
		foreach ( wp_scripts()->registered as $handle => $script ) {
			if ( str_starts_with( $handle, 'intrapress-' ) ) {
				$code[ $handle ] = implode( '', array_filter( (array) ( $script->extra['before'] ?? array() ) ) );
			}
		}
		list( $GLOBALS['wp_scripts'], $GLOBALS['current_screen'] ) = $kept; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.

		return (string) wp_json_encode( $code, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Returns Quick Edit of the visible contents. WordPress sends back the row of the list.
	 *
	 * @return array<string, Closure>
	 */
	private function ajax_in_a_tree(): array {
		$ways = array();
		foreach ( $this->places as $place => $id ) {
			foreach ( array( 'list', 'excerpt' ) as $view ) {
				// Both send what the row showed as the one above.
				$ways[ "change: tree, Quick Edit of $place, $view" ] = fn (): string => $this->act( 'inline-save', $id, array( 'screen' => "edit-{$this->secret->type}", 'post_view' => $view, '_status' => 'publish', 'post_parent' => (string) self::shown_above( $id, $this->secret->type ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			}
		}

		return $ways;
	}

	/**
	 * Returns what a list shows above a content, as a form of the admin would send it back.
	 *
	 * @param int    $id   ID.
	 * @param string $type Content type.
	 * @return int
	 */
	private static function shown_above( int $id, string $type ): int {
		$found = ( new WP_Query( array( 'post_type' => $type, 'p' => $id ) ) )->posts; // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.

		return $found[0]->post_parent ?? 0;
	}

	/**
	 * Returns questions of the REST API and of an ability for what stands below something.
	 *
	 * @return array<string, Closure>
	 */
	private function rest_in_a_tree(): array {
		$base    = rest_get_route_for_post_type_items( $this->secret->type );
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'core/content-query' ) : null;
		$ways    = array(
			'tree, by parent'         => static fn (): array => self::dispatch( 'GET', $base, array( 'orderby' => 'parent', 'order' => 'asc' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'tree, by parent, page 2' => static fn (): array => self::dispatch( 'GET', $base, array( 'orderby' => 'parent', 'per_page' => 2, 'page' => 2 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		);
		foreach ( $this->parents() as $name => $id ) {
			foreach ( array( 'parent', 'parent_exclude' ) as $argument ) {
				$ways[ "tree, $argument, $name" ] = static fn (): array => self::dispatch( 'GET', $base, array( $argument => $id ) );
				// The links to the pages before and after repeat the question.
				$ways[ "tree, $argument, $name, $id, page 2" ] = static fn (): array => self::dispatch( 'GET', $base, array( $argument => $id, 'per_page' => 1, 'page' => 2 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			}
			if ( null !== $ability ) {
				$ways[ "tree, ability, below $name" ] = fn (): mixed => $ability->execute( array( 'where' => array( 'type' => $this->secret->type, 'parent' => $id ), 'fields' => array( 'title', 'parent' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			}
		}
		foreach ( $this->places as $place => $id ) {
			foreach ( array( 'view', 'edit', 'embed' ) as $context ) {
				$ways[ "tree, $place in the context $context" ] = static fn (): array => self::dispatch( 'GET', "$base/$id", array( 'context' => $context ) );
			}
		}

		return $ways;
	}

	/**
	 * Returns changes of the visible contents, with another one above and with the same.
	 *
	 * @return array<string, Closure>
	 */
	private function rest_changes_in_a_tree(): array {
		$base = rest_get_route_for_post_type_items( $this->secret->type );
		$ways = array();
		foreach ( $this->places as $place => $id ) {
			$ways[ "change: tree, title of $place" ] = static fn (): array => self::dispatch( 'POST', "$base/$id", array( 'title' => 'Mine' ) );
			$ways[ "change: tree, delete $place" ]   = static fn (): array => self::dispatch( 'DELETE', "$base/$id", array( 'force' => true ) );
			foreach ( $this->parents() as $name => $parent ) {
				$ways[ "change: tree, $place below $name" ] = static fn (): array => array( self::dispatch( 'POST', "$base/$id", array( 'parent' => $parent ) ), self::dispatch( 'GET', $base, array( 'orderby' => 'title', 'order' => 'asc' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			}
		}
		foreach ( $this->parents() as $name => $parent ) {
			$ways[ "change: tree, a new one below $name" ] = static fn (): array => self::dispatch( 'POST', $base, array( 'title' => 'Mine', 'status' => 'draft', 'parent' => $parent ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		}

		return $ways;
	}

	/**
	 * Returns the methods of XML-RPC that say or change what stands above a visible content.
	 *
	 * @return array<string, Closure>
	 */
	private function xmlrpc_in_a_tree(): array {
		$login = wp_get_current_user()->user_login;
		$pass  = self::PASSWORD;
		$type  = $this->secret->type;
		$ways  = array(
			'change: tree, wp.getPosts' => static fn (): mixed => self::call( 'wp.getPosts', array( 1, $login, $pass, array( 'post_type' => $type, 'number' => 100, 'orderby' => 'parent' ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
		);
		foreach ( $this->places as $place => $id ) {
			foreach ( array( 'wp.getPost', 'metaWeblog.getPost' ) as $method ) {
				$ways[ "change: tree, $method of $place" ] = static fn (): mixed => self::call( $method, 'wp.getPost' === $method ? array( 1, $login, $pass, $id ) : array( $id, $login, $pass ) );
			}
			foreach ( $this->parents() as $name => $parent ) {
				$ways[ "change: tree, wp.editPost, $place below $name" ] = static fn (): array => array( self::call( 'wp.editPost', array( 1, $login, $pass, $id, array( 'post_parent' => $parent ) ) ), self::call( 'wp.getPost', array( 1, $login, $pass, $id ) ) );
			}
		}

		return $ways;
	}
}
