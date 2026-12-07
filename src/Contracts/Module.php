<?php
/**
 * Module contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * Every feature of OFB Core is a module.
 *
 * A module is constructed unconditionally (construction must be free of side
 * effects and must not touch the database) but `register()` is called only when
 * the module is enabled in Settings. A disabled module therefore adds no hooks
 * at all, rather than adding hooks that check a flag.
 *
 * Modules opt into the rest of the chassis by additionally implementing
 * {@see ProvidesCapabilities}, {@see ProvidesSettings}, {@see ProvidesMigrations}
 * and {@see ProvidesAssets}. Those are separate interfaces so a module declares
 * only what it actually uses.
 */
interface Module {

	/**
	 * Stable machine identifier, e.g. `companies`.
	 *
	 * Used as the settings group key and the enable/disable key. Changing it
	 * after release orphans a site's settings, so treat it as permanent.
	 *
	 * @return string
	 */
	public function id(): string;

	/**
	 * Human-readable, translated name for the Settings screen.
	 *
	 * @return string
	 */
	public function name(): string;

	/**
	 * One-line, translated description for the Settings screen.
	 *
	 * @return string
	 */
	public function description(): string;

	/**
	 * Module identifiers this module cannot run without.
	 *
	 * The registry refuses to register a module whose dependencies are not
	 * themselves registered and enabled.
	 *
	 * @return string[]
	 */
	public function dependencies(): array;

	/**
	 * Whether this module may be switched off from the Settings screen.
	 *
	 * Returning false renders the toggle as permanently on and disabled.
	 *
	 * @return bool
	 */
	public function is_optional(): bool;

	/**
	 * Add the module's hooks.
	 *
	 * Called once, on `plugins_loaded`, only when the module is enabled.
	 *
	 * @return void
	 */
	public function register(): void;
}
