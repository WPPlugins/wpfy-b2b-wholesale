<?php
/**
 * Company permission registry.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies;

defined( 'ABSPATH' ) || exit;

/**
 * The things a member can be allowed to do inside their company.
 *
 * These are the columns of the permission grid on the Companies settings tab.
 * Which roles hold which of them is admin-configurable; the list of them is
 * not, because a permission nothing in the code checks is a checkbox that
 * silently does nothing.
 *
 * A module in a later phase adds its own permission through the
 * `ofbcore_company_permissions` filter and it appears in the grid.
 */
final class CompanyPermissions {

	public const PLACE_ORDER    = 'place_order';
	public const REQUEST_QUOTE  = 'request_quote';
	public const APPROVE_ORDERS = 'approve_orders';
	public const VIEW_ORDERS    = 'view_orders';
	public const VIEW_INVOICES  = 'view_invoices';
	public const MANAGE_USERS   = 'manage_users';
	public const MANAGE_COMPANY = 'manage_company';

	/**
	 * Memoised permission list.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $permissions = null;

	/**
	 * Every company permission.
	 *
	 * @return array<string, string> Permission slug => translated label.
	 */
	public static function all(): array {
		if ( null !== self::$permissions ) {
			return self::$permissions;
		}

		$permissions = array(
			self::PLACE_ORDER    => __( 'Place orders', 'wpfy-b2b-wholesale' ),
			self::REQUEST_QUOTE  => __( 'Request quotes', 'wpfy-b2b-wholesale' ),
			self::APPROVE_ORDERS => __( 'Approve orders', 'wpfy-b2b-wholesale' ),
			self::VIEW_ORDERS    => __( 'View company orders', 'wpfy-b2b-wholesale' ),
			self::VIEW_INVOICES  => __( 'View invoices', 'wpfy-b2b-wholesale' ),
			self::MANAGE_USERS   => __( 'Manage company users', 'wpfy-b2b-wholesale' ),
			self::MANAGE_COMPANY => __( 'Edit company details', 'wpfy-b2b-wholesale' ),
		);

		/**
		 * Filters the permissions a company role can hold.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, string> $permissions Permission slug => label.
		 */
		self::$permissions = (array) apply_filters( 'ofbcore_company_permissions', $permissions );

		return self::$permissions;
	}

	/**
	 * Drop the memoised list.
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$permissions = null;
	}

	/**
	 * Permission slugs only.
	 *
	 * @return string[]
	 */
	public static function slugs(): array {
		return array_keys( self::all() );
	}

	/**
	 * Whether a permission exists.
	 *
	 * @param string $permission Permission slug.
	 * @return bool
	 */
	public static function exists( string $permission ): bool {
		return array_key_exists( $permission, self::all() );
	}

	/**
	 * Translated label for a permission.
	 *
	 * @param string $permission Permission slug.
	 * @return string
	 */
	public static function label( string $permission ): string {
		return self::all()[ $permission ] ?? $permission;
	}

	/**
	 * Cells of the grid that cannot be unticked.
	 *
	 * An Owner who cannot manage their own company or its people leaves the
	 * account area with no way back in, and the only remedy is a developer or a
	 * shop administrator. Everything else in the grid is freely configurable —
	 * this is the one place where letting the setting through would produce an
	 * unrecoverable state rather than an inconvenient one.
	 *
	 * @return array<string, string[]> Role slug => permission slugs that stay on.
	 */
	public static function locked(): array {
		/**
		 * Filters the permission cells that cannot be turned off.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, string[]> $locked Role slug => permission slugs.
		 */
		return (array) apply_filters(
			'ofbcore_locked_company_permissions',
			array(
				CompanyRoles::OWNER => array( self::MANAGE_COMPANY, self::MANAGE_USERS ),
			)
		);
	}

	/**
	 * Whether a given cell of the grid is locked on.
	 *
	 * @param string $role       Role slug.
	 * @param string $permission Permission slug.
	 * @return bool
	 */
	public static function is_locked( string $role, string $permission ): bool {
		return in_array( $permission, self::locked()[ $role ] ?? array(), true );
	}

	/**
	 * The grid as it ships, before a site changes anything.
	 *
	 * @return array<string, array<string, bool>> Role slug => permission slug => granted.
	 */
	public static function defaults(): array {
		$grants = array(
			CompanyRoles::OWNER    => array( self::PLACE_ORDER, self::REQUEST_QUOTE, self::APPROVE_ORDERS, self::VIEW_ORDERS, self::VIEW_INVOICES, self::MANAGE_USERS, self::MANAGE_COMPANY ),
			CompanyRoles::BUYER    => array( self::PLACE_ORDER, self::REQUEST_QUOTE, self::VIEW_ORDERS, self::VIEW_INVOICES ),
			CompanyRoles::APPROVER => array( self::PLACE_ORDER, self::REQUEST_QUOTE, self::APPROVE_ORDERS, self::VIEW_ORDERS, self::VIEW_INVOICES ),
			CompanyRoles::VIEWER   => array( self::VIEW_ORDERS, self::VIEW_INVOICES ),
		);

		$defaults = array();

		foreach ( CompanyRoles::slugs() as $role ) {
			foreach ( self::slugs() as $permission ) {
				$defaults[ $role ][ $permission ] = in_array( $permission, $grants[ $role ] ?? array(), true );
			}
		}

		/**
		 * Filters the default permission grid.
		 *
		 * A client project registering a new role through
		 * `ofbcore_company_roles` grants it its starting permissions here.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, array<string, bool>> $defaults Role slug => permission slug => granted.
		 */
		return (array) apply_filters( 'ofbcore_default_company_permissions', $defaults );
	}
}
