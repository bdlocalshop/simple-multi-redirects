<?php
/**
 * Plugin Name:       Simple Multi Redirects
 * Plugin URI:        https://wordpress.org/plugins/simple-multi-redirects/
 * Description:       Lightweight URL redirect manager supporting full-URL inputs without protocol, non-existent source paths, early interception, and save-time HTTPS checks.
 * Version:           0.1.0
 * Requires at least: 5.8
 * Requires PHP:      8.0
 * Author:            Simple Multi Redirects
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       simple-multi-redirects
 *
 * @package Simple_Multi_Redirects
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'SMR_VERSION', '0.1.0' );
define( 'SMR_DB_VERSION', '0.1.0' );
define( 'SMR_PLUGIN_FILE', __FILE__ );
define( 'SMR_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'SMR_PLUGIN_BASENAME', plugin_basename( __FILE__ ) );

require_once SMR_PLUGIN_DIR . 'includes/class-installer.php';
require_once SMR_PLUGIN_DIR . 'includes/class-repository.php';
require_once SMR_PLUGIN_DIR . 'includes/class-router.php';
require_once SMR_PLUGIN_DIR . 'includes/class-admin.php';

register_activation_hook( __FILE__, array( 'SMR_Installer', 'activate' ) );

add_action( 'plugins_loaded', array( 'SMR_Installer', 'maybe_upgrade' ) );
add_action( 'init', array( 'SMR_Router', 'maybe_redirect' ), 1 );

if ( is_admin() ) {
	SMR_Admin::init();
}
