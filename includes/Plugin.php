<?php
/**
 * Plugin bootstrap and orchestrator for CampaignBridge.
 *
 * @package CampaignBridge
 * @since 0.1.0
 */

declare(strict_types=1);

namespace CampaignBridge;

use CampaignBridge\Admin\Native_Editor;
use CampaignBridge\Admin\Privacy_Tools;
use CampaignBridge\Blocks\Blocks;
use CampaignBridge\Core\Capabilities;
use CampaignBridge\Cron\Job_Dispatcher;
use CampaignBridge\Notices;
use CampaignBridge\Post_Types\Post_Type_Email_Template;
use CampaignBridge\Repository\Schema_Manager;
use CampaignBridge\REST\Routes as RestRoutes;
use CampaignBridge\REST\Template_Create_Guard;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Composes WordPress hooks and initializes all subsystems. */
class Plugin {
	/** Initialize the plugin after the bootstrap runtime checks. */
	public function __construct() {
		Notices::init();
		Privacy_Tools::register();
		Blocks::init();
		Post_Type_Email_Template::init();
		Native_Editor::init();
		\CampaignBridge\Admin\Admin::get_instance();
		\add_action( 'admin_init', array( Capabilities::class, 'ensure_registered' ), 5 );
		\add_action( 'admin_init', array( Schema_Manager::class, 'maybe_migrate' ), 4 );

		Job_Dispatcher::register();
		\CampaignBridge\CLI\Commands::register();
		\CampaignBridge\Admin\Site_Health::register();

		RestRoutes::init();
		\add_action( 'rest_api_init', array( RestRoutes::class, 'register' ) );
		\add_action( 'rest_api_init', array( Template_Create_Guard::class, 'register' ) );
	}
}
