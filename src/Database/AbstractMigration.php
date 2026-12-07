<?php
/**
 * Migration base class.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Database;

use OFB\Core\Contracts\Migration;
use wpdb;

defined( 'ABSPATH' ) || exit;

/**
 * Shared plumbing for schema changes.
 *
 * Table names are composed here from `$wpdb->prefix` plus a hardcoded suffix,
 * so no caller-supplied string can reach the SQL. Column definitions are
 * literals written by a developer at authoring time and handed to `dbDelta`,
 * which is the only sanctioned way to create a table in WordPress; there is no
 * point at which request data is interpolated into DDL.
 */
abstract class AbstractMigration implements Migration {

	/**
	 * WordPress database handle.
	 *
	 * @var wpdb
	 */
	protected wpdb $wpdb;

	/**
	 * Table registry.
	 *
	 * @var TableRegistry
	 */
	protected TableRegistry $tables;

	/**
	 * Constructor.
	 *
	 * @param TableRegistry $tables Table registry.
	 */
	public function __construct( TableRegistry $tables ) {
		global $wpdb;

		$this->wpdb   = $wpdb;
		$this->tables = $tables;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function describe(): string {
		return static::class;
	}

	/**
	 * Full, prefixed name for one of this plugin's tables.
	 *
	 * @param string $suffix Unprefixed name, e.g. `companies`.
	 * @return string
	 */
	protected function table( string $suffix ): string {
		return $this->tables->name( $suffix );
	}

	/**
	 * Create or update a table and record it for the uninstall routine.
	 *
	 * @param string $suffix      Unprefixed name.
	 * @param string $definition  Column and key definitions, without the
	 *                            enclosing `CREATE TABLE … ( … )`.
	 * @return void
	 */
	protected function create_table( string $suffix, string $definition ): void {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$sql = sprintf(
			"CREATE TABLE %s (\n%s\n) %s;",
			$this->table( $suffix ),
			trim( $definition ),
			$this->wpdb->get_charset_collate()
		);

		dbDelta( $sql );

		$this->tables->remember( $suffix );
	}

	/**
	 * Add a column to an existing table, if it is not already there.
	 *
	 * The column name is checked against `[a-z0-9_]`, the table and column
	 * identifiers are prepared with `%i`, and the definition is restricted to
	 * the SQL type grammar used by this plugin's migrations.
	 *
	 * @param string $suffix     Unprefixed table name.
	 * @param string $column     Column name.
	 * @param string $definition Column definition, e.g. `longtext NULL`.
	 * @throws \InvalidArgumentException When the column definition is outside the supported DDL grammar.
	 * @return void
	 */
	protected function add_column( string $suffix, string $column, string $definition ): void {
		global $wpdb;

		$column = (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( $column ) );

		if ( '' === $column || $this->column_exists( $suffix, $column ) ) {
			return;
		}

		$definition = strtolower( trim( $definition ) );

		// Each supported DDL statement is a fixed literal, so the definition
		// itself never becomes a dynamically assembled SQL fragment.
		switch ( $definition ) {
			case 'longtext null':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed schema migration statement; identifiers are prepared.
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN %i longtext NULL', $this->table( $suffix ), $column ) );
				break;

			case 'tinyint(1) not null default 0':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed schema migration statement; identifiers are prepared.
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN %i tinyint(1) NOT NULL DEFAULT 0', $this->table( $suffix ), $column ) );
				break;

			case 'int(10) unsigned not null default 0':
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed schema migration statement; identifiers are prepared.
				$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i ADD COLUMN %i int(10) unsigned NOT NULL DEFAULT 0', $this->table( $suffix ), $column ) );
				break;

			default:
				throw new \InvalidArgumentException( 'Unsupported SQL column definition in database migration.' );
		}
	}

	/**
	 * Whether a column exists on one of this plugin's tables.
	 *
	 * @param string $suffix Unprefixed table name.
	 * @param string $column Column name.
	 * @return bool
	 */
	protected function column_exists( string $suffix, string $column ): bool {
		global $wpdb;

		$table = $this->table( $suffix );

		// `information_schema` takes the table name as a value, so this check is
		// fully prepared: no identifier is ever interpolated into the SQL.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check; caching would defeat the purpose.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND COLUMN_NAME = %s',
				$table,
				$column
			)
		);

		return null !== $found;
	}

	/**
	 * Whether an index exists on one of this plugin's tables.
	 *
	 * @param string $suffix Unprefixed table name.
	 * @param string $index  Index name.
	 * @return bool
	 */
	protected function index_exists( string $suffix, string $index ): bool {
		global $wpdb;

		$table = $this->table( $suffix );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check; caching would defeat the purpose.
		$found = $wpdb->get_var(
			$wpdb->prepare(
				'SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s AND INDEX_NAME = %s',
				$table,
				$index
			)
		);

		return null !== $found;
	}
}
