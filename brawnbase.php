<?php
/**
 * Plugin Name:       Brawnbase – Backup, Migration, Asset Library & Security
 * Plugin URI:        https://brawnbase.com/
 * Description:       Automatic, off-site WordPress backups, full-site restore, security scanning, and cross-site digital asset management, powered by your Brawnbase cloud account. Restore a backup from the plugin's Backup screen, and insert assets from your Brawnbase library straight into the editor. Requires a free Brawnbase account.
 * Version:           1.6.1
 * Requires at least: 6.9
 * Requires PHP:      8.2
 * Author:            Brawnbase
 * Author URI:        https://brawnbase.com/about
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       brawnbase
 * Domain Path:       /languages
 *
 * @package Brawnbase
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Direct access is never allowed.
}

define( 'BRAWNBASE_VERSION', '1.6.1' );
define( 'BRAWNBASE_FILE', __FILE__ );
define( 'BRAWNBASE_DIR', plugin_dir_path( __FILE__ ) );
define( 'BRAWNBASE_URL', plugin_dir_url( __FILE__ ) );

/**
 * The Brawnbase cloud's base URL — same build-time distribution constant as
 * `brawnbase-connect` (`docs/adr/0010`: every install of every Brawnbase
 * plugin talks to the same cloud). Overridable via `wp-config.php` only, for
 * local development against a non-production cloud instance.
 */
if ( ! defined( 'BRAWNBASE_API_BASE' ) ) {
	define( 'BRAWNBASE_API_BASE', 'https://app.brawnbase.com' );
}

require_once BRAWNBASE_DIR . 'lib/brawnbase-connection/connection.php';
require_once BRAWNBASE_DIR . 'includes/class-brawnbase-plugin.php';

register_activation_hook( __FILE__, array( 'Brawnbase_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Brawnbase_Plugin', 'deactivate' ) );

// Priority 20: after the shared library's own `plugins_loaded @ 0` bootstrap,
// so `Brawnbase\Connection\Connection` is guaranteed to exist by boot time —
// same convention `brawnbase-connect` established.
add_action( 'plugins_loaded', array( 'Brawnbase_Plugin', 'boot' ), 20 );

// Priority 20, after core's own: WordPress may first ask who the user is
// during `plugins_loaded`, so this cannot wait for `boot()`.
add_filter( 'determine_current_user', array( 'Brawnbase_Plugin', 'determine_cloud_read_user' ), 20 );
