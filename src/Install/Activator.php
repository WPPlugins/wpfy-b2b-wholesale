<?php
/**
 * Activation routine.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Install;

use OFB\Core\Plugin;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Brings a site up to date with this build of the plugin.
 *
 * Activation cannot rely on `plugins_loaded`: by the time WordPress includes a
 * plugin in order to activate it, that hook has already fired for the request.
 * Everything the plugin normally does on boot is therefore done explicitly
 * here.
 */
final class Activator {

	/**
	 * Option recording the plugin version a site was last activated with.
	 */
	public const VERSION_OPTION = 'ofbcore_version';

	/**
	 * Run activation.
	 *
	 * @param bool $network_wide Whether the plugin is being network activated.
	 * @return void
	 */
	public static function activate( bool $network_wide = false ): void {
		self::guard_environment();

		if ( $network_wide && is_multisite() ) {
			foreach ( self::site_ids() as $site_id ) {
				switch_to_blog( $site_id );
				self::install();
				restore_current_blog();
			}

			return;
		}

		self::install();
	}

	/**
	 * Set a single site up.
	 *
	 * @return void
	 */
	public static function install(): void {
		$plugin = Plugin::instance();

		/**
		 * Fires at the start of the activation routine, before anything is written.
		 *
		 * @since 0.1.0
		 *
		 * @param Plugin $plugin The container.
		 */
		do_action( 'ofbcore_before_activate', $plugin );

		$plugin->settings()->flush();
		$plugin->modules()->collect();
		$plugin->migrations()->run();
		$plugin->capabilities()->apply();

		self::schedule_cron();

		// `init` has already fired for this request, so the endpoints a module
		// adds are not registered yet. Flag the flush for the next request.
		Plugin::request_rewrite_flush();

		update_option( self::VERSION_OPTION, OFBCORE_VERSION, true );

		$plugin->logger()->info(
			'OFB Core activated.',
			array(
				'version'    => OFBCORE_VERSION,
				'db_version' => $plugin->migrations()->current_version(),
			)
		);

		/**
		 * Fires once activation has completed.
		 *
		 * @since 0.1.0
		 *
		 * @param Plugin $plugin The container.
		 */
		do_action( 'ofbcore_after_activate', $plugin );
	}

	/**
	 * Every site on the network.
	 *
	 * @return int[]
	 */
	private static function site_ids(): array {
		$sites = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);

		return array_map( 'intval', (array) $sites );
	}

	/**
	 * Refuse to activate on an unsupported stack.
	 *
	 * Failing loudly at activation is the only safe moment to fail: everything
	 * afterwards runs on a live storefront.
	 *
	 * @return void
	 */
	private static function guard_environment(): void {
		$problem = '';

		if ( version_compare( PHP_VERSION, OFBCORE_MIN_PHP, '<' ) ) {
			$problem = sprintf(
				/* translators: 1: required PHP version, 2: running PHP version. */
				__( 'wpfy B2B Wholesale requires PHP %1$s or later. This server is running PHP %2$s.', 'wpfy-b2b-wholesale' ),
				OFBCORE_MIN_PHP,
				PHP_VERSION
			);
		} elseif ( version_compare( get_bloginfo( 'version' ), OFBCORE_MIN_WP, '<' ) ) {
			$problem = sprintf(
				/* translators: 1: required WordPress version, 2: running WordPress version. */
				__( 'wpfy B2B Wholesale requires WordPress %1$s or later. This site is running WordPress %2$s.', 'wpfy-b2b-wholesale' ),
				OFBCORE_MIN_WP,
				get_bloginfo( 'version' )
			);
		}

		if ( '' === $problem ) {
			return;
		}

		deactivate_plugins( OFBCORE_BASENAME );

		wp_die(
			esc_html( $problem ),
			esc_html__( 'wpfy B2B Wholesale cannot be activated', 'wpfy-b2b-wholesale' ),
			array( 'back_link' => true )
		);
	}

	/**
	 * Schedule the recurring jobs the plugin owns.
	 *
	 * @return void
	 */
	private static function schedule_cron(): void {
		if ( ! wp_next_scheduled( Logger::CLEANUP_HOOK ) ) {
			wp_schedule_event( time() + HOUR_IN_SECONDS, 'daily', Logger::CLEANUP_HOOK );
		}
	}
}
