<?php
/**
 * Capability provider contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A module that introduces WordPress capabilities.
 *
 * Capabilities are mapped onto roles once, at activation and whenever the set
 * of enabled modules changes. Nothing in the codebase ever compares a role
 * name; every check is `current_user_can( 'ofbcore_…' )`.
 */
interface ProvidesCapabilities {

	/**
	 * Capabilities this module declares, mapped to the WordPress roles that
	 * receive them by default.
	 *
	 * Example:
	 *
	 *     return array(
	 *         'ofbcore_manage_companies' => array( 'administrator', 'shop_manager' ),
	 *         'ofbcore_view_companies'   => array( 'administrator', 'shop_manager' ),
	 *     );
	 *
	 * @return array<string, string[]> Capability slug => role slugs.
	 */
	public function capabilities(): array;
}
