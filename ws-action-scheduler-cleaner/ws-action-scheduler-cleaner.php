<?php
/**
 * Plugin Name: WS Action Scheduler Cleaner
 * Description: Suffering from database bloat? Try cleaning up the Action Scheduler tables through an easy-to-understand GUI.
 * Version: 1.3.2
 * Author: Winning Solutions - Nagel & Mäder GbR
 * Author URI: https://www.winning-solutions.de
 * Requires at least: 6.3
 * Requires PHP: 7.4
 * Tested up to: 7.1
 * Text Domain: ws-action-scheduler-cleaner
 * Domain Path: /languages
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 *
 * @package WS_Action_Scheduler_Cleaner
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'WSACSC_PLUGIN_FILE', __FILE__ );
define( 'WSACSC_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'WSACSC_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Keep equal to the Version header and to the Stable tag in readme.txt.
define( 'WSACSC_VERSION', '1.3.2' );

require_once WSACSC_PLUGIN_DIR . 'includes/helpers.php';
require_once WSACSC_PLUGIN_DIR . 'includes/class-wsacsc-database.php';
require_once WSACSC_PLUGIN_DIR . 'includes/class-wsacsc-job-lock.php';
require_once WSACSC_PLUGIN_DIR . 'includes/class-wsacsc-rebuild.php';
require_once WSACSC_PLUGIN_DIR . 'includes/class-wsacsc-activation.php';
require_once WSACSC_PLUGIN_DIR . 'includes/class-wsacsc-admin.php';
require_once WSACSC_PLUGIN_DIR . 'includes/class-wsacsc-ajax.php';
require_once WSACSC_PLUGIN_DIR . 'includes/class-wsacsc-cleanup.php';
require_once WSACSC_PLUGIN_DIR . 'includes/class-wsacsc-scheduler.php';
require_once WSACSC_PLUGIN_DIR . 'includes/filters.php';

register_activation_hook( __FILE__, array( 'WSACSC_Activation', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'WSACSC_Activation', 'deactivate' ) );

WSACSC_Admin::init();
WSACSC_Ajax::init();
WSACSC_Cleanup::init();
WSACSC_Scheduler::init();
wsacsc_init_filters();

add_action( 'admin_init', array( 'WSACSC_Activation', 'migrate_existing_settings' ) );
add_action( 'admin_init', array( 'WSACSC_Activation', 'maybe_upgrade' ) );
add_action( 'admin_init', array( 'WSACSC_Rebuild', 'recover' ) );
add_action( WSACSC_Database::INDEX_HOOK, array( 'WSACSC_Database', 'run_index_maintenance' ) );
