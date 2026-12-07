<?php
/**
 * Uninstall routine.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Install;

use OFB\Core\Capabilities\CapabilityRegistry;
use OFB\Core\Database\MigrationRunner;
use OFB\Core\Database\TableRegistry;
use OFB\Core\Settings\Settings;
use OFB\Core\Support\Logger;
use OFB\Core\Support\UploadDirectory;

defined( 'ABSPATH' ) || exit;

/**
 * Removes the plugin.
 *
 * The default is to leave every row of business data exactly where it is.
 * Companies, negotiated prices and quotes are a client's records, and this
 * plugin runs on sites where losing them is the developer's liability, not an
 * inconvenience. Data is destroyed only when someone has deliberately ticked
 * "delete all OFB Core data" beforehand.
 *
 * Runs with the plugin's classes autoloaded but nothing else booted, so it
 * reads its inputs from options rather than from the container.
 */
final class Uninstaller {

	/**
	 * Options this plugin owns, deleted only on a full removal.
	 *
	 * @var string[]
	 */
	private const OPTIONS = array(
		Settings::OPTION,
		MigrationRunner::VERSION_OPTION,
		TableRegistry::OPTION,
		Activator::VERSION_OPTION,
		\OFB\Core\Plugin::REWRITE_FLAG,
		'ofbcore_log_hash',
		'ofbcore_migration_lock',
		'ofbcore_created_roles',
		'ofbcore_granted_capabilities',
		'ofbcore_invoice_counter',
		// WooCommerce stores a gateway's settings under its own name, so this
		// one does not carry the plugin's prefix and was missed until an
		// uninstall test went looking for what was left behind.
		'woocommerce_' . \OFB\Core\NetTerms\Gateway::ID . '_settings',
	);

	/**
	 * User meta keys this plugin owns.
	 *
	 * Per-user state rather than site data: a rep's switched context, their
	 * recently-used companies, a half-built quote basket. None of it means
	 * anything once the plugin is gone.
	 *
	 * @var string[]
	 */
	private const USER_META = array(
		'_ofbcore_acting_company',
		'_ofbcore_recent_companies',
		'ofbcore_quote_basket',
	);

	/**
	 * Run uninstall.
	 *
	 * @return void
	 */
	public static function uninstall(): void {
		if ( is_multisite() ) {
			$sites = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);

			foreach ( (array) $sites as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::remove();
				restore_current_blog();
			}

			return;
		}

		self::remove();
	}

	/**
	 * Remove the plugin from a single site.
	 *
	 * @return void
	 */
	private static function remove(): void {
		$settings = new Settings();
		$tables   = new TableRegistry();

		$remove_data = $settings->get_bool( Settings::GROUP_GENERAL . '.remove_data_on_uninstall' );

		/**
		 * Fires before the uninstall routine runs.
		 *
		 * @since 0.1.0
		 *
		 * @param bool $remove_data Whether business data is about to be destroyed.
		 */
		do_action( 'ofbcore_before_uninstall', $remove_data );

		wp_clear_scheduled_hook( Logger::CLEANUP_HOOK );
		wp_clear_scheduled_hook( \OFB\Core\Quotes\QuotesModule::EXPIRY_HOOK );

		// Capabilities are not site data. A deleted plugin's capabilities do
		// nothing but clutter every role, so they always go — and only the ones
		// this plugin recorded granting are removed.
		$logger  = new Logger( $settings );
		$modules = new \OFB\Core\Modules\ModuleRegistry( $settings, $logger );
		$roles   = new \OFB\Core\Capabilities\RoleRegistry( $modules, $logger );

		( new CapabilityRegistry( $modules, $roles, $logger ) )->revoke_all();

		// Roles this plugin created go too, but only after their holders have
		// been moved somewhere they can still sign in.
		$roles->remove_all();

		if ( ! $remove_data ) {
			/**
			 * Fires after a data-preserving uninstall.
			 *
			 * @since 0.1.0
			 */
			do_action( 'ofbcore_after_uninstall', false );

			return;
		}

		self::drop_tables( $tables );
		self::delete_options();
		self::delete_user_capabilities();
		self::delete_user_meta();
		self::delete_transients();
		self::delete_files();
		self::delete_logs();

		/**
		 * Fires after a full uninstall.
		 *
		 * @since 0.1.0
		 */
		do_action( 'ofbcore_after_uninstall', true );
	}

	/**
	 * Drop every table this plugin created.
	 *
	 * Names come from `$wpdb->prefix` plus a suffix that the table registry has
	 * already stripped to `[a-z0-9_]`. No request data reaches this statement,
	 * and identifiers cannot be bound as placeholders.
	 *
	 * @param TableRegistry $tables Table registry.
	 * @return void
	 */
	private static function drop_tables( TableRegistry $tables ): void {
		global $wpdb;

		foreach ( $tables->full_names() as $table ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Identifier built from $wpdb->prefix and a normalised suffix; identifiers cannot be prepared.
			$wpdb->query( sprintf( 'DROP TABLE IF EXISTS `%s`', esc_sql( $table ) ) );
		}
	}

	/**
	 * Delete every option this plugin owns.
	 *
	 * @return void
	 */
	private static function delete_options(): void {
		$options = self::OPTIONS;

		/**
		 * Filters the options removed on a full uninstall.
		 *
		 * @since 0.1.0
		 *
		 * @param string[] $options Option names.
		 */
		$options = (array) apply_filters( 'ofbcore_uninstall_options', $options );

		foreach ( $options as $option ) {
			delete_option( (string) $option );
		}
	}

	/**
	 * Strip leftover `ofbcore_*` capabilities from individual users.
	 *
	 * {@see CapabilityRegistry::revoke_all()} deliberately removes only what it
	 * recorded granting, so a capability an administrator added by hand to one
	 * user survives — which is right while the plugin is merely deactivated and
	 * may come back.
	 *
	 * On a full removal it is not: the person has asked for everything to go,
	 * and a capability naming a plugin that is no longer installed is residue
	 * rather than a setting. Only capabilities with this plugin's prefix are
	 * touched, and only on this path.
	 *
	 * @return void
	 */
	private static function delete_user_capabilities(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall; there is no API for finding capability rows by content.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key LIKE %s AND meta_value LIKE %s",
				'%' . $wpdb->esc_like( 'capabilities' ),
				'%' . $wpdb->esc_like( 'ofbcore_' ) . '%'
			),
			ARRAY_A
		);

		foreach ( (array) $rows as $row ) {
			$caps = maybe_unserialize( $row['meta_value'] );

			if ( ! is_array( $caps ) ) {
				continue;
			}

			$kept = array_filter(
				$caps,
				static fn( string $capability ): bool => ! str_starts_with( $capability, 'ofbcore_' ),
				ARRAY_FILTER_USE_KEY
			);

			if ( count( $kept ) === count( $caps ) ) {
				continue;
			}

			update_user_meta( (int) $row['user_id'], (string) $row['meta_key'], $kept );
		}
	}

	/**
	 * Delete the per-user state this plugin owns.
	 *
	 * @return void
	 */
	private static function delete_user_meta(): void {
		/**
		 * Filters the user meta keys removed on a full uninstall.
		 *
		 * @since 0.10.0
		 *
		 * @param string[] $keys Meta keys.
		 */
		$keys = (array) apply_filters( 'ofbcore_uninstall_user_meta', self::USER_META );

		foreach ( $keys as $key ) {
			delete_metadata( 'user', 0, (string) $key, '', true );
		}
	}

	/**
	 * Delete the private files this plugin stored.
	 *
	 * Quote attachments and catalogue documents live outside the media library
	 * precisely so WordPress does not manage them — which means nothing else
	 * will ever clean them up either.
	 *
	 * Order meta is deliberately left alone. An invoice number, a purchase
	 * order reference and the company an order was placed for are part of what
	 * that order *was*; removing them would rewrite a shop's own history to
	 * tidy up after a plugin.
	 *
	 * @return void
	 */
	private static function delete_files(): void {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return;
		}

		/**
		 * Filters the private file directories removed on a full uninstall.
		 *
		 * @since 0.10.0
		 *
		 * @param string[] $folders Directory names under `uploads/`.
		 */
		$folders = (array) apply_filters(
			'ofbcore_uninstall_file_folders',
			array( 'ofb-core-quotes', 'ofb-core-documents' )
		);

		foreach ( $folders as $folder ) {
			$directory = UploadDirectory::within( $uploads['basedir'], trailingslashit( $uploads['basedir'] ) . trim( (string) $folder, '/' ) );

			if ( '' === $directory || ! is_dir( $directory ) ) {
				continue;
			}

			// scandir, not glob: glob('*') skips the dotfiles, and the
			// directory's own .htaccess guard is one.
			foreach ( array_diff( (array) scandir( $directory ), array( '.', '..' ) ) as $entry ) {
				$file = $directory . $entry;

				if ( ! is_link( $file ) && is_file( $file ) ) {
					wp_delete_file_from_directory( $file, $directory );
				}
			}

			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Best-effort; a directory someone else put files in is left alone.
			@rmdir( $directory );
		}
	}

	/**
	 * Delete every transient this plugin owns.
	 *
	 * These all expire on their own within minutes, so this is not about
	 * freeing space — it is about the promise that a full uninstall leaves
	 * nothing of this plugin behind, which a row in `wp_options` plainly is.
	 *
	 * Matched by name rather than listed, because they are created per request
	 * with a random suffix and there is no register of them.
	 *
	 * @return void
	 */
	private static function delete_transients(): void {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall; there is no API for deleting transients by prefix.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
				$wpdb->esc_like( '_transient_ofbcore_' ) . '%',
				$wpdb->esc_like( '_transient_timeout_ofbcore_' ) . '%'
			)
		);

		foreach ( $names as $name ) {
			delete_option( (string) $name );
		}
	}

	/**
	 * Delete the log directory and everything in it.
	 *
	 * @return void
	 */
	private static function delete_logs(): void {
		$uploads = wp_get_upload_dir();

		if ( ! empty( $uploads['error'] ) || empty( $uploads['basedir'] ) ) {
			return;
		}

		$directory = UploadDirectory::within( $uploads['basedir'], trailingslashit( $uploads['basedir'] ) . 'ofb-core-logs/' );

		if ( '' === $directory || ! is_dir( $directory ) ) {
			return;
		}

		// `scandir` rather than `glob`, so the dot-files that guard the
		// directory — `.htaccess` in particular — are removed too. Missing them
		// leaves the directory non-empty and the `rmdir` below silently fails.
		$entries = scandir( $directory );

		foreach ( is_array( $entries ) ? $entries : array() as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}

			if ( ! is_link( $directory . $entry ) && is_file( $directory . $entry ) ) {
				wp_delete_file_from_directory( $directory . $entry, $directory );
			}
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_rmdir, WordPress.PHP.NoSilencedErrors.Discouraged -- Best effort; a non-empty directory is left alone rather than forced.
		@rmdir( $directory );
	}
}
