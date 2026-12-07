<?php
/**
 * Plugin container.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core;

use OFB\Core\Admin\Menu;
use OFB\Core\Assets\AssetLoader;
use OFB\Core\Capabilities\CapabilityRegistry;
use OFB\Core\Capabilities\RoleRegistry;
use OFB\Core\Database\MigrationRunner;
use OFB\Core\Database\TableRegistry;
use OFB\Core\Install\Activator;
use OFB\Core\Modules\ModuleRegistry;
use OFB\Core\Settings\Settings;
use OFB\Core\Settings\SettingsPage;
use OFB\Core\Settings\SettingsSchema;
use OFB\Core\Support\Logger;
use OFB\Core\Support\Mailer;
use OFB\Core\Template\TemplateLoader;

defined( 'ABSPATH' ) || exit;

/**
 * The chassis.
 *
 * Holds one instance of every service and decides, once, in what order they
 * come up. Construction has no side effects: nothing here queries, enqueues or
 * hooks until `boot()` runs, and nothing touches the database until
 * `plugins_loaded`.
 */
final class Plugin {

	/**
	 * Option set when rewrite rules need regenerating on the next request.
	 */
	public const REWRITE_FLAG = 'ofbcore_flush_rewrites';

	/**
	 * Singleton instance.
	 *
	 * @var self|null
	 */
	private static ?self $instance = null;

	/**
	 * Whether `boot()` has run.
	 *
	 * @var bool
	 */
	private bool $booted = false;

	/**
	 * Whether the environment check passed.
	 *
	 * @var bool|null
	 */
	private ?bool $environment_ok = null;

	/**
	 * Settings store.
	 *
	 * @var Settings
	 */
	private Settings $settings;

	/**
	 * Logger.
	 *
	 * @var Logger
	 */
	private Logger $logger;

	/**
	 * Table registry.
	 *
	 * @var TableRegistry
	 */
	private TableRegistry $tables;

	/**
	 * Module registry.
	 *
	 * @var ModuleRegistry
	 */
	private ModuleRegistry $modules;

	/**
	 * Migration runner.
	 *
	 * @var MigrationRunner
	 */
	private MigrationRunner $migrations;

	/**
	 * Role registry.
	 *
	 * @var RoleRegistry
	 */
	private RoleRegistry $roles;

	/**
	 * Capability registry.
	 *
	 * @var CapabilityRegistry
	 */
	private CapabilityRegistry $capabilities;

	/**
	 * Template loader.
	 *
	 * @var TemplateLoader
	 */
	private TemplateLoader $templates;

	/**
	 * Outgoing mail.
	 *
	 * @var Mailer
	 */
	private Mailer $mailer;

	/**
	 * Asset loader.
	 *
	 * @var AssetLoader
	 */
	private AssetLoader $assets;

	/**
	 * Settings schema.
	 *
	 * @var SettingsSchema
	 */
	private SettingsSchema $schema;

	/**
	 * Wire the object graph.
	 */
	private function __construct() {
		$this->settings     = new Settings();
		$this->logger       = new Logger( $this->settings );
		$this->tables       = new TableRegistry();
		$this->modules      = new ModuleRegistry( $this->settings, $this->logger );
		$this->migrations   = new MigrationRunner( $this->modules, $this->tables, $this->logger );
		$this->roles        = new RoleRegistry( $this->modules, $this->logger );
		$this->capabilities = new CapabilityRegistry( $this->modules, $this->roles, $this->logger );
		$this->templates    = new TemplateLoader( $this->logger );
		$this->mailer       = new Mailer( $this->templates, $this->logger );
		$this->assets       = new AssetLoader( $this->modules, $this->settings, $this->logger );
		$this->schema       = new SettingsSchema( $this->modules );
	}

	/**
	 * The container.
	 *
	 * @return self
	 */
	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Add the plugin's own hooks.
	 *
	 * @return void
	 */
	public function boot(): void {
		if ( $this->booted ) {
			return;
		}

		$this->booted = true;

		// Declared at include time: WooCommerce fires this during its own init.
		add_action( 'before_woocommerce_init', array( $this, 'declare_woocommerce_compatibility' ) );

		add_filter( 'ofbcore_modules', array( $this, 'register_core_modules' ) );

		add_action( 'init', array( $this, 'maybe_upgrade' ), 5 );
		add_action( 'init', array( $this, 'maybe_flush_rewrites' ), 999 );
		add_action( 'plugins_loaded', array( $this, 'load' ), 5 );
		add_action( 'admin_notices', array( $this, 'render_environment_notice' ) );
	}

	/**
	 * Ask for rewrite rules to be regenerated on the next request.
	 *
	 * Rules cannot be flushed at the moment a module wants them changed:
	 * activation runs after `init`, and a settings save happens before the
	 * endpoints for the new configuration have been registered. Flagging the
	 * work and doing it late on the following `init` is the only ordering that
	 * is correct in every case.
	 *
	 * @return void
	 */
	public static function request_rewrite_flush(): void {
		update_option( self::REWRITE_FLAG, 1, false );
	}

	/**
	 * Regenerate rewrite rules if a module asked for it.
	 *
	 * Runs late on `init`, by which point every endpoint has been registered.
	 *
	 * @return void
	 */
	public function maybe_flush_rewrites(): void {
		if ( ! get_option( self::REWRITE_FLAG ) ) {
			return;
		}

		delete_option( self::REWRITE_FLAG );

		flush_rewrite_rules( false );

		$this->logger->info( 'Rewrite rules regenerated.' );
	}

	/**
	 * Bring the plugin up.
	 *
	 * @return void
	 */
	public function load(): void {
		if ( ! $this->environment_ok() ) {
			return;
		}

		$this->logger->register();

		// Schema first: a module's hooks may fire in this same request.
		if ( $this->migrations->needs_migration() ) {
			$this->migrations->run();
		}

		$this->modules->collect();

		/**
		 * Fires once the chassis is up but before any module has hooked.
		 *
		 * @since 0.1.0
		 *
		 * @param Plugin $plugin The container.
		 */
		do_action( 'ofbcore_init', $this );

		$this->modules->register_all();

		// Modules add their declared defaults during `register()`, and the
		// defaults were memoised before that when the module toggles were read.
		$this->settings->flush_defaults();

		$this->assets->register();

		( new Menu( $this->modules ) )->register();
		( new SettingsPage( $this->settings, $this->schema, $this->capabilities, $this->modules, $this->logger ) )->register();

		/**
		 * Fires once every active module has registered its hooks.
		 *
		 * This is the hook a client project uses when it needs OFB Core fully
		 * assembled before it wires its own behaviour on top.
		 *
		 * @since 0.1.0
		 *
		 * @param Plugin $plugin The container.
		 */
		do_action( 'ofbcore_loaded', $this );
	}

	/**
	 * Catch a site up after the plugin's files have been replaced.
	 *
	 * A plugin updated by FTP, a Git deploy or WP-CLI never fires its
	 * activation hook again, so anything activation does once has to be
	 * repeatable here. Schema is handled by the migration runner; this covers
	 * the rest — most importantly the capabilities of a module that did not
	 * exist in the version the site last activated, which would otherwise be
	 * granted to nobody and leave its admin screens invisible.
	 *
	 * Runs on `init` rather than `plugins_loaded`, because a module may declare
	 * a translated role label and asking for a translation before `init` earns
	 * a "loaded too early" notice on every page of the site.
	 *
	 * Deliberately cheap in the common case: one autoloaded option compared
	 * against a constant.
	 *
	 * @return void
	 */
	public function maybe_upgrade(): void {
		$stored = (string) get_option( Activator::VERSION_OPTION, '' );

		if ( OFBCORE_VERSION === $stored ) {
			return;
		}

		$this->capabilities->apply();

		self::request_rewrite_flush();

		update_option( Activator::VERSION_OPTION, OFBCORE_VERSION, true );

		$this->logger->info(
			'OFB Core upgraded.',
			array(
				'from' => '' === $stored ? 'unknown' : $stored,
				'to'   => OFBCORE_VERSION,
			)
		);

		/**
		 * Fires once after the plugin's files have been updated in place.
		 *
		 * @since 0.2.0
		 *
		 * @param string $from Version the site was last running.
		 * @param string $to   Version now installed.
		 */
		do_action( 'ofbcore_upgraded', $stored, OFBCORE_VERSION );
	}

	/**
	 * Add the modules that ship with the plugin.
	 *
	 * Core registers its own modules through the same filter a client project
	 * would use, so there is one code path for adding a module and not two.
	 *
	 * @param array<int, mixed> $modules Module classes or instances.
	 * @return array<int, mixed>
	 */
	public function register_core_modules( array $modules ): array {
		$modules[] = \OFB\Core\Companies\CompaniesModule::class;
		$modules[] = \OFB\Core\Accounts\AccountsModule::class;
		$modules[] = \OFB\Core\Pricing\PricingModule::class;
		$modules[] = \OFB\Core\Quotes\QuotesModule::class;
		$modules[] = \OFB\Core\BulkOrder\BulkOrderModule::class;
		$modules[] = \OFB\Core\NetTerms\NetTermsModule::class;
		$modules[] = \OFB\Core\Reps\RepsModule::class;
		$modules[] = \OFB\Core\Catalog\CatalogModule::class;

		return $modules;
	}

	/**
	 * Tell WooCommerce which of its newer subsystems this plugin supports.
	 *
	 * HPOS is declared now because nothing in the plugin reads or writes order
	 * data through post meta. Cart and checkout blocks are deliberately not
	 * declared yet; that claim belongs with the payment gateway in Phase 6.
	 *
	 * @return void
	 */
	public function declare_woocommerce_compatibility(): void {
		if ( ! class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			return;
		}

		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', OFBCORE_FILE, true );
	}

	/**
	 * Whether WooCommerce is present at a version this plugin supports.
	 *
	 * @return bool
	 */
	public function environment_ok(): bool {
		if ( null !== $this->environment_ok ) {
			return $this->environment_ok;
		}

		$ok = defined( 'WC_VERSION' ) && version_compare( (string) WC_VERSION, OFBCORE_MIN_WC, '>=' );

		if ( ! $ok ) {
			$this->logger->error(
				'OFB Core inactive: WooCommerce requirement not met.',
				array(
					'required' => OFBCORE_MIN_WC,
					'found'    => defined( 'WC_VERSION' ) ? WC_VERSION : 'not active',
				)
			);
		}

		$this->environment_ok = $ok;

		return $ok;
	}

	/**
	 * Explain, in the admin, why the plugin is doing nothing.
	 *
	 * The plugin never deactivates itself. A plugin that disappears from the
	 * active list without being asked to is worse than one that says why it is
	 * idle.
	 *
	 * @return void
	 */
	public function render_environment_notice(): void {
		$screen = get_current_screen();
		if ( ! $screen || 'plugins' !== $screen->base || ! current_user_can( 'activate_plugins' ) || $this->environment_ok() ) {
			return;
		}

		printf(
			'<div class="notice notice-error"><p>%s</p></div>',
			esc_html(
				sprintf(
					/* translators: %s: minimum supported WooCommerce version. */
					__( 'wpfy B2B Wholesale is inactive because WooCommerce %s or later was not found. Your data is untouched; the plugin resumes as soon as WooCommerce is active.', 'wpfy-b2b-wholesale' ),
					OFBCORE_MIN_WC
				)
			)
		);
	}

	/**
	 * Settings store.
	 *
	 * @return Settings
	 */
	public function settings(): Settings {
		return $this->settings;
	}

	/**
	 * Logger.
	 *
	 * @return Logger
	 */
	public function logger(): Logger {
		return $this->logger;
	}

	/**
	 * Table registry.
	 *
	 * @return TableRegistry
	 */
	public function tables(): TableRegistry {
		return $this->tables;
	}

	/**
	 * Module registry.
	 *
	 * @return ModuleRegistry
	 */
	public function modules(): ModuleRegistry {
		return $this->modules;
	}

	/**
	 * Migration runner.
	 *
	 * @return MigrationRunner
	 */
	public function migrations(): MigrationRunner {
		return $this->migrations;
	}

	/**
	 * Capability registry.
	 *
	 * @return CapabilityRegistry
	 */
	public function capabilities(): CapabilityRegistry {
		return $this->capabilities;
	}

	/**
	 * Role registry.
	 *
	 * @return RoleRegistry
	 */
	public function roles(): RoleRegistry {
		return $this->roles;
	}

	/**
	 * Template loader.
	 *
	 * @return TemplateLoader
	 */
	public function templates(): TemplateLoader {
		return $this->templates;
	}

	/**
	 * Outgoing mail.
	 *
	 * @return Mailer
	 */
	public function mailer(): Mailer {
		return $this->mailer;
	}

	/**
	 * Asset loader.
	 *
	 * @return AssetLoader
	 */
	public function assets(): AssetLoader {
		return $this->assets;
	}

	/**
	 * Settings schema.
	 *
	 * @return SettingsSchema
	 */
	public function schema(): SettingsSchema {
		return $this->schema;
	}

	/**
	 * Prevent cloning of the container.
	 *
	 * @return void
	 */
	private function __clone() {
	}
}
