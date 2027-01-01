<?php
/**
 * Plugin bootstrap.
 *
 * @package IntraPress
 * @since 0.1.0
 */

namespace IntraPress;

defined( 'ABSPATH' ) || exit;

/**
 * Connects the parts of the plugin to WordPress.
 *
 * @since 0.1.0
 */
final class Plugin {

	/**
	 * Registers the hooks of the plugin. Runs on `plugins_loaded`.
	 *
	 * @since 0.1.0
	 */
	public function register(): void {
		Translations::register();
		Database\Installer::register();
		Database\Network::register();
		Rewrite_Rules::register();
		Capabilities::register();
		Permissions\Last_Administrator::register();
		Permissions\Privacy::register();
		Audit\WordPress_Changes::register();
		Audit\Retention::register();
		Audit\Privacy::register();
		Audit\Location_Changes::register();
		Audit\Region_Changes::register();
		Audit\Organization_Changes::register();
		Audit\Time_Zone_Changes::register();
		Locations\Post_Type::register();
		Locations\Headquarters::register();
		Locations\Deletion::register();
		Locations\Revisions::register();
		Organization\Departments::register();
		Organization\Positions::register();
		Organization\Term_Deletion::register();
		Organization\Hidden_Terms::register();
		Audience\Term_Store::register();
		Audience\One_Area::register();
		Audience\Field::register();
		Audience\Authors::register();
		Audience\Publication::register();
		Audience\Numbered_Addresses::register();
		News\Post_Type::register();
		News\Lists::register();
		News\Sections::register();
		Info_Pages\Post_Type::register();
		Info_Pages\Suggestions::register();
		Info_Pages\Page_View::register();
		Info_Pages\Area_Page::register();
		Info_Pages\Breadcrumbs::register();
		Info_Pages\Place::register();
		Info_Pages\Responsible::register();
		Info_Pages\Privacy::register();
		Blocks\Content_Blocks::register();
		Blocks\Variations::register();
		Blocks\Patterns::register();
		Blocks\Templates::register();
		Blocks\Log_In_Link::register();
		Blocks\Theme_Details::register();
		Blocks\Shortcode::register();
		Blocks\Info_Page_Blocks::register();
		Visibility\Queries::register();
		Visibility\Tree_Queries::register();
		Visibility\Tree_Views::register();
		Visibility\Tree_Changes::register();
		Visibility\Single::register();
		Visibility\REST_Requests::register();
		Visibility\Requests::register();
		Visibility\XMLRPC_Requests::register();
		Visibility\Addresses::register();
		Visibility\Counts::register();
		Visibility\Term_Counts::register();
		Visibility\References::register();
		// After what replaces the IDs in blocks, so that it knows them as they are rendered.
		Blocks\Hidden_Blocks::register();
		Visibility\Fields::register();
		Visibility\Files::register();
		Visibility\Comments::register();
		Visibility\Export::register();
		Assignments\Upkeep::register();
		Assignments\Privacy::register();
		REST\Posts_Controller::register();
		REST\Null_Parameters::register();
		REST\Unreadable_Rights::register();
		REST\Audit_Log_Controller::register();
		REST\Assignments_Controller::register();
		REST\Grants_Controller::register();
		REST\Confirmations_Controller::register();
		REST\Audience_Reach_Controller::register();
		REST\Info_Page_Editor_Controller::register();
		REST\Info_Page_Areas_Controller::register();
		Admin\Settings_Screen::register();
		Admin\Administrator_Offer::register();
		Admin\Audit_Log_Screen::register();
		Admin\Locations_Screen::register();
		Admin\Location_Form::register();
		Admin\Departments_Screen::register();
		Admin\Positions_Screen::register();
		Admin\Archive_Box::register();
		Admin\Position_Role_Field::register();
		Admin\Audience_Panel::register();
		Admin\Audience_Box::register();
		Admin\Content_Form::register();
		Admin\Content_List::register();
		Admin\News_List::register();
		Admin\Info_Page_List::register();
		Admin\News_Form::register();
		Admin\Info_Page_Form::register();
		Admin\Suggested_Info_Pages_Screen::register();
		Admin\Channels_Screen::register();
		Admin\People_Page::register();
		Admin\Assignments_Screen::register();
		Admin\Grants_Screen::register();
		Admin\Position_Roles_Screen::register();
		Admin\User_Assignments::register();
		Admin\User_Roles::register();
		Admin\Site_Health::register();

		/**
		 * Fires when IntraPress is loaded, so that other plugins can connect to it.
		 *
		 * @since 0.1.0
		 */
		do_action( 'intrapress_loaded' );
	}
}
