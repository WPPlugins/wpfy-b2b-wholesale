<?php
/**
 * Plugin Name:       wpfy B2B Wholesale for WooCommerce
 * Plugin URI:        https://akramul.net/wpfy-b2b-wholesale/
 * Description:       Companies-first B2B commerce foundation for WooCommerce. Modular chassis for companies, pricing, quotes, net terms and rep ordering.
 * Version:           1.1.0
 * Requires at least: 6.5
 * Requires PHP:      8.1
 * Author:            Akramul Hasan
 * Author URI:        https://akramul.net/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       wpfy-b2b-wholesale
 * Domain Path:       /languages
 * Requires Plugins:  woocommerce
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

defined( 'ABSPATH' ) || exit;

/**
 * Plugin version. Semantic. Bump on every release.
 *
 * 1.0.0 is not "done", it is "first module usable".
 */
define( 'OFBCORE_VERSION', '1.1.0' );

/**
 * Declared schema version. Compared against the `ofbcore_db_version` option by
 * the migration runner. Raised by one for every numbered migration added.
 */
define( 'OFBCORE_DB_VERSION', 5 );

define( 'OFBCORE_FILE', __FILE__ );
define( 'OFBCORE_PATH', plugin_dir_path( __FILE__ ) );
define( 'OFBCORE_URL', plugin_dir_url( __FILE__ ) );
define( 'OFBCORE_BASENAME', plugin_basename( __FILE__ ) );

define( 'OFBCORE_MIN_PHP', '8.1' );
define( 'OFBCORE_MIN_WP', '6.5' );
define( 'OFBCORE_MIN_WC', '8.0' );

/**
 * Autoloading.
 *
 * Composer's autoloader is preferred, but the plugin must never fatal on a
 * client site where `vendor/` was not shipped, so a minimal PSR-4 autoloader
 * stands in. There are no runtime Composer dependencies by design.
 */
if ( is_readable( OFBCORE_PATH . 'vendor/autoload.php' ) ) {
	require_once OFBCORE_PATH . 'vendor/autoload.php';
} else {
	require_once OFBCORE_PATH . 'src/Autoloader.php';
	( new OFB\Core\Autoloader( 'OFB\\Core\\', OFBCORE_PATH . 'src/' ) )->register();
}

require_once OFBCORE_PATH . 'src/functions.php';

/**
 * Install hooks.
 *
 * Registered against the file, not inside the container, so that a fatal in
 * module code can never leave a site unable to deactivate the plugin.
 */
register_activation_hook( __FILE__, array( OFB\Core\Install\Activator::class, 'activate' ) );
register_deactivation_hook( __FILE__, array( OFB\Core\Install\Deactivator::class, 'deactivate' ) );

/**
 * Boot.
 *
 * Nothing happens at include time beyond wiring hooks. Everything that touches
 * the database, options or the module list waits for `plugins_loaded`.
 */
OFB\Core\Plugin::instance()->boot();
