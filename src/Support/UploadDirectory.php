<?php
/**
 * Filesystem boundaries for plugin-managed uploads.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Support;

defined( 'ABSPATH' ) || exit;

/**
 * Validates and prepares plugin-owned upload directories.
 */
final class UploadDirectory {

	/**
	 * Validate a dedicated directory under the current site's uploads base.
	 *
	 * The base comes from WordPress and can itself be a configured symlink.
	 * Within it, require ordinary directory components so the filesystem path
	 * and the corresponding uploads URL refer to the same location.
	 *
	 * @param string $basedir    WordPress uploads directory for the current site.
	 * @param string $directory Proposed plugin directory, which may not exist yet.
	 * @return string Validated directory with trailing slash, or an empty string.
	 */
	public static function within( string $basedir, string $directory ): string {
		if ( '' === $basedir || str_contains( $basedir . $directory, "\0" ) || wp_is_stream( $basedir ) || wp_is_stream( $directory ) ) {
			return '';
		}

		if ( ! path_is_absolute( str_replace( '/', DIRECTORY_SEPARATOR, $basedir ) ) ) {
			return '';
		}

		$base      = trailingslashit( wp_normalize_path( $basedir ) );
		$directory = untrailingslashit( wp_normalize_path( $directory ) );
		if ( ! str_starts_with( $directory, $base ) ) {
			return '';
		}

		$segments = explode( '/', substr( $directory, strlen( $base ) ) );
		// On a network's main site, the shared uploads base can also contain
		// storage reserved for other sites.
		if ( is_multisite() && in_array( strtolower( $segments[0] ), array( 'sites', 'blogs.dir' ), true ) ) {
			return '';
		}

		$path = $base;
		foreach ( $segments as $segment ) {
			if ( '' === $segment || rtrim( $segment, ' .' ) === '' ) {
				return '';
			}

			$path .= $segment;
			if ( is_link( $path ) || ( file_exists( $path ) && ! is_dir( $path ) ) ) {
				return '';
			}
			$path .= '/';
		}

		return $path;
	}

	/**
	 * Create a validated directory and add its Apache and directory index guards.
	 *
	 * @param string $basedir    WordPress uploads directory for the current site.
	 * @param string $directory Proposed plugin directory.
	 * @return string Writable plugin directory, or an empty string on failure.
	 */
	public static function prepare( string $basedir, string $directory ): string {
		$directory = self::within( $basedir, $directory );
		if ( '' === $directory || ( ! is_dir( $directory ) && ! wp_mkdir_p( $directory ) ) ) {
			return '';
		}

		$directory = self::within( $basedir, $directory );
		if ( '' === $directory || ! wp_is_writable( $directory ) ) {
			return '';
		}

		$guards = array(
			'.htaccess'  => "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nOrder Allow,Deny\nDeny from all\n</IfModule>\n",
			'index.html' => '',
		);

		foreach ( $guards as $filename => $contents ) {
			$guard = $directory . $filename;
			if ( is_link( $guard ) || ( file_exists( $guard ) && ! is_file( $guard ) ) ) {
				return '';
			}
			if ( ! file_exists( $guard ) ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- Local guard files; caller handles an unavailable directory.
				if ( false === @file_put_contents( $guard, $contents ) ) {
					return '';
				}
			}
		}

		return $directory;
	}
}
