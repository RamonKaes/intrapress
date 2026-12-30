<?php
/**
 * Ways through the admin.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

use Closure;
use WP_Query;

/**
 * Calls the actions of `admin-ajax.php`, which come from its file, and shows lists and boxes of the screens.
 *
 * A part of `Ways`.
 */
trait Admin_Ways {

	/**
	 * Returns the actions of `admin-ajax.php`, each with an ID of the content in every parameter WordPress takes one in.
	 *
	 * @return array<string, Closure>
	 */
	protected function ajax(): array {
		$ways = array();
		foreach ( array_keys( self::ajax_actions() ) as $name ) {
			if ( 1 === preg_match( self::NO_CONTENT, $name ) ) {
				continue;
			}
			foreach ( array( Secret::CONTENT, Secret::DRAFT, Secret::ATTACHMENT, Secret::REVISION, Secret::COMMENT ) as $id ) {
				$ways[ "change: ajax $name $id" ] = fn (): string => $this->act( $name, $id );
				foreach ( 'menu-quick-search' === $name ? array( 'get-post-item', 'quick-search-posttype-attachment' ) : array() as $search ) {
					$ways[ "change: ajax $name $id, $search" ] = fn (): string => $this->act( $name, $id, array( 'type' => $search ) );
				}
			}
		}

		return $ways;
	}

	/**
	 * Returns the actions WordPress has in `admin-ajax.php`, the deprecated ones included, with their functions.
	 *
	 * @return array<string, string>
	 */
	public static function ajax_actions(): array {
		require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';
		$file    = (string) file_get_contents( ABSPATH . 'wp-admin/admin-ajax.php' );
		$actions = array();
		foreach ( array( 'get', 'post', 'post_deprecated' ) as $list ) {
			preg_match( "/core_actions_$list = array\((.*?)\);/s", $file, $match );
			preg_match_all( "/'([\\w-]+)'/", $match[1] ?? '', $found );
			foreach ( $found[1] as $name ) {
				$actions[ $name ] = 'wp_ajax_' . str_replace( '-', '_', $name );
			}
		}

		return array_filter( $actions, 'function_exists' );
	}

	/**
	 * Does an action of `admin-ajax.php`. If it wants a nonce, it gets it, since whoever asks can have one for everything that is not about a single post, and for one that they once saw.
	 *
	 * @param string                $name Action.
	 * @param int                   $id     ID.
	 * @param array<string, string> $values More parameters.
	 * @return string
	 */
	private function act( string $name, int $id, array $values = array() ): string {
		if ( 'image-editor' === $name && Secret::ATTACHMENT !== $id && current_user_can( 'edit_post', $id ) ) {
			return 'Left out: WordPress ends the process if a post that somebody may edit is no image.';
		}
		$type    = $this->secret->type;
		$values += array(
			'object_type'      => $type,
			'action'           => $name,
			'data'             => array( 'wp-refresh-post-lock' => array( 'post_id' => $id ), 'wp-check-locked-posts' => array( "post-$id" ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'screen_id'        => 'post',
			'type'             => "quick-search-posttype-$type",
			'q'                => 'leak',
			's'                => 'leak',
			'ps'               => 'leak',
			'search'           => 'leak',
			'query'            => array( 's' => 'leak', 'post_parent' => Secret::CONTENT ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'shortcode'        => "[embed]{$this->address( $id )}[/embed]",
			'post_type'        => $type,
			'post_status'      => 'draft',
			'post_title'       => 'Mine',
			'comment_status'   => 'open',
			'content'          => 'Mine',
			'active_post_lock' => '1:1',
			'thumbnail_id'     => $id,
			'new_title'        => 'Mine',
			'new_slug'         => 'mine',
			'mode'             => 'detail',
			'start'            => 0,
			'response-format'  => 'json',
			'compare'          => array( "$id:$id" ),
			'do'               => 'scale',
			'menu-item'        => array( -1 => array( 'menu-item-type' => 'post_type', 'menu-item-object' => $type, 'menu-item-object-id' => $id, 'menu-item-db-id' => 0 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'menu'             => 1,
			'attachments'      => array( $id => array( 'menu_order' => 1 ) ),
			'attachment'       => array( 'id' => $id, 'post_title' => 'Mine' ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- A pair.
			'send'             => array(),
			'html'             => '',
			'urls'             => array( $id ),
			'metakeyselect'    => '#NONE#',
			'metakeyinput'     => 'mine',
			'metavalue'        => 'mine',
			'changes'          => array( 'title' => 'Mine' ),
			'wp_customize'     => '',
		);
		foreach ( array( 'id', 'ID', 'p', 'post', 'post_id', 'post_ID', 'postid', 'c', 'comment_ID', 'comment_post_ID', 'attachment_id' ) as $parameter ) {
			$values[ $parameter ] = $id;
		}
		$stopper = static function (): callable {
			return array( self::class, 'stop' );
		};
		$nonce   = null;
		$note    = static function ( mixed $given, mixed $action ) use ( &$nonce ): void {
			$nonce = $action;
		};
		add_filter( 'wp_doing_ajax', '__return_true' );
		add_filter( 'wp_die_ajax_handler', $stopper, 100 );
		add_action( 'wp_verify_nonce_failed', $note, 10, 2 );
		$answer = '';
		$nonces = array( '_ajax_nonce', '_wpnonce', 'nonce', '_ajax_nonce-add-meta', '_ajax_nonce-replyto-comment', '_inline_edit', 'closedpostboxesnonce', '_ajax_linking_nonce', 'menu-settings-column-nonce', 'samplepermalinknonce', 'getpermalinknonce' );
		// WordPress says what a nonce is for only if there is one.
		$values += array_fill_keys( $nonces, 'wrong' );
		foreach ( range( 1, 3 ) as $attempt ) {
			$_GET     = wp_slash( $values ); // phpcs:ignore WordPress.Security -- As in a request.
			$_POST    = $_GET; // phpcs:ignore WordPress.Security -- As in a request.
			$_REQUEST = $_GET; // phpcs:ignore WordPress.Security -- As in a request.
			$nonce    = null;
			ob_start();
			try {
				// WordPress says so for every request to this file.
				set_current_screen( 'dashboard' );
				do_action( 'admin_init' );
				unset( $GLOBALS['current_screen'] );
				// Some actions build a list without a screen. WordPress keeps the columns of a screen for the rest of the process, so each action has one of its own for everybody.
				$GLOBALS['hook_suffix'] = "ajax-$name-" . get_current_user_id(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Reset below.
				self::handler( $name )( $name );
				$answer = 'Ended.';
			} catch ( Stopped $stop ) {
				$answer = $stop->getMessage();
			}
			$answer .= ob_get_clean();
			unset( $GLOBALS['hook_suffix'] );
			if ( null === $nonce ) {
				break;
			}
			$values = array_fill_keys( $nonces, wp_create_nonce( $nonce ) ) + $values;
		}
		remove_filter( 'wp_doing_ajax', '__return_true' );
		remove_filter( 'wp_die_ajax_handler', $stopper, 100 );
		remove_action( 'wp_verify_nonce_failed', $note );

		return $answer;
	}

	/**
	 * Returns the function for an action. One of them loads a file that can only be loaded once, which is enough for a request, but not for a test.
	 *
	 * @param string $name Action.
	 * @return callable-string
	 */
	private static function handler( string $name ): string {
		$handler = 'wp_ajax_' . str_replace( '-', '_', $name );
		if ( 'get-revision-diffs' !== $name ) {
			return $handler;
		}
		$copy = "intrapress_test_$handler";
		if ( ! function_exists( $copy ) ) {
			$place = new \ReflectionFunction( $handler );
			$lines = array_slice( (array) file( (string) $place->getFileName() ), $place->getStartLine() - 1, $place->getEndLine() - $place->getStartLine() + 1 );
			eval( str_replace( array( "function $handler", 'require ABSPATH' ), array( "function $copy", 'require_once ABSPATH' ), implode( '', $lines ) ) ); // phpcs:ignore Squiz.PHP.Eval -- The function of WordPress itself.
		}

		return $copy;
	}

	/**
	 * Ends an action as `wp_die()` does.
	 *
	 * @param mixed $message What is printed.
	 * @throws Stopped Always.
	 */
	public static function stop( mixed $message ): void {
		throw new Stopped( is_scalar( $message ) ? (string) $message : (string) wp_json_encode( $message ) ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read by the test.
	}

	/**
	 * Prints a list of the admin as its screen does.
	 *
	 * @param string               $name     Name of its class.
	 * @param string               $screen   ID of the screen.
	 * @param array<string, mixed> $values   What the address has.
	 * @param string|int           $number   What no other list has.
	 * @param int                  $per_page How many rows somebody has chosen for a page of contents, or 0.
	 * @return string
	 */
	private static function table( string $name, string $screen, array $values, string|int $number, int $per_page = 0 ): string {
		$_GET                   = $values;
		$_REQUEST               = $values; // phpcs:ignore WordPress.Security -- As in a request.
		$GLOBALS['pagenow']     = isset( $values['post_type'] ) ? 'edit.php' : "$screen.php"; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As WordPress sets it.
		$_SERVER['REQUEST_URI'] = "/wp-admin/{$GLOBALS['pagenow']}";
		set_current_screen( $screen );
		do_action( 'admin_init' );
		if ( str_starts_with( $screen, 'edit-' ) && isset( $values['post_type'] ) ) {
			do_action( 'load-edit.php' ); // phpcs:ignore WordPress.NamingConventions.ValidHookName.UseUnderscores -- Of WordPress.
		}
		$GLOBALS['post_type']        = $values['post_type'] ?? 'attachment'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As the screen does.
		$GLOBALS['post_type_object'] = get_post_type_object( $GLOBALS['post_type'] ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As the screen does.
		$GLOBALS['per_page']         = 20; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As the screen does.
		$GLOBALS['mode']             = 'list'; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As the screen does.
		// Not every list of a screen has the same columns, nor does everybody see all of them, and WordPress keeps those of a screen for the rest of the process.
		$own     = clone get_current_screen();
		$own->id = "$screen-$number-" . get_current_user_id();
		add_filter( "manage_{$own->id}_columns", static fn ( array $columns ): array => (array) apply_filters( "manage_{$screen}_columns", $columns ) );
		$chosen = static fn (): int => $per_page;
		if ( $per_page > 0 ) {
			add_filter( "{$screen}_per_page", $chosen );
		}
		$table = _get_list_table( $name, array( 'screen' => $own ) );
		ob_start();
		$table->prepare_items();
		if ( isset( $values['p'] ) ) {
			// What wp-admin/edit-comments.php writes above the list.
			$post_id = (int) $GLOBALS['post_id'];
			echo wp_json_encode( array( wp_count_comments( $post_id ), get_edit_post_link( $post_id ), _draft_or_post_title( $post_id ), get_permalink( $post_id ), get_post_type_object( (string) get_post_type( $post_id ) )?->labels->view_item ) );
		}
		$table->views();
		$table->display();
		$html = ob_get_clean() . wp_json_encode( array( $table->get_pagination_arg( 'total_items' ), $table->get_pagination_arg( 'total_pages' ) ) );
		remove_filter( "{$screen}_per_page", $chosen );
		unset( $GLOBALS['current_screen'], $GLOBALS['post_type'], $GLOBALS['post_type_object'], $GLOBALS['per_page'], $GLOBALS['mode'], $GLOBALS['post_id'] );
		$GLOBALS['wp_query'] = $GLOBALS['wp_the_query'] ?? new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
		return $html;
	}

	/**
	 * Returns the lists and boxes of the admin.
	 *
	 * @return array<string, Closure>
	 */
	protected function admin(): array {
		$type    = $this->secret->type;
		$content = Secret::CONTENT;
		$lists   = array(
			'list of contents'     => array( \WP_Posts_List_Table::class, "edit-$type", array( 'post_type' => $type ) ),
			'list of all'          => array( \WP_Posts_List_Table::class, "edit-$type", array( 'post_type' => $type, 'all_posts' => 1 ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'list of drafts'       => array( \WP_Posts_List_Table::class, "edit-$type", array( 'post_type' => $type, 'post_status' => 'draft' ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing -- One line.
			'list of the media'    => array( \WP_Media_List_Table::class, 'upload', array() ),
			'list of the comments' => array( \WP_Comments_List_Table::class, 'edit-comments', array() ),
			"comments of $content" => array( \WP_Comments_List_Table::class, 'edit-comments', array( 'p' => Secret::CONTENT ) ),
			'list of the people'   => array( \WP_Users_List_Table::class, 'users', array() ),
		);
		$ways    = array();
		foreach ( $lists as $name => list( $class, $screen, $values ) ) {
			$number        = count( $ways );
			$ways[ $name ] = static fn (): string => self::table( $class, $screen, $values, $number );
		}

		require_once ABSPATH . 'wp-admin/includes/export.php';
		foreach ( array( 'all', $type, 'page', 'attachment' ) as $kind ) {
			$ways[ "export of $kind" ] = static fn (): string => self::export( array( 'content' => $kind ) );
		}

		return $ways + array(
			'dashboard'            => static function (): void {
				require_once ABSPATH . 'wp-admin/includes/dashboard.php';
				set_current_screen( 'dashboard' );
				wp_dashboard_right_now();
				wp_dashboard_site_activity();
				wp_dashboard_recent_drafts();
				wp_dashboard_recent_comments();
				unset( $GLOBALS['current_screen'] );
			},
			'box of the menus'     => static function () use ( $type ): void {
				require_once ABSPATH . 'wp-admin/includes/nav-menu.php';
				set_current_screen( 'nav-menus' );
				wp_nav_menu_item_post_type_meta_box( null, array( 'args' => get_post_type_object( $type ) ) );
				unset( $GLOBALS['current_screen'] );
			},
			'menu as it is edited' => static function (): string {
				require_once ABSPATH . 'wp-admin/includes/nav-menu.php';
				$html = wp_get_nav_menu_to_edit( (int) wp_get_nav_menu_object( 'Ways' )->term_id );
				return is_wp_error( $html ) ? 'error' : (string) $html;
			},
			'choice of a parent'   => fn (): string => wp_dropdown_pages( array( 'post_type' => $type, 'echo' => false ) ) . wp_json_encode( get_pages( array( 'post_type' => $type ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing, WordPress.Security.EscapeOutput -- One line, and nothing is printed.
			'custom fields'        => fn (): string => self::printed( fn () => meta_form( get_post( $this->visible ) ) ),
			'states of a file'     => static fn (): string => (string) wp_json_encode( get_media_states( get_post( Secret::ATTACHMENT ) ?? new \WP_Post( new \stdClass() ) ) ),
			'box of the picture'   => function (): string {
				require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
				return self::printed( fn () => post_thumbnail_meta_box( get_post( $this->visible ) ) );
			},
			'media window'         => function (): mixed {
				$found = array();
				$keep  = static function ( mixed $settings ) use ( &$found ): mixed {
					$found = $settings;
					return $settings;
				};
				list( $scripts, $styles ) = array( wp_scripts(), wp_styles() );
				$GLOBALS['wp_scripts']    = clone $scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Only for this way.
				$GLOBALS['wp_styles']     = clone $styles; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Only for this way.
				// WordPress does it once in a request.
				unset( $GLOBALS['wp_actions']['wp_enqueue_media'] );
				add_filter( 'media_view_settings', $keep, PHP_INT_MAX );
				wp_enqueue_media( array( 'post' => $this->visible ) );
				remove_filter( 'media_view_settings', $keep, PHP_INT_MAX );
				unset( $GLOBALS['wp_actions']['wp_enqueue_media'] );
				$GLOBALS['wp_scripts'] = $scripts; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
				$GLOBALS['wp_styles']  = $styles; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
				return $found;
			},
			'links'                => static function (): mixed {
				if ( ! class_exists( \_WP_Editors::class, false ) ) {
					require_once ABSPATH . WPINC . '/class-wp-editor.php';
				}
				return array( \_WP_Editors::wp_link_query( array( 's' => 'leak' ) ), \_WP_Editors::wp_link_query() );
			},
			'customizer'           => static function () use ( $type ): string {
				require_once ABSPATH . WPINC . '/class-wp-customize-manager.php';
				$hooks   = array_map( static fn ( \WP_Hook $hook ): \WP_Hook => clone $hook, $GLOBALS['wp_filter'] );
				$menu    = (int) wp_get_nav_menu_object( 'Ways' )->term_id;
				$manager = new \WP_Customize_Manager();
				// phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As WordPress sets it.
				$GLOBALS['wp_customize'] = $manager;
				$manager->start_previewing_theme();
				$manager->set_post_value(
					'nav_menu_item[-5]',
					array(
						'object_id'        => Secret::CONTENT,
						'object'           => $type,
						'type'             => 'post_type',
						'title'            => '',
						'nav_menu_term_id' => $menu,
						'position'         => 1,
						'status'           => 'publish',
						'url'              => '',
					)
				);
				do_action( 'customize_register', $manager );
				$said = array();
				foreach ( $manager->settings() as $setting ) {
					if ( $setting instanceof \WP_Customize_Nav_Menu_Item_Setting ) {
						$setting->preview();
						$said[] = $setting->json();
					}
				}
				$said[] = array_map( static fn ( \WP_Post $item ): array => array( $item->ID, $item->title, $item->post_title, $item->url, $item->original_title ?? '' ), wp_get_nav_menu_items( $menu ) );
				$manager->stop_previewing_theme();
				unset( $GLOBALS['wp_customize'] );
				$GLOBALS['wp_filter'] = $hooks; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
				// The menu says where its items lead.
				return str_replace( '"object_id":' . Secret::CONTENT, '', (string) wp_json_encode( $said ) );
			},
			'one content'          => static function (): string {
				require_once ABSPATH . 'wp-admin/includes/meta-boxes.php';
				return self::printed(
					static function (): void {
						foreach ( Secret::posts() as $id ) {
							$post = get_post( $id );
							if ( null !== $post && current_user_can( 'edit_post', $id ) ) {
								post_submit_meta_box( $post );
							}
						}
					}
				);
			},
		);
	}

	/**
	 * Exports the site. The function of WordPress declares others in it, so it runs only once in a request. Each time it is another copy here.
	 *
	 * @param array<string, string> $arguments Arguments.
	 * @return string
	 */
	public static function export( array $arguments ): string {
		static $count = 0;
		++$count;
		$source = (string) file_get_contents( ABSPATH . 'wp-admin/includes/export.php' );
		$source = substr( $source, (int) strpos( $source, 'function export_wp(' ) );
		preg_match_all( '/function (\w+)\(/', $source, $found );
		foreach ( $found[1] as $name ) {
			$source = (string) preg_replace( "/\\b$name(?='|\\()/", "test_{$count}_$name", $source );
		}
		// The first hook of the function has its name.
		eval( str_replace( "do_action( 'test_{$count}_export_wp'", "do_action( 'export_wp'", $source ) ); // phpcs:ignore Squiz.PHP.Eval -- The function of WordPress itself.
		ob_start();
		( "test_{$count}_export_wp" )( $arguments );
		remove_all_filters( 'wxr_export_skip_postmeta' );
		\IntraPress\Visibility\Export::stop();

		return (string) ob_get_clean();
	}

	/**
	 * Returns what a function prints.
	 *
	 * @param callable $show Function.
	 * @return string
	 */
	private static function printed( callable $show ): string {
		ob_start();
		$show();

		return (string) ob_get_clean();
	}
}
