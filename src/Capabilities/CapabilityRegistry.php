<?php
/**
 * Capability registry.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Capabilities;

use OFB\Core\Contracts\ProvidesCapabilities;
use OFB\Core\Modules\ModuleRegistry;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Maps plugin capabilities onto WordPress roles.
 *
 * Every permission check in OFB Core is `current_user_can( 'ofbcore_…' )`.
 * Nothing anywhere compares a role name, because role names are the one thing a
 * site owner is guaranteed to have changed.
 *
 * Grants are recorded in an option so they can be revoked precisely. Only
 * capabilities this plugin actually granted are ever removed, which means a
 * capability an administrator added by hand, or through a membership plugin,
 * survives a module being switched off.
 */
final class CapabilityRegistry {

	/**
	 * Capability required to reach the OFB Core admin screens.
	 */
	public const MANAGE_SETTINGS = 'ofbcore_manage_settings';

	/**
	 * Option recording what this plugin granted, and to which roles.
	 */
	private const GRANTED_OPTION = 'ofbcore_granted_capabilities';

	/**
	 * Constructor.
	 *
	 * @param ModuleRegistry $modules Module registry.
	 * @param RoleRegistry   $roles   Role registry.
	 * @param Logger         $logger  Logger.
	 */
	public function __construct(
		private readonly ModuleRegistry $modules,
		private readonly RoleRegistry $roles,
		private readonly Logger $logger
	) {
	}

	/**
	 * Core's own capabilities and their default roles.
	 *
	 * @return array<string, string[]>
	 */
	private function core_capabilities(): array {
		return array(
			self::MANAGE_SETTINGS => array( 'administrator' ),
		);
	}

	/**
	 * Every capability that should currently be granted.
	 *
	 * @return array<string, string[]> Capability slug => role slugs.
	 */
	public function all(): array {
		$capabilities = $this->core_capabilities();

		foreach ( $this->modules->active_implementing( ProvidesCapabilities::class ) as $module ) {
			if ( ! $module instanceof ProvidesCapabilities ) {
				continue;
			}

			foreach ( $module->capabilities() as $capability => $roles ) {
				$capability = $this->normalise( $capability );

				if ( '' === $capability ) {
					continue;
				}

				$existing                    = $capabilities[ $capability ] ?? array();
				$capabilities[ $capability ] = array_values( array_unique( array_merge( $existing, (array) $roles ) ) );
			}
		}

		/**
		 * Filters the capability-to-role map before it is applied.
		 *
		 * This is the hook a client project uses to hand a capability to a role
		 * that OFB Core does not know about, or to withhold one it ships with.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, string[]> $capabilities Capability slug => role slugs.
		 */
		$capabilities = (array) apply_filters( 'ofbcore_capabilities', $capabilities );

		return array_filter(
			$capabilities,
			static fn( $roles ): bool => is_array( $roles ) && array() !== $roles
		);
	}

	/**
	 * Reconcile the roles in the database with the current capability map.
	 *
	 * Called at activation and whenever the set of enabled modules changes, so
	 * that switching a module on immediately grants the capabilities it needs.
	 *
	 * @return void
	 */
	public function apply(): void {
		// A module may declare both a role and capabilities for it, so the role
		// has to exist before anything is mapped onto it.
		$this->roles->apply();

		$roles   = wp_roles();
		$desired = $this->all();
		$granted = $this->granted();

		/**
		 * Fires before capabilities are reconciled onto roles.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, string[]> $desired Capability map about to be applied.
		 * @param array<string, string[]> $granted Capability map previously applied.
		 */
		do_action( 'ofbcore_before_capabilities_apply', $desired, $granted );

		// Revoke only what this plugin previously granted and no longer wants.
		foreach ( $granted as $capability => $role_slugs ) {
			foreach ( (array) $role_slugs as $role_slug ) {
				if ( in_array( $role_slug, $desired[ $capability ] ?? array(), true ) ) {
					continue;
				}

				$role = $roles->get_role( $role_slug );

				if ( $role ) {
					$role->remove_cap( $capability );
				}
			}
		}

		foreach ( $desired as $capability => $role_slugs ) {
			foreach ( $role_slugs as $role_slug ) {
				$role = $roles->get_role( $role_slug );

				if ( ! $role ) {
					$this->logger->warning(
						'Capability not granted: role does not exist on this site.',
						array(
							'capability' => $capability,
							'role'       => $role_slug,
						)
					);

					continue;
				}

				$role->add_cap( $capability );
			}
		}

		update_option( self::GRANTED_OPTION, $desired, false );

		/**
		 * Fires after capabilities have been reconciled onto roles.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, string[]> $desired Capability map that was applied.
		 */
		do_action( 'ofbcore_after_capabilities_apply', $desired );
	}

	/**
	 * Remove every capability this plugin granted.
	 *
	 * Used on uninstall. Capabilities are not site data — a removed plugin's
	 * capabilities do nothing but clutter every role — so this runs regardless
	 * of the "remove data on uninstall" setting.
	 *
	 * @return void
	 */
	public function revoke_all(): void {
		$roles = wp_roles();

		foreach ( $this->granted() as $capability => $role_slugs ) {
			foreach ( (array) $role_slugs as $role_slug ) {
				$role = $roles->get_role( $role_slug );

				if ( $role ) {
					$role->remove_cap( $capability );
				}
			}
		}

		delete_option( self::GRANTED_OPTION );
	}

	/**
	 * The capability map this plugin last applied.
	 *
	 * @return array<string, string[]>
	 */
	public function granted(): array {
		$granted = get_option( self::GRANTED_OPTION, array() );

		return is_array( $granted ) ? $granted : array();
	}

	/**
	 * Strip anything that could not legally be a capability slug.
	 *
	 * @param mixed $capability Candidate slug.
	 * @return string
	 */
	private function normalise( mixed $capability ): string {
		return (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $capability ) );
	}
}
