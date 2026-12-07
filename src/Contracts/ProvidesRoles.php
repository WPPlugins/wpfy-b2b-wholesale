<?php
/**
 * Role provider contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A module that needs a WordPress role of its own to exist.
 *
 * The counterpart to {@see ProvidesCapabilities}: that one hands capabilities
 * to roles a site already has, this one creates a role the site does not have
 * yet. Roles are created before capabilities are mapped, so a module can
 * declare both and have the second land on the first.
 *
 * Creating a role is a heavier thing than granting a capability — users end up
 * holding it, and removing it strands them — so a role is only ever removed on
 * a full uninstall, and only after its holders have been moved somewhere safe.
 */
interface ProvidesRoles {

	/**
	 * Roles this module needs.
	 *
	 * Each entry accepts:
	 *   - `label`        string  Translated display name. Required.
	 *   - `clone`        string  Role slug to copy capabilities from, e.g.
	 *                            `customer`. Optional.
	 *   - `capabilities` array   Capability => bool, applied over the clone.
	 *   - `fallback`     string  Role that holders are moved to if this one is
	 *                            ever removed. Defaults to `customer`.
	 *
	 * Example:
	 *
	 *     return array(
	 *         'ofbcore_pending_customer' => array(
	 *             'label'        => __( 'Customer (pending approval)', 'wpfy-b2b-wholesale' ),
	 *             'clone'        => 'customer',
	 *             'capabilities' => array( 'ofbcore_place_orders' => false ),
	 *         ),
	 *     );
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function roles(): array;
}
