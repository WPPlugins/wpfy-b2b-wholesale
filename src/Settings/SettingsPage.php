<?php
/**
 * Settings screen.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Settings;

use OFB\Core\Admin\Menu;
use OFB\Core\Capabilities\CapabilityRegistry;
use OFB\Core\Modules\ModuleRegistry;
use OFB\Core\Support\Logger;

defined( 'ABSPATH' ) || exit;

/**
 * Renders and saves the Settings screen.
 *
 * Core owns the whole render/sanitise/store path. A module contributes a
 * declaration and nothing else — no form markup, no `update_option()`, no nonce
 * handling of its own — which is what keeps the security surface of the
 * settings screen a single, auditable place.
 *
 * A save only ever writes the group belonging to the tab that was on screen, so
 * saving General cannot clear a module's settings, and a checkbox left
 * unticked on another tab cannot be mistaken for an intentional "off".
 */
final class SettingsPage {

	/**
	 * Settings API group name. Also the option name.
	 */
	private const GROUP = Settings::OPTION;

	/**
	 * Hidden form field naming the tab that was submitted.
	 *
	 * Deliberately a sibling of the option array rather than a key inside it.
	 * `update_option()` on an option that does not exist yet falls through to
	 * `add_option()`, which runs the sanitise filter a second time on the value
	 * the first pass returned. A marker carried inside the array would be gone
	 * by then, and the second pass would discard the whole submission — so on a
	 * fresh install the very first save would silently do nothing.
	 */
	private const TAB_FIELD = 'ofbcore_settings_tab';

	/**
	 * Constructor.
	 *
	 * @param Settings           $settings     Settings store.
	 * @param SettingsSchema     $schema       Settings schema.
	 * @param CapabilityRegistry $capabilities Capability registry.
	 * @param ModuleRegistry     $modules      Module registry.
	 * @param Logger             $logger       Logger.
	 */
	public function __construct(
		private readonly Settings $settings,
		private readonly SettingsSchema $schema,
		private readonly CapabilityRegistry $capabilities,
		private readonly ModuleRegistry $modules,
		private readonly Logger $logger
	) {
	}

	/**
	 * Wire the settings hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_page' ), 11 );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
		add_filter( 'ofbcore_settings_defaults', array( $this, 'merge_schema_defaults' ) );

		// Without this, `options.php` would demand `manage_options` regardless
		// of the capability this screen was registered with.
		add_filter( 'option_page_capability_' . self::GROUP, array( $this, 'save_capability' ) );

		add_action( 'update_option_' . Settings::OPTION, array( $this, 'on_saved' ), 10, 2 );
	}

	/**
	 * Register the Settings submenu.
	 *
	 * Shares the parent slug so it becomes the landing screen for the menu
	 * rather than adding a duplicate first item.
	 *
	 * @return void
	 */
	public function add_page(): void {
		add_submenu_page(
			Menu::PARENT_SLUG,
			__( 'wpfy B2B Wholesale Settings', 'wpfy-b2b-wholesale' ),
			__( 'Settings', 'wpfy-b2b-wholesale' ),
			CapabilityRegistry::MANAGE_SETTINGS,
			Menu::PARENT_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * The capability required to save this screen.
	 *
	 * @return string
	 */
	public function save_capability(): string {
		return CapabilityRegistry::MANAGE_SETTINGS;
	}

	/**
	 * Make the declared field defaults available to every settings read.
	 *
	 * @param array<string, mixed> $defaults Existing defaults.
	 * @return array<string, mixed>
	 */
	public function merge_schema_defaults( array $defaults ): array {
		foreach ( $this->schema->defaults() as $group => $fields ) {
			$defaults[ $group ] = array_merge( $defaults[ $group ] ?? array(), $fields );
		}

		return $defaults;
	}

	/**
	 * Register the option and every declared section and field.
	 *
	 * All tabs are registered, not only the one on screen, so that the sanitise
	 * callback can validate a submission against its declared schema without
	 * depending on the current request's query string.
	 *
	 * @return void
	 */
	public function register_settings(): void {
		register_setting(
			self::GROUP,
			Settings::OPTION,
			array(
				'type'              => 'array',
				'sanitize_callback' => array( $this, 'sanitize' ),
				'default'           => $this->settings->defaults(),
				'show_in_rest'      => false,
			)
		);

		foreach ( $this->schema->tabs() as $tab ) {
			foreach ( $tab->sections as $section ) {
				add_settings_section(
					$tab->id . '_' . $section->id,
					$section->title,
					function () use ( $section ): void {
						if ( '' !== $section->description ) {
							printf( '<p class="description">%s</p>', wp_kses_post( $section->description ) );
						}
					},
					$tab->page_slug()
				);

				foreach ( $section->fields as $field ) {
					add_settings_field(
						$tab->id . '_' . $field->id,
						Field::TYPE_CHECKBOX === $field->type ? '' : $field->label,
						function () use ( $field, $tab ): void {
							$field->render(
								sprintf( '%s[%s]', Settings::OPTION, $tab->group ),
								$this->settings->get( $tab->group . '.' . $field->id, $field->default )
							);
						},
						$tab->page_slug(),
						$tab->id . '_' . $section->id
					);
				}
			}
		}
	}

	/**
	 * Sanitise a submission.
	 *
	 * Only the submitted tab's group is touched. Every other group is carried
	 * across from what is already stored, untouched, because it was never on
	 * screen and therefore was never submitted.
	 *
	 * Runs on two kinds of write, and treats them differently:
	 *
	 *   - A settings-form post, identified by `option_page`. Strictly validated
	 *     against the declared schema. Anything not declared is dropped.
	 *   - A programmatic `update_option()` from inside the plugin. Passed
	 *     through, because validating it against the schema would silently
	 *     erase the settings of every module that happens to be inactive in
	 *     the request doing the writing.
	 *
	 * @param mixed $input Raw submitted option value.
	 * @return array<string, mixed>
	 */
	public function sanitize( mixed $input ): array {
		$stored = $this->settings->stored();

		if ( ! is_array( $input ) ) {
			return $stored;
		}

		if ( ! $this->is_form_submission() ) {
			return $input;
		}

		// The nonce for this request was verified by `options.php` before the
		// option was written; this adds the capability half of the check.
		if ( ! current_user_can( CapabilityRegistry::MANAGE_SETTINGS ) ) {
			$this->logger->warning( 'Settings save rejected: insufficient capability.', array( 'user' => get_current_user_id() ) );

			add_settings_error( self::GROUP, 'ofbcore_forbidden', __( 'You do not have permission to change these settings.', 'wpfy-b2b-wholesale' ) );

			return $stored;
		}

		$tab = $this->submitted_tab();

		if ( ! $tab instanceof Tab ) {
			$this->logger->warning( 'Settings save rejected: unknown tab.' );

			add_settings_error( self::GROUP, 'ofbcore_unknown_tab', __( 'Those settings could not be saved. Please reload the page and try again.', 'wpfy-b2b-wholesale' ) );

			return $stored;
		}

		$submitted = isset( $input[ $tab->group ] ) && is_array( $input[ $tab->group ] ) ? $input[ $tab->group ] : array();
		$clean     = $stored[ $tab->group ] ?? array();

		foreach ( $tab->fields() as $field_id => $field ) {
			// An unticked checkbox is not submitted at all, so absence has to be
			// read as false rather than as "leave the stored value alone".
			$raw = $submitted[ $field_id ] ?? ( Field::TYPE_CHECKBOX === $field->type ? false : null );

			if ( null === $raw && ! array_key_exists( $field_id, $submitted ) ) {
				continue;
			}

			$clean[ $field_id ] = $field->sanitize( $raw );
		}

		if ( Settings::GROUP_MODULES === $tab->group ) {
			$clean = $this->force_required_modules( $clean );
		}

		$stored[ $tab->group ] = $clean;

		/**
		 * Filters a sanitised settings array before it is stored.
		 *
		 * @since 0.1.0
		 *
		 * @param array<string, mixed> $stored Full settings array.
		 * @param Tab                  $tab    Tab that was submitted.
		 */
		return (array) apply_filters( 'ofbcore_sanitize_settings', $stored, $tab );
	}

	/**
	 * Whether the current request is a post of the settings form.
	 *
	 * `options.php` sets `option_page` and verifies its nonce before any option
	 * is written, so its presence is what separates a real form submission from
	 * an `update_option()` call made elsewhere in the plugin.
	 *
	 * @return bool
	 */
	private function is_form_submission(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Identifying the request type; options.php verified the nonce before this filter ran.
		$option_page = isset( $_POST['option_page'] ) ? sanitize_key( wp_unslash( (string) $_POST['option_page'] ) ) : '';

		return self::GROUP === $option_page;
	}

	/**
	 * The tab the submission came from, validated against the schema.
	 *
	 * @return Tab|null
	 */
	private function submitted_tab(): ?Tab {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- options.php verified the nonce before this filter ran; the value is validated against the declared schema below.
		$tab_id = isset( $_POST[ self::TAB_FIELD ] ) ? sanitize_key( wp_unslash( (string) $_POST[ self::TAB_FIELD ] ) ) : '';

		return $this->schema->tab( $tab_id );
	}

	/**
	 * Keep non-optional modules switched on.
	 *
	 * Their checkbox renders disabled, and a disabled checkbox submits nothing,
	 * so the value has to be restored rather than read from the request.
	 *
	 * @param array<string, mixed> $modules Submitted module toggles.
	 * @return array<string, mixed>
	 */
	private function force_required_modules( array $modules ): array {
		foreach ( $this->modules->all() as $module ) {
			if ( ! $module->is_optional() ) {
				$modules[ $module->id() ] = true;
			}
		}

		return $modules;
	}

	/**
	 * React to a saved settings change.
	 *
	 * Enabling a module has to grant its capabilities immediately; waiting for
	 * the next activation would leave the module visible but unusable.
	 *
	 * @param mixed $old_value Previous option value.
	 * @param mixed $value     New option value.
	 * @return void
	 */
	public function on_saved( mixed $old_value, mixed $value ): void {
		$old_modules = is_array( $old_value ) ? ( $old_value[ Settings::GROUP_MODULES ] ?? array() ) : array();
		$new_modules = is_array( $value ) ? ( $value[ Settings::GROUP_MODULES ] ?? array() ) : array();

		if ( $old_modules === $new_modules ) {
			return;
		}

		$this->settings->flush();
		$this->modules->flush_activity();
		$this->capabilities->apply();

		// A module that was switched on registers endpoints this request never
		// saw, and one switched off leaves rules behind that now go nowhere.
		\OFB\Core\Plugin::request_rewrite_flush();

		$this->logger->info( 'Module activation changed; capabilities reconciled.', array( 'modules' => $new_modules ) );
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( CapabilityRegistry::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to manage wpfy B2B Wholesale.', 'wpfy-b2b-wholesale' ), 403 );
		}

		$tabs    = $this->schema->tabs();
		$current = $this->current_tab();

		echo '<div class="wrap ofbcore-settings">';

		printf( '<h1>%s</h1>', esc_html__( 'wpfy B2B Wholesale Settings', 'wpfy-b2b-wholesale' ) );

		settings_errors( self::GROUP );

		if ( 1 < count( $tabs ) ) {
			echo '<h2 class="nav-tab-wrapper">';

			foreach ( $tabs as $tab ) {
				printf(
					'<a href="%1$s" class="nav-tab%2$s">%3$s</a>',
					esc_url( add_query_arg( array( 'tab' => $tab->id ), admin_url( 'admin.php?page=' . Menu::PARENT_SLUG ) ) ),
					$tab->id === $current->id ? ' nav-tab-active' : '',
					esc_html( $tab->label )
				);
			}

			echo '</h2>';
		}

		if ( $current->is_empty() ) {
			$this->render_empty_state( $current );

			echo '</div>';

			return;
		}

		echo '<form method="post" action="' . esc_url( admin_url( 'options.php' ) ) . '">';

		settings_fields( self::GROUP );

		printf(
			'<input type="hidden" name="%s" value="%s" />',
			esc_attr( self::TAB_FIELD ),
			esc_attr( $current->id )
		);

		do_settings_sections( $current->page_slug() );
		submit_button();

		echo '</form>';
		echo '</div>';
	}

	/**
	 * Render the message shown when a tab has nothing on it.
	 *
	 * @param Tab $tab Current tab.
	 * @return void
	 */
	private function render_empty_state( Tab $tab ): void {
		$message = Settings::GROUP_MODULES === $tab->group
			? __( 'No modules are installed yet. wpfy B2B Wholesale is running as a foundation only — nothing has been added to your storefront.', 'wpfy-b2b-wholesale' )
			: __( 'There is nothing to configure on this tab yet.', 'wpfy-b2b-wholesale' );

		printf( '<div class="notice notice-info inline"><p>%s</p></div>', esc_html( $message ) );
	}

	/**
	 * The tab being viewed.
	 *
	 * @return Tab
	 */
	private function current_tab(): Tab {
		$tabs = $this->schema->tabs();

		// Read-only navigation state. No nonce: this selects which declared tab
		// to display and is validated against the schema before use.
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$requested = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( (string) $_GET['tab'] ) ) : '';

		if ( '' !== $requested && isset( $tabs[ $requested ] ) ) {
			return $tabs[ $requested ];
		}

		return $tabs[ Settings::GROUP_GENERAL ] ?? reset( $tabs );
	}
}
