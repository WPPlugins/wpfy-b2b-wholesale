<?php
/**
 * The rep's company switcher.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Reps\Frontend;

use OFB\Core\Reps\RepsModule;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Where a rep picks the company they are ordering for.
 *
 * Lives in the account area rather than the admin, because a rep placing an
 * order does it on the storefront — with the customer's prices, the customer's
 * quote basket and the customer's credit — and sending them to wp-admin to
 * choose and then back out again would be a worse tool than the telephone they
 * are already holding.
 */
final class Switcher {

	/**
	 * Account endpoint slug.
	 */
	private const ENDPOINT = 'order-for';

	/**
	 * Nonce action for switching.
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
		add_action( 'init', array( $this, 'add_endpoint' ) );
		add_filter( 'woocommerce_get_query_vars', array( $this, 'add_query_var' ) );
		add_filter( 'woocommerce_account_menu_items', array( $this, 'add_menu_item' ) );
		add_action( 'woocommerce_account_' . self::ENDPOINT . '_endpoint', array( $this, 'render' ) );

		add_action( 'template_redirect', array( $this, 'handle' ) );

		add_shortcode( 'ofbcore_rep_switcher', array( $this, 'shortcode' ) );
	}

	/**
	 * The endpoint slug, filterable.
	 *
	 * @return string
	 */
	public static function endpoint(): string {
		/**
		 * Filters the account endpoint the switcher lives on.
		 *
		 * @since 0.8.0
		 *
		 * @param string $endpoint Endpoint slug.
		 */
		return (string) apply_filters( 'ofbcore_rep_switcher_endpoint', self::ENDPOINT );
	}

	/**
	 * Register the account endpoint.
	 *
	 * @return void
	 */
	public function add_endpoint(): void {
		add_rewrite_endpoint( self::endpoint(), EP_ROOT | EP_PAGES );
	}

	/**
	 * Tell WooCommerce about the query var.
	 *
	 * @param array<string, string> $vars Query vars.
	 * @return array<string, string>
	 */
	public function add_query_var( $vars ): array {
		$vars = (array) $vars;

		$vars[ self::endpoint() ] = self::endpoint();

		return $vars;
	}

	/**
	 * Add the menu item, but only for someone who can use it.
	 *
	 * @param array<string, string> $items Menu items.
	 * @return array<string, string>
	 */
	public function add_menu_item( $items ): array {
		$items = (array) $items;

		if ( ! $this->module->session()->is_rep() ) {
			return $items;
		}

		$new = array();

		foreach ( $items as $key => $label ) {
			if ( 'customer-logout' === $key ) {
				$new[ self::endpoint() ] = __( 'Order for a customer', 'wpfy-b2b-wholesale' );
			}

			$new[ $key ] = $label;
		}

		if ( ! isset( $new[ self::endpoint() ] ) ) {
			$new[ self::endpoint() ] = __( 'Order for a customer', 'wpfy-b2b-wholesale' );
		}

		return $new;
	}

	/**
	 * The switcher, as a shortcode for themes that want it elsewhere.
	 *
	 * @return string
	 */
	public function shortcode(): string {
		ob_start();

		$this->render();

		return (string) ob_get_clean();
	}

	/**
	 * Render the screen.
	 *
	 * @return void
	 */
	public function render(): void {
		$session = $this->module->session();

		if ( ! $session->is_rep() ) {
			$this->module->templates()->render(
				'reps/no-access.php',
				array( 'message' => __( 'Ordering on a customer’s behalf is not available on your account.', 'wpfy-b2b-wholesale' ) )
			);

			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only search term on a screen the capability check above already guards.
		$search = isset( $_GET['company_search'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['company_search'] ) ) : '';

		$this->module->templates()->render(
			'reps/switcher.php',
			array(
				'acting'       => $session->acting_company(),
				'recent'       => $session->recent(),
				'results'      => '' !== $search ? $session->searchable( $search ) : array(),
				'search'       => $search,
				'searched'     => '' !== $search,
				'withheld'     => $this->module->withheld_labels(),
				'allowed'      => $this->module->allowed_labels(),
				'nonce_action' => self::NONCE,
				'form_action'  => $this->url(),
				'shop_url'     => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ),
			)
		);
	}

	/**
	 * Handle a switch or an exit.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! isset( $_POST['ofbcore_rep_action'] ) ) {
			return;
		}

		// Capability first, nonce second. A valid nonce from someone who is not
		// a rep is still not permission to become one.
		if ( ! $this->module->session()->is_rep() ) {
			$this->notice( __( 'You do not have permission to order on a company’s behalf.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce();
		}

		check_admin_referer( self::NONCE );

		$action = sanitize_key( wp_unslash( (string) $_POST['ofbcore_rep_action'] ) );

		if ( 'exit' === $action ) {
			$this->module->session()->exit_context();

			$this->notice( __( 'You are ordering as yourself again. Your basket has been emptied.', 'wpfy-b2b-wholesale' ) );

			$this->bounce();
		}

		if ( 'switch' !== $action ) {
			$this->bounce();
		}

		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;

		$result = $this->module->session()->switch_to( $company_id );

		if ( $result instanceof WP_Error ) {
			$this->notice( $result->get_error_message(), 'error' );

			$this->bounce();
		}

		$this->notice(
			sprintf(
				/* translators: %s: a company name. */
				__( 'You are now ordering for %s. Prices, quotes and credit are theirs, and every order will say you placed it.', 'wpfy-b2b-wholesale' ),
				$result->name
			)
		);

		// Straight to the catalogue: the rep switched in order to order, and
		// bouncing them back to the switcher they just used is a wasted click.
		wp_safe_redirect(
			function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' )
		);

		exit;
	}

	/**
	 * The switcher's own URL.
	 *
	 * @return string
	 */
	public function url(): string {
		if ( function_exists( 'wc_get_account_endpoint_url' ) ) {
			return wc_get_account_endpoint_url( self::endpoint() );
		}

		return home_url( '/' );
	}

	/**
	 * Show a message on the next page.
	 *
	 * @param string $message Message.
	 * @param string $type    WooCommerce notice type.
	 * @return void
	 */
	private function notice( string $message, string $type = 'success' ): void {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $message, $type );
		}
	}

	/**
	 * Back to the switcher, so a refresh does not resubmit.
	 *
	 * @return never
	 */
	private function bounce(): void {
		wp_safe_redirect( $this->url() );

		exit;
	}
}
