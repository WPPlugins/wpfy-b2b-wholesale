<?php
/**
 * Settings section value object.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * A titled group of fields on the Settings screen.
 */
final class Section {

	/**
	 * Constructor.
	 *
	 * @param string  $id          Section key, unique within its owning group.
	 * @param string  $title       Translated heading.
	 * @param string  $description Translated intro paragraph.
	 * @param Field[] $fields      Fields in this section.
	 */
	public function __construct(
		public readonly string $id,
		public readonly string $title,
		public readonly string $description = '',
		public readonly array $fields = array()
	) {
	}

	/**
	 * Default values for every field in the section, keyed by field id.
	 *
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		$defaults = array();

		foreach ( $this->fields as $field ) {
			$defaults[ $field->id ] = $field->default;
		}

		return $defaults;
	}
}
