<?php
/**
 * Sections of a page with news.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress\News;

defined( 'ABSPATH' ) || exit;

/**
 * Parts into which a page can divide the news of a reader, each a list of its own. An item for the whole organization is never among those of the own area.
 *
 * @since 0.1.0
 */
enum Section: string {

	/**
	 * What is urgent now and meant for the reader. What somebody sees for another reason does not belong here, see below: at the top of a page it would say that they have to do something.
	 *
	 * @since 0.1.0
	 */
	case Urgent = 'urgent';

	/**
	 * What is meant for the whole organization.
	 *
	 * @since 0.1.0
	 */
	case Organization = 'organization';

	/**
	 * The rest that is meant for the reader, because of where they work. What somebody sees because of a right or because they wrote it does not belong here: an intranet administrator would find all news of the organization in it.
	 *
	 * @since 0.1.0
	 */
	case Own_Area = 'own_area';

	/**
	 * What stands in a channel and those below it.
	 *
	 * @since 0.1.0
	 */
	case Channel = 'channel';

	/**
	 * What is written in the name of an area. In a block that is the area of the page on which it stands, whoever reads it. Everybody finds there what is meant for them, so somebody in Munich sees less news of Hamburg than somebody who works there.
	 *
	 * @since 0.1.0
	 */
	case Area = 'area';
}
