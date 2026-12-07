<?php
/**
 * Deactivation routine.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Install;

use OFB\Core\Plugin;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Stands the plugin down without touching a byte of site data.
 *
 * Deactivation is routinely used to diagnose a conflict. It must be completely
 * reversible: tables, settings, capabilities and logs all survive, and
 * reactivating restores the site to exactly where it was.
 */
final class Deactivator {

	/**
	 * Run deactivation.
	 *
	 * @param bool $network_wide Whether the plugin is being network deactivated.
	 * @return void
	 */
	public static function deactivate( bool $network_wide = false ): void {
		if ( $network_wide && is_multisite() ) {
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);

			foreach ( (array) $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::stand_down();
				restore_current_blog();
			}

			return;
		}

		self::stand_down();
	}

	/**
	 * Stand a single site down.
	 *
	 * @return void
	 */
	private static function stand_down(): void {
		/**
		 * Fires at the start of deactivation.
		 *
		 * @since 0.1.0
		 */
		do_action( 'ofbcore_before_deactivate' );

		wp_clear_scheduled_hook( Logger::CLEANUP_HOOK );
		wp_clear_scheduled_hook( \OFB\Core\Quotes\QuotesModule::EXPIRY_HOOK );

		// Drop the endpoints this plugin added, so a deactivated plugin does not
		// leave URLs behind that now 404.
		delete_option( Plugin::REWRITE_FLAG );
		flush_rewrite_rules( false );

		Plugin::instance()->logger()->info( 'OFB Core deactivated. No data was removed.' );

		/**
		 * Fires once deactivation has completed.
		 *
		 * @since 0.1.0
		 */
		do_action( 'ofbcore_after_deactivate' );
	}
}
