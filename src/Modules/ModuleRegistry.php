<?php
/**
 * Module registry.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Modules;

use OFB\Core\Contracts\Module;
use OFB\Core\Settings\Settings;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Holds every known module and decides which of them get to add hooks.
 *
 * Construction of a module is free — it may not query, enqueue or hook. Only
 * `register()` does work, and it is called only for modules that are both
 * enabled in Settings and have all their dependencies satisfied. A module
 * switched off in Settings therefore adds no hooks whatsoever; it does not add
 * hooks that check a flag.
 */
final class ModuleRegistry {

	/**
	 * Instantiated modules, keyed by id.
	 *
	 * @var array<string, Module>
	 */
	private array $modules = array();

	/**
	 * Ids of modules whose `register()` has run.
	 *
	 * @var string[]
	 */
	private array $registered = array();

	/**
	 * Whether {@see collect()} has run.
	 *
	 * @var bool
	 */
	private bool $collected = false;

	/**
	 * Memoised activity decisions, keyed by module id.
	 *
	 * @var array<string, bool>
	 */
	private array $active_cache = array();

	/**
	 * Constructor.
	 *
	 * @param Settings $settings Settings store.
	 * @param Logger   $logger   Logger.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly Logger $logger
	) {
	}

	/**
	 * Build the module list.
	 *
	 * Idempotent: safe to call from both the activation routine and the normal
	 * `plugins_loaded` path.
	 *
	 * @return void
	 */
	public function collect(): void {
		if ( $this->collected ) {
			return;
		}

		$this->collected = true;

		/**
		 * Filters the modules OFB Core knows about.
		 *
		 * Entries may be a class name implementing {@see Module} or an already
		 * constructed instance. This is the single extension point for adding a
		 * module from a client-specific plugin or a theme.
		 *
		 * @since 0.1.0
		 *
		 * @param array<int, class-string<Module>|Module> $modules Module classes or instances.
		 */
		$candidates = (array) apply_filters( 'ofbcore_modules', array() );

		foreach ( $candidates as $candidate ) {
			$module = $this->instantiate( $candidate );

			if ( ! $module instanceof Module ) {
				continue;
			}

			$id = $module->id();

			if ( '' === $id ) {
				$this->logger->error( 'Module rejected: empty identifier.', array( 'class' => $module::class ) );
				continue;
			}

			if ( isset( $this->modules[ $id ] ) ) {
				$this->logger->error(
					'Module rejected: duplicate identifier.',
					array(
						'id'       => $id,
						'existing' => $this->modules[ $id ]::class,
						'rejected' => $module::class,
					)
				);
				continue;
			}

			$this->modules[ $id ] = $module;
		}

		/**
		 * Fires once every module has been instantiated but before any has
		 * registered its hooks.
		 *
		 * @since 0.1.0
		 *
		 * @param ModuleRegistry $registry The registry.
		 */
		do_action( 'ofbcore_modules_collected', $this );
	}

	/**
	 * Register hooks for every active module, dependencies first.
	 *
	 * @return void
	 */
	public function register_all(): void {
		$this->collect();

		foreach ( array_keys( $this->modules ) as $id ) {
			$this->register_module( $id );
		}
	}

	/**
	 * Register one module and, first, anything it depends on.
	 *
	 * @param string   $id      Module identifier.
	 * @param string[] $visited Ids already visited on this branch, for cycle detection.
	 * @return void
	 */
	private function register_module( string $id, array $visited = array() ): void {
		if ( in_array( $id, $this->registered, true ) || ! $this->is_active( $id ) ) {
			return;
		}

		if ( in_array( $id, $visited, true ) ) {
			return;
		}

		$visited[] = $id;
		$module    = $this->modules[ $id ];

		foreach ( $module->dependencies() as $dependency ) {
			$this->register_module( $dependency, $visited );
		}

		$this->registered[] = $id;

		/**
		 * Fires before a module registers its hooks.
		 *
		 * @since 0.1.0
		 *
		 * @param Module $module The module.
		 */
		do_action( 'ofbcore_before_module_register', $module );

		$module->register();

		/**
		 * Fires after a module has registered its hooks.
		 *
		 * @since 0.1.0
		 *
		 * @param Module $module The module.
		 */
		do_action( 'ofbcore_after_module_register', $module );
	}

	/**
	 * Whether a module is enabled and all of its dependencies are too.
	 *
	 * @param string   $id      Module identifier.
	 * @param string[] $visited Ids already visited on this branch, for cycle detection.
	 * @return bool
	 */
	public function is_active( string $id, array $visited = array() ): bool {
		if ( array_key_exists( $id, $this->active_cache ) ) {
			return $this->active_cache[ $id ];
		}

		if ( ! isset( $this->modules[ $id ] ) || in_array( $id, $visited, true ) ) {
			return false;
		}

		$module = $this->modules[ $id ];

		$active = $module->is_optional() ? $this->settings->is_module_enabled( $id ) : true;

		if ( $active ) {
			$visited[] = $id;

			foreach ( $module->dependencies() as $dependency ) {
				if ( ! $this->is_active( $dependency, $visited ) ) {
					$this->logger->warning(
						'Module inactive: unsatisfied dependency.',
						array(
							'module'     => $id,
							'dependency' => $dependency,
						)
					);

					$active = false;
					break;
				}
			}
		}

		/**
		 * Filters whether a module is active.
		 *
		 * @since 0.1.0
		 *
		 * @param bool   $active Whether the module will register its hooks.
		 * @param string $id     Module identifier.
		 * @param Module $module The module.
		 */
		$active = (bool) apply_filters( 'ofbcore_module_is_active', $active, $id, $module );

		$this->active_cache[ $id ] = $active;

		return $active;
	}

	/**
	 * Forget memoised activity decisions.
	 *
	 * Called after the module toggles are saved, so that capability
	 * reconciliation in the same request sees the new state rather than the one
	 * the request started with.
	 *
	 * @return void
	 */
	public function flush_activity(): void {
		$this->active_cache = array();
	}

	/**
	 * Every known module, active or not.
	 *
	 * @return array<string, Module>
	 */
	public function all(): array {
		$this->collect();

		return $this->modules;
	}

	/**
	 * Every active module.
	 *
	 * @return array<string, Module>
	 */
	public function active(): array {
		$this->collect();

		return array_filter(
			$this->modules,
			fn( Module $module ): bool => $this->is_active( $module->id() )
		);
	}

	/**
	 * Every active module implementing a given interface.
	 *
	 * @param string $interface_name Fully qualified interface name.
	 * @return array<string, Module>
	 */
	public function active_implementing( string $interface_name ): array {
		return array_filter(
			$this->active(),
			static fn( Module $module ): bool => $module instanceof $interface_name
		);
	}

	/**
	 * Fetch a module by id, whether active or not.
	 *
	 * @param string $id Module identifier.
	 * @return Module|null
	 */
	public function get( string $id ): ?Module {
		$this->collect();

		return $this->modules[ $id ] ?? null;
	}

	/**
	 * Whether any module is currently active.
	 *
	 * @return bool
	 */
	public function has_active(): bool {
		return array() !== $this->active();
	}

	/**
	 * Turn a class name or instance into a module instance.
	 *
	 * @param mixed $candidate Class name or instance.
	 * @return Module|null
	 */
	private function instantiate( mixed $candidate ): ?Module {
		if ( $candidate instanceof Module ) {
			return $candidate;
		}

		if ( ! is_string( $candidate ) || ! class_exists( $candidate ) || ! is_subclass_of( $candidate, Module::class ) ) {
			$this->logger->error(
				'Module rejected: not a Module implementation.',
				array( 'candidate' => is_string( $candidate ) ? $candidate : get_debug_type( $candidate ) )
			);

			return null;
		}

		return new $candidate();
	}
}
