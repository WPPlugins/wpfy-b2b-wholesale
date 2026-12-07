<?php
/**
 * Quote attachments.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes;

use OFB\Core\Support\Logger;
use OFB\Core\Support\PrivateFiles;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Files a customer sends with a request — a drawing, a spec sheet, a photo of
 * the part they need matching.
 *
 * Deliberately **not** the media library. A drawing is somebody's intellectual
 * property, and the media library is a public directory with predictable URLs;
 * a competitor who guesses one gets the file. These live in a directory that is
 * blocked at the web server, under filenames nobody can guess, and reach the
 * browser only through a download route that checks the requester may see that
 * quote.
 *
 * The `.htaccess` guard does nothing on nginx, which is most managed hosting —
 * hence the unguessable name as well. Defence in depth, because either one
 * alone is a single point of failure for a customer's confidential drawing.
 */
final class Attachments {

	/**
	 * Query argument that requests a file.
	 */
	public const DOWNLOAD_ARG = 'ofbcore-quote-file';

	/**
	 * The shared private-file store this is a thin wrapper around.
	 *
	 * @var PrivateFiles|null
	 */
	private ?PrivateFiles $files = null;

	/**
	 * Constructor.
	 *
	 * @param QuotesModule $module Quotes module.
	 * @param Logger       $logger Logger.
	 */
	public function __construct(
		private readonly QuotesModule $module,
		private readonly Logger $logger
	) {
	}

	/**
	 * Wire the download route.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_serve' ), 1 );
	}

	/**
	 * File types a customer may send.
	 *
	 * @return array<string, string> Extension pattern => mime type.
	 */
	public static function allowed_types(): array {
		/**
		 * Filters the file types a quote request accepts.
		 *
		 * Anything executable is absent on purpose and should stay that way.
		 *
		 * @since 0.5.0
		 *
		 * @param array<string, string> $types Extension pattern => mime type.
		 */
		return (array) apply_filters(
			'ofbcore_quote_attachment_types',
			array(
				'pdf'          => 'application/pdf',
				'jpg|jpeg|jpe' => 'image/jpeg',
				'png'          => 'image/png',
				'gif'          => 'image/gif',
				'webp'         => 'image/webp',
				'dxf'          => 'image/vnd.dxf',
				'dwg'          => 'image/vnd.dwg',
				'csv'          => 'text/csv',
				'txt'          => 'text/plain',
				'xls'          => 'application/vnd.ms-excel',
				'xlsx'         => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
				'doc'          => 'application/msword',
				'docx'         => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
				'zip'          => 'application/zip',
			)
		);
	}

	/**
	 * The largest file accepted, in bytes.
	 *
	 * @return int
	 */
	public static function max_size(): int {
		/**
		 * Filters the maximum size of a quote attachment.
		 *
		 * @since 0.5.0
		 *
		 * @param int $bytes Maximum size in bytes.
		 */
		return (int) apply_filters( 'ofbcore_quote_attachment_max_size', 10 * MB_IN_BYTES );
	}

	/**
	 * Take one uploaded file.
	 *
	 * @param array<string, mixed> $file One entry of `$_FILES`, already unslashed.
	 * @return array<string, mixed>|WP_Error The stored record, or why not.
	 */
	public function store( array $file ): array|WP_Error {
		$stored = $this->files()->store( $file, self::allowed_types(), self::max_size() );

		if ( $stored instanceof WP_Error && 'ofbcore_upload_type' === $stored->get_error_code() ) {
			// The shared store cannot know what a quote accepts, and "that kind
			// of file is not accepted" is unhelpful to a customer holding a
			// drawing. Said again here, in the words this context needs.
			return new WP_Error(
				'ofbcore_upload_type',
				__( 'That kind of file is not accepted. Send a PDF, an image, a drawing or a spreadsheet.', 'wpfy-b2b-wholesale' )
			);
		}

		return $stored;
	}

	/**
	 * The shared private-file store.
	 *
	 * @return PrivateFiles
	 */
	private function files(): PrivateFiles {
		if ( null === $this->files ) {
			$this->files = new PrivateFiles(
				'ofb-core-quotes',
				$this->logger,
				static function ( string $directory ): string {
					/**
					 * Filters where quote attachments are stored.
					 *
					 * @since 0.5.0
					 *
					 * @param string $directory Dedicated directory under the site's uploads base, with trailing slash.
					 */
					return (string) apply_filters( 'ofbcore_quote_attachment_directory', $directory );
				}
			);
		}

		return $this->files;
	}

	/**
	 * The URL that serves an attachment.
	 *
	 * @param Quote                $quote  The quote.
	 * @param array<string, mixed> $record The stored record.
	 * @return string
	 */
	public function url( Quote $quote, array $record ): string {
		$args = array(
			self::DOWNLOAD_ARG => (string) ( $record['file'] ?? '' ),
			'quote'            => $quote->id,
		);

		// A guest's link carries the same key that opened the quote, so the
		// file is exactly as reachable as the quote it belongs to and no more.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only; the key is validated against storage when the file is served.
		if ( isset( $_GET['key'] ) ) {
			$args['key'] = sanitize_text_field( wp_unslash( (string) $_GET['key'] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		return add_query_arg( $args, home_url( '/' ) );
	}

	/**
	 * Serve an attachment, if this request is asking for one.
	 *
	 * @return void
	 */
	public function maybe_serve(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$file = isset( $_GET[ self::DOWNLOAD_ARG ] ) ? sanitize_file_name( wp_unslash( (string) $_GET[ self::DOWNLOAD_ARG ] ) ) : '';
		$id   = isset( $_GET['quote'] ) ? absint( wp_unslash( $_GET['quote'] ) ) : 0;
		$key  = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $file || $id <= 0 ) {
			return;
		}

		$quote = $this->module->quotes()->find( $id );

		if ( ! $quote instanceof Quote || ! $this->module->access()->can_view( $quote, $key ) ) {
			wp_die( esc_html__( 'That file is not available.', 'wpfy-b2b-wholesale' ), 403 );
		}

		// The name has to be one this quote actually carries. Without this,
		// any readable name in the directory would be served to anyone holding
		// any valid quote link.
		$known = false;

		foreach ( $quote->attachments as $record ) {
			if ( (string) ( $record['file'] ?? '' ) === $file ) {
				$known = true;

				break;
			}
		}

		if ( ! $known ) {
			wp_die( esc_html__( 'That file is not available.', 'wpfy-b2b-wholesale' ), 403 );
		}

		$this->files()->send( $file, (string) ( $record['name'] ?? $file ), (string) ( $record['type'] ?? '' ) );
	}

	/**
	 * Remove the files belonging to a quote.
	 *
	 * @param Quote $quote The quote.
	 * @return void
	 */
	public function delete_for( Quote $quote ): void {
		foreach ( $quote->attachments as $record ) {
			$this->files()->delete( (string) ( $record['file'] ?? '' ) );
		}
	}

	/**
	 * The storage directory, created and blocked on first use.
	 *
	 * @return string Path with trailing slash, or an empty string on failure.
	 */
	public function directory(): string {
		return $this->files()->directory();
	}
}
