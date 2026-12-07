<?php
/**
 * Logger.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Support;

use OFB\Core\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * The plugin's only logging path.
 *
 * There are no `error_log()` calls scattered through the codebase. Everything
 * goes through here, which means logging can be switched off from Settings,
 * log files land somewhere web-inaccessible, and old files are pruned rather
 * than growing without limit on a client's server.
 *
 * `error` and `critical` are always recorded — a site owner should not have to
 * have enabled debug logging beforehand to find out why something broke.
 * Everything below that is recorded only when debug logging is on.
 */
final class Logger {

	public const DEBUG    = 'debug';
	public const INFO     = 'info';
	public const WARNING  = 'warning';
	public const ERROR    = 'error';
	public const CRITICAL = 'critical';

	/**
	 * Severity ranking, low to high.
	 *
	 * @var array<string, int>
	 */
	private const SEVERITY = array(
		self::DEBUG    => 10,
		self::INFO     => 20,
		self::WARNING  => 30,
		self::ERROR    => 40,
		self::CRITICAL => 50,
	);

	/**
	 * Option holding the random suffix used in log filenames.
	 */
	private const HASH_OPTION = 'ofbcore_log_hash';

	/**
	 * Cron hook that prunes expired log files.
	 */
	public const CLEANUP_HOOK = 'ofbcore_cleanup_logs';

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings store.
	 */
	public function __construct( private readonly Settings $settings ) {
	}

	/**
	 * Wire the log cleanup cron.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( self::CLEANUP_HOOK, array( $this, 'cleanup' ) );
	}

	/**
	 * Record a message.
	 *
	 * @param string              $level   One of the level constants.
	 * @param string              $message Message. Never include secrets or raw user input.
	 * @param array<string,mixed> $context Structured context appended as JSON.
	 * @return void
	 */
	public function log( string $level, string $message, array $context = array() ): void {
		$level = isset( self::SEVERITY[ $level ] ) ? $level : self::INFO;

		if ( ! $this->should_record( $level ) ) {
			return;
		}

		$line = sprintf(
			'[%s] %s: %s%s',
			gmdate( 'Y-m-d H:i:s' ),
			strtoupper( $level ),
			$message,
			array() === $context ? '' : ' ' . (string) wp_json_encode( $context )
		);

		/**
		 * Filters a formatted log line before it is written.
		 *
		 * Returning an empty string suppresses the line, which is how a client
		 * project redirects logging to its own sink.
		 *
		 * @since 0.1.0
		 *
		 * @param string              $line    Formatted line.
		 * @param string              $level   Severity level.
		 * @param string              $message Raw message.
		 * @param array<string,mixed> $context Context.
		 */
		$line = (string) apply_filters( 'ofbcore_log_line', $line, $level, $message, $context );

		if ( '' === $line ) {
			return;
		}

		$this->write( $line );
	}

	/**
	 * Record a debug message.
	 *
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Context.
	 * @return void
	 */
	public function debug( string $message, array $context = array() ): void {
		$this->log( self::DEBUG, $message, $context );
	}

	/**
	 * Record an informational message.
	 *
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Context.
	 * @return void
	 */
	public function info( string $message, array $context = array() ): void {
		$this->log( self::INFO, $message, $context );
	}

	/**
	 * Record a warning.
	 *
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Context.
	 * @return void
	 */
	public function warning( string $message, array $context = array() ): void {
		$this->log( self::WARNING, $message, $context );
	}

	/**
	 * Record an error.
	 *
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Context.
	 * @return void
	 */
	public function error( string $message, array $context = array() ): void {
		$this->log( self::ERROR, $message, $context );
	}

	/**
	 * Record a critical failure.
	 *
	 * @param string              $message Message.
	 * @param array<string,mixed> $context Context.
	 * @return void
	 */
	public function critical( string $message, array $context = array() ): void {
		$this->log( self::CRITICAL, $message, $context );
	}

	/**
	 * Whether a message at this level should be written.
	 *
	 * @param string $level Severity level.
	 * @return bool
	 */
	private function should_record( string $level ): bool {
		$record = self::SEVERITY[ $level ] >= self::SEVERITY[ self::ERROR ] || $this->settings->get_bool( Settings::GROUP_GENERAL . '.debug_logging' );

		/**
		 * Filters whether a log entry is recorded.
		 *
		 * @since 0.1.0
		 *
		 * @param bool   $record Whether to write the entry.
		 * @param string $level  Severity level.
		 */
		return (bool) apply_filters( 'ofbcore_log_should_record', $record, $level );
	}

	/**
	 * Append a line to today's log file.
	 *
	 * @param string $line Formatted line.
	 * @return void
	 */
	private function write( string $line ): void {
		$directory = $this->directory();

		if ( '' === $directory ) {
			return;
		}

		$file = $directory . sprintf( 'ofb-core-%s-%s.log', gmdate( 'Y-m-d' ), $this->hash() );

		if ( is_link( $file ) ) {
			return;
		}

		// A failed log write must never surface as a warning on a client's
		// storefront, and WP_Filesystem has no append mode.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents, WordPress.PHP.NoSilencedErrors.Discouraged
		@file_put_contents( $file, $line . PHP_EOL, FILE_APPEND | LOCK_EX );
	}

	/**
	 * The log directory, created and protected on first use.
	 *
	 * @return string Path with trailing slash, or an empty string on failure.
	 */
	public function directory(): string {
		$uploads = wp_get_upload_dir();
		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return '';
		}

		/**
		 * Filters the directory OFB Core writes logs to.
		 *
		 * @since 0.1.0
		 *
		 * @param string $directory Dedicated directory under the site's uploads base, with trailing slash.
		 */
		$directory = (string) apply_filters( 'ofbcore_log_directory', trailingslashit( $uploads['basedir'] ) . 'ofb-core-logs/' );

		return UploadDirectory::prepare( $uploads['basedir'], $directory );
	}

	/**
	 * Random suffix that makes log filenames unguessable.
	 *
	 * Defence in depth: the directory is already blocked by `.htaccess`, but
	 * that file does nothing on nginx, which most managed WordPress hosts run.
	 *
	 * @return string
	 */
	private function hash(): string {
		$hash = get_option( self::HASH_OPTION );

		if ( ! is_string( $hash ) || 20 > strlen( $hash ) ) {
			$hash = wp_generate_password( 32, false, false );

			update_option( self::HASH_OPTION, $hash, false );
		}

		return $hash;
	}

	/**
	 * Delete log files older than the configured retention period.
	 *
	 * @return void
	 */
	public function cleanup(): void {
		$directory = $this->directory();

		if ( '' === $directory ) {
			return;
		}

		$days = max( 1, $this->settings->get_int( Settings::GROUP_GENERAL . '.log_retention_days', 30 ) );

		/**
		 * Filters how many days of log files are kept.
		 *
		 * @since 0.1.0
		 *
		 * @param int $days Retention in days.
		 */
		$days   = max( 1, (int) apply_filters( 'ofbcore_log_retention_days', $days ) );
		$cutoff = time() - ( $days * DAY_IN_SECONDS );
		$files  = glob( $directory . 'ofb-core-*.log' );

		if ( ! is_array( $files ) ) {
			return;
		}

		foreach ( $files as $file ) {
			if ( ! is_link( $file ) && is_file( $file ) && filemtime( $file ) < $cutoff ) {
				wp_delete_file_from_directory( $file, $directory );
			}
		}
	}
}
