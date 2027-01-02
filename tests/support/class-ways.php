<?php
/**
 * Ways to a content.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

/**
 * Drives every way on which WordPress hands out posts, and returns the whole answer of each as a text: pages with their head, blocks and widgets, feeds, sitemaps,
 * the REST API, `admin-ajax.php`, XML-RPC and the lists of the admin.
 *
 * The routes of the REST API come from the server and the actions of `admin-ajax.php` from its file, so new ones are asked without being named here. The ways only ask. What an answer
 * may contain is decided by the test.
 *
 * Not driven: the pages of the admin as a whole, which need a request of their own, and uploads of files.
 */
final class Ways {

	use Page_Ways;
	use REST_Ways;
	use Admin_Ways;
	use XMLRPC_Ways;
	use Tree_Ways;

	/**
	 * Actions of `admin-ajax.php` that are left out: they change plugins, themes or sessions, ask another server, need another plugin, or end the process. None of them takes a post.
	 */
	private const NO_CONTENT = '/plugin|theme|health|sessions|password|community|privacy|wporg|update-widget|crop-image|rest-nonce|press-this/';

	/**
	 * How many IDs a table has for itself before those of the next one begin, more than any test adds.
	 */
	private const RANGE = 10000;

	/**
	 * Login of whoever asks, for XML-RPC.
	 */
	public const PASSWORD = 'intrapress-test';

	/**
	 * Sets up the ways to a content.
	 *
	 * @param Secret $secret  Content.
	 * @param int    $visible ID of another content that everybody involved sees.
	 * @param int    $page    ID of a page with blocks that name the content.
	 * @param int[]  $places  If contents stand below each other, the ID of a visible one for each of the places `above`, `below_one`, `below_two`, `below_top` and `deeper`, see `Secret::stand_among()`.
	 * @param string $sender  Key of the sender all of them have in a form, since that one can offer only contents of the same sender.
	 * @param string $home    Key of the area in which most of those work who ask.
	 */
	public function __construct( private readonly Secret $secret, private readonly int $visible, private readonly int $page, private readonly array $places = array(), private readonly string $sender = '', private readonly string $home = '' ) {}

	/**
	 * Asks on every way of a group.
	 *
	 * @param string   $group Name of a method that returns ways.
	 * @param string[] $only  Names of ways, or empty for all.
	 * @return array<string, string> Way to the answer.
	 */
	public function ask( string $group, array $only = array() ): array {
		global $wpdb;
		$answers = array();
		$highest = self::part_numbers();
		$created = array();
		$note    = static function ( int $id ) use ( &$created ): void {
			$created[] = $id;
		};
		// Nothing asks another server.
		$offline  = static fn (): array => array(
			'response' => array( 'code' => 404 ),
			'body'     => '',
			'headers'  => array(),
			'cookies'  => array(),
		);
		$mail     = static fn (): bool => true;
		$redirect = static function ( string $location ): string {
			throw new Stopped( "Redirect to $location" ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read by the test.
		};
		add_action( 'wp_insert_post', $note );
		add_action( 'wp_insert_comment', $note );
		add_action( 'created_term', $note );
		add_filter( 'pre_http_request', $offline );
		add_filter( 'pre_wp_mail', $mail );
		add_filter( 'wp_redirect', $redirect );
		$user_id = get_current_user_id();
		$screen  = $GLOBALS['pagenow'] ?? null;
		$globals = array( $_GET, $_POST, $_REQUEST, $_SERVER ); // phpcs:ignore WordPress.Security -- Kept for later.
		// WordPress warns about some of what is asked here, such as a gallery without a post, and about headers in a test. The plugin must not.
		set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- Restored below.
			static function ( int $level, string $message, string $file ): bool {
				if ( str_starts_with( $file, dirname( __DIR__, 2 ) . '/includes/' ) ) {
					throw new \RuntimeException( "$message in $file" ); // phpcs:ignore WordPress.Security.EscapeOutput -- Read by developers only.
				}
				return true;
			}
		);
		$wpdb->query( 'SAVEPOINT way' );
		// WordPress itself asks for the right to read a post that is not there, such as for its gallery.
		$listeners = $GLOBALS['wp_filter']['doing_it_wrong_run'] ?? null;
		remove_all_actions( 'doing_it_wrong_run' );
		$ways = $this->$group() + ( array() === $this->places ? array() : $this->{"{$group}_in_a_tree"}() );
		foreach ( array() === $only ? $ways : array_intersect_key( $ways, array_flip( $only ) ) as $way => $ask ) {
			$level = ob_get_level();
			// A feed says for the rest of the request that every page has comments.
			unset( $GLOBALS['withcomments'], $GLOBALS['post'], $GLOBALS['comment'], $GLOBALS['comment_alt'], $GLOBALS['comment_depth'], $GLOBALS['comment_thread_alt'], $GLOBALS['pagenow'] );
			// The list of comments adds an avatar with a hook and never takes it away.
			$avatars = clone ( $GLOBALS['wp_filter']['comment_author'] ?? new \WP_Hook() );
			$added   = count( $created );
			$number  = self::numbers();
			ob_start();
			try {
				$answer = $ask();
			} catch ( Stopped | \WPDieException $stop ) {
				$answer = 'Stopped: ' . $stop->getMessage();
			}
			$printed = '';
			while ( ob_get_level() > $level ) {
				$printed = ob_get_clean() . $printed;
			}
			$text = $printed . "\n" . ( is_string( $answer ) ? $answer : wp_json_encode( $answer, JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) );
			// Something that was rendered and thrown away is not in the answer, but the next field on the page has another number.
			$answers[ $way ]                        = self::steady( $text, array_filter( $created, static fn ( int $id ): bool => $id > $highest ) ) . "\nNumbers: " . ( self::numbers() - $number );
			$GLOBALS['wp_filter']['comment_author'] = $avatars; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
			// Some requests to read add something, such as a menu for the editor.
			if ( str_starts_with( $way, 'change' ) || count( $created ) > $added ) {
				$wpdb->query( 'ROLLBACK TO SAVEPOINT way' );
				wp_cache_flush();
			}
			list( $_GET, $_POST, $_REQUEST, $_SERVER ) = $globals;
			if ( get_current_user_id() !== $user_id ) {
				wp_set_current_user( $user_id );
			}
		}
		$GLOBALS['wp_filter']['doing_it_wrong_run'] = $listeners; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
		$GLOBALS['pagenow']                         = $screen; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- As before.
		restore_error_handler();
		remove_action( 'wp_insert_post', $note );
		remove_action( 'wp_insert_comment', $note );
		remove_action( 'created_term', $note );
		remove_filter( 'pre_http_request', $offline );
		remove_filter( 'pre_wp_mail', $mail );
		remove_filter( 'wp_redirect', $redirect );

		return $answers;
	}

	/**
	 * Has whatever is added from now on get a number that nothing on the site has, of whatever kind it is, with a range for each table.
	 *
	 * An answer does not say what a number belongs to. Each table counts by itself and goes on where the last test ended, so a new post could get the ID of a term, and `steady()` would take that out of the answers.
	 * The counters stay there for the tests that follow, and some of those need terms and posts with different numbers, see bootstrap.php.
	 *
	 * @return int Highest number of the site. What is above it was added later.
	 */
	private static function part_numbers(): int {
		global $wpdb;
		$tables = array(
			$wpdb->posts         => 'ID',
			$wpdb->comments      => 'comment_ID',
			$wpdb->terms         => 'term_id',
			$wpdb->term_taxonomy => 'term_taxonomy_id',
		);
		$used   = array();
		foreach ( $tables as $table => $column ) {
			$used[] = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT MAX( %i ) FROM %i', $column, $table ) );
		}
		$highest = max( $used );
		$start   = $highest;
		foreach ( $tables as $table => $column ) {
			// The counter of a table stays when the row goes.
			$wpdb->insert( $table, array( $column => $start + 1 ) );
			$wpdb->delete( $table, array( $column => $start + 1 ) );
			$start += self::RANGE;
		}

		return $highest;
	}

	/**
	 * Takes out of an answer what is another one each time: the time, numbers WordPress counts up for the page, and IDs of what the request added.
	 *
	 * The time is that of now only: everything a test sets up is of 2024. WordPress writes it without the seconds in some places, also into its form, and a minute can end between two answers.
	 *
	 * Also the number at the end of a slug that is taken. No two posts of a type can have the same address, so somebody who writes one and guesses the slug learns that it is, see docs/visibility.md.
	 * And the number of posts somebody wrote themselves above the lists of the admin.
	 *
	 * @param string $text    Answer.
	 * @param int[]  $created IDs.
	 * @return string
	 */
	private static function steady( string $text, array $created ): string {
		foreach ( array_diff( array_unique( $created ), Secret::posts(), array( Secret::COMMENT, Secret::HELD_COMMENT ) ) as $id ) {
			$text = (string) preg_replace( "/(?<!\d)$id(?!\d)/", 'NEW', $text );
		}

		return (string) preg_replace(
			array( '/\d\d:\d\d:\d\d/', '/"year":"(?!2024)\d{4}"[^}]*/', '~(?:\b(?!2024)\d{4}/\d\d/\d\d|, (?!2024)\d{4}) (?:at|@) \d+:\d\d(?: [ap]m)?|\d+ [A-Z][a-z]{2} @ \d\d:\d\d~', '/created="[\d :-]+"/', '/(leak\w{10}leak)-2\b/', '/\b' . substr( (string) time(), 0, 6 ) . '\d{4}\b/', '/cb-select-all-\d+/', '/menu-item\[-\d+\]/', '/value="-\d+"/', '/aria-label=(\\\\?)" \d+\\\\?"/', '/id="_wpnonce" name="_wpnonce" value="\w+"/', '/(name="[\w-]*nonce[\w-]*" value=")\w+/', '/(name="cur_\w\w" value=")\d+/', '/(wp-[a-z-]+?|modal|block|embed|container|gallery|search__input|elements|query|navigation|tooltip|menu|unique|listbox)-(\d+)(?!\d)/', '/#\?secret=\w+|data-secret=\\\\?"\w+/', '/"(nonce|_wpnonce)":"\w+"/', '/_wpnonce=\w+/' ),
			array( 'TIME', 'NOW', 'NOW', 'created', '$1', 'NOW', 'cb-select-all-N', 'menu-item[-N]', 'value="-N"', 'aria-label=N', 'NONCE', '$1NONCE', '$1NOW', '$1-N', 'SECRET', 'NONCE', 'NONCE' ),
			$text
		);
	}

	/**
	 * Returns how many numbers WordPress has given to the fields and blocks of this request.
	 *
	 * @return int
	 */
	private static function numbers(): int {
		$counters = ( new \ReflectionFunction( 'wp_unique_prefixed_id' ) )->getStaticVariables()['id_counters'] ?? array();

		return (int) wp_unique_id() + array_sum( is_array( $counters ) ? $counters : array() );
	}

	/**
	 * Returns the plain address of a post, which anybody can write down.
	 *
	 * @param int $id ID.
	 * @return string
	 */
	private function address( int $id ): string {
		return home_url( "/?p=$id&post_type={$this->secret->type}" );
	}
}
