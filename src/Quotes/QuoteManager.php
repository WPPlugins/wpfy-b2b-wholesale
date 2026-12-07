<?php
/**
 * Quote write operations.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes;

use OFB\Core\Companies\Company;
use OFB\Core\Quotes\Contracts\QuoteRepository;
use OFB\Core\Quotes\Repositories\WpdbQuoteRepository;
use OFB\Core\Support\Logger;
use WC_Order;
use WC_Order_Item_Product;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Every change a quote can undergo.
 *
 * Status moves go through {@see transition()} and nowhere else, so the state
 * machine is genuinely the state machine rather than a diagram that the code
 * mostly agrees with. A quote cannot reach `ordered` without having been
 * accepted, and a declined one cannot come back.
 */
final class QuoteManager {

	/**
	 * Order meta linking an order back to the quote it came from.
	 */
	public const ORDER_META = '_ofbcore_quote_id';

	/**
	 * Constructor.
	 *
	 * @param QuotesModule    $module Quotes module.
	 * @param QuoteRepository $quotes Quote repository.
	 * @param Logger          $logger Logger.
	 */
	public function __construct(
		private readonly QuotesModule $module,
		private readonly QuoteRepository $quotes,
		private readonly Logger $logger
	) {
	}

	/**
	 * Turn a basket into a request.
	 *
	 * @param QuoteItem[]                     $items       The lines.
	 * @param string                          $notes       Anything the customer said.
	 * @param array<int, array<string,mixed>> $attachments Stored attachment records.
	 * @param string                          $guest_email Email, when nobody is signed in.
	 * @return Quote|WP_Error The stored quote, carrying its raw key in `guest_access_key` when it has one.
	 */
	public function submit( array $items, string $notes = '', array $attachments = array(), string $guest_email = '' ): Quote|WP_Error {
		if ( array() === $items ) {
			return new WP_Error( 'ofbcore_quote_empty', __( 'There is nothing to ask a price for.', 'wpfy-b2b-wholesale' ) );
		}

		$user_id = get_current_user_id();
		$quote   = new Quote();

		if ( $user_id > 0 ) {
			$quote->user_id    = $user_id;
			$company           = $this->module->companies()?->context()->acting_company_for( $user_id );
			$quote->company_id = $company instanceof Company ? $company->id : null;
		} else {
			$guest_email = sanitize_email( $guest_email );

			if ( '' === $guest_email || ! is_email( $guest_email ) ) {
				return new WP_Error( 'ofbcore_quote_email_required', __( 'Please give us an email address so we can send your quote.', 'wpfy-b2b-wholesale' ) );
			}

			$quote->guest_email = $guest_email;
		}

		$raw_key = '';

		// A guest needs a way back to their quote that does not involve an
		// account they have not made yet.
		if ( $quote->is_guest() ) {
			$raw_key                 = wp_generate_password( 40, false, false );
			$quote->guest_access_key = WpdbQuoteRepository::hash_key( $raw_key );
		}

		$quote->status       = QuoteStatus::REQUESTED;
		$quote->notes        = sanitize_textarea_field( $notes );
		$quote->attachments  = $attachments;
		$quote->submitted_at = current_time( 'mysql', true );
		$quote->items        = $items;

		/**
		 * Fires before a quote request is stored.
		 *
		 * @since 0.5.0
		 *
		 * @param Quote $quote The quote about to be stored.
		 */
		do_action( 'ofbcore_before_quote_submit', $quote );

		if ( $this->quotes->insert( $quote ) <= 0 ) {
			return new WP_Error( 'ofbcore_quote_not_saved', __( 'Your request could not be saved. Please try again.', 'wpfy-b2b-wholesale' ) );
		}

		$this->logger->info(
			'Quote requested.',
			array(
				'quote' => $quote->id,
				'lines' => count( $items ),
				'guest' => $quote->is_guest(),
			)
		);

		/**
		 * Fires after a quote request is stored.
		 *
		 * @since 0.5.0
		 *
		 * @param Quote  $quote   The stored quote.
		 * @param string $raw_key The guest key, for a guest quote. Never stored.
		 */
		do_action( 'ofbcore_after_quote_submit', $quote, $raw_key );

		$this->module->mailer()->send_received( $quote, $raw_key );
		$this->module->mailer()->send_admin_notice( $quote );

		// Handed back so the caller can put the link in front of the guest
		// straight away, rather than making them wait on an email.
		$quote->guest_access_key = $raw_key;

		return $quote;
	}

	/**
	 * Store the seller's prices without sending anything.
	 *
	 * @param Quote              $quote       The quote.
	 * @param array<int, string> $prices      Line id => unit price, as submitted.
	 * @param string             $expires_at  Expiry, MySQL datetime in UTC, or empty.
	 * @param string             $admin_notes Internal notes.
	 * @return true|WP_Error
	 */
	public function save_pricing( Quote $quote, array $prices, string $expires_at = '', string $admin_notes = '' ): bool|WP_Error {
		foreach ( $quote->items as $item ) {
			if ( ! array_key_exists( $item->id, $prices ) ) {
				continue;
			}

			$raw = trim( (string) $prices[ $item->id ] );

			$item->quoted_unit_price = ( '' === $raw || ! is_numeric( $raw ) ) ? null : max( 0.0, (float) $raw );

			$item->recalculate();
		}

		$quote->expires_at  = $expires_at;
		$quote->admin_notes = $admin_notes;

		if ( ! $this->quotes->update( $quote ) ) {
			return new WP_Error( 'ofbcore_quote_not_saved', __( 'The quote could not be saved.', 'wpfy-b2b-wholesale' ) );
		}

		return true;
	}

	/**
	 * Send a priced quote to the customer.
	 *
	 * @param Quote $quote The quote.
	 * @return true|WP_Error
	 */
	public function send( Quote $quote ): bool|WP_Error {
		if ( ! $quote->is_fully_priced() ) {
			return new WP_Error( 'ofbcore_quote_unpriced', __( 'Every line needs a price before this can be sent.', 'wpfy-b2b-wholesale' ) );
		}

		if ( '' === $quote->expires_at ) {
			return new WP_Error( 'ofbcore_quote_no_expiry', __( 'Give the quote an expiry date before sending it.', 'wpfy-b2b-wholesale' ) );
		}

		$quote->quoted_at = current_time( 'mysql', true );

		$moved = $this->transition( $quote, QuoteStatus::QUOTED );

		if ( $moved instanceof WP_Error ) {
			return $moved;
		}

		$this->module->mailer()->send_quoted( $quote );

		return true;
	}

	/**
	 * Accept a quote and turn it into an order.
	 *
	 * @param Quote $quote The quote.
	 * @return int|WP_Error The order id.
	 */
	public function accept( Quote $quote ): int|WP_Error {
		if ( $quote->has_expired() ) {
			// Read from the date rather than the status, so a quote whose cron
			// has not caught up cannot still be accepted at a price that has
			// already lapsed.
			$this->expire( $quote );

			return new WP_Error( 'ofbcore_quote_expired', __( 'That quote has expired. Ask us for a fresh one.', 'wpfy-b2b-wholesale' ) );
		}

		$moved = $this->transition( $quote, QuoteStatus::ACCEPTED );

		if ( $moved instanceof WP_Error ) {
			return $moved;
		}

		$order_id = $this->convert_to_order( $quote );

		if ( $order_id instanceof WP_Error ) {
			return $order_id;
		}

		$quote->order_id = $order_id;

		$ordered = $this->transition( $quote, QuoteStatus::ORDERED );

		if ( $ordered instanceof WP_Error ) {
			return $ordered;
		}

		$this->module->mailer()->send_decision_notice( $quote, QuoteStatus::ACCEPTED );

		return $order_id;
	}

	/**
	 * Decline a quote.
	 *
	 * @param Quote  $quote  The quote.
	 * @param string $reason Anything the customer wanted to say.
	 * @return true|WP_Error
	 */
	public function decline( Quote $quote, string $reason = '' ): bool|WP_Error {
		if ( '' !== $reason ) {
			$quote->admin_notes = trim( $quote->admin_notes . "\n" . sprintf( /* translators: %s: the customer's reason for declining. */ __( 'Declined by the customer: %s', 'wpfy-b2b-wholesale' ), $reason ) );
		}

		$moved = $this->transition( $quote, QuoteStatus::DECLINED );

		if ( $moved instanceof WP_Error ) {
			return $moved;
		}

		$this->module->mailer()->send_decision_notice( $quote, QuoteStatus::DECLINED );

		return true;
	}

	/**
	 * Mark a quote expired.
	 *
	 * @param Quote $quote The quote.
	 * @return true|WP_Error
	 */
	public function expire( Quote $quote ): bool|WP_Error {
		$moved = $this->transition( $quote, QuoteStatus::EXPIRED );

		if ( $moved instanceof WP_Error ) {
			return $moved;
		}

		$this->module->mailer()->send_expired( $quote );

		return true;
	}

	/**
	 * Move a quote to a new status.
	 *
	 * The only place the status column is written. Everything else asks for a
	 * move and is told no if the state machine says so.
	 *
	 * @param Quote  $quote The quote.
	 * @param string $to    Target status.
	 * @return true|WP_Error
	 */
	public function transition( Quote $quote, string $to ): bool|WP_Error {
		$from = $quote->status;

		if ( ! QuoteStatus::can_transition( $from, $to ) ) {
			return new WP_Error(
				'ofbcore_quote_transition_refused',
				sprintf(
					/* translators: 1: current status, 2: attempted status. */
					__( 'A quote that is %1$s cannot become %2$s.', 'wpfy-b2b-wholesale' ),
					QuoteStatus::label( $from ),
					QuoteStatus::label( $to )
				)
			);
		}

		/**
		 * Fires before a quote changes status.
		 *
		 * @since 0.5.0
		 *
		 * @param Quote  $quote The quote.
		 * @param string $from  Current status.
		 * @param string $to    Target status.
		 */
		do_action( 'ofbcore_before_quote_transition', $quote, $from, $to );

		$quote->status = $to;

		if ( ! $this->quotes->update( $quote ) ) {
			$quote->status = $from;

			return new WP_Error( 'ofbcore_quote_not_saved', __( 'That change could not be saved.', 'wpfy-b2b-wholesale' ) );
		}

		$this->logger->info(
			'Quote status changed.',
			array(
				'quote' => $quote->id,
				'from'  => $from,
				'to'    => $to,
			)
		);

		/**
		 * Fires after a quote changes status.
		 *
		 * @since 0.5.0
		 *
		 * @param Quote  $quote The quote.
		 * @param string $from  Previous status.
		 * @param string $to    New status.
		 */
		do_action( 'ofbcore_after_quote_transition', $quote, $from, $to );

		return true;
	}

	/**
	 * Build a WooCommerce order from an accepted quote.
	 *
	 * At the quoted prices, explicitly. The line totals are set from the quote
	 * rather than recalculated from the catalogue, because the whole point of a
	 * quote is that it is not the catalogue price — and because by the time the
	 * customer accepts, a price rule may well have changed underneath it.
	 *
	 * @param Quote $quote The quote.
	 * @return int|WP_Error
	 */
	public function convert_to_order( Quote $quote ): int|WP_Error {
		if ( ! function_exists( 'wc_create_order' ) ) {
			return new WP_Error( 'ofbcore_no_woocommerce', __( 'WooCommerce is not available.', 'wpfy-b2b-wholesale' ) );
		}

		$order = wc_create_order( array( 'customer_id' => $quote->is_guest() ? 0 : (int) $quote->user_id ) );

		if ( is_wp_error( $order ) || ! $order instanceof WC_Order ) {
			return new WP_Error( 'ofbcore_order_not_created', __( 'The order could not be created.', 'wpfy-b2b-wholesale' ) );
		}

		foreach ( $quote->items as $line ) {
			$total = (float) ( $line->line_total ?? 0 );
			$item  = new WC_Order_Item_Product();

			$product = $line->product();

			if ( null !== $product ) {
				$item->set_product( $product );
			}

			// Set after the product, so the quoted price is what survives —
			// `set_product()` copies the catalogue price in.
			$item->set_name( $line->name() );
			$item->set_quantity( $line->qty );
			$item->set_subtotal( (string) $total );
			$item->set_total( (string) $total );

			if ( $line->is_non_catalogue() ) {
				$item->add_meta_data( __( 'Requested', 'wpfy-b2b-wholesale' ), $line->description, true );

				if ( '' !== $line->sku_text ) {
					$item->add_meta_data( __( 'Part number', 'wpfy-b2b-wholesale' ), $line->sku_text, true );
				}
			}

			$order->add_item( $item );
		}

		$this->apply_addresses( $order, $quote );

		$order->update_meta_data( self::ORDER_META, (string) $quote->id );
		$order->add_order_note(
			sprintf(
				/* translators: %s: a quote reference, e.g. Q-00007. */
				__( 'Created from quote %s, at the quoted prices.', 'wpfy-b2b-wholesale' ),
				$quote->reference()
			)
		);

		$order->calculate_totals( false );
		$order->set_status( 'pending', __( 'Awaiting payment against an accepted quote.', 'wpfy-b2b-wholesale' ) );
		$order->save();

		$this->logger->info(
			'Quote converted to an order.',
			array(
				'quote' => $quote->id,
				'order' => $order->get_id(),
				'total' => $order->get_total(),
			)
		);

		/**
		 * Fires after a quote becomes an order.
		 *
		 * @since 0.5.0
		 *
		 * @param WC_Order $order The order.
		 * @param Quote    $quote The quote it came from.
		 */
		do_action( 'ofbcore_after_quote_ordered', $order, $quote );

		return (int) $order->get_id();
	}

	/**
	 * Put the customer's details on the order.
	 *
	 * @param WC_Order $order The order.
	 * @param Quote    $quote The quote.
	 * @return void
	 */
	private function apply_addresses( WC_Order $order, Quote $quote ): void {
		$user = $quote->user();

		if ( $user instanceof WP_User ) {
			$customer = new \WC_Customer( $user->ID );

			$order->set_address( $customer->get_billing(), 'billing' );
			$order->set_address( $customer->get_shipping(), 'shipping' );
		}

		if ( '' === $order->get_billing_email() ) {
			$order->set_billing_email( $quote->email() );
		}

		$company = null !== $quote->company_id ? $this->module->companies()?->companies()->find( (int) $quote->company_id ) : null;

		if ( ! $company instanceof Company ) {
			return;
		}

		// A company quote is the company's order, so its billing details win
		// over whatever the individual has saved for themselves.
		$billing = $company->billing_address->to_array();

		if ( '' !== trim( implode( '', $billing ) ) ) {
			unset( $billing['label'] );

			$order->set_address( array_filter( $billing ), 'billing' );

			if ( '' === $order->get_billing_email() ) {
				$order->set_billing_email( $quote->email() );
			}
		}

		$order->update_meta_data( '_ofbcore_company_id', (string) $company->id );
	}

	/**
	 * Link a guest quote to the signed-in customer's existing account.
	 *
	 * Account registration and authentication stay with WordPress and
	 * WooCommerce. The quote's emailed access key is checked by the caller,
	 * and the account email must match the address on the quote.
	 *
	 * @param Quote $quote The quote.
	 * @return bool|WP_Error Whether the quote was linked.
	 */
	public function claim( Quote $quote ): bool|WP_Error {
		if ( ! $quote->is_guest() ) {
			return new WP_Error( 'ofbcore_quote_not_guest', __( 'This quote already belongs to an account.', 'wpfy-b2b-wholesale' ) );
		}

		$user = wp_get_current_user();

		if ( ! $user instanceof WP_User || $user->ID <= 0 ) {
			return new WP_Error( 'ofbcore_quote_sign_in_required', __( 'Please sign in before saving this quote to your account.', 'wpfy-b2b-wholesale' ) );
		}

		$quote_email = strtolower( sanitize_email( $quote->guest_email ) );
		$user_email  = strtolower( sanitize_email( $user->user_email ) );

		if ( '' === $quote_email || ! is_email( $quote_email ) ) {
			return new WP_Error( 'ofbcore_quote_no_email', __( 'This quote does not have a valid email address.', 'wpfy-b2b-wholesale' ) );
		}

		if ( '' === $user_email || $quote_email !== $user_email ) {
			return new WP_Error( 'ofbcore_quote_email_mismatch', __( 'Please sign in with the email address used for this quote.', 'wpfy-b2b-wholesale' ) );
		}

		$quote->user_id = (int) $user->ID;

		// The guest key stops working once the quote belongs to an account.
		$quote->guest_access_key = '';

		if ( ! $this->quotes->update( $quote ) ) {
			return new WP_Error( 'ofbcore_quote_not_saved', __( 'The quote could not be saved to your account. Please try again.', 'wpfy-b2b-wholesale' ) );
		}

		$this->logger->info(
			'Guest quote linked to an existing customer account.',
			array(
				'quote' => $quote->id,
				'user'  => $user->ID,
			)
		);

		/**
		 * Fires after a guest quote is linked to a customer account.
		 *
		 * @since 0.5.0
		 *
		 * @param Quote $quote   The quote, now owned.
		 * @param int   $user_id The account that owns the quote.
		 */
		do_action( 'ofbcore_after_quote_claimed', $quote, (int) $user->ID );

		return true;
	}

	/**
	 * Expire everything whose date has passed.
	 *
	 * @return int How many were expired.
	 */
	public function run_expiry_sweep(): int {
		$due = $this->quotes->query(
			array(
				'status'         => QuoteStatus::open(),
				'expired_before' => current_time( 'mysql', true ),
				'per_page'       => 0,
			)
		);

		$expired = 0;

		foreach ( $due as $quote ) {
			if ( true === $this->expire( $quote ) ) {
				++$expired;
			}
		}

		if ( $expired > 0 ) {
			$this->logger->info( 'Quotes expired by the daily sweep.', array( 'count' => $expired ) );
		}

		return $expired;
	}

}
