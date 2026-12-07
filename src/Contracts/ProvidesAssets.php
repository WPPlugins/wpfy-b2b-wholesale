<?php
/**
 * Asset provider contract.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Contracts;

defined( 'ABSPATH' ) || exit;

/**
 * A module that ships its own CSS or JS.
 *
 * Assets are declared, not enqueued directly, so that core can version them,
 * resolve them to a URL, and expose one consistent filter surface for a theme
 * that wants to dequeue a skin and supply its own.
 */
interface ProvidesAssets {

	/**
	 * Asset definitions keyed by handle suffix.
	 *
	 * Each entry accepts:
	 *   - `src`     string  Path relative to the plugin's `assets/` directory.
	 *   - `deps`    array   Dependency handles. Optional.
	 *   - `context` string  `frontend`, `admin` or `both`. Default `frontend`.
	 *   - `skin`    bool    Whether this is presentational and therefore
	 *                       dequeuable by a theme. Default false.
	 *   - `footer`  bool    Scripts only. Default true.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public function assets(): array;
}
