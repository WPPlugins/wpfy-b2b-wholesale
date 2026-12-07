<?php
/**
 * Invoices.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms;

use OFB\Core\Companies\Company;
use WC_Order;
use WC_Order_Item_Fee;
use WC_Order_Item_Product;
use WC_Order_Item_Shipping;
use WC_Product;

defined( 'ABSPATH' ) || exit;

/**
 * Numbering and issuing invoices for orders placed on account.
 *
 * An invoice number is not a display detail. In most places a business sells,
 * it has to be sequential and gapless, because that is what makes a sales
 * ledger auditable — which is why this keeps its own counter rather than
 * borrowing the order id. Orders get created and abandoned all day; invoices
 * must not have holes in them.
 *
 * Issued once and then immutable. Re-running this on an order that already has
 * a number returns the number it already has, because an invoice that changes
 * its own identity after the customer has filed it is worse than useless.
 */
final class Invoice {

	/**
	 * Order meta holding the invoice number.
	 */
	public const NUMBER_META = '_ofbcore_invoice_number';

	/**
	 * Order meta holding the issue date, MySQL datetime in UTC.
	 */
	public const DATE_META = '_ofbcore_invoice_date';

	/**
	 * Order meta holding the due date, MySQL datetime in UTC.
	 */
	public const DUE_META = '_ofbcore_invoice_due';

	/**
	 * Option holding the sequence counter.
	 */
	private const COUNTER_OPTION = 'ofbcore_invoice_counter';

	/**
	 * Constructor.
	 *
	 * @param NetTermsModule $module Net terms module.
	 */
	public function __construct( private readonly NetTermsModule $module ) {
	}

	/**
	 * Issue an invoice for an order, if it does not have one.
	 *
	 * @param WC_Order $order The order.
	 * @return string The invoice number.
	 */
	public function issue( WC_Order $order ): string {
		$existing = $this->number( $order );

		if ( '' !== $existing ) {
			return $existing;
		}

		$number = $this->format( $this->next_sequence() );
		$issued = current_time( 'mysql', true );

		$order->update_meta_data( self::NUMBER_META, $number );
		$order->update_meta_data( self::DATE_META, $issued );
		$order->update_meta_data( self::DUE_META, $this->due_date( $order, $issued ) );
		$order->save();

		$order->add_order_note(
			sprintf(
				/* translators: %s: an invoice number. */
				__( 'Invoice %s issued.', 'wpfy-b2b-wholesale' ),
				$number
			)
		);

		/**
		 * Fires after an invoice has been issued.
		 *
		 * @since 0.7.0
		 *
		 * @param string   $number The invoice number.
		 * @param WC_Order $order  The order.
		 */
		do_action( 'ofbcore_after_invoice_issued', $number, $order );

		return $number;
	}

	/**
	 * The invoice number on an order, or an empty string.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	public function number( WC_Order $order ): string {
		return (string) $order->get_meta( self::NUMBER_META );
	}

	/**
	 * Whether an order has been invoiced.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	public function exists( WC_Order $order ): bool {
		return '' !== $this->number( $order );
	}

	/**
	 * When the invoice was issued, as a MySQL datetime in UTC.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	public function issued_at( WC_Order $order ): string {
		return (string) $order->get_meta( self::DATE_META );
	}

	/**
	 * When it falls due, as a MySQL datetime in UTC.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	public function due_at( WC_Order $order ): string {
		return (string) $order->get_meta( self::DUE_META );
	}

	/**
	 * Whether an invoice is past its due date and still owed.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	public function is_overdue( WC_Order $order ): bool {
		$due = $this->due_at( $order );

		if ( '' === $due || $this->module->credit()->outstanding_on( $order ) <= 0.00005 ) {
			return false;
		}

		return strtotime( $due ) < time();
	}

	/**
	 * How many days this order's company gets to pay.
	 *
	 * @param Company|null $company The company.
	 * @return int
	 */
	public function terms_days( ?Company $company ): int {
		$days = $company instanceof Company && $company->payment_terms_days > 0
			? $company->payment_terms_days
			: $this->module->default_terms_days();

		/**
		 * Filters how many days a company has to pay.
		 *
		 * @since 0.7.0
		 *
		 * @param int          $days    Days.
		 * @param Company|null $company The company.
		 */
		return max( 0, (int) apply_filters( 'ofbcore_payment_terms_days', $days, $company ) );
	}

	/**
	 * Everything a rendered invoice needs, in one array.
	 *
	 * Assembled here rather than in the renderer so the PDF and the on-screen
	 * version cannot disagree about what the invoice says.
	 *
	 * @param WC_Order $order The order.
	 * @return array<string, mixed>
	 */
	public function data( WC_Order $order ): array {
		$company = $this->module->company_for_order( $order );
		$credit  = $this->module->credit();

		$lines = array();

		foreach ( $order->get_items() as $item ) {
			// Only product lines carry a SKU and a quantity worth dividing by.
			// A coupon or a tax row is a WC_Order_Item too, and answering
			// get_product() on one is how this breaks on somebody else's store.
			if ( ! $item instanceof WC_Order_Item_Product ) {
				continue;
			}

			$quantity = max( 1, (int) $item->get_quantity() );
			$product  = $item->get_product();

			$lines[] = array(
				'name'  => (string) $item->get_name(),
				'sku'   => $product instanceof WC_Product ? (string) $product->get_sku() : '',
				'qty'   => $quantity,
				'each'  => (float) $item->get_total() / $quantity,
				'total' => (float) $item->get_total(),
			);
		}

		$extras = array();

		foreach ( $order->get_items( array( 'shipping', 'fee' ) ) as $extra ) {
			if ( ! $extra instanceof WC_Order_Item_Shipping && ! $extra instanceof WC_Order_Item_Fee ) {
				continue;
			}

			$extras[] = array(
				'label'  => (string) $extra->get_name(),
				'amount' => (float) $extra->get_total(),
			);
		}

		$data = array(
			'order'       => $order,
			'company'     => $company,
			'number'      => $this->number( $order ),
			'issued_at'   => $this->issued_at( $order ),
			'due_at'      => $this->due_at( $order ),
			'terms_days'  => $this->terms_days( $company ),
			'po'          => $this->module->purchase_orders()->for_order( $order ),
			'lines'       => $lines,
			'extras'      => $extras,
			'subtotal'    => (float) $order->get_subtotal(),
			'tax'         => (float) $order->get_total_tax(),
			'total'       => (float) $order->get_total(),
			'outstanding' => $credit->outstanding_on( $order ),
			'overdue'     => $this->is_overdue( $order ),
			'currency'    => (string) $order->get_currency(),
			'seller'      => $this->module->seller_details(),
		);

		/**
		 * Filters the data a rendered invoice is built from.
		 *
		 * @since 0.7.0
		 *
		 * @param array<string, mixed> $data  Invoice data.
		 * @param WC_Order             $order The order.
		 */
		return (array) apply_filters( 'ofbcore_invoice_data', $data, $order );
	}

	/**
	 * Work out a due date.
	 *
	 * @param WC_Order $order  The order.
	 * @param string   $issued Issue date, MySQL datetime in UTC.
	 * @return string
	 */
	private function due_date( WC_Order $order, string $issued ): string {
		$days = $this->terms_days( $this->module->company_for_order( $order ) );

		return gmdate( 'Y-m-d H:i:s', (int) strtotime( $issued ) + ( $days * DAY_IN_SECONDS ) );
	}

	/**
	 * Turn a sequence number into an invoice number.
	 *
	 * @param int $sequence The raw sequence.
	 * @return string
	 */
	private function format( int $sequence ): string {
		$pattern = $this->module->invoice_format();

		$number = strtr(
			$pattern,
			array(
				'{number}' => str_pad( (string) $sequence, $this->module->invoice_padding(), '0', STR_PAD_LEFT ),
				'{year}'   => gmdate( 'Y' ),
				'{month}'  => gmdate( 'm' ),
			)
		);

		/**
		 * Filters a formatted invoice number.
		 *
		 * @since 0.7.0
		 *
		 * @param string $number   The formatted number.
		 * @param int    $sequence The raw sequence.
		 */
		return (string) apply_filters( 'ofbcore_invoice_number', $number, $sequence );
	}

	/**
	 * Take the next number in the sequence.
	 *
	 * `LAST_INSERT_ID(expr)` is MySQL's own sequence idiom: the `UPDATE` sets
	 * the counter and stashes the new value against **this connection**, so the
	 * read that follows cannot pick up a number another request just took. Two
	 * simultaneous orders get two different invoice numbers, which is the whole
	 * point of a sequence.
	 *
	 * @return int
	 */
	private function next_sequence(): int {
		global $wpdb;

		$start = max( 1, $this->module->invoice_start() );

		if ( false === get_option( self::COUNTER_OPTION, false ) ) {
			// Autoload off: read once per invoice, never on a front-end page.
			add_option( self::COUNTER_OPTION, (string) ( $start - 1 ), '', false );
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic sequence; an options API read-then-write would hand two orders the same number.
		$updated = $wpdb->query(
			$wpdb->prepare(
				'UPDATE %i SET option_value = LAST_INSERT_ID(option_value + 1) WHERE option_name = %s',
				$wpdb->options,
				self::COUNTER_OPTION
			)
		);

		if ( $updated ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Connection-local read of the value the statement above set.
			$sequence = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' );

			if ( $sequence > 0 ) {
				wp_cache_delete( self::COUNTER_OPTION, 'options' );

				return max( $start, $sequence );
			}
		}

		// A database that would not play along still has to produce a number.
		// Falling back to the options API risks a collision under load, which is
		// why it is the fallback and not the method.
		$sequence = max( $start, (int) get_option( self::COUNTER_OPTION, $start - 1 ) + 1 );

		update_option( self::COUNTER_OPTION, (string) $sequence, false );

		$this->module->logger()->warning(
			'Invoice sequence fell back to the options API.',
			array( 'sequence' => $sequence )
		);

		return $sequence;
	}
}
