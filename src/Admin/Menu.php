<?php
/**
 * Admin menu.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Admin;

use OFB\Core\Capabilities\CapabilityRegistry;
use OFB\Core\Modules\ModuleRegistry;

defined( 'ABSPATH' ) || exit;

/**
 * The single top-level admin menu everything else hangs off.
 *
 * Later phases add their screens as submenus of {@see Menu::PARENT_SLUG} rather
 * than creating menus of their own, so a site running four OFB modules still
 * has one item in the sidebar.
 */
final class Menu {

	/**
	 * Slug of the top-level menu.
	 */
	public const PARENT_SLUG = 'ofb-core';

	/**
	 * Position in the admin sidebar, just below WooCommerce.
	 */
	private const POSITION = 56;

	/**
	 * Constructor.
	 *
	 * @param ModuleRegistry $modules Module registry.
	 */
	public function __construct( private readonly ModuleRegistry $modules ) {
	}

	/**
	 * Wire the menu hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'admin_menu', array( $this, 'add_menu' ), 10 );

		// Late, so every module and the settings screen have already had their
		// turn at `ofbcore_admin_menu`. See {@see Menu::add_fallback()}.
		add_action( 'admin_menu', array( $this, 'add_fallback' ), 999 );

		add_filter( 'plugin_action_links_' . OFBCORE_BASENAME, array( $this, 'add_action_links' ) );
	}

	/**
	 * Register the top-level menu.
	 *
	 * @return void
	 */
	public function add_menu(): void {
		// No callback here on purpose.
		//
		// The settings screen registers a submenu against this same slug, and
		// when a submenu shares its parent's slug WordPress derives the same
		// hook name for both and attaches *both* callbacks to it. Passing one
		// here meant the landing screen rendered this class's fallback and the
		// settings screen underneath it, every time. The fallback is added
		// separately in {@see Menu::add_fallback()}, and only if nothing else
		// claimed the slug.
		add_menu_page(
			__( 'wpfy B2B Wholesale', 'wpfy-b2b-wholesale' ),
			__( 'wpfy B2B Wholesale', 'wpfy-b2b-wholesale' ),
			CapabilityRegistry::MANAGE_SETTINGS,
			self::PARENT_SLUG,
			'',
			'dashicons-groups',
			self::POSITION
		);

		/**
		 * Fires after the top-level menu exists, before submenus are added.
		 *
		 * Modules add their screens here with `add_submenu_page()` against
		 * {@see Menu::PARENT_SLUG}.
		 *
		 * @since 0.1.0
		 *
		 * @param string         $parent_slug Parent menu slug.
		 * @param ModuleRegistry $modules     Module registry.
		 */
		do_action( 'ofbcore_admin_menu', self::PARENT_SLUG, $this->modules );
	}

	/**
	 * Add a Settings shortcut to the plugin's row on the Plugins screen.
	 *
	 * @param string[] $links Existing action links.
	 * @return string[]
	 */
	public function add_action_links( array $links ): array {
		if ( ! current_user_can( CapabilityRegistry::MANAGE_SETTINGS ) ) {
			return $links;
		}

		array_unshift(
			$links,
			sprintf(
				'<a href="%s">%s</a>',
				esc_url( admin_url( 'admin.php?page=' . self::PARENT_SLUG ) ),
				esc_html__( 'Settings', 'wpfy-b2b-wholesale' )
			)
		);

		return $links;
	}

	/**
	 * Claim the landing slug only if nothing else did.
	 *
	 * The settings screen normally registers a submenu against the parent slug
	 * and becomes the landing screen. If it could not — its module is gone, or
	 * it fatalled while registering — the slug has no callback at all and the
	 * menu item leads to an empty page. This runs last and fills that gap with
	 * an explanation.
	 *
	 * @return void
	 */
	public function add_fallback(): void {
		global $submenu;

		$claimed = false;

		foreach ( (array) ( $submenu[ self::PARENT_SLUG ] ?? array() ) as $item ) {
			if ( isset( $item[2] ) && self::PARENT_SLUG === $item[2] ) {
				$claimed = true;
				break;
			}
		}

		if ( $claimed ) {
			return;
		}

		add_submenu_page(
			self::PARENT_SLUG,
			__( 'wpfy B2B Wholesale', 'wpfy-b2b-wholesale' ),
			__( 'wpfy B2B Wholesale', 'wpfy-b2b-wholesale' ),
			CapabilityRegistry::MANAGE_SETTINGS,
			self::PARENT_SLUG,
			array( $this, 'render_fallback' )
		);
	}

	/**
	 * Explain an unreachable settings screen.
	 *
	 * Only registered by {@see Menu::add_fallback()} when the settings screen
	 * did not claim the landing slug, so a missing screen degrades to a
	 * sentence rather than a blank page.
	 *
	 * @return void
	 */
	public function render_fallback(): void {
		if ( ! current_user_can( CapabilityRegistry::MANAGE_SETTINGS ) ) {
			wp_die( esc_html__( 'You do not have permission to manage wpfy B2B Wholesale.', 'wpfy-b2b-wholesale' ), 403 );
		}

		printf(
			'<div class="wrap"><h1>%s</h1><p>%s</p></div>',
			esc_html__( 'wpfy B2B Wholesale', 'wpfy-b2b-wholesale' ),
			esc_html__( 'The settings screen could not be loaded.', 'wpfy-b2b-wholesale' )
		);
	}
}
