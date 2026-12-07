<?php
/**
 * Fired when the plugin is deleted from the Plugins screen.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$ofbcore_dir = plugin_dir_path( __FILE__ );

// The plugin's own bootstrap does not run during uninstall, so the constants
// and the autoloader are set up here, and only what the uninstall routine
// actually needs.
if ( ! defined( 'OFBCORE_PATH' ) ) {
	define( 'OFBCORE_PATH', $ofbcore_dir );
}

if ( is_readable( $ofbcore_dir . 'vendor/autoload.php' ) ) {
	require_once $ofbcore_dir . 'vendor/autoload.php';
} else {
	require_once $ofbcore_dir . 'src/Autoloader.php';
	( new OFB\Core\Autoloader( 'OFB\\Core\\', $ofbcore_dir . 'src/' ) )->register();
}

OFB\Core\Install\Uninstaller::uninstall();
