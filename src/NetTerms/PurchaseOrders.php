<?php
/**
 * Purchase order references.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms;

use OFB\Core\Companies\Company;
use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * The customer's own reference for an order.
 *
 * A purchase order number is the buyer's internal identifier, not the shop's.
 * It exists because their accounts payable department matches invoices against
 * POs and will not pay one that carries no reference they recognise — so for
 * some customers it is compulsory, and demanding it from customers who have no
 * PO system at all is a good way to lose the sale.
 *
 * Which is why "required" is a property of the company rather than a store
 * setting. The store setting only decides the default for companies that have
 * not been told otherwise.
 */
final class PurchaseOrders {

	/**
	 * Order meta the reference is stored under.
	 */
	public const META = '_ofbcore_po_reference';

	/**
	 * Longest reference accepted.
	 */
	private const MAX_LENGTH = 64;

	/**
	 * Wire the hooks that show it outside checkout.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_store_api_checkout_update_order_from_request', array( $this, 'capture_from_store_api' ), 10, 2 );
		add_action( 'woocommerce_admin_order_data_after_billing_address', array( $this, 'render_admin' ) );
		add_filter( 'woocommerce_get_order_item_totals', array( $this, 'add_to_totals' ), 10, 2 );
		add_filter( 'woocommerce_email_order_meta_fields', array( $this, 'add_to_email' ), 10, 3 );
	}

	/**
	 * Whether this company has to give a reference.
	 *
	 * @param Company|null $company The company.
	 * @return bool
	 */
	public function is_required( ?Company $company ): bool {
		$required = $company instanceof Company
			? $company->po_required
			: false;

		/**
		 * Filters whether a purchase order reference is compulsory.
		 *
		 * @since 0.7.0
		 *
		 * @param bool         $required Whether it is required.
		 * @param Company|null $company  The company.
		 */
		return (bool) apply_filters( 'ofbcore_po_reference_required', $required, $company );
	}

	/**
	 * Render the field on the classic checkout.
	 *
	 * @param Company|null $company The company.
	 * @return void
	 */
	public function render_field( ?Company $company ): void {
		$required = $this->is_required( $company );

		printf(
			'<p class="form-row form-row-wide ofbcore-po-field"><label for="%1$s">%2$s%3$s</label>
			<input type="text" class="input-text" name="%1$s" id="%1$s" maxlength="%4$d" value="%5$s" autocomplete="off" %6$s /><span class="description">%7$s</span></p>',
			esc_attr( Gateway::PO_FIELD ),
			esc_html__( 'Your purchase order reference', 'wpfy-b2b-wholesale' ),
			$required ? '&nbsp;<abbr class="required" title="' . esc_attr__( 'required', 'wpfy-b2b-wholesale' ) . '">*</abbr>' : '',
			(int) self::MAX_LENGTH,
			esc_attr( $this->submitted() ),
			$required ? 'required="required"' : '',
			esc_html(
				$required
					? __( 'Your account is set up to need one. It goes on the invoice.', 'wpfy-b2b-wholesale' )
					: __( 'Optional. If you give one, it goes on the invoice.', 'wpfy-b2b-wholesale' )
			)
		);
	}

	/**
	 * The reference as submitted with this request.
	 *
	 * Two routes lead here, and neither reads unverified input:
	 *
	 * - The classic checkout posts a form. Its nonce is verified here, before
	 *   the field is read, so this cannot be reached by a forged request.
	 * - The block checkout sends payment data through the Store API, which
	 *   authenticates the request itself and never carries a form nonce.
	 *   `capture_from_store_api()` stores the reference on the order as it is
	 *   created, and it is read back from the order here.
	 *
	 * @param WC_Order|null $order The order, once there is one.
	 * @return string
	 */
	public function submitted( ?WC_Order $order = null ): string {
		$raw = $this->posted_reference();

		if ( '' === $raw ) {
			$order = $order ?? $this->draft_order();

			if ( $order instanceof WC_Order ) {
				$raw = (string) $order->get_meta( self::META );
			}
		}

		return $this->clean( $raw );
	}

	/**
	 * The block checkout's draft order for this shopper, if there is one.
	 *
	 * WooCommerce validates a payment method's fields without handing over the
	 * order, but it keeps the draft order's id in the session.
	 *
	 * @return WC_Order|null
	 */
	private function draft_order(): ?WC_Order {
		if ( ! function_exists( 'WC' ) || null === WC()->session ) {
			return null;
		}

		$order_id = absint( WC()->session->get( 'store_api_draft_order', 0 ) );
		$order    = $order_id > 0 ? wc_get_order( $order_id ) : null;

		return $order instanceof WC_Order ? $order : null;
	}

	/**
	 * The reference in a nonce-verified classic checkout or pay-page post.
	 *
	 * @return string
	 */
	private function posted_reference(): string {
		if ( ! $this->has_valid_checkout_nonce() ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by has_valid_checkout_nonce() above.
		if ( ! isset( $_POST[ Gateway::PO_FIELD ] ) || ! is_scalar( $_POST[ Gateway::PO_FIELD ] ) ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by has_valid_checkout_nonce() above.
		return sanitize_text_field( wp_unslash( (string) $_POST[ Gateway::PO_FIELD ] ) );
	}

	/**
	 * Whether the request carries one of WooCommerce's checkout nonces.
	 *
	 * @return bool
	 */
	private function has_valid_checkout_nonce(): bool {
		$checks = array(
			'woocommerce-process-checkout-nonce' => 'woocommerce-process_checkout',
			'woocommerce-pay-nonce'              => 'woocommerce-pay',
		);

		foreach ( $checks as $field => $action ) {
			// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This is the nonce being read.
			$nonce = isset( $_POST[ $field ] ) && is_scalar( $_POST[ $field ] ) ? sanitize_key( wp_unslash( (string) $_POST[ $field ] ) ) : '';

			if ( '' !== $nonce && false !== wp_verify_nonce( $nonce, $action ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Keep the reference a block checkout sent, on the order it created.
	 *
	 * The Store API hands the payment method's own fields over in the request
	 * it passes to this action, which it has already authenticated. Nothing is
	 * read from the superglobals.
	 *
	 * @param mixed $order   The order being built.
	 * @param mixed $request The Store API request.
	 * @return void
	 */
	public function capture_from_store_api( $order, $request ): void {
		if ( ! $order instanceof WC_Order || ! is_object( $request ) || ! method_exists( $request, 'get_param' ) ) {
			return;
		}

		$payment_method = (string) $request->get_param( 'payment_method' );

		if ( Gateway::ID !== $payment_method ) {
			return;
		}

		$data = $request->get_param( 'payment_data' );

		if ( ! is_array( $data ) ) {
			return;
		}

		foreach ( $data as $entry ) {
			if ( ! is_array( $entry ) || ( $entry['key'] ?? '' ) !== Gateway::PO_FIELD || ! isset( $entry['value'] ) || ! is_scalar( $entry['value'] ) ) {
				continue;
			}

			$order->update_meta_data( self::META, $this->clean( sanitize_text_field( (string) $entry['value'] ) ) );
			$order->save_meta_data();

			return;
		}
	}

	/**
	 * Why the submitted reference will not do, if it will not.
	 *
	 * @param Company|null  $company The company.
	 * @param WC_Order|null $order   The order, once there is one.
	 * @return WP_Error|null
	 */
	public function problem_with_submitted( ?Company $company, ?WC_Order $order = null ): ?WP_Error {
		$reference = $this->submitted( $order );

		if ( '' === $reference && $this->is_required( $company ) ) {
			return new WP_Error(
				'ofbcore_po_required',
				__( 'Your account needs a purchase order reference on every order. Please add yours to pay on account.', 'wpfy-b2b-wholesale' )
			);
		}

		return null;
	}

	/**
	 * Store the reference on an order.
	 *
	 * @param WC_Order     $order   The order.
	 * @param Company|null $company The company.
	 * @return void
	 */
	public function save_to_order( WC_Order $order, ?Company $company = null ): void {
		$reference = $this->submitted( $order );

		if ( '' === $reference ) {
			return;
		}

		$order->update_meta_data( self::META, $reference );

		/**
		 * Fires when a purchase order reference is stored on an order.
		 *
		 * @since 0.7.0
		 *
		 * @param string       $reference The reference.
		 * @param WC_Order     $order     The order.
		 * @param Company|null $company   The company.
		 */
		do_action( 'ofbcore_after_po_reference_saved', $reference, $order, $company );
	}

	/**
	 * The reference on an order.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	public function for_order( WC_Order $order ): string {
		return (string) $order->get_meta( self::META );
	}

	/**
	 * Show it on the admin order screen.
	 *
	 * @param mixed $order The order.
	 * @return void
	 */
	public function render_admin( $order ): void {
		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$reference = $this->for_order( $order );

		if ( '' === $reference ) {
			return;
		}

		printf(
			'<p><strong>%s</strong><br />%s</p>',
			esc_html__( 'Purchase order reference', 'wpfy-b2b-wholesale' ),
			esc_html( $reference )
		);
	}

	/**
	 * Add it to the order totals table, where the customer will look for it.
	 *
	 * @param array<string, array<string, string>> $rows  Total rows.
	 * @param mixed                                $order The order.
	 * @return array<string, array<string, string>>
	 */
	public function add_to_totals( $rows, $order = null ): array {
		$rows = (array) $rows;

		if ( ! $order instanceof WC_Order ) {
			return $rows;
		}

		$reference = $this->for_order( $order );

		if ( '' === $reference ) {
			return $rows;
		}

		$rows['ofbcore_po'] = array(
			'label' => __( 'Your reference:', 'wpfy-b2b-wholesale' ),
			'value' => esc_html( $reference ),
		);

		return $rows;
	}

	/**
	 * Add it to order emails.
	 *
	 * @param array<string, array<string, string>> $fields        Meta fields.
	 * @param bool                                 $sent_to_admin Whether this is the shop's copy.
	 * @param mixed                                $order         The order.
	 * @return array<string, array<string, string>>
	 */
	public function add_to_email( $fields, $sent_to_admin = false, $order = null ): array {
		$fields = (array) $fields;

		if ( ! $order instanceof WC_Order ) {
			return $fields;
		}

		$reference = $this->for_order( $order );

		if ( '' === $reference ) {
			return $fields;
		}

		$fields['ofbcore_po'] = array(
			'label' => __( 'Your purchase order reference', 'wpfy-b2b-wholesale' ),
			'value' => $reference,
		);

		return $fields;
	}

	/**
	 * Normalise a reference.
	 *
	 * @param string $raw Whatever was typed.
	 * @return string
	 */
	private function clean( string $raw ): string {
		$clean = sanitize_text_field( trim( $raw ) );

		if ( function_exists( 'mb_substr' ) ) {
			return mb_substr( $clean, 0, self::MAX_LENGTH );
		}

		return substr( $clean, 0, self::MAX_LENGTH );
	}
}
