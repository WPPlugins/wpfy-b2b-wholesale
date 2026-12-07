<?php
/**
 * The "you are ordering for…" banner.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Reps\Frontend;

use OFB\Core\Companies\Company;
use OFB\Core\Reps\RepsModule;

defined( 'ABSPATH' ) || exit;

/**
 * A standing reminder of whose account the rep is in.
 *
 * The most expensive mistake this feature can cause is a rep forgetting they
 * are switched and placing their own order — or the next order — against
 * somebody else's account and credit. Nothing about a switched storefront looks
 * different otherwise: the prices are simply different numbers, and a rep who
 * does this all day will not notice.
 *
 * So the banner is on every page, not just the account area, and carries the
 * way out with it. It is deliberately hard to miss and deliberately impossible
 * to dismiss — a banner with a close button is a banner that gets closed, and
 * then the reminder is gone exactly when it matters.
 */
final class Banner {

	/**
	 * Nonce action for the exit control.
	 */
	private const NONCE = 'ofbcore_rep_switch';

	/**
	 * Constructor.
	 *
	 * @param RepsModule $module Reps module.
	 */
	public function __construct( private readonly RepsModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'wp_body_open', array( $this, 'render' ), 5 );

		// Themes predating `wp_body_open` are still common on client sites, and
		// a banner that silently fails to appear on one of them is worse than
		// no banner at all.
		add_action( 'wp_footer', array( $this, 'render_fallback' ), 5 );

		add_action( 'admin_notices', array( $this, 'render_admin' ) );
		add_action( 'admin_bar_menu', array( $this, 'add_admin_bar' ), 100 );
	}

	/**
	 * Render the banner.
	 *
	 * @return void
	 */
	public function render(): void {
		$company = $this->company();

		if ( ! $company instanceof Company ) {
			return;
		}

		$this->module->rendered_banner( true );

		$this->module->templates()->render(
			'reps/banner.php',
			array(
				'company'      => $company,
				'nonce_action' => self::NONCE,
				'form_action'  => $this->module->switcher()->url(),
				'switch_url'   => $this->module->switcher()->url(),
			)
		);
	}

	/**
	 * Render in the footer when the theme never opened its body for us.
	 *
	 * @return void
	 */
	public function render_fallback(): void {
		if ( $this->module->rendered_banner() ) {
			return;
		}

		$this->render();
	}

	/**
	 * The same warning inside wp-admin.
	 *
	 * The notice appears on order screens, where a switched rep needs it.
	 *
	 * @return void
	 */
	public function render_admin(): void {
		$screen = get_current_screen();
		if ( ! $screen || ! in_array( $screen->id, array( 'shop_order', 'edit-shop_order', wc_get_page_screen_id( 'shop-order' ) ), true ) ) {
			return;
		}

		$company = $this->company();

		if ( ! $company instanceof Company ) {
			return;
		}

		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %s: a company name. */
					__( 'You are currently ordering on behalf of %s.', 'wpfy-b2b-wholesale' ),
					$company->name
				)
			),
			esc_url( $this->module->switcher()->url() ),
			esc_html__( 'Stop', 'wpfy-b2b-wholesale' )
		);
	}

	/**
	 * Add it to the admin bar, which follows the rep everywhere.
	 *
	 * @param mixed $bar The admin bar.
	 * @return void
	 */
	public function add_admin_bar( $bar ): void {
		$company = $this->company();

		if ( ! $company instanceof Company || ! is_object( $bar ) || ! method_exists( $bar, 'add_node' ) ) {
			return;
		}

		$bar->add_node(
			array(
				'id'    => 'ofbcore-acting-as',
				'title' => sprintf(
					/* translators: %s: a company name. */
					__( 'Ordering for: %s', 'wpfy-b2b-wholesale' ),
					$company->name
				),
				'href'  => $this->module->switcher()->url(),
				'meta'  => array( 'class' => 'ofbcore-acting-as' ),
			)
		);
	}

	/**
	 * The company being acted for, if any.
	 *
	 * @return Company|null
	 */
	private function company(): ?Company {
		return $this->module->session()->acting_company();
	}
}
