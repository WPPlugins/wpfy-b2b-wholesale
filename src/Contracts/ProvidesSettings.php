<?php
/**
 * Settings provider contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Contracts;

use OFB\Core\Settings\Section;

defined( 'ABSPATH' ) || exit;

/**
 * A module that contributes fields to the Settings screen.
 *
 * The module declares sections and fields; core renders, sanitises and stores
 * them under the module's own key inside the single `ofbcore_settings` option.
 * A module never registers its own settings page, and core never needs editing
 * to accommodate a new module's settings.
 *
 * This interface is for admin-UI data only: values a shop owner can safely
 * change. Structural decisions (price resolution order, quote status
 * transitions, which company roles exist) are filters in code, not settings.
 */
interface ProvidesSettings {

	/**
	 * Sections of fields this module contributes.
	 *
	 * Values are stored at `ofbcore_settings[ <module id> ][ <field id> ]`.
	 *
	 * @return Section[]
	 */
	public function settings_sections(): array;
}
