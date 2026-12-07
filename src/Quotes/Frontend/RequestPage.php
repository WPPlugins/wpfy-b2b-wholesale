<?php
/**
 * Standalone request form for things not in the catalogue.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes\Frontend;

use OFB\Core\Quotes\QuotesModule;

defined( 'ABSPATH' ) || exit;

/**
 * "Tell us what you need."
 *
 * No product association at all: a description, a quantity, and a file. This is
 * how most trade enquiries actually start — someone has a drawing, or a broken
 * part, or a line from a bill of materials, and no idea what the shop calls it.
 *
 * Adds to the basket rather than submitting straight away, so a free-text line
 * and three catalogue lines can go off as one request instead of four.
 */
final class RequestPage {

	/**
	 * Nonce action for the form.
	 */
	private const NONCE = 'ofbcore_quote_request';

	/**
	 * Constructor.
	 *
	 * @param QuotesModule $module Quotes module.
	 */
	public function __construct( private readonly QuotesModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_shortcode( 'ofbcore_quote_request', array( $this, 'render' ) );
		add_action( 'template_redirect', array( $this, 'handle' ) );
	}

	/**
	 * Render the form.
	 *
	 * @return string
	 */
	public function render(): string {
		if ( ! $this->module->can_gather() ) {
			return $this->module->templates()->get(
				'quotes/sign-in.php',
				array(
					'message'   => __( 'Please sign in to ask us for a price.', 'wpfy-b2b-wholesale' ),
					'login_url' => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'myaccount' ) : wp_login_url(),
				)
			);
		}

		return $this->module->templates()->get(
			'quotes/request-form.php',
			array(
				'nonce_action' => self::NONCE,
				'form_action'  => $this->module->request_url(),
				'basket_url'   => $this->module->basket_url(),
				'basket_count' => $this->module->basket()->count(),
			)
		);
	}

	/**
	 * Handle a submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! isset( $_POST['ofbcore_request_action'] ) ) {
			return;
		}

		if ( ! $this->module->can_gather() ) {
			$this->notice( __( 'Please sign in to request a quote.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce( $this->module->request_url() );
		}

		check_admin_referer( self::NONCE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified above.
		$description = isset( $_POST['description'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['description'] ) ) : '';
		$sku         = isset( $_POST['sku_text'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['sku_text'] ) ) : '';
		$qty         = isset( $_POST['qty'] ) ? max( 1, absint( wp_unslash( $_POST['qty'] ) ) ) : 1;
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		if ( '' === trim( $description ) ) {
			$this->notice( __( 'Tell us what you are looking for and we will price it.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce( $this->module->request_url() );
		}

		$this->module->basket()->add_custom( $description, $qty, $sku );

		$this->notice( __( 'Added to your quote basket. Add anything else you need, then send it over.', 'wpfy-b2b-wholesale' ) );

		$this->bounce( $this->module->basket_url() );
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
	 * Redirect, so a refresh does not resubmit.
	 *
	 * @param string $url Where to go.
	 * @return never
	 */
	private function bounce( string $url ): void {
		wp_safe_redirect( $url );

		exit;
	}
}
