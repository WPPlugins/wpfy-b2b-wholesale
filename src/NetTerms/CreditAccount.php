<?php
/**
 * The credit account service.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms;

use OFB\Core\Companies\Company;
use OFB\Core\NetTerms\Contracts\CreditEntryRepository;
use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Every movement of a company's credit, in one place.
 *
 * Nothing else in the plugin writes `credit_used`, and nothing else writes the
 * ledger. Two rules follow from that, and both matter more than they look:
 *
 * 1. **The balance moves first, the ledger second.** The balance carries the
 *    conditional check that enforces the limit; if it refuses, there was no
 *    movement to record. Writing the ledger first would leave a line claiming
 *    something that never happened.
 * 2. **A charge is written against the order, once.** The order carries
 *    {@see self::CHARGED_META} so a retried payment, a duplicated webhook or an
 *    admin re-saving an order cannot charge a company twice for one order.
 */
final class CreditAccount {

	/**
	 * Order meta recording how much credit that order consumed.
	 *
	 * The amount, not a flag: an order's total can be edited after the fact,
	 * and releasing "the order total" later would give back an amount that was
	 * never taken.
	 */
	public const CHARGED_META = '_ofbcore_credit_charged';

	/**
	 * Constructor.
	 *
	 * @param NetTermsModule        $module  Net terms module.
	 * @param CreditEntryRepository $entries Ledger repository.
	 */
	public function __construct(
		private readonly NetTermsModule $module,
		private readonly CreditEntryRepository $entries
	) {
	}

	/**
	 * Credit still available to a company.
	 *
	 * @param Company $company The company.
	 * @return float
	 */
	public function available( Company $company ): float {
		return $company->available_credit();
	}

	/**
	 * Whether an amount would fit inside a company's remaining credit.
	 *
	 * @param Company $company The company.
	 * @param float   $amount  Amount to test.
	 * @return bool
	 */
	public function can_afford( Company $company, float $amount ): bool {
		$fits = $amount <= $this->available( $company ) + 0.00005;

		/**
		 * Filters whether an amount fits inside a company's remaining credit.
		 *
		 * Where a project puts a grace allowance, a hard stop on certain
		 * customers, or a rule about who may exceed a limit.
		 *
		 * @since 0.7.0
		 *
		 * @param bool    $fits    Whether it fits.
		 * @param Company $company The company.
		 * @param float   $amount  The amount tested.
		 */
		return (bool) apply_filters( 'ofbcore_credit_can_afford', $fits, $company, $amount );
	}

	/**
	 * Whether a company may pay on account at all.
	 *
	 * @param Company|null $company The company, or null for a customer without one.
	 * @return bool
	 */
	public function is_eligible( ?Company $company ): bool {
		$eligible = $company instanceof Company
			&& $company->is_active()
			&& $company->has_credit_account();

		/**
		 * Filters whether a company may pay on account.
		 *
		 * @since 0.7.0
		 *
		 * @param bool         $eligible Whether they may.
		 * @param Company|null $company  The company, if there is one.
		 */
		return (bool) apply_filters( 'ofbcore_can_pay_on_account', $eligible, $company );
	}

	/**
	 * Take credit for an order.
	 *
	 * @param Company  $company The company.
	 * @param WC_Order $order   The order.
	 * @param float    $amount  Amount to take.
	 * @return true|WP_Error
	 */
	public function charge( Company $company, WC_Order $order, float $amount ): bool|WP_Error {
		$order_id = (int) $order->get_id();

		if ( $amount <= 0 ) {
			return new WP_Error( 'ofbcore_credit_zero', __( 'There is nothing to charge on this order.', 'wpfy-b2b-wholesale' ) );
		}

		if ( $this->charged_amount( $order ) > 0 ) {
			// Already taken. Not an error: a retried payment reaching here twice
			// is ordinary, and the right answer is "yes, that is done".
			return true;
		}

		/**
		 * Fires before an order takes credit from a company.
		 *
		 * @since 0.7.0
		 *
		 * @param Company  $company The company.
		 * @param WC_Order $order   The order.
		 * @param float    $amount  Amount about to be taken.
		 */
		do_action( 'ofbcore_before_credit_charge', $company, $order, $amount );

		// Conditional: this is where the limit is actually enforced, in the
		// same statement that moves the balance.
		if ( ! $this->module->companies()->companies()->adjust_credit_used( $company->id, $amount, true ) ) {
			$fresh = $this->module->companies()->companies()->find( $company->id );

			return new WP_Error(
				'ofbcore_credit_exceeded',
				$this->shortfall_message( $fresh instanceof Company ? $fresh : $company, $amount )
			);
		}

		$this->write(
			$company->id,
			CreditEntry::CHARGE,
			$amount,
			$order_id,
			array( 'currency' => $order->get_currency() )
		);

		$order->update_meta_data( self::CHARGED_META, (string) $amount );
		$order->save();

		/**
		 * Fires after an order has taken credit from a company.
		 *
		 * @since 0.7.0
		 *
		 * @param Company  $company The company.
		 * @param WC_Order $order   The order.
		 * @param float    $amount  Amount taken.
		 */
		do_action( 'ofbcore_after_credit_charge', $company, $order, $amount );

		return true;
	}

	/**
	 * Give back the credit an order took.
	 *
	 * @param WC_Order $order  The order.
	 * @param string   $reason Why, for the ledger note.
	 * @return bool Whether anything was released.
	 */
	public function release( WC_Order $order, string $reason = '' ): bool {
		$amount = $this->charged_amount( $order );

		if ( $amount <= 0 ) {
			return false;
		}

		$company_id = $this->module->company_id_for_order( $order );

		if ( $company_id <= 0 ) {
			return false;
		}

		/**
		 * Fires before an order's credit is given back.
		 *
		 * @since 0.7.0
		 *
		 * @param WC_Order $order  The order.
		 * @param float    $amount Amount about to be released.
		 */
		do_action( 'ofbcore_before_credit_release', $order, $amount );

		// Never limit-checked. Giving credit back cannot breach a limit, and
		// refusing would strand the charge on the account for good.
		$this->module->companies()->companies()->adjust_credit_used( $company_id, -$amount, false );

		$this->write(
			$company_id,
			CreditEntry::RELEASE,
			-$amount,
			(int) $order->get_id(),
			array(
				'currency' => $order->get_currency(),
				'notes'    => $reason,
			)
		);

		// Cleared, so a later cancellation of the same order cannot release it
		// a second time.
		$order->delete_meta_data( self::CHARGED_META );
		$order->save();

		/**
		 * Fires after an order's credit has been given back.
		 *
		 * @since 0.7.0
		 *
		 * @param WC_Order $order  The order.
		 * @param float    $amount Amount released.
		 */
		do_action( 'ofbcore_after_credit_release', $order, $amount );

		return true;
	}

	/**
	 * Record a payment against a company, and optionally an order.
	 *
	 * @param int                  $company_id Company id.
	 * @param float                $amount     Amount paid. Positive.
	 * @param array<string, mixed> $details    `order_id`, `method`, `reference`, `notes`.
	 * @return CreditEntry|WP_Error
	 */
	public function record_payment( int $company_id, float $amount, array $details = array() ): CreditEntry|WP_Error {
		$company = $this->module->companies()?->companies()->find( $company_id );

		if ( ! $company instanceof Company ) {
			return new WP_Error( 'ofbcore_company_not_found', __( 'That company no longer exists.', 'wpfy-b2b-wholesale' ) );
		}

		if ( $amount <= 0 ) {
			return new WP_Error( 'ofbcore_payment_zero', __( 'Enter an amount greater than zero.', 'wpfy-b2b-wholesale' ) );
		}

		// Paying more than is owed is a real thing that happens — a customer
		// pays a round number, or pays two invoices with one transfer. Taking
		// the balance below zero is not: the account would then read as though
		// the shop owed them credit, which it does not.
		if ( $amount > $company->credit_used + 0.00005 ) {
			return new WP_Error(
				'ofbcore_payment_too_large',
				sprintf(
					/* translators: %s: the amount currently outstanding. */
					__( 'That is more than is outstanding on this account. There is %s owing.', 'wpfy-b2b-wholesale' ),
					self::money( $company->credit_used )
				)
			);
		}

		$order_id = (int) ( $details['order_id'] ?? 0 );

		/**
		 * Fires before a payment is recorded.
		 *
		 * @since 0.7.0
		 *
		 * @param Company $company The company.
		 * @param float   $amount  Amount about to be recorded.
		 * @param array<string, mixed> $details Payment details.
		 */
		do_action( 'ofbcore_before_payment_recorded', $company, $amount, $details );

		if ( ! $this->module->companies()->companies()->adjust_credit_used( $company_id, -$amount, false ) ) {
			return new WP_Error( 'ofbcore_payment_failed', __( 'That payment could not be recorded. Nothing was changed.', 'wpfy-b2b-wholesale' ) );
		}

		$entry = $this->write(
			$company_id,
			CreditEntry::PAYMENT,
			-$amount,
			$order_id > 0 ? $order_id : null,
			array(
				'currency'  => (string) ( $details['currency'] ?? get_woocommerce_currency() ),
				'method'    => (string) ( $details['method'] ?? '' ),
				'reference' => (string) ( $details['reference'] ?? '' ),
				'notes'     => (string) ( $details['notes'] ?? '' ),
			)
		);

		if ( $order_id > 0 ) {
			$this->mark_order_paid( $order_id, $amount );
		}

		/**
		 * Fires after a payment has been recorded.
		 *
		 * @since 0.7.0
		 *
		 * @param CreditEntry $entry   The ledger line.
		 * @param Company     $company The company.
		 */
		do_action( 'ofbcore_after_payment_recorded', $entry, $company );

		return $entry;
	}

	/**
	 * Correct a balance by hand.
	 *
	 * @param int    $company_id Company id.
	 * @param float  $delta      Signed amount.
	 * @param string $notes      Why.
	 * @return CreditEntry|WP_Error
	 */
	public function adjust( int $company_id, float $delta, string $notes = '' ): CreditEntry|WP_Error {
		if ( abs( $delta ) < 0.00005 ) {
			return new WP_Error( 'ofbcore_adjustment_zero', __( 'Enter an amount to adjust by.', 'wpfy-b2b-wholesale' ) );
		}

		if ( ! $this->module->companies()->companies()->adjust_credit_used( $company_id, $delta, false ) ) {
			return new WP_Error( 'ofbcore_adjustment_failed', __( 'That adjustment could not be made.', 'wpfy-b2b-wholesale' ) );
		}

		return $this->write(
			$company_id,
			CreditEntry::ADJUSTMENT,
			$delta,
			null,
			array(
				'currency' => get_woocommerce_currency(),
				'notes'    => $notes,
			)
		);
	}

	/**
	 * How much credit an order took.
	 *
	 * @param WC_Order $order The order.
	 * @return float
	 */
	public function charged_amount( WC_Order $order ): float {
		return (float) $order->get_meta( self::CHARGED_META );
	}

	/**
	 * What is still owed on one order.
	 *
	 * @param WC_Order $order The order.
	 * @return float
	 */
	public function outstanding_on( WC_Order $order ): float {
		$charged = $this->charged_amount( $order );

		if ( $charged <= 0 ) {
			return 0.0;
		}

		$paid = 0.0;

		foreach ( $this->entries->query( array( 'order_id' => (int) $order->get_id() ) ) as $entry ) {
			if ( CreditEntry::PAYMENT === $entry->type ) {
				$paid += abs( $entry->amount );
			}
		}

		return max( 0.0, $charged - $paid );
	}

	/**
	 * Difference between a company's stored balance and its ledger.
	 *
	 * Zero on a healthy account. Anything else means something wrote
	 * `credit_used` without going through here, and a shop manager wants to
	 * know rather than find out from a customer.
	 *
	 * @param Company $company The company.
	 * @return float
	 */
	public function reconciliation_gap( Company $company ): float {
		return round( $company->credit_used - $this->entries->balance( $company->id ), 4 );
	}

	/**
	 * The message shown when an order will not fit.
	 *
	 * Names the figure, because "payment method unavailable" tells a buyer
	 * nothing they can act on and "you have 1,500 available" tells them exactly
	 * what to do next.
	 *
	 * @param Company $company The company.
	 * @param float   $amount  What was asked for.
	 * @return string
	 */
	public function shortfall_message( Company $company, float $amount ): string {
		$message = sprintf(
			/* translators: 1: the order total, 2: credit still available, 3: the credit limit. */
			__( 'This order comes to %1$s, and there is %2$s left on your account against a limit of %3$s. Pay down the balance or use another payment method, and get in touch if you would like the limit reviewed.', 'wpfy-b2b-wholesale' ),
			self::money( $amount ),
			self::money( $this->available( $company ) ),
			self::money( $company->credit_limit )
		);

		/**
		 * Filters the message shown when an order exceeds a company's credit.
		 *
		 * @since 0.7.0
		 *
		 * @param string  $message The message.
		 * @param Company $company The company.
		 * @param float   $amount  The order total.
		 */
		return (string) apply_filters( 'ofbcore_credit_shortfall_message', $message, $company, $amount );
	}

	/**
	 * Write a ledger line.
	 *
	 * @param int                  $company_id Company id.
	 * @param string               $type       Entry type.
	 * @param float                $amount     Signed amount.
	 * @param int|null             $order_id   Order id, if any.
	 * @param array<string, mixed> $extra      `currency`, `method`, `reference`, `notes`.
	 * @return CreditEntry
	 */
	private function write( int $company_id, string $type, float $amount, ?int $order_id, array $extra = array() ): CreditEntry {
		$entry = new CreditEntry();

		$entry->company_id  = $company_id;
		$entry->order_id    = $order_id;
		$entry->type        = $type;
		$entry->amount      = $amount;
		$entry->currency    = (string) ( $extra['currency'] ?? '' );
		$entry->method      = (string) ( $extra['method'] ?? '' );
		$entry->reference   = (string) ( $extra['reference'] ?? '' );
		$entry->notes       = (string) ( $extra['notes'] ?? '' );
		$entry->recorded_by = get_current_user_id() > 0 ? get_current_user_id() : null;

		$this->entries->insert( $entry );

		return $entry;
	}

	/**
	 * Note a payment on the order, and complete it once it is settled.
	 *
	 * @param int   $order_id Order id.
	 * @param float $amount   Amount paid.
	 * @return void
	 */
	private function mark_order_paid( int $order_id, float $amount ): void {
		$order = wc_get_order( $order_id );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$order->add_order_note(
			sprintf(
				/* translators: %s: an amount of money. */
				__( 'Payment of %s recorded against the account.', 'wpfy-b2b-wholesale' ),
				self::money( $amount )
			)
		);

		if ( $this->outstanding_on( $order ) > 0.00005 ) {
			$order->save();

			return;
		}

		$order->update_meta_data( '_ofbcore_settled_at', current_time( 'mysql', true ) );
		$order->save();

		/**
		 * Fires when an order on account has been paid in full.
		 *
		 * @since 0.7.0
		 *
		 * @param WC_Order $order The order.
		 */
		do_action( 'ofbcore_order_settled', $order );
	}

	/**
	 * Format money for a message.
	 *
	 * Entities are decoded, not just stripped: `wc_price()` returns a currency
	 * symbol as a numeric entity, and these strings end up in an exception
	 * message, a JavaScript string and a PDF — none of which decode HTML.
	 *
	 * @param float $amount Amount.
	 * @return string
	 */
	public static function money( float $amount ): string {
		return function_exists( 'wc_price' )
			? html_entity_decode( wp_strip_all_tags( wc_price( $amount ) ), ENT_QUOTES, 'UTF-8' )
			: number_format_i18n( $amount, 2 );
	}
}
