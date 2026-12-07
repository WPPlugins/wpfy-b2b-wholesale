<?php
/**
 * Pay on account gateway.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms;

use Exception;
use OFB\Core\Companies\Company;
use WC_Order;
use WC_Payment_Gateway;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * "Pay on account" — the trade counter's oldest payment method.
 *
 * The customer does not pay now. They have an agreed credit limit, the order
 * consumes part of it, an invoice follows, and the shop records the payment
 * when it arrives. Everything that makes this different from a card gateway
 * comes down to one thing: the money has not moved, so the risk is the shop's,
 * and the limit is the only thing managing it.
 *
 * Availability and affordability are deliberately separate questions. The
 * gateway stays **visible** to any company with an account, even when the cart
 * is too big for what is left on it, and refuses at validation with a message
 * naming the figures. A payment method that silently disappears when the basket
 * grows is the single most confusing thing a B2B checkout can do — the buyer
 * has no idea what changed and no way to find out.
 */
final class Gateway extends WC_Payment_Gateway {

	/**
	 * Gateway identifier, as WooCommerce stores it on the order.
	 */
	public const ID = 'ofbcore_net_terms';

	/**
	 * Checkout field carrying the customer's purchase order reference.
	 */
	public const PO_FIELD = 'ofbcore_po_reference';

	/**
	 * The module, resolved lazily so construction stays side-effect free.
	 *
	 * @var NetTermsModule|null
	 */
	private ?NetTermsModule $module = null;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->id                 = self::ID;
		$this->method_title       = __( 'Pay on account (net terms)', 'wpfy-b2b-wholesale' );
		$this->method_description = __( 'Lets approved companies place orders against an agreed credit limit and pay on invoice. Limits are set on each company under wpfy B2B Wholesale → Companies.', 'wpfy-b2b-wholesale' );
		$this->has_fields         = true;
		$this->supports           = array( 'products' );

		$this->init_form_fields();
		$this->init_settings();

		$this->title       = $this->get_option( 'title' );
		$this->description = $this->get_option( 'description' );
		$this->enabled     = $this->get_option( 'enabled' );

		add_action(
			'woocommerce_update_options_payment_gateways_' . $this->id,
			// Wrapped rather than passed directly: process_admin_options()
			// returns a bool, and an action callback must return nothing.
			function (): void {
				$this->process_admin_options();
			}
		);
	}

	/**
	 * The module this gateway belongs to.
	 *
	 * WooCommerce constructs gateways whenever it feels like it, including on
	 * requests where OFB Core is not otherwise involved, so this is resolved on
	 * demand rather than injected.
	 *
	 * @return NetTermsModule|null
	 */
	private function module(): ?NetTermsModule {
		if ( $this->module instanceof NetTermsModule ) {
			return $this->module;
		}

		$module = function_exists( 'ofbcore' ) ? ofbcore()->modules()->get( NetTermsModule::ID ) : null;

		if ( ! $module instanceof NetTermsModule || ! ofbcore()->modules()->is_active( NetTermsModule::ID ) ) {
			return null;
		}

		$this->module = $module;

		return $this->module;
	}

	/**
	 * The settings shown on WooCommerce's own Payments screen.
	 *
	 * Kept to what is genuinely a gateway concern — whether it is on and how it
	 * is worded. Terms, invoicing and per-company limits live where the rest of
	 * OFB Core's settings live, because they are not payment settings.
	 *
	 * @return void
	 */
	public function init_form_fields(): void {
		$this->form_fields = array(
			'enabled'      => array(
				'title'   => __( 'Enable', 'wpfy-b2b-wholesale' ),
				'type'    => 'checkbox',
				'label'   => __( 'Let approved companies pay on account', 'wpfy-b2b-wholesale' ),
				'default' => 'no',
			),
			'title'        => array(
				'title'       => __( 'Title', 'wpfy-b2b-wholesale' ),
				'type'        => 'text',
				'description' => __( 'What the customer sees at checkout.', 'wpfy-b2b-wholesale' ),
				'default'     => __( 'Pay on account', 'wpfy-b2b-wholesale' ),
				'desc_tip'    => true,
			),
			'description'  => array(
				'title'       => __( 'Description', 'wpfy-b2b-wholesale' ),
				'type'        => 'textarea',
				'description' => __( 'Shown under the title. The customer’s own balance is added to this automatically.', 'wpfy-b2b-wholesale' ),
				'default'     => __( 'Charge this order to your account and pay against the invoice.', 'wpfy-b2b-wholesale' ),
			),
			'instructions' => array(
				'title'       => __( 'Instructions', 'wpfy-b2b-wholesale' ),
				'type'        => 'textarea',
				'description' => __( 'Added to the order confirmation page and email.', 'wpfy-b2b-wholesale' ),
				'default'     => __( 'Your invoice will follow. Please quote the invoice number when you pay.', 'wpfy-b2b-wholesale' ),
			),
		);
	}

	/**
	 * Whether to offer this gateway on this checkout.
	 *
	 * @return bool
	 */
	public function is_available(): bool {
		if ( 'yes' !== $this->enabled ) {
			return false;
		}

		$module = $this->module();

		if ( null === $module ) {
			return false;
		}

		return $module->credit()->is_eligible( $module->current_company() );
	}

	/**
	 * Title and description, with the customer's own balance in it.
	 *
	 * @return string
	 */
	public function get_description(): string {
		$description = (string) $this->description;
		$module      = $this->module();
		$company     = $module?->current_company();

		if ( $module instanceof NetTermsModule && $company instanceof Company ) {
			$description = trim(
				$description . ' ' . sprintf(
					/* translators: 1: credit still available, 2: the credit limit. */
					__( 'You have %1$s available of a %2$s limit.', 'wpfy-b2b-wholesale' ),
					CreditAccount::money( $module->credit()->available( $company ) ),
					CreditAccount::money( $company->credit_limit )
				)
			);
		}

		return $description;
	}

	/**
	 * The fields shown under the payment method on the classic checkout.
	 *
	 * @return void
	 */
	public function payment_fields(): void {
		$module  = $this->module();
		$company = $module?->current_company();

		if ( ! $module instanceof NetTermsModule || ! $company instanceof Company ) {
			return;
		}

		echo wp_kses_post( wpautop( wptexturize( $this->get_description() ) ) );

		$total     = $this->cart_total();
		$available = $module->credit()->available( $company );

		// Said here as well as at validation, so the buyer knows before they
		// press the button rather than after.
		if ( $total > 0 && $total > $available + 0.00005 ) {
			printf(
				'<p class="ofbcore-credit-warning"><strong>%s</strong></p>',
				esc_html( $module->credit()->shortfall_message( $company, $total ) )
			);
		}

		$module->purchase_orders()->render_field( $company );
	}

	/**
	 * Validate the classic checkout's fields before an order is created.
	 *
	 * @return bool
	 */
	public function validate_fields(): bool {
		$module  = $this->module();
		$company = $module?->current_company();

		if ( ! $module instanceof NetTermsModule || ! $company instanceof Company ) {
			wc_add_notice( __( 'Paying on account is not available on this order.', 'wpfy-b2b-wholesale' ), 'error' );

			return false;
		}

		$problem = $this->problem_with( $module, $company, $this->cart_total() );

		if ( $problem instanceof WP_Error ) {
			wc_add_notice( $problem->get_error_message(), 'error' );

			return false;
		}

		return true;
	}

	/**
	 * Take the order.
	 *
	 * @param int $order_id Order id.
	 * @return array<string, string>
	 * @throws Exception When the order cannot be placed on account.
	 */
	public function process_payment( $order_id ): array {
		$order  = wc_get_order( $order_id );
		$module = $this->module();

		if ( ! $order instanceof WC_Order || ! $module instanceof NetTermsModule ) {
			throw new Exception( esc_html__( 'That order could not be found.', 'wpfy-b2b-wholesale' ) );
		}

		$company = $module->current_company();

		if ( ! $company instanceof Company ) {
			throw new Exception( esc_html__( 'Paying on account is only available to company accounts.', 'wpfy-b2b-wholesale' ) );
		}

		$total = (float) $order->get_total();

		// Checked again here, and not only in validate_fields(), because the
		// block checkout never calls that — and because between validating and
		// arriving here a colleague may have spent the same credit.
		$problem = $this->problem_with( $module, $company, $total, $order );

		if ( $problem instanceof WP_Error ) {
			throw new Exception( esc_html( $problem->get_error_message() ) );
		}

		$module->purchase_orders()->save_to_order( $order, $company );

		// The company is written onto the order before the charge, so that even
		// a failure leaves a record of who this was meant to be for.
		$order->update_meta_data( NetTermsModule::COMPANY_META, (string) $company->id );
		$order->save();

		$charged = $module->credit()->charge( $company, $order, $total );

		if ( $charged instanceof WP_Error ) {
			throw new Exception( esc_html( $charged->get_error_message() ) );
		}

		$order->add_order_note(
			sprintf(
				/* translators: 1: an amount of money, 2: a company name. */
				__( '%1$s charged to %2$s’s credit account.', 'wpfy-b2b-wholesale' ),
				CreditAccount::money( $total ),
				$company->name
			)
		);

		// Not payment_complete(): nothing has been paid. The order is confirmed
		// and owed for, which is a different thing, and recording it as paid
		// would make every revenue report in the shop wrong.
		$order->update_status(
			$module->order_status(),
			__( 'Placed on account.', 'wpfy-b2b-wholesale' )
		);

		wc_reduce_stock_levels( $order->get_id() );

		if ( function_exists( 'WC' ) && null !== WC()->cart ) {
			WC()->cart->empty_cart();
		}

		return array(
			'result'   => 'success',
			'redirect' => $this->get_return_url( $order ),
		);
	}

	/**
	 * Why this order cannot go on account, if it cannot.
	 *
	 * @param NetTermsModule $module  The module.
	 * @param Company        $company The company.
	 * @param float          $total   Order total.
	 * @param WC_Order|null  $order   The order, once there is one.
	 * @return WP_Error|null
	 */
	private function problem_with( NetTermsModule $module, Company $company, float $total, ?WC_Order $order = null ): ?WP_Error {
		if ( ! $module->credit()->is_eligible( $company ) ) {
			return new WP_Error(
				'ofbcore_not_eligible',
				__( 'This account cannot pay on terms at the moment. Please choose another payment method or get in touch.', 'wpfy-b2b-wholesale' )
			);
		}

		$po = $module->purchase_orders()->problem_with_submitted( $company, $order );

		if ( $po instanceof WP_Error ) {
			return $po;
		}

		if ( ! $module->credit()->can_afford( $company, $total ) ) {
			return new WP_Error( 'ofbcore_credit_exceeded', $module->credit()->shortfall_message( $company, $total ) );
		}

		return null;
	}

	/**
	 * What the cart currently comes to.
	 *
	 * @return float
	 */
	private function cart_total(): float {
		if ( ! function_exists( 'WC' ) || null === WC()->cart ) {
			return 0.0;
		}

		return (float) WC()->cart->get_total( 'edit' );
	}

	/**
	 * Add the instructions to the thank-you page.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function thankyou_page( $order_id = 0 ): void {
		$instructions = (string) $this->get_option( 'instructions' );

		if ( '' !== $instructions ) {
			echo wp_kses_post( wpautop( wptexturize( $instructions ) ) );
		}
	}

	/**
	 * Add the instructions to the customer's order email.
	 *
	 * @param mixed $order         The order.
	 * @param bool  $sent_to_admin Whether this is the shop's copy.
	 * @param bool  $plain_text    Whether the email is plain text.
	 * @return void
	 */
	public function email_instructions( $order, $sent_to_admin = false, $plain_text = false ): void {
		$instructions = (string) $this->get_option( 'instructions' );

		if ( '' === $instructions || $sent_to_admin || ! $order instanceof WC_Order ) {
			return;
		}

		if ( self::ID !== $order->get_payment_method() ) {
			return;
		}

		echo wp_kses_post( wpautop( wptexturize( $instructions ) ) . PHP_EOL );
	}
}
