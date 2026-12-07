<?php
/**
 * Company permission matrix.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies;

use OFB\Core\Settings\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Which company roles hold which company permissions.
 *
 * The grid a shop owner edits on the Companies settings tab. Every permission
 * check in the plugin reads this at runtime rather than comparing a role name,
 * which is what lets an owner decide their own Buyers may not request quotes —
 * without a line of code changing anywhere.
 *
 * Stored under `ofbcore_settings['companies']['permissions']` as
 * `role => permission => bool`, merged over the defaults so that a role or a
 * permission added later by a filter arrives with a sensible starting value
 * instead of silently denying everything.
 */
final class PermissionMatrix {

	/**
	 * Settings key this grid is stored under, within the companies group.
	 */
	public const SETTING_KEY = 'permissions';

	/**
	 * Memoised resolved grid.
	 *
	 * @var array<string, array<string, bool>>|null
	 */
	private ?array $matrix = null;

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings store.
	 */
	public function __construct( private readonly Settings $settings ) {
	}

	/**
	 * The resolved grid.
	 *
	 * @return array<string, array<string, bool>> Role slug => permission slug => granted.
	 */
	public function all(): array {
		if ( null !== $this->matrix ) {
			return $this->matrix;
		}

		$stored   = $this->settings->get( CompaniesModule::ID . '.' . self::SETTING_KEY, array() );
		$stored   = is_array( $stored ) ? $stored : array();
		$defaults = CompanyPermissions::defaults();
		$matrix   = array();

		foreach ( CompanyRoles::slugs() as $role ) {
			foreach ( CompanyPermissions::slugs() as $permission ) {
				if ( CompanyPermissions::is_locked( $role, $permission ) ) {
					$matrix[ $role ][ $permission ] = true;

					continue;
				}

				$matrix[ $role ][ $permission ] = isset( $stored[ $role ][ $permission ] )
					? (bool) $stored[ $role ][ $permission ]
					: (bool) ( $defaults[ $role ][ $permission ] ?? false );
			}
		}

		/**
		 * Filters the whole resolved permission grid.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, array<string, bool>> $matrix Role slug => permission slug => granted.
		 */
		$this->matrix = (array) apply_filters( 'ofbcore_company_permission_matrix', $matrix );

		return $this->matrix;
	}

	/**
	 * Whether a role holds a permission.
	 *
	 * @param string $role       Role slug.
	 * @param string $permission Permission slug.
	 * @return bool
	 */
	public function allows( string $role, string $permission ): bool {
		$matrix = $this->all();
		$allows = (bool) ( $matrix[ $role ][ $permission ] ?? false );

		/**
		 * Filters a single permission decision.
		 *
		 * @since 0.2.0
		 *
		 * @param bool   $allows     Whether the role holds the permission.
		 * @param string $role       Role slug.
		 * @param string $permission Permission slug.
		 */
		return (bool) apply_filters( 'ofbcore_company_role_allows', $allows, $role, $permission );
	}

	/**
	 * The permissions one role holds.
	 *
	 * @param string $role Role slug.
	 * @return string[]
	 */
	public function permissions_for( string $role ): array {
		return array_keys( array_filter( $this->all()[ $role ] ?? array() ) );
	}

	/**
	 * Drop the memoised grid, so the next read reflects a fresh save.
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->matrix = null;
	}

	/**
	 * Sanitise a submitted grid.
	 *
	 * Only known roles and known permissions survive, so a crafted payload
	 * cannot invent a role that some later check might match against. Locked
	 * cells are forced on regardless of what was submitted.
	 *
	 * @param mixed $value Raw submitted grid.
	 * @return array<string, array<string, bool>>
	 */
	public static function sanitize_grid( mixed $value ): array {
		$value = is_array( $value ) ? $value : array();
		$clean = array();

		foreach ( CompanyRoles::slugs() as $role ) {
			foreach ( CompanyPermissions::slugs() as $permission ) {
				$clean[ $role ][ $permission ] = CompanyPermissions::is_locked( $role, $permission )
					? true
					: ! empty( $value[ $role ][ $permission ] );
			}
		}

		return $clean;
	}
}
