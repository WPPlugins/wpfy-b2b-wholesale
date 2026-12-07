<?php
/**
 * Invoice rendering and delivery.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms;

use OFB\Core\Companies\Company;
use OFB\Core\Support\Pdf;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Puts an invoice on a page, and hands it to whoever is entitled to it.
 *
 * The layout is deliberately plain — a header, an address block, a line table,
 * totals and a payment footer. "Styled later" is the plan's phrasing and the
 * right instinct: an invoice that a client's accountant can read beats one that
 * matches a brand guide, and every store will want its own anyway. Which is
 * what `ofbcore_invoice_pdf` is for: return a string from that filter and this
 * renderer is bypassed entirely, library and all.
 */
final class InvoiceRenderer {

	/**
	 * Query argument that asks for an invoice.
	 */
	public const DOWNLOAD_ARG = 'ofbcore-invoice';

	/**
	 * Left margin, millimetres.
	 */
	private const LEFT = 18.0;

	/**
	 * Right margin measured from the left edge, millimetres.
	 */
	private const RIGHT = 192.0;

	/**
	 * Where the line table's body starts on a continuation page.
	 */
	private const PAGE_TOP = 24.0;

	/**
	 * Last baseline before a new page is needed.
	 */
	private const PAGE_BOTTOM = 258.0;

	/**
	 * Constructor.
	 *
	 * @param NetTermsModule $module Net terms module.
	 */
	public function __construct( private readonly NetTermsModule $module ) {
	}

	/**
	 * Wire the download route.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_serve' ), 1 );
		add_action( 'admin_post_ofbcore_invoice', array( $this, 'serve_admin' ) );
	}

	/**
	 * The URL that serves an order's invoice.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	public function url( WC_Order $order ): string {
		return wp_nonce_url(
			add_query_arg(
				array( self::DOWNLOAD_ARG => (int) $order->get_id() ),
				home_url( '/' )
			),
			'ofbcore_invoice_' . $order->get_id(),
			'invoice_nonce'
		);
	}

	/**
	 * Whether someone may download this order's invoice.
	 *
	 * @param WC_Order $order The order.
	 * @return bool
	 */
	public function can_download( WC_Order $order ): bool {
		$allowed = false;
		$user_id = get_current_user_id();

		if ( current_user_can( NetTermsModule::CAP_MANAGE ) || current_user_can( 'edit_shop_orders' ) ) {
			$allowed = true;
		} elseif ( $user_id > 0 && (int) $order->get_customer_id() === $user_id ) {
			$allowed = true;
		} elseif ( $user_id > 0 ) {
			// A colleague at the same company who is allowed to see its orders.
			$company_id = $this->module->company_id_for_order( $order );

			$allowed = $company_id > 0
				&& function_exists( 'ofbcore_user_can_in_company' )
				&& ofbcore_user_can_in_company( $user_id, 'view_orders', $company_id );
		}

		/**
		 * Filters whether the current visitor may download an invoice.
		 *
		 * @since 0.7.0
		 *
		 * @param bool     $allowed Whether they may.
		 * @param WC_Order $order   The order.
		 */
		return (bool) apply_filters( 'ofbcore_can_download_invoice', $allowed, $order );
	}

	/**
	 * Serve an invoice, if this request is asking for one.
	 *
	 * @return void
	 */
	public function maybe_serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Presence check only; the nonce is verified before the value is used.
		if ( ! isset( $_GET[ self::DOWNLOAD_ARG ] ) ) {
			return;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Cast to an integer, then used only to build the nonce action it is verified against on the next line.
		$order_id = absint( wp_unslash( $_GET[ self::DOWNLOAD_ARG ] ) );

		// The nonce is bound to this order id, so it is checked before anything
		// else is done with the request. Entitlement follows: a valid nonce is
		// not permission, and is never treated as such.
		check_admin_referer( 'ofbcore_invoice_' . $order_id, 'invoice_nonce' );

		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof WC_Order || ! $this->can_download( $order ) ) {
			wp_die( esc_html__( 'That invoice is not available.', 'wpfy-b2b-wholesale' ), 403 );
		}

		$this->send( $order );
	}

	/**
	 * Serve an invoice from the admin.
	 *
	 * @return void
	 */
	public function serve_admin(): void {
		if ( ! current_user_can( NetTermsModule::CAP_MANAGE ) && ! current_user_can( 'edit_shop_orders' ) ) {
			wp_die( esc_html__( 'You do not have permission to view invoices.', 'wpfy-b2b-wholesale' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Verified immediately below.
		$order_id = isset( $_GET['order'] ) ? absint( wp_unslash( $_GET['order'] ) ) : 0;

		check_admin_referer( 'ofbcore_invoice_' . $order_id, 'invoice_nonce' );

		$order = $order_id > 0 ? wc_get_order( $order_id ) : null;

		if ( ! $order instanceof WC_Order ) {
			wp_die( esc_html__( 'That invoice is not available.', 'wpfy-b2b-wholesale' ), 404 );
		}

		$this->send( $order );
	}

	/**
	 * Stream an invoice to the browser.
	 *
	 * @param WC_Order $order The order.
	 * @return never
	 */
	private function send( WC_Order $order ): void {
		$data = $this->module->invoices()->data( $order );

		if ( '' === (string) $data['number'] ) {
			wp_die( esc_html__( 'This order has not been invoiced yet.', 'wpfy-b2b-wholesale' ), 404 );
		}

		/**
		 * Filters the rendered invoice PDF.
		 *
		 * Return a string of PDF bytes to replace OFB Core's own renderer
		 * entirely — the hook for a store that needs a designed invoice or
		 * true Unicode, using whatever library it likes.
		 *
		 * @since 0.7.0
		 *
		 * @param string|null          $pdf   The PDF bytes, or null to render here.
		 * @param array<string, mixed> $data  Invoice data.
		 * @param WC_Order             $order The order.
		 */
		$pdf = apply_filters( 'ofbcore_invoice_pdf', null, $data, $order );

		$bytes = is_string( $pdf ) && '' !== $pdf ? $pdf : $this->render( $data );

		nocache_headers();

		header( 'Content-Type: application/pdf' );
		header( 'Content-Disposition: attachment; filename="' . $this->filename( $data ) . '"' );
		header( 'Content-Length: ' . strlen( $bytes ) );
		header( 'X-Content-Type-Options: nosniff' );

		echo $bytes; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary PDF body, not markup.

		exit;
	}

	/**
	 * Draw the invoice.
	 *
	 * @param array<string, mixed> $data Invoice data.
	 * @return string PDF bytes.
	 */
	public function render( array $data ): string {
		$pdf = new Pdf();
		$pdf->add_page();

		$order    = $data['order'];
		$currency = $this->currency_prefix( $pdf, (string) $data['currency'] );

		$y = $this->draw_header( $pdf, $data );
		$y = $this->draw_parties( $pdf, $data, $y );
		$y = $this->draw_lines( $pdf, $data, $y, $currency );

		$this->draw_totals( $pdf, $data, $y, $currency );
		$this->draw_footer( $pdf, $data );

		return $pdf->output();
	}

	/**
	 * Title block and invoice meta.
	 *
	 * @param Pdf                  $pdf  The document.
	 * @param array<string, mixed> $data Invoice data.
	 * @return float The next free y position.
	 */
	private function draw_header( Pdf $pdf, array $data ): float {
		$seller = (array) $data['seller'];

		$pdf->text( self::LEFT, 24, __( 'INVOICE', 'wpfy-b2b-wholesale' ), 20, Pdf::BOLD );
		$pdf->text( self::LEFT, 31, (string) ( $seller['name'] ?? '' ), 11, Pdf::BOLD );

		$y = 36.5;

		foreach ( (array) ( $seller['lines'] ?? array() ) as $line ) {
			if ( '' === trim( (string) $line ) ) {
				continue;
			}

			$pdf->text( self::LEFT, $y, (string) $line, 9, Pdf::REGULAR, 0.35 );

			$y += 4.2;
		}

		$rows = array(
			array( __( 'Invoice number', 'wpfy-b2b-wholesale' ), (string) $data['number'] ),
			array( __( 'Issued', 'wpfy-b2b-wholesale' ), $this->date( (string) $data['issued_at'] ) ),
			array( __( 'Due', 'wpfy-b2b-wholesale' ), $this->date( (string) $data['due_at'] ) ),
			array( __( 'Order', 'wpfy-b2b-wholesale' ), '#' . $data['order']->get_order_number() ),
		);

		if ( '' !== (string) $data['po'] ) {
			$rows[] = array( __( 'Your reference', 'wpfy-b2b-wholesale' ), (string) $data['po'] );
		}

		$meta_y = 24.0;

		foreach ( $rows as $row ) {
			$pdf->text_right( 150, $meta_y, $row[0], 9, Pdf::REGULAR, 0.4 );
			$pdf->text_right( self::RIGHT, $meta_y, $row[1], 9, Pdf::BOLD );

			$meta_y += 5.0;
		}

		if ( (bool) $data['overdue'] ) {
			$pdf->text_right( self::RIGHT, $meta_y + 1.5, __( 'OVERDUE', 'wpfy-b2b-wholesale' ), 10, Pdf::BOLD );

			$meta_y += 5.0;
		}

		return max( $y, $meta_y ) + 4.0;
	}

	/**
	 * Who it is to.
	 *
	 * @param Pdf                  $pdf  The document.
	 * @param array<string, mixed> $data Invoice data.
	 * @param float                $y    Current y.
	 * @return float
	 */
	private function draw_parties( Pdf $pdf, array $data, float $y ): float {
		$pdf->rule( self::LEFT, $y, self::RIGHT );

		$y += 6.0;

		$pdf->text( self::LEFT, $y, __( 'Billed to', 'wpfy-b2b-wholesale' ), 9, Pdf::BOLD, 0.4 );

		$y += 5.0;

		foreach ( $this->billing_lines( $data ) as $line ) {
			$pdf->text( self::LEFT, $y, $line, 10 );

			$y += 4.6;
		}

		return $y + 3.0;
	}

	/**
	 * The address block, from the company where there is one.
	 *
	 * @param array<string, mixed> $data Invoice data.
	 * @return string[]
	 */
	private function billing_lines( array $data ): array {
		$order   = $data['order'];
		$company = $data['company'];
		$lines   = array();

		if ( $company instanceof Company ) {
			$lines[] = $company->name;

			foreach ( $company->billing_address->to_array() as $key => $value ) {
				// `company` is skipped because the company's own name is already
				// the first line; printing both gives "Northwind Trading" twice.
				if ( in_array( $key, array( 'label', 'first_name', 'last_name', 'company' ), true ) || '' === trim( (string) $value ) ) {
					continue;
				}

				$lines[] = (string) $value;
			}

			if ( '' !== $company->tax_id ) {
				$lines[] = sprintf(
					/* translators: %s: a tax registration number. */
					__( 'Tax ID: %s', 'wpfy-b2b-wholesale' ),
					$company->tax_id
				);
			}
		}

		// No company, or a company with no address on file — fall back to what
		// the customer actually typed at checkout rather than print nothing.
		if ( count( $lines ) < 2 ) {
			$formatted = $order->get_formatted_billing_address();

			if ( is_string( $formatted ) && '' !== $formatted ) {
				foreach ( explode( "\n", wp_strip_all_tags( str_replace( '<br/>', "\n", $formatted ) ) ) as $line ) {
					if ( '' !== trim( $line ) && ! in_array( trim( $line ), $lines, true ) ) {
						$lines[] = trim( $line );
					}
				}
			}
		}

		return array() === $lines ? array( (string) $order->get_billing_company() ) : $lines;
	}

	/**
	 * The line table, paginating when it runs off the page.
	 *
	 * @param Pdf                  $pdf      The document.
	 * @param array<string, mixed> $data     Invoice data.
	 * @param float                $y        Current y.
	 * @param string               $currency Currency prefix.
	 * @return float
	 */
	private function draw_lines( Pdf $pdf, array $data, float $y, string $currency ): float {
		$y = $this->draw_table_head( $pdf, $y );

		foreach ( (array) $data['lines'] as $line ) {
			$name = (string) $line['name'];

			if ( '' !== (string) $line['sku'] ) {
				$name .= '  (' . $line['sku'] . ')';
			}

			$wrapped = $pdf->wrap( $name, 96, 9.5 );

			if ( $y + ( count( $wrapped ) * 4.4 ) > self::PAGE_BOTTOM ) {
				$pdf->add_page();

				$y = $this->draw_table_head( $pdf, self::PAGE_TOP );
			}

			foreach ( $wrapped as $index => $part ) {
				$pdf->text( self::LEFT + 2, $y + ( $index * 4.4 ), $part, 9.5 );
			}

			$pdf->text_right( 132, $y, number_format_i18n( (float) $line['qty'] ), 9.5 );
			$pdf->text_right( 160, $y, $currency . $this->amount( (float) $line['each'] ), 9.5 );
			$pdf->text_right( self::RIGHT - 2, $y, $currency . $this->amount( (float) $line['total'] ), 9.5 );

			$y += max( 6.2, count( $wrapped ) * 4.4 + 1.8 );
		}

		return $y;
	}

	/**
	 * The table's header band.
	 *
	 * @param Pdf   $pdf The document.
	 * @param float $y   Current y.
	 * @return float
	 */
	private function draw_table_head( Pdf $pdf, float $y ): float {
		$pdf->fill( self::LEFT, $y, self::RIGHT - self::LEFT, 7.0 );

		$pdf->text( self::LEFT + 2, $y + 4.8, __( 'Description', 'wpfy-b2b-wholesale' ), 9, Pdf::BOLD );
		$pdf->text_right( 132, $y + 4.8, __( 'Qty', 'wpfy-b2b-wholesale' ), 9, Pdf::BOLD );
		$pdf->text_right( 160, $y + 4.8, __( 'Each', 'wpfy-b2b-wholesale' ), 9, Pdf::BOLD );
		$pdf->text_right( self::RIGHT - 2, $y + 4.8, __( 'Amount', 'wpfy-b2b-wholesale' ), 9, Pdf::BOLD );

		return $y + 12.5;
	}

	/**
	 * Subtotal, extras, tax and the total.
	 *
	 * @param Pdf                  $pdf      The document.
	 * @param array<string, mixed> $data     Invoice data.
	 * @param float                $y        Current y.
	 * @param string               $currency Currency prefix.
	 * @return void
	 */
	private function draw_totals( Pdf $pdf, array $data, float $y, string $currency ): void {
		if ( $y > self::PAGE_BOTTOM - 40 ) {
			$pdf->add_page();

			$y = self::PAGE_TOP;
		}

		$pdf->rule( 132, $y - 2, self::RIGHT );

		$y += 4.0;

		$rows = array( array( __( 'Subtotal', 'wpfy-b2b-wholesale' ), (float) $data['subtotal'], false ) );

		foreach ( (array) $data['extras'] as $extra ) {
			$rows[] = array( (string) $extra['label'], (float) $extra['amount'], false );
		}

		if ( abs( (float) $data['tax'] ) > 0.00005 ) {
			$rows[] = array( __( 'Tax', 'wpfy-b2b-wholesale' ), (float) $data['tax'], false );
		}

		$rows[] = array( __( 'Total', 'wpfy-b2b-wholesale' ), (float) $data['total'], true );

		foreach ( $rows as $row ) {
			$font = $row[2] ? Pdf::BOLD : Pdf::REGULAR;

			$pdf->text_right( 160, $y, (string) $row[0], $row[2] ? 10.5 : 9.5, $font );
			$pdf->text_right( self::RIGHT - 2, $y, $currency . $this->amount( (float) $row[1] ), $row[2] ? 10.5 : 9.5, $font );

			$y += $row[2] ? 7.0 : 5.4;
		}

		$outstanding = (float) $data['outstanding'];

		if ( $outstanding > 0.00005 && abs( $outstanding - (float) $data['total'] ) > 0.00005 ) {
			$pdf->text_right( 160, $y, __( 'Still to pay', 'wpfy-b2b-wholesale' ), 10, Pdf::BOLD );
			$pdf->text_right( self::RIGHT - 2, $y, $currency . $this->amount( $outstanding ), 10, Pdf::BOLD );
		}

		if ( $outstanding <= 0.00005 ) {
			$pdf->text_right( self::RIGHT - 2, $y, __( 'PAID IN FULL', 'wpfy-b2b-wholesale' ), 10, Pdf::BOLD );
		}
	}

	/**
	 * Payment terms and instructions at the foot of the last page.
	 *
	 * @param Pdf                  $pdf  The document.
	 * @param array<string, mixed> $data Invoice data.
	 * @return void
	 */
	private function draw_footer( Pdf $pdf, array $data ): void {
		$y = 268.0;

		$pdf->rule( self::LEFT, $y, self::RIGHT );

		$y += 5.0;

		$terms = (int) $data['terms_days'] > 0
			? sprintf(
				/* translators: 1: a number of days, 2: a date. */
				__( 'Payment terms: %1$d days. Due %2$s.', 'wpfy-b2b-wholesale' ),
				(int) $data['terms_days'],
				$this->date( (string) $data['due_at'] )
			)
			: __( 'Payment due on receipt.', 'wpfy-b2b-wholesale' );

		$pdf->text( self::LEFT, $y, $terms, 9, Pdf::REGULAR, 0.3 );

		$instructions = $this->module->payment_instructions();

		if ( '' !== $instructions ) {
			$y += 4.4;

			foreach ( $pdf->wrap( $instructions, self::RIGHT - self::LEFT, 8.5 ) as $index => $line ) {
				$pdf->text( self::LEFT, $y + ( $index * 3.9 ), $line, 8.5, Pdf::REGULAR, 0.4 );
			}
		}
	}

	/**
	 * The currency, as something the standard fonts can actually print.
	 *
	 * A great many currency symbols — the Taka among them — have no Latin-1
	 * code point, and printing a question mark on an invoice is worse than
	 * printing the ISO code. So the symbol is tested first and the code used
	 * when it will not survive.
	 *
	 * @param Pdf    $pdf      The document, which knows what it can encode.
	 * @param string $currency Currency code.
	 * @return string A prefix, with its trailing space where one is wanted.
	 */
	private function currency_prefix( Pdf $pdf, string $currency ): string {
		$symbol = function_exists( 'get_woocommerce_currency_symbol' )
			? html_entity_decode( get_woocommerce_currency_symbol( $currency ), ENT_QUOTES, 'UTF-8' )
			: '';

		if ( '' !== $symbol && $pdf->can_render( $symbol ) ) {
			return $symbol;
		}

		return '' !== $currency ? $currency . ' ' : '';
	}

	/**
	 * Format an amount without a currency symbol.
	 *
	 * @param float $amount The amount.
	 * @return string
	 */
	private function amount( float $amount ): string {
		$decimals = function_exists( 'wc_get_price_decimals' ) ? wc_get_price_decimals() : 2;

		return number_format( $amount, $decimals, '.', ',' );
	}

	/**
	 * Render a stored UTC datetime as a date in the site's timezone.
	 *
	 * @param string $mysql_datetime MySQL datetime in UTC.
	 * @return string
	 */
	private function date( string $mysql_datetime ): string {
		if ( '' === $mysql_datetime ) {
			return '—';
		}

		$formatted = wp_date( (string) get_option( 'date_format', 'Y-m-d' ), (int) strtotime( $mysql_datetime . ' UTC' ) );

		return is_string( $formatted ) && '' !== $formatted ? $formatted : $mysql_datetime;
	}

	/**
	 * The filename the browser saves it under.
	 *
	 * @param array<string, mixed> $data Invoice data.
	 * @return string
	 */
	private function filename( array $data ): string {
		return sanitize_file_name( sprintf( 'invoice-%s.pdf', (string) $data['number'] ) );
	}
}
