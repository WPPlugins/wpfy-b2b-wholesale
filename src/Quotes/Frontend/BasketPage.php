<?php
/**
 * The quote basket page.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes\Frontend;

use OFB\Core\Quotes\Quote;
use OFB\Core\Quotes\QuotesModule;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Where someone reviews what they have gathered and sends it.
 *
 * The last stop before a request becomes a real row a seller has to answer, so
 * it is also where the guest email is asked for and where files can be added.
 */
final class BasketPage {

	/**
	 * Nonce action for the forms here.
	 */
	private const NONCE = 'ofbcore_quote_basket';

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
		add_shortcode( 'ofbcore_quote_basket', array( $this, 'render' ) );
		add_action( 'template_redirect', array( $this, 'handle' ) );
	}

	/**
	 * Render the basket.
	 *
	 * @return string
	 */
	public function render(): string {
		$basket = $this->module->basket();

		return $this->module->templates()->get(
			'quotes/basket.php',
			array(
				'lines'        => $this->lines(),
				'is_empty'     => $basket->is_empty(),
				'allow_guests' => $this->module->allows_guests(),
				'logged_in'    => is_user_logged_in(),
				'request_url'  => $this->module->request_url(),
				'shop_url'     => function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ),
				'nonce_action' => self::NONCE,
				'form_action'  => $this->module->basket_url(),
				'max_upload'   => \OFB\Core\Quotes\Attachments::max_size(),
			)
		);
	}

	/**
	 * The basket's lines, resolved for display.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private function lines(): array {
		$lines = array();

		foreach ( $this->module->basket()->lines() as $index => $line ) {
			$product_id = (int) ( $line['product_id'] ?? 0 );
			$product    = $product_id > 0 && function_exists( 'wc_get_product' ) ? wc_get_product( $product_id ) : null;

			$lines[] = array(
				'index'       => $index,
				'product'     => $product instanceof \WC_Product ? $product : null,
				'name'        => $product ? $product->get_name() : (string) ( $line['description'] ?? __( 'Unnamed item', 'wpfy-b2b-wholesale' ) ),
				'sku'         => $product && '' !== $product->get_sku() ? $product->get_sku() : (string) ( $line['sku_text'] ?? '' ),
				'description' => (string) ( $line['description'] ?? '' ),
				'qty'         => max( 1, (int) ( $line['qty'] ?? 1 ) ),
			);
		}

		return $lines;
	}

	/**
	 * Handle a submission.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! isset( $_POST['ofbcore_basket_action'] ) ) {
			return;
		}

		check_admin_referer( self::NONCE );

		$action = sanitize_key( wp_unslash( (string) $_POST['ofbcore_basket_action'] ) );
		$basket = $this->module->basket();

		if ( 'update' === $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing, WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Verified above; every value is cast through absint() on the next line.
			$quantities = isset( $_POST['qty'] ) && is_array( $_POST['qty'] ) ? array_map( 'absint', wp_unslash( $_POST['qty'] ) ) : array();

			foreach ( $quantities as $index => $qty ) {
				$basket->set_quantity( (int) $index, (int) $qty );
			}

			$this->notice( __( 'Your quote basket has been updated.', 'wpfy-b2b-wholesale' ) );

			$this->bounce();
		}

		if ( 'remove' === $action ) {
			$basket->remove( isset( $_POST['line'] ) ? absint( wp_unslash( $_POST['line'] ) ) : -1 );

			$this->notice( __( 'That line was removed.', 'wpfy-b2b-wholesale' ) );

			$this->bounce();
		}

		if ( 'submit' === $action ) {
			$this->submit();
		}

		$this->bounce();
	}

	/**
	 * Turn the basket into a request.
	 *
	 * @return never
	 */
	private function submit(): void {
		$basket = $this->module->basket();

		if ( $basket->is_empty() ) {
			$this->notice( __( 'There is nothing in your quote basket.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce();
		}

		if ( ! is_user_logged_in() && ! $this->module->allows_guests() ) {
			$this->notice( __( 'Please sign in to request a quote.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce();
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified by the caller.
		$notes = isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['notes'] ) ) : '';
		$email = isset( $_POST['guest_email'] ) ? sanitize_email( wp_unslash( (string) $_POST['guest_email'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$attachments = $this->collect_attachments();

		if ( $attachments instanceof WP_Error ) {
			$this->notice( $attachments->get_error_message(), 'error' );

			$this->bounce();
		}

		$quote = $this->module->manager()->submit( $basket->to_items(), $notes, $attachments, $email );

		if ( $quote instanceof WP_Error ) {
			$this->notice( $quote->get_error_message(), 'error' );

			$this->bounce();
		}

		$basket->clear();

		$this->notice(
			sprintf(
				/* translators: %s: a quote reference, e.g. Q-00007. */
				__( 'Thank you — your request %s is with us. We will email you as soon as it is priced.', 'wpfy-b2b-wholesale' ),
				$quote->reference()
			)
		);

		// The guest key is only in memory at this point; putting it in the
		// redirect means they reach their quote without waiting on an email.
		wp_safe_redirect( $this->module->quote_url( $quote, $quote->is_guest() ? $quote->guest_access_key : '' ) );

		exit;
	}

	/**
	 * Take any uploaded files.
	 *
	 * @return array<int, array<string, mixed>>|WP_Error
	 */
	private function collect_attachments(): array|WP_Error {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- The nonce for this request is verified in handle(), which is the only caller.
		if ( empty( $_FILES['attachments'] ) || ! is_array( $_FILES['attachments']['name'] ?? null ) ) {
			return array();
		}

		$stored = array();
		$files  = $_FILES['attachments']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- Each field is sanitised in Attachments::store().

		foreach ( array_keys( $files['name'] ) as $index ) {
			if ( '' === (string) $files['name'][ $index ] ) {
				continue;
			}

			$record = $this->module->attachments()->store(
				array(
					'name'     => sanitize_file_name( wp_unslash( (string) $files['name'][ $index ] ) ),
					'tmp_name' => sanitize_text_field( wp_unslash( (string) $files['tmp_name'][ $index ] ) ),
					'size'     => (int) $files['size'][ $index ],
				)
			);

			if ( $record instanceof WP_Error ) {
				return $record;
			}

			$stored[] = $record;
		}
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		return $stored;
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
	 * Back to the basket, so a refresh does not resubmit.
	 *
	 * @return never
	 */
	private function bounce(): void {
		wp_safe_redirect( $this->module->basket_url() );

		exit;
	}
}
