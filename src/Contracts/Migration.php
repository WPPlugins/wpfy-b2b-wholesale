<?php
/**
 * Migration contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * One forward-only schema change.
 *
 * Migrations are never edited after release and never reversed. A mistake in a
 * shipped migration is corrected by a new migration with a higher version.
 */
interface Migration {

	/**
	 * Version this migration brings the schema to.
	 *
	 * Unique across the whole plugin and monotonically increasing. Must match
	 * the numeric prefix of the class name, e.g. `Migration_0001_Companies`
	 * returns 1.
	 *
	 * @return int
	 */
	public static function version(): int;

	/**
	 * Short description, written to the log when the migration runs.
	 *
	 * @return string
	 */
	public static function describe(): string;

	/**
	 * Apply the schema change.
	 *
	 * Must be idempotent where possible: a site can be interrupted mid-upgrade
	 * and re-enter the runner.
	 *
	 * @return void
	 */
	public function up(): void;
}
