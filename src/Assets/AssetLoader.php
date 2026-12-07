<?php
/**
 * Asset loader.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Assets;

use OFB\Core\Contracts\ProvidesAssets;
use OFB\Core\Modules\ModuleRegistry;
use OFB\Core\Settings\Settings;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Registers and enqueues the plugin's CSS and JS.
 *
 * Two classes of asset, kept apart on purpose:
 *
 *   - **Structural**: layout and behaviour a feature needs in order to work at
 *     all. Enqueued whenever a module is active, and not intended to be
 *     removed.
 *   - **Skin**: colour, type and spacing. Enqueued only when the site wants it,
 *     and removable in one filter so a theme can style OFB Core entirely on its
 *     own terms without fighting specificity.
 *
 * Nothing is enqueued at all when no module is active, so a freshly activated
 * plugin adds zero bytes to a page.
 */
final class AssetLoader {

	/**
	 * Prefix for every handle this plugin registers.
	 */
	private const HANDLE_PREFIX = 'ofbcore-';

	/**
	 * Constructor.
	 *
	 * @param ModuleRegistry $modules  Module registry.
	 * @param Settings       $settings Settings store.
	 * @param Logger         $logger   Logger.
	 */
	public function __construct(
		private readonly ModuleRegistry $modules,
		private readonly Settings $settings,
		private readonly Logger $logger
	) {
	}

	/**
	 * Wire the enqueue hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_frontend' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue_admin' ) );
	}

	/**
	 * Enqueue front-end assets.
	 *
	 * @return void
	 */
	public function enqueue_frontend(): void {
		$this->enqueue_for( 'frontend' );
	}

	/**
	 * Enqueue admin assets.
	 *
	 * @return void
	 */
	public function enqueue_admin(): void {
		$this->enqueue_for( 'admin' );
	}

	/**
	 * Enqueue every asset declared for a context.
	 *
	 * @param string $context `frontend` or `admin`.
	 * @return void
	 */
	private function enqueue_for( string $context ): void {
		if ( ! $this->modules->has_active() ) {
			return;
		}

		foreach ( $this->definitions() as $handle_suffix => $asset ) {
			$asset_context = $asset['context'] ?? 'frontend';

			if ( 'both' !== $asset_context && $asset_context !== $context ) {
				continue;
			}

			if ( ! empty( $asset['skin'] ) && ! $this->should_load_skin( $handle_suffix ) ) {
				continue;
			}

			// A module whose asset is only worth loading on one page says so
			// with a `condition`. Without it, switching a module on costs every
			// page of the site a file it will never use.
			if ( isset( $asset['condition'] ) && is_callable( $asset['condition'] ) && ! $asset['condition']() ) {
				continue;
			}

			$this->enqueue_one( (string) $handle_suffix, $asset );
		}
	}

	/**
	 * Enqueue a single declared asset.
	 *
	 * @param string              $handle_suffix Handle suffix.
	 * @param array<string,mixed> $asset         Asset definition.
	 * @return void
	 */
	private function enqueue_one( string $handle_suffix, array $asset ): void {
		$src = isset( $asset['src'] ) ? ltrim( (string) $asset['src'], '/' ) : '';

		if ( '' === $src || str_contains( $src, '..' ) ) {
			$this->logger->error( 'Asset skipped: illegal source path.', array( 'handle' => $handle_suffix ) );

			return;
		}

		$handle = self::HANDLE_PREFIX . sanitize_key( $handle_suffix );
		$path   = OFBCORE_PATH . 'assets/' . $src;

		if ( ! is_readable( $path ) ) {
			$this->logger->error(
				'Asset skipped: file missing.',
				array(
					'handle' => $handle,
					'path'   => $src,
				)
			);

			return;
		}

		$url  = OFBCORE_URL . 'assets/' . $src;
		$deps = isset( $asset['deps'] ) ? (array) $asset['deps'] : array();

		if ( str_ends_with( $src, '.css' ) ) {
			wp_enqueue_style( $handle, $url, $deps, $this->version( $path ) );

			return;
		}

		wp_enqueue_script(
			$handle,
			$url,
			$deps,
			$this->version( $path ),
			array( 'in_footer' => (bool) ( $asset['footer'] ?? true ) )
		);

		if ( empty( $asset['localize'] ) ) {
			return;
		}

		// A callable, so data that costs something to build — a nonce, a
		// permalink, a translated string — is only built when the script is
		// actually going out.
		$data = is_callable( $asset['localize'] ) ? $asset['localize']() : $asset['localize'];

		if ( is_array( $data ) && array() !== $data ) {
			wp_localize_script( $handle, (string) ( $asset['object'] ?? 'ofbCore' ), $data );
		}
	}

	/**
	 * Every asset definition, core's plus every active module's.
	 *
	 * @return array<string, array<string,mixed>>
	 */
	private function definitions(): array {
		$assets = array(
			'core' => array(
				'src'     => 'css/ofb-core.css',
				'context' => 'both',
			),
			'skin' => array(
				'src'     => 'css/ofb-core-skin.css',
				'context' => 'frontend',
				'deps'    => array( self::HANDLE_PREFIX . 'core' ),
				'skin'    => true,
			),
			'app'  => array(
				'src'     => 'js/ofb-core.js',
				'context' => 'frontend',
				'footer'  => true,
			),
		);

		foreach ( $this->modules->active_implementing( ProvidesAssets::class ) as $module ) {
			if ( ! $module instanceof ProvidesAssets ) {
				continue;
			}

			foreach ( $module->assets() as $handle_suffix => $definition ) {
				$handle_suffix = $module->id() . '-' . $handle_suffix;

				if ( isset( $assets[ $handle_suffix ] ) ) {
					$this->logger->error( 'Asset skipped: duplicate handle.', array( 'handle' => $handle_suffix ) );

					continue;
				}

				$assets[ $handle_suffix ] = (array) $definition;
			}
		}

		/**
		 * Filters every asset OFB Core will enqueue.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, array<string,mixed>> $assets Asset definitions keyed by handle suffix.
		 */
		return (array) apply_filters( 'ofbcore_assets', $assets );
	}

	/**
	 * Whether a presentational asset should be loaded.
	 *
	 * @param string $handle_suffix Handle suffix.
	 * @return bool
	 */
	private function should_load_skin( string $handle_suffix ): bool {
		$load = $this->settings->get_bool( Settings::GROUP_GENERAL . '.load_skin_styles', true );

		/**
		 * Filters whether OFB Core's presentational styles are loaded.
		 *
		 * A theme that styles OFB Core itself returns false here and gets the
		 * structural CSS without any of the plugin's own visual opinions.
		 *
		 * @since 0.1.0
		 *
		 * @param bool   $load          Whether to enqueue the skin.
		 * @param string $handle_suffix Handle suffix of the skin asset.
		 */
		return (bool) apply_filters( 'ofbcore_enqueue_skin', $load, $handle_suffix );
	}

	/**
	 * Cache-busting version for an asset.
	 *
	 * @param string $path Absolute path to the asset.
	 * @return string
	 */
	private function version( string $path ): string {
		if ( defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG ) {
			$modified = filemtime( $path );

			if ( false !== $modified ) {
				return (string) $modified;
			}
		}

		return OFBCORE_VERSION;
	}
}
