<?php
/**
 * Settings store.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Settings;

defined( 'ABSPATH' ) || exit;

/**
 * Read and write access to the single `ofbcore_settings` option.
 *
 * One option, one autoloaded row, grouped by owner:
 *
 *     array(
 *         'general' => array( 'debug_logging' => false, … ),
 *         'modules' => array( 'companies' => true, … ),
 *         'pricing' => array( … module-declared fields … ),
 *     )
 *
 * Nothing else in the plugin calls `get_option()` for settings. Reads use dot
 * notation and fall back to the declared default, so a fresh install behaves
 * identically to one that has visited the settings screen and saved.
 */
final class Settings {

	/**
	 * Option name.
	 */
	public const OPTION = 'ofbcore_settings';

	/**
	 * Group key holding core's own settings.
	 */
	public const GROUP_GENERAL = 'general';

	/**
	 * Group key holding module enable/disable toggles.
	 */
	public const GROUP_MODULES = 'modules';

	/**
	 * In-memory copy of the option.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $data = null;

	/**
	 * Memoised defaults.
	 *
	 * @var array<string, mixed>|null
	 */
	private ?array $defaults = null;

	/**
	 * The whole settings array, merged over defaults.
	 *
	 * @return array<string, mixed>
	 */
	public function all(): array {
		if ( null === $this->data ) {
			$stored = get_option( self::OPTION, array() );

			$this->data = is_array( $stored ) ? $stored : array();
		}

		return $this->merge( $this->defaults(), $this->data );
	}

	/**
	 * The stored settings array, without defaults merged in.
	 *
	 * Used when writing, so that saving never persists a default that the site
	 * never explicitly chose.
	 *
	 * @return array<string, mixed>
	 */
	public function stored(): array {
		$this->all();

		return $this->data ?? array();
	}

	/**
	 * Read a value by dot path, e.g. `general.debug_logging`.
	 *
	 * @param string $path     Dot-separated path.
	 * @param mixed  $fallback Returned when neither a stored value nor a default exists.
	 * @return mixed
	 */
	public function get( string $path, mixed $fallback = null ): mixed {
		$value    = $this->all();
		$segments = explode( '.', $path );

		foreach ( $segments as $segment ) {
			if ( ! is_array( $value ) || ! array_key_exists( $segment, $value ) ) {
				return $fallback;
			}

			$value = $value[ $segment ];
		}

		/**
		 * Filters a single resolved setting value.
		 *
		 * @since 0.1.0
		 *
		 * @param mixed  $value Resolved value.
		 * @param string $path  Dot path that was requested.
		 */
		return apply_filters( 'ofbcore_setting', $value, $path );
	}

	/**
	 * Read a boolean setting.
	 *
	 * @param string $path     Dot-separated path.
	 * @param bool   $fallback Fallback.
	 * @return bool
	 */
	public function get_bool( string $path, bool $fallback = false ): bool {
		return (bool) $this->get( $path, $fallback );
	}

	/**
	 * Read an integer setting.
	 *
	 * @param string $path     Dot-separated path.
	 * @param int    $fallback Fallback.
	 * @return int
	 */
	public function get_int( string $path, int $fallback = 0 ): int {
		return (int) $this->get( $path, $fallback );
	}

	/**
	 * Write a value by dot path. Does not persist until {@see save()}.
	 *
	 * @param string $path  Dot-separated path.
	 * @param mixed  $value Value to store.
	 * @return void
	 */
	public function set( string $path, mixed $value ): void {
		$data     = $this->stored();
		$segments = explode( '.', $path );
		$cursor   = &$data;

		foreach ( $segments as $segment ) {
			if ( ! isset( $cursor[ $segment ] ) || ! is_array( $cursor[ $segment ] ) ) {
				$cursor[ $segment ] = array();
			}

			$cursor = &$cursor[ $segment ];
		}

		$cursor = $value;
		unset( $cursor );

		$this->data = $data;
	}

	/**
	 * Replace the whole settings array in memory.
	 *
	 * @param array<string, mixed> $data Settings array.
	 * @return void
	 */
	public function replace( array $data ): void {
		$this->data = $data;
	}

	/**
	 * Persist the in-memory settings.
	 *
	 * @return bool True when the option was written or already identical.
	 */
	public function save(): bool {
		$data = $this->stored();

		/**
		 * Fires before settings are written.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, mixed> $data Settings about to be saved.
		 */
		do_action( 'ofbcore_before_settings_save', $data );

		$result = update_option( self::OPTION, $data );

		/**
		 * Fires after settings are written.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, mixed> $data Settings that were saved.
		 */
		do_action( 'ofbcore_after_settings_save', $data );

		return $result;
	}

	/**
	 * Drop the in-memory copy so the next read hits the database.
	 *
	 * @return void
	 */
	public function flush(): void {
		$this->data     = null;
		$this->defaults = null;
	}

	/**
	 * Drop only the memoised defaults.
	 *
	 * Deciding which modules are active reads this option, which memoises the
	 * defaults — before any module has had the chance to add its own through
	 * `ofbcore_settings_defaults`. Core clears the memo once every module has
	 * registered, so a module's declared defaults are actually in it. Without
	 * this, every module default silently resolves to null and only the
	 * fallbacks passed at each call site keep things working.
	 *
	 * @return void
	 */
	public function flush_defaults(): void {
		$this->defaults = null;
	}

	/**
	 * Whether a module is switched on.
	 *
	 * A module with no stored preference is considered enabled; a module is
	 * only off when a site has explicitly turned it off.
	 *
	 * @param string $module_id Module identifier.
	 * @return bool
	 */
	public function is_module_enabled( string $module_id ): bool {
		$modules = $this->get( self::GROUP_MODULES, array() );

		if ( ! is_array( $modules ) || ! array_key_exists( $module_id, $modules ) ) {
			return true;
		}

		return (bool) $modules[ $module_id ];
	}

	/**
	 * Declared defaults for every group.
	 *
	 * @return array<string, mixed>
	 */
	public function defaults(): array {
		if ( null !== $this->defaults ) {
			return $this->defaults;
		}

		$defaults = array(
			self::GROUP_GENERAL => array(
				'debug_logging'            => false,
				'log_retention_days'       => 30,
				'remove_data_on_uninstall' => false,
				'load_skin_styles'         => true,
			),
			self::GROUP_MODULES => array(),
		);

		/**
		 * Filters the declared settings defaults.
		 *
		 * Modules that need their defaults readable on the frontend — where the
		 * settings screen's schema is never built — add them here.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, mixed> $defaults Defaults, grouped by owner key.
		 */
		$this->defaults = (array) apply_filters( 'ofbcore_settings_defaults', $defaults );

		return $this->defaults;
	}

	/**
	 * Recursively merge stored values over defaults.
	 *
	 * Unlike `array_merge_recursive`, a scalar in `$over` replaces the value in
	 * `$base` rather than being appended to it.
	 *
	 * @param array<string, mixed> $base Defaults.
	 * @param array<string, mixed> $over Stored values.
	 * @return array<string, mixed>
	 */
	private function merge( array $base, array $over ): array {
		foreach ( $over as $key => $value ) {
			if ( is_array( $value ) && isset( $base[ $key ] ) && is_array( $base[ $key ] ) ) {
				$base[ $key ] = $this->merge( $base[ $key ], $value );
				continue;
			}

			$base[ $key ] = $value;
		}

		return $base;
	}
}
