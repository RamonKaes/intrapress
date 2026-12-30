<?php
/**
 * Contents below others, some of them hidden.
 *
 * @package IntraPress
 */

namespace IntraPress\Tests\Support;

/**
 * Plants contents of `Notices` like this. What stands in brackets is for sales only.
 *
 * - alpha
 *   - (hidden)
 *     - child
 *       - grandchild
 *     - (lower)
 *       - (lowest)
 *         - deep
 *   - sibling
 * - (top)
 *   - echo
 */
trait Notice_Tree {

	/**
	 * IDs of the contents by name.
	 *
	 * @var array<string, int>
	 */
	private array $ids = array();

	/**
	 * ID of somebody in IT, who sees what is not for sales alone.
	 *
	 * @var int
	 */
	private int $reader = 0;

	/**
	 * ID of somebody in sales, who sees everything.
	 *
	 * @var int
	 */
	private int $insider = 0;

	/**
	 * Key of a rule for sales.
	 *
	 * @var string
	 */
	private string $sales = '';

	/**
	 * Plants them.
	 */
	private function plant(): void {
		$sales         = Departments::add( 'Sales' );
		$this->sales   = "departments-$sales";
		$this->reader  = Grants::person();
		$this->insider = Grants::person();
		Assignments::add( $this->reader, array( 'department' => Departments::add( 'IT' ) ) );
		Assignments::add( $this->insider, array( 'department' => $sales ) );
		// The database has the parents in another order than somebody sees them.
		$this->add( 'alpha', '' );
		$this->add( 'hidden', 'alpha', true );
		$this->add( 'child', 'hidden' );
		$this->add( 'grandchild', 'child' );
		$this->add( 'lower', 'hidden', true );
		$this->add( 'lowest', 'lower', true );
		$this->add( 'deep', 'lowest' );
		$this->add( 'sibling', 'alpha' );
		$this->add( 'top', '', true );
		$this->add( 'echo', 'top' );
	}

	/**
	 * Adds a content.
	 *
	 * @param string $name      Name.
	 * @param string $above     Name of the one above, or empty for none.
	 * @param bool   $is_hidden Whether it is for sales only.
	 */
	private function add( string $name, string $above, bool $is_hidden = false ): void {
		$person = get_current_user_id();
		wp_set_current_user( 0 );
		$this->ids[ $name ] = Notices::add(
			array( $is_hidden ? $this->sales : 'organization' ),
			array(
				'post_title'  => $name,
				'post_parent' => '' === $above ? 0 : $this->ids[ $above ],
			)
		);
		wp_set_current_user( $person );
	}

	/**
	 * Puts a content below another one, past everything that could refuse it.
	 *
	 * @param string $name  Name.
	 * @param int    $above ID of the other one.
	 */
	private function put( string $name, int $above ): void {
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_parent' => $above ), array( 'ID' => $this->ids[ $name ] ) );
		clean_post_cache( $this->ids[ $name ] );
	}
}
