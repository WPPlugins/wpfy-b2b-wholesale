<?php
/**
 * Files the web server must not serve directly.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Support;

use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Storage for files that only some people may have.
 *
 * The media library is the wrong home for these. It is a public directory with
 * predictable URLs, and anything in it is one guessed path away from anyone —
 * so a customer's drawing, or a datasheet a shop only gives to OEM accounts,
 * cannot live there and still be private.
 *
 * New uploads require a dedicated directory under the site's uploads path and
 * a verified HTTP denial. Random filenames provide an additional safeguard.
 *
 * Extracted from the quote attachments this started as, because catalogue
 * documents need exactly the same thing and a second copy of "store a file
 * where the web server cannot reach it" is a second place to get it wrong.
 */
final class PrivateFiles {

	/**
	 * Constructor.
	 *
	 * @param string        $folder   Directory name under `uploads/`.
	 * @param Logger        $logger   Logger.
	 * @param callable|null $override Given the default path, returns the path to
	 *                                use. Each caller applies its own documented
	 *                                filter here rather than this class invoking
	 *                                a hook whose name is a variable — a dynamic
	 *                                hook name is unreadable, ungreppable, and
	 *                                invisible to every tool that indexes hooks.
	 */
	public function __construct(
		private readonly string $folder,
		private readonly Logger $logger,
		private readonly mixed $override = null
	) {
	}

	/**
	 * Take one uploaded file.
	 *
	 * @param array<string, mixed>  $file      One entry of `$_FILES`, already unslashed.
	 * @param array<string, string> $types     Allowed extension pattern => mime type.
	 * @param int                   $max_bytes Largest file accepted.
	 * @return array{file: string, name: string, type: string, size: int}|WP_Error
	 */
	public function store( array $file, array $types, int $max_bytes ): array|WP_Error {
		$name = sanitize_file_name( (string) ( $file['name'] ?? '' ) );
		$tmp  = (string) ( $file['tmp_name'] ?? '' );
		$size = (int) ( $file['size'] ?? 0 );

		if ( '' === $name || '' === $tmp || ! is_uploaded_file( $tmp ) ) {
			return new WP_Error( 'ofbcore_upload_missing', __( 'That file did not arrive. Please try again.', 'wpfy-b2b-wholesale' ) );
		}

		if ( $size > $max_bytes ) {
			return new WP_Error(
				'ofbcore_upload_too_large',
				sprintf(
					/* translators: %s: the largest accepted file size. */
					__( 'That file is too big. The limit is %s.', 'wpfy-b2b-wholesale' ),
					size_format( $max_bytes )
				)
			);
		}

		// Checked against the file's real contents, not the extension it
		// arrived with, so renaming a script to .pdf gets nowhere.
		$checked = wp_check_filetype_and_ext( $tmp, $name, $types );

		if ( empty( $checked['ext'] ) || empty( $checked['type'] ) ) {
			return new WP_Error(
				'ofbcore_upload_type',
				__( 'That kind of file is not accepted.', 'wpfy-b2b-wholesale' )
			);
		}

		$directory = $this->directory();

		if ( '' === $directory ) {
			return new WP_Error( 'ofbcore_upload_no_directory', __( 'Files cannot be stored on this site right now.', 'wpfy-b2b-wholesale' ) );
		}

		if ( ! $this->verify_protection( $directory ) ) {
			return new WP_Error( 'ofbcore_upload_unprotected', __( 'Private uploads are unavailable. Ask your host to block direct web access to the private upload folders.', 'wpfy-b2b-wholesale' ) );
		}

		require_once ABSPATH . 'wp-admin/includes/file.php';

		$private_destination = static function ( array $uploads ) use ( $directory ): array {
			$uploads['basedir'] = untrailingslashit( $directory );
			$uploads['path']    = $uploads['basedir'];
			$uploads['baseurl'] = '';
			$uploads['url']     = '';
			$uploads['subdir']  = '';
			return $uploads;
		};

		$private_upload = array(
			'name'     => wp_generate_password( 32, false, false ) . '.' . $checked['ext'],
			'tmp_name' => $tmp,
			'type'     => $checked['type'],
			'size'     => $size,
			'error'    => UPLOAD_ERR_OK,
		);

		add_filter( 'upload_dir', $private_destination, PHP_INT_MAX );
		try {
			$uploaded = wp_handle_upload(
				$private_upload,
				array(
					'test_form' => false,
					'mimes'     => $types,
				)
			);
		} finally {
			remove_filter( 'upload_dir', $private_destination, PHP_INT_MAX );
		}

		if ( empty( $uploaded['file'] ) || ! is_file( $uploaded['file'] ) || realpath( dirname( $uploaded['file'] ) ) !== realpath( $directory ) ) {
			$this->logger->error(
				'Private file could not be stored.',
				array(
					'folder' => $this->folder,
					'name'   => $name,
				)
			);

			return new WP_Error( 'ofbcore_upload_failed', __( 'That file could not be saved.', 'wpfy-b2b-wholesale' ) );
		}

		return array(
			'file' => wp_basename( $uploaded['file'] ),
			'name' => $name,
			'type' => (string) $checked['type'],
			'size' => $size,
		);
	}

	/**
	 * Whether a stored file is present.
	 *
	 * @param string $stored_name The stored filename.
	 * @return bool
	 */
	public function exists( string $stored_name ): bool {
		$path = $this->path( $stored_name );

		return '' !== $path && is_file( $path ) && is_readable( $path );
	}

	/**
	 * The absolute path of a stored file.
	 *
	 * @param string $stored_name The stored filename.
	 * @return string Empty when the name is not one this store could have made.
	 */
	public function path( string $stored_name ): string {
		$clean     = sanitize_file_name( $stored_name );
		$directory = $this->directory();

		// A name that changed under sanitising was trying to be something else
		// — a traversal, most likely — and is refused rather than corrected.
		if ( '' === $clean || $clean !== $stored_name || '' === $directory ) {
			return '';
		}

		$path = $directory . $clean;

		return is_link( $path ) ? '' : $path;
	}

	/**
	 * Remove a stored file.
	 *
	 * @param string $stored_name The stored filename.
	 * @return void
	 */
	public function delete( string $stored_name ): void {
		$path = $this->path( $stored_name );

		if ( '' !== $path && is_file( $path ) ) {
			wp_delete_file_from_directory( $path, dirname( $path ) );
		}
	}

	/**
	 * Stream a file to the browser.
	 *
	 * @param string $stored_name The stored filename.
	 * @param string $filename    Name to offer it under.
	 * @param string $type        Mime type.
	 * @param bool   $inline      Show it in the browser rather than download it.
	 * @return never
	 */
	public function send( string $stored_name, string $filename, string $type = '', bool $inline = false ): void {
		$path = $this->path( $stored_name );

		if ( '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			wp_die( esc_html__( 'That file is not available.', 'wpfy-b2b-wholesale' ), 404 );
		}

		// WordPress has already decided this request is a 404 — the URL matches
		// no post, no page and no archive, because it is a query argument on the
		// home URL. Streaming a file under a 404 status works in a browser and
		// is wrong everywhere else: caches will not store it, clients that check
		// the status treat a good download as a failure, and every one of these
		// shows up in the site's 404 log.
		status_header( 200 );
		nocache_headers();

		header( 'Content-Type: ' . ( '' !== $type ? $type : 'application/octet-stream' ) );
		header(
			sprintf(
				'Content-Disposition: %s; filename="%s"',
				$inline ? 'inline' : 'attachment',
				rawurldecode( sanitize_file_name( $filename ) )
			)
		);
		header( 'Content-Length: ' . (string) filesize( $path ) );
		header( 'X-Content-Type-Options: nosniff' );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Streaming a file to the browser; WP_Filesystem would read it into memory first.
		readfile( $path );

		exit;
	}

	/**
	 * Verify that the destination can safely accept a new upload.
	 *
	 * @return bool
	 */
	public function is_protected(): bool {
		return $this->verify_protection( $this->directory() );
	}

	/**
	 * Check direct HTTP access to this exact upload destination.
	 *
	 * @param string $directory Validated upload destination.
	 * @return bool
	 */
	private function verify_protection( string $directory ): bool {
		if ( '' === $directory ) {
			return false;
		}

		$uploads = wp_get_upload_dir();
		if ( empty( $uploads['baseurl'] ) || UploadDirectory::within( $uploads['basedir'], $directory ) !== $directory ) {
			return false;
		}

		$base     = trailingslashit( wp_normalize_path( $uploads['basedir'] ) );
		$relative = substr( $directory, strlen( $base ) );
		$url      = trailingslashit( (string) $uploads['baseurl'] ) . implode( '/', array_map( 'rawurlencode', explode( '/', $relative ) ) );
		if ( wp_parse_url( $url, PHP_URL_HOST ) !== wp_parse_url( site_url(), PHP_URL_HOST ) ) {
			return false;
		}

		$key    = 'ofbcore_private_' . md5( $directory . '|' . $url );
		$cached = get_transient( $key );
		if ( false !== $cached ) {
			return 'yes' === $cached;
		}

		$probe = 'probe-' . wp_generate_password( 32, false, false ) . '.txt';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged -- A temporary probe; failure prevents uploads.
		if ( false === @file_put_contents( $directory . $probe, 'ofbcore' ) ) {
			return false;
		}

		$response = wp_remote_get(
			$url . $probe,
			array(
				'timeout'     => 5,
				'redirection' => 0,
			)
		);

		wp_delete_file( $directory . $probe );

		$protected = 403 === (int) wp_remote_retrieve_response_code( $response );
		set_transient( $key, $protected ? 'yes' : 'no', MINUTE_IN_SECONDS );

		return $protected;
	}

	/**
	 * The storage directory, created and blocked on first use.
	 *
	 * @return string Path with trailing slash, or an empty string on failure.
	 */
	public function directory(): string {
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}

		$directory = trailingslashit( $uploads['basedir'] ) . $this->folder . '/';
		if ( is_callable( $this->override ) ) {
			$directory = (string) ( $this->override )( $directory );
		}

		return UploadDirectory::prepare( $uploads['basedir'], $directory );
	}
}
