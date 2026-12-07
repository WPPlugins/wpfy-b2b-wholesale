<?php
/**
 * Role registry.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Capabilities;

use OFB\Core\Contracts\ProvidesRoles;
use OFB\Core\Modules\ModuleRegistry;
use OFB\Core\Support\Logger;
use WP_User_Query;

defined( 'ABSPATH' ) || exit;

/**
 * Creates the WordPress roles that modules declare.
 *
 * Roles are created, never silently destroyed. A role is a thing users end up
 * holding, and deleting one leaves those accounts with no role at all — locked
 * out of their own account area with no obvious cause. So a role this plugin
 * created is removed only on a full uninstall, and only after everyone holding
 * it has been moved to a fallback.
 *
 * Capabilities on an existing role are topped up but never pruned: a site that
 * has deliberately granted something extra to a role keeps it.
 */
final class RoleRegistry {

	/**
	 * Option recording the roles this plugin created.
	 */
	private const CREATED_OPTION = 'ofbcore_created_roles';

	/**
	 * Role that holders are moved to when nothing else is specified.
	 */
	private const DEFAULT_FALLBACK = 'customer';

	/**
	 * Constructor.
	 *
	 * @param ModuleRegistry $modules Module registry.
	 * @param Logger         $logger  Logger.
	 */
	public function __construct(
		private readonly ModuleRegistry $modules,
		private readonly Logger $logger
	) {
	}

	/**
	 * Every role the active modules declare.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function all(): array {
		$roles = array();

		foreach ( $this->modules->active_implementing( ProvidesRoles::class ) as $module ) {
			if ( ! $module instanceof ProvidesRoles ) {
				continue;
			}

			foreach ( $module->roles() as $slug => $definition ) {
				$slug = $this->normalise( $slug );

				if ( '' === $slug || ! is_array( $definition ) || empty( $definition['label'] ) ) {
					continue;
				}

				$roles[ $slug ] = $definition;
			}
		}

		/**
		 * Filters the WordPress roles OFB Core creates.
		 *
		 * @since 0.3.0
		 *
		 * @param array<string, array<string, mixed>> $roles Role slug => definition.
		 */
		return (array) apply_filters( 'ofbcore_roles', $roles );
	}

	/**
	 * Create any declared role that does not exist yet, and top up the
	 * capabilities of ones that do.
	 *
	 * @return void
	 */
	public function apply(): void {
		$declared = $this->all();

		if ( array() === $declared ) {
			return;
		}

		$created = $this->created();

		foreach ( $declared as $slug => $definition ) {
			$capabilities = $this->capabilities_for( $definition );
			$role         = get_role( $slug );

			if ( null === $role ) {
				add_role( $slug, (string) $definition['label'], $capabilities );

				if ( ! in_array( $slug, $created, true ) ) {
					$created[] = $slug;
				}

				$this->logger->info( 'Role created.', array( 'role' => $slug ) );

				continue;
			}

			// Add what is missing; never take away, in case the site has
			// deliberately granted this role something of its own.
			foreach ( $capabilities as $capability => $granted ) {
				if ( ! isset( $role->capabilities[ $capability ] ) ) {
					$role->add_cap( $capability, (bool) $granted );
				}
			}
		}

		update_option( self::CREATED_OPTION, $created, false );
	}

	/**
	 * Remove the roles this plugin created.
	 *
	 * Everyone holding one is moved to its fallback first, so no account is
	 * left without a role.
	 *
	 * @return void
	 */
	public function remove_all(): void {
		$created  = $this->created();
		$declared = $this->all();

		foreach ( $created as $slug ) {
			$fallback = (string) ( $declared[ $slug ]['fallback'] ?? self::DEFAULT_FALLBACK );

			$this->reassign( $slug, $fallback );

			remove_role( $slug );

			$this->logger->info(
				'Role removed.',
				array(
					'role'     => $slug,
					'fallback' => $fallback,
				)
			);
		}

		delete_option( self::CREATED_OPTION );
	}

	/**
	 * Move every holder of a role onto another one.
	 *
	 * @param string $from Role being removed.
	 * @param string $to   Role to move holders to.
	 * @return void
	 */
	private function reassign( string $from, string $to ): void {
		if ( null === get_role( $to ) ) {
			$to = self::DEFAULT_FALLBACK;
		}

		$query = new WP_User_Query(
			array(
				'role'   => $from,
				'fields' => 'ID',
				'number' => -1,
			)
		);

		foreach ( (array) $query->get_results() as $user_id ) {
			$user = get_userdata( (int) $user_id );

			if ( ! $user ) {
				continue;
			}

			$user->remove_role( $from );

			// Only give them the fallback if removing this role left them with
			// nothing; a user with other roles keeps what they have.
			if ( array() === $user->roles && null !== get_role( $to ) ) {
				$user->add_role( $to );
			}
		}
	}

	/**
	 * The capabilities a declared role should hold.
	 *
	 * @param array<string, mixed> $definition Role definition.
	 * @return array<string, bool>
	 */
	private function capabilities_for( array $definition ): array {
		$capabilities = array();

		if ( ! empty( $definition['clone'] ) ) {
			$source = get_role( (string) $definition['clone'] );

			if ( null !== $source ) {
				$capabilities = array_map( 'boolval', (array) $source->capabilities );
			}
		}

		foreach ( (array) ( $definition['capabilities'] ?? array() ) as $capability => $granted ) {
			$capabilities[ (string) $capability ] = (bool) $granted;
		}

		return $capabilities;
	}

	/**
	 * The roles this plugin has recorded creating.
	 *
	 * @return string[]
	 */
	public function created(): array {
		$created = get_option( self::CREATED_OPTION, array() );

		return is_array( $created ) ? array_values( array_filter( array_map( array( $this, 'normalise' ), $created ) ) ) : array();
	}

	/**
	 * Strip anything that could not legally be a role slug.
	 *
	 * @param mixed $slug Candidate slug.
	 * @return string
	 */
	private function normalise( mixed $slug ): string {
		return (string) preg_replace( '/[^a-z0-9_]/', '', strtolower( (string) $slug ) );
	}
}
