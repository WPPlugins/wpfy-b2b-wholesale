<?php
/**
 * Settings schema.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Settings;

use OFB\Core\Contracts\ProvidesSettings;
use OFB\Core\Modules\ModuleRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * Assembles the Settings screen from core's fields plus whatever the active
 * modules declare.
 *
 * This is the reason a later phase's settings never require editing Phase 0's
 * code: a module implements {@see ProvidesSettings}, and its tab appears.
 *
 * Everything expressed here is admin-UI data — values a shop owner can change
 * without breaking anything. Structural decisions (price resolution order,
 * quote status transitions, which company roles exist) are deliberately absent
 * from this screen and live behind filters in code instead.
 */
final class SettingsSchema {

	/**
	 * Memoised tabs.
	 *
	 * @var array<string, Tab>|null
	 */
	private ?array $tabs = null;

	/**
	 * Constructor.
	 *
	 * @param ModuleRegistry $modules Module registry.
	 */
	public function __construct( private readonly ModuleRegistry $modules ) {
	}

	/**
	 * Every tab on the Settings screen, in display order.
	 *
	 * @return array<string, Tab>
	 */
	public function tabs(): array {
		if ( null !== $this->tabs ) {
			return $this->tabs;
		}

		$tabs = array(
			Settings::GROUP_GENERAL => $this->general_tab(),
			Settings::GROUP_MODULES => $this->modules_tab(),
		);

		foreach ( $this->modules->active_implementing( ProvidesSettings::class ) as $module ) {
			if ( ! $module instanceof ProvidesSettings ) {
				continue;
			}

			$sections = $module->settings_sections();

			if ( array() === $sections ) {
				continue;
			}

			$tabs[ $module->id() ] = new Tab(
				$module->id(),
				$module->name(),
				$module->id(),
				$sections
			);
		}

		/**
		 * Filters the Settings screen's tabs.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, Tab> $tabs Tabs keyed by slug.
		 */
		$this->tabs = (array) apply_filters( 'ofbcore_settings_tabs', $tabs );

		return $this->tabs;
	}

	/**
	 * One tab by slug.
	 *
	 * @param string $id Tab slug.
	 * @return Tab|null
	 */
	public function tab( string $id ): ?Tab {
		return $this->tabs()[ $id ] ?? null;
	}

	/**
	 * Declared defaults for every tab, keyed by group.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function defaults(): array {
		$defaults = array();

		foreach ( $this->tabs() as $tab ) {
			$group = $defaults[ $tab->group ] ?? array();

			foreach ( $tab->sections as $section ) {
				$group = array_merge( $group, $section->defaults() );
			}

			$defaults[ $tab->group ] = $group;
		}

		return $defaults;
	}

	/**
	 * Core's own settings tab.
	 *
	 * @return Tab
	 */
	private function general_tab(): Tab {
		return new Tab(
			Settings::GROUP_GENERAL,
			__( 'General', 'wpfy-b2b-wholesale' ),
			Settings::GROUP_GENERAL,
			array(
				new Section(
					'presentation',
					__( 'Presentation', 'wpfy-b2b-wholesale' ),
					__( 'Structural styles are always loaded so features work correctly. Only the presentational layer is optional.', 'wpfy-b2b-wholesale' ),
					array(
						new Field(
							'load_skin_styles',
							Field::TYPE_CHECKBOX,
							__( 'Load wpfy B2B Wholesale’s own styles on the storefront', 'wpfy-b2b-wholesale' ),
							__( 'Turn this off if your theme styles wpfy B2B Wholesale itself.', 'wpfy-b2b-wholesale' ),
							true
						),
					)
				),
				new Section(
					'logging',
					__( 'Logging', 'wpfy-b2b-wholesale' ),
					__( 'Errors are always recorded. Everything below error level is recorded only while debug logging is on.', 'wpfy-b2b-wholesale' ),
					array(
						new Field(
							'debug_logging',
							Field::TYPE_CHECKBOX,
							__( 'Enable debug logging', 'wpfy-b2b-wholesale' ),
							__( 'Writes to a protected directory inside your uploads folder. Leave off in normal operation.', 'wpfy-b2b-wholesale' ),
							false
						),
						new Field(
							'log_retention_days',
							Field::TYPE_NUMBER,
							__( 'Keep logs for', 'wpfy-b2b-wholesale' ),
							__( 'Days. Older log files are deleted automatically once a day.', 'wpfy-b2b-wholesale' ),
							30,
							array(),
							array(
								'min'  => 1,
								'max'  => 365,
								'step' => 1,
							)
						),
					)
				),
				new Section(
					'data',
					__( 'Data', 'wpfy-b2b-wholesale' ),
					__( 'wpfy B2B Wholesale never removes your data when it is deactivated.', 'wpfy-b2b-wholesale' ),
					array(
						new Field(
							'remove_data_on_uninstall',
							Field::TYPE_CHECKBOX,
							__( 'Delete all wpfy B2B Wholesale data when the plugin is deleted', 'wpfy-b2b-wholesale' ),
							__( 'Off by default. When on, deleting the plugin permanently drops its tables and settings. This cannot be undone.', 'wpfy-b2b-wholesale' ),
							false
						),
					)
				),
			)
		);
	}

	/**
	 * The module enable/disable tab.
	 *
	 * @return Tab
	 */
	private function modules_tab(): Tab {
		$fields = array();

		foreach ( $this->modules->all() as $module ) {
			$optional = $module->is_optional();

			$fields[] = new Field(
				$module->id(),
				Field::TYPE_CHECKBOX,
				$module->name(),
				$optional
					? $module->description()
					: trim( $module->description() . ' ' . __( '(Required — this module cannot be switched off.)', 'wpfy-b2b-wholesale' ) ),
				true,
				array(),
				$optional ? array() : array( 'disabled' => true )
			);
		}

		return new Tab(
			Settings::GROUP_MODULES,
			__( 'Modules', 'wpfy-b2b-wholesale' ),
			Settings::GROUP_MODULES,
			array(
				new Section(
					'modules',
					__( 'Active modules', 'wpfy-b2b-wholesale' ),
					__( 'A module that is switched off adds no code to your site at all — it does not run and check a setting, it simply is not there.', 'wpfy-b2b-wholesale' ),
					$fields
				),
			)
		);
	}
}
