<?php
/**
 * Table registry.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Database;

defined( 'ABSPATH' ) || exit;

/**
 * The authoritative list of tables OFB Core owns.
 *
 * Migrations record every table they create here. The uninstall routine reads
 * the list back without loading a single module class, which is what lets a
 * deleted plugin clean up after itself even though its code is already gone.
 */
final class TableRegistry {

	/**
	 * Option holding the recorded table suffixes.
	 */
	public const OPTION = 'ofbcore_tables';

	/**
	 * Prefix applied to every table this plugin owns, after `$wpdb->prefix`.
	 */
	public const TABLE_PREFIX = 'ofbcore_';

	/**
	 * Full, prefixed table name for a suffix.
	 *
	 * Table names are built from `$wpdb->prefix` and a hardcoded suffix only.
	 * No caller-supplied value ever reaches a table name.
	 *
	 * @param string $suffix Unprefixed name, e.g. `companies`.
	 * @return string
	 */
	public function name( string $suffix ): string {
		global $wpdb;

		return $wpdb->prefix . self::TABLE_PREFIX . $this->normalise( $suffix );
	}

	/**
	 * Record that a table exists.
	 *
	 * @param string $suffix Unprefixed name.
	 * @return void
	 */
	public function remember( string $suffix ): void {
		$suffix = $this->normalise( $suffix );
		$known  = $this->all();

		if ( '' === $suffix || in_array( $suffix, $known, true ) ) {
			return;
		}

		$known[] = $suffix;

		update_option( self::OPTION, $known, false );
	}

	/**
	 * Every recorded table suffix.
	 *
	 * @return string[]
	 */
	public function all(): array {
		$known = get_option( self::OPTION, array() );

		return is_array( $known ) ? array_values( array_filter( array_map( array( $this, 'normalise' ), $known ) ) ) : array();
	}

	/**
	 * Every recorded table as a full, prefixed name.
	 *
	 * @return string[]
	 */
	public function full_names(): array {
		return array_map( array( $this, 'name' ), $this->all() );
	}

	/**
	 * Whether a recorded table actually exists in the database.
	 *
	 * @param string $suffix Unprefixed name.
	 * @return bool
	 */
	public function exists( string $suffix ): bool {
		global $wpdb;

		$table = $this->name( $suffix );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Schema check, cannot be cached meaningfully.
		return $table === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) );
	}

	/**
	 * Strip anything that could not legally be part of a table name.
	 *
	 * @param mixed $suffix Candidate suffix.
	 * @return string
	 */
	private function normalise( mixed $suffix ): string {
		return (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $suffix ) );
	}
}
