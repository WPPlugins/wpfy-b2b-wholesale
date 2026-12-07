<?php
/**
 * Settings tab value object.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * One tab on the Settings screen.
 *
 * A tab owns exactly one group key inside the `ofbcore_settings` option, which
 * is what lets a save touch only the fields that were actually on screen.
 */
final class Tab {

	/**
	 * Constructor.
	 *
	 * @param string    $id       URL slug for the tab.
	 * @param string    $label    Translated tab label.
	 * @param string    $group    Settings group key this tab writes to.
	 * @param Section[] $sections Sections rendered on this tab.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $label,
		public readonly string $group,
		public readonly array $sections = array()
	) {
	}

	/**
	 * The Settings API page slug this tab's sections are registered against.
	 *
	 * @return string
	 */
	public function page_slug(): string {
		return 'ofbcore_settings_' . $this->id;
	}

	/**
	 * Every field on this tab, keyed by field id.
	 *
	 * @return array<string, Field>
	 */
	public function fields(): array {
		$fields = array();

		foreach ( $this->sections as $section ) {
			foreach ( $section->fields as $field ) {
				$fields[ $field->id ] = $field;
			}
		}

		return $fields;
	}

	/**
	 * Whether this tab has anything to render.
	 *
	 * @return bool
	 */
	public function is_empty(): bool {
		return array() === $this->fields();
	}
}
