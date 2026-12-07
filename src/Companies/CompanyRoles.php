<?php
/**
 * Company role registry.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies;

defined( 'ABSPATH' ) || exit;

/**
 * The roles a person can hold *within a company*.
 *
 * Not to be confused with WordPress roles. A user is an ordinary WordPress
 * Customer as far as WordPress is concerned; this is their standing inside the
 * company they buy for.
 *
 * Four roles ship by default. Adding a wholly new one — a Warehouse Manager
 * some future project needs — is deliberately not admin UI: doing it safely
 * means deciding its capabilities, migrating existing users onto it and
 * handling its removal while people still hold it, which is a materially bigger
 * feature than a text field. It is available to a developer through the
 * `ofbcore_company_roles` filter instead, so a future project registers one in
 * a few lines without touching this module.
 *
 * What each role is *allowed to do* is a different question, and that one is
 * admin-configurable. See {@see PermissionMatrix}.
 */
final class CompanyRoles {

	public const OWNER    = 'owner';
	public const BUYER    = 'buyer';
	public const APPROVER = 'approver';
	public const VIEWER   = 'viewer';

	/**
	 * Memoised role list.
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private static ?array $roles = null;

	/**
	 * Every company role.
	 *
	 * @return array<string, array<string, string>> Role slug => array with `label` and `description`.
	 */
	public static function all(): array {
		if ( null !== self::$roles ) {
			return self::$roles;
		}

		$roles = array(
			self::OWNER    => array(
				'label'       => __( 'Owner', 'wpfy-b2b-wholesale' ),
				'description' => __( 'Full control of the company record and its people. Never capped by a spending limit.', 'wpfy-b2b-wholesale' ),
			),
			self::BUYER    => array(
				'label'       => __( 'Buyer', 'wpfy-b2b-wholesale' ),
				'description' => __( 'Places orders and requests quotes, within their spending limit if one is set.', 'wpfy-b2b-wholesale' ),
			),
			self::APPROVER => array(
				'label'       => __( 'Approver', 'wpfy-b2b-wholesale' ),
				'description' => __( 'Signs off a buyer’s order or quote before it is placed.', 'wpfy-b2b-wholesale' ),
			),
			self::VIEWER   => array(
				'label'       => __( 'Viewer', 'wpfy-b2b-wholesale' ),
				'description' => __( 'Read-only. For finance or accounts staff who need visibility without purchasing rights.', 'wpfy-b2b-wholesale' ),
			),
		);

		/**
		 * Filters the roles available within a company.
		 *
		 * Registering a role here is all a client project needs to do; it will
		 * appear in the admin, in the permission matrix and in every role
		 * selector automatically.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, array<string, string>> $roles Role slug => label and description.
		 */
		$filtered = (array) apply_filters( 'ofbcore_company_roles', $roles );

		self::$roles = array_filter(
			$filtered,
			static fn( $role ): bool => is_array( $role ) && isset( $role['label'] )
		);

		return self::$roles;
	}

	/**
	 * Drop the memoised list. Used by tests and after a filter changes late.
	 *
	 * @return void
	 */
	public static function flush(): void {
		self::$roles = null;
	}

	/**
	 * Role slugs only.
	 *
	 * @return string[]
	 */
	public static function slugs(): array {
		return array_keys( self::all() );
	}

	/**
	 * Role slug => label, for a select control.
	 *
	 * @return array<string, string>
	 */
	public static function choices(): array {
		return array_map(
			static fn( array $role ): string => (string) $role['label'],
			self::all()
		);
	}

	/**
	 * Whether a role exists.
	 *
	 * @param string $role Role slug.
	 * @return bool
	 */
	public static function exists( string $role ): bool {
		return array_key_exists( $role, self::all() );
	}

	/**
	 * Translated label for a role, falling back to the raw slug.
	 *
	 * @param string $role Role slug.
	 * @return string
	 */
	public static function label( string $role ): string {
		$roles = self::all();

		return isset( $roles[ $role ] ) ? (string) $roles[ $role ]['label'] : $role;
	}

	/**
	 * Description for a role.
	 *
	 * @param string $role Role slug.
	 * @return string
	 */
	public static function description( string $role ): string {
		$roles = self::all();

		return isset( $roles[ $role ] ) ? (string) ( $roles[ $role ]['description'] ?? '' ) : '';
	}

	/**
	 * The role a new member gets when none is chosen.
	 *
	 * @return string
	 */
	public static function default_role(): string {
		$default = self::exists( self::BUYER ) ? self::BUYER : (string) ( self::slugs()[0] ?? self::BUYER );

		/**
		 * Filters the default role for a new company member.
		 *
		 * @since 0.2.0
		 *
		 * @param string $default Role slug.
		 */
		return (string) apply_filters( 'ofbcore_default_company_role', $default );
	}

	/**
	 * Coerce an arbitrary value to a valid role slug.
	 *
	 * @param mixed $role Candidate role.
	 * @return string
	 */
	public static function sanitize( mixed $role ): string {
		$role = sanitize_key( (string) $role );

		return self::exists( $role ) ? $role : self::default_role();
	}
}
