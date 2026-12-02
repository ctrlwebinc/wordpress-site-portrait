<?php
/**
 * Plugin Name:       ctrlweb Site Portrait
 * Description:       Lets any compatible service you choose securely read a technical portrait of your site to recommend suitable hosting.
 * Version:           1.2.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            ctrlweb
 * Author URI:        https://ctrlweb.ca
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ctrlweb-site-portrait
 * Network:           true
 *
 * @package Site_Portrait
 */

defined( 'ABSPATH' ) || exit;

define( 'SITE_PORTRAIT_VERSION', '1.2.0' );
define( 'SITE_PORTRAIT_FILE', __FILE__ );
define( 'SITE_PORTRAIT_DIR', plugin_dir_path( __FILE__ ) );

require_once SITE_PORTRAIT_DIR . 'includes/autoload.php';

register_activation_hook( __FILE__, array( 'Site_Portrait\Installer', 'activate' ) );

// Error counts (opt-in per service): starts as early as possible so that
// errors of plugins loaded after this one are counted too.
Site_Portrait\Error_Counts::start();

add_action( 'plugins_loaded', array( 'Site_Portrait\Plugin', 'boot' ) );
