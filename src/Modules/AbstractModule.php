<?php
/**
 * Convenience base class for modules.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Modules;

use OFB\Core\Contracts\Module;
use OFB\Core\Plugin;

defined( 'ABSPATH' ) || exit;

/**
 * Supplies the boilerplate every module would otherwise repeat.
 *
 * A module extends this and implements `id()`, `name()` and `register()`.
 * Everything else has a sane default it can override.
 */
abstract class AbstractModule implements Module {

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return '';
	}

	/**
	 * {@inheritDoc}
	 */
	public function dependencies(): array {
		return array();
	}

	/**
	 * {@inheritDoc}
	 */
	public function is_optional(): bool {
		return true;
	}

	/**
	 * The plugin container.
	 *
	 * @return Plugin
	 */
	protected function plugin(): Plugin {
		return Plugin::instance();
	}

	/**
	 * Read one of this module's own settings.
	 *
	 * Public because a module's own collaborators — a gate, a screen — need it
	 * and holding the whole container to get at it would be worse.
	 *
	 * @param string $key      Field id within this module's settings group.
	 * @param mixed  $fallback Returned when nothing is stored and no default exists.
	 * @return mixed
	 */
	public function setting( string $key, mixed $fallback = null ): mixed {
		return $this->plugin()->settings()->get( $this->id() . '.' . $key, $fallback );
	}
}
