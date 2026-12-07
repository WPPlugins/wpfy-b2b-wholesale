<?php
/**
 * Fallback PSR-4 autoloader.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core;

defined( 'ABSPATH' ) || exit;

/**
 * Minimal PSR-4 autoloader, used only when `vendor/autoload.php` is absent.
 *
 * The plugin has no runtime Composer dependencies, so a missing vendor
 * directory must degrade to this rather than to a fatal error.
 */
final class Autoloader {

	/**
	 * Namespace prefix this autoloader answers for, with trailing separator.
	 *
	 * @var string
	 */
	private string $prefix;

	/**
	 * Base directory for the prefix, with trailing slash.
	 *
	 * @var string
	 */
	private string $base_dir;

	/**
	 * Constructor.
	 *
	 * @param string $prefix   Namespace prefix, e.g. `OFB\Core\`.
	 * @param string $base_dir Directory the prefix maps to.
	 */
	public function __construct( string $prefix, string $base_dir ) {
		$this->prefix   = trim( $prefix, '\\' ) . '\\';
		$this->base_dir = rtrim( $base_dir, '/\\' ) . '/';
	}

	/**
	 * Register with the SPL autoload stack.
	 *
	 * @return void
	 */
	public function register(): void {
		spl_autoload_register( array( $this, 'load' ) );
	}

	/**
	 * Resolve a class name to a file and require it.
	 *
	 * @param string $class_name Fully qualified class name.
	 * @return void
	 */
	public function load( string $class_name ): void {
		if ( ! str_starts_with( $class_name, $this->prefix ) ) {
			return;
		}

		$relative = substr( $class_name, strlen( $this->prefix ) );
		$path     = $this->base_dir . str_replace( '\\', '/', $relative ) . '.php';

		if ( is_readable( $path ) ) {
			require_once $path;
		}
	}
}
