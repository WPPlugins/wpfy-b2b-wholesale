<?php
/**
 * Migration provider contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A module that owns database tables.
 *
 * Migrations are forward-only and numbered globally across the whole plugin,
 * not per module, so that the single `ofbcore_db_version` option is enough to
 * know exactly what has been applied.
 */
interface ProvidesMigrations {

	/**
	 * Fully qualified class names of migrations this module owns.
	 *
	 * Each must implement {@see Migration}. Order in the array is irrelevant;
	 * the runner sorts by declared version.
	 *
	 * @return class-string<Migration>[]
	 */
	public function migrations(): array;
}
