<?php
/**
 * Migration runner.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Database;

use OFB\Core\Contracts\Migration;
use OFB\Core\Contracts\ProvidesMigrations;
use OFB\Core\Modules\ModuleRegistry;
use OFB\Core\Support\Logger;
use Throwable;

defined( 'ABSPATH' ) || exit;

/**
 * Brings the database up to the schema version the plugin declares.
 *
 * Runs on activation and on `plugins_loaded`, because a plugin updated by FTP,
 * Git deploy or a WP-CLI update never fires its activation hook again.
 *
 * Migrations run for every registered module, not only the enabled ones. The
 * version counter is global, so skipping a disabled module's migration would
 * advance the counter past a change that was never applied and leave the site
 * permanently unable to enable that module.
 */
final class MigrationRunner {

	/**
	 * Option holding the highest applied schema version.
	 */
	public const VERSION_OPTION = 'ofbcore_db_version';

	/**
	 * Option used as a mutex while migrations run.
	 */
	private const LOCK_OPTION = 'ofbcore_migration_lock';

	/**
	 * Seconds after which a held lock is treated as abandoned.
	 */
	private const LOCK_TIMEOUT = 300;

	/**
	 * Constructor.
	 *
	 * @param ModuleRegistry $modules Module registry.
	 * @param TableRegistry  $tables  Table registry.
	 * @param Logger         $logger  Logger.
	 */
	public function __construct(
		private readonly ModuleRegistry $modules,
		private readonly TableRegistry $tables,
		private readonly Logger $logger
	) {
	}

	/**
	 * The schema version currently applied to this site.
	 *
	 * @return int
	 */
	public function current_version(): int {
		return (int) get_option( self::VERSION_OPTION, 0 );
	}

	/**
	 * The schema version this build of the plugin expects.
	 *
	 * @return int
	 */
	public function target_version(): int {
		return (int) OFBCORE_DB_VERSION;
	}

	/**
	 * Whether the database is behind the plugin.
	 *
	 * Deliberately cheap: one autoloaded option read, no module collection, so
	 * it can sit on `plugins_loaded` for every request without cost.
	 *
	 * @return bool
	 */
	public function needs_migration(): bool {
		return $this->current_version() < $this->target_version();
	}

	/**
	 * Run any outstanding migrations.
	 *
	 * @return void
	 */
	public function run(): void {
		if ( ! $this->needs_migration() || ! $this->acquire_lock() ) {
			return;
		}

		$from = $this->current_version();
		$to   = $this->target_version();

		/**
		 * Fires before outstanding migrations run.
		 *
		 * @since 0.1.0
		 *
		 * @param int $from Currently applied version.
		 * @param int $to   Target version.
		 */
		do_action( 'ofbcore_before_migrate', $from, $to );

		try {
			foreach ( $this->pending( $from, $to ) as $migration_class ) {
				$this->apply( $migration_class );
			}

			update_option( self::VERSION_OPTION, $to, true );

			$this->logger->info(
				'Schema migrated.',
				array(
					'from' => $from,
					'to'   => $to,
				)
			);
		} catch ( Throwable $error ) {
			$this->logger->critical(
				'Migration failed; schema left at the last successfully applied version.',
				array(
					'from'    => $from,
					'stopped' => $this->current_version(),
					'error'   => $error->getMessage(),
				)
			);
		} finally {
			$this->release_lock();
		}

		/**
		 * Fires after the migration pass completes, successfully or not.
		 *
		 * @since 0.1.0
		 *
		 * @param int $from Version before the pass.
		 * @param int $to   Version reached.
		 */
		do_action( 'ofbcore_after_migrate', $from, $this->current_version() );
	}

	/**
	 * Apply one migration and advance the stored version.
	 *
	 * The version is written immediately after each migration, so an
	 * interrupted upgrade resumes at the right place rather than replaying
	 * changes that already landed.
	 *
	 * @param class-string<Migration> $migration_class Migration class name.
	 * @return void
	 */
	private function apply( string $migration_class ): void {
		$migration = new $migration_class( $this->tables );

		$migration->up();

		update_option( self::VERSION_OPTION, $migration_class::version(), true );

		$this->logger->info(
			'Migration applied.',
			array(
				'version'   => $migration_class::version(),
				'migration' => $migration_class::describe(),
			)
		);
	}

	/**
	 * Migration classes that apply between two versions, in order.
	 *
	 * @param int $from Exclusive lower bound.
	 * @param int $to   Inclusive upper bound.
	 * @return array<int, class-string<Migration>>
	 */
	private function pending( int $from, int $to ): array {
		$pending = array();

		foreach ( $this->all() as $migration_class ) {
			$version = $migration_class::version();

			if ( $version <= $from || $version > $to ) {
				continue;
			}

			if ( isset( $pending[ $version ] ) ) {
				$this->logger->error(
					'Duplicate migration version; the later declaration was ignored.',
					array(
						'version' => $version,
						'kept'    => $pending[ $version ],
						'ignored' => $migration_class,
					)
				);

				continue;
			}

			$pending[ $version ] = $migration_class;
		}

		ksort( $pending );

		return $pending;
	}

	/**
	 * Every migration class declared by any registered module.
	 *
	 * @return array<int, class-string<Migration>>
	 */
	private function all(): array {
		$this->modules->collect();

		$migrations = array();

		foreach ( $this->modules->all() as $module ) {
			if ( $module instanceof ProvidesMigrations ) {
				$migrations = array_merge( $migrations, $module->migrations() );
			}
		}

		/**
		 * Filters the full set of migration classes.
		 *
		 * @since 0.1.0
		 *
		 * @param array<int, class-string<Migration>> $migrations Migration class names.
		 */
		$migrations = (array) apply_filters( 'ofbcore_migrations', $migrations );

		return array_values(
			array_filter(
				$migrations,
				static fn( $class_name ): bool => is_string( $class_name ) && class_exists( $class_name ) && is_subclass_of( $class_name, Migration::class )
			)
		);
	}

	/**
	 * Take the migration lock.
	 *
	 * `add_option` is an INSERT, so two concurrent requests cannot both win.
	 *
	 * @return bool Whether the lock was acquired.
	 */
	private function acquire_lock(): bool {
		if ( add_option( self::LOCK_OPTION, time(), '', false ) ) {
			return true;
		}

		$held_since = (int) get_option( self::LOCK_OPTION, 0 );

		if ( $held_since > 0 && ( time() - $held_since ) < self::LOCK_TIMEOUT ) {
			return false;
		}

		$this->logger->warning( 'Abandoned migration lock reclaimed.', array( 'held_since' => $held_since ) );

		update_option( self::LOCK_OPTION, time(), false );

		return true;
	}

	/**
	 * Release the migration lock.
	 *
	 * @return void
	 */
	private function release_lock(): void {
		delete_option( self::LOCK_OPTION );
	}
}
