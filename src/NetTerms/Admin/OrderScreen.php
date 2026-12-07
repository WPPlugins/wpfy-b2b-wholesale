<?php
/**
 * Net terms on the order screen.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms\Admin;

use OFB\Core\Companies\Admin\CompanyAdmin;
use OFB\Core\Companies\Company;
use OFB\Core\NetTerms\Gateway;
use OFB\Core\NetTerms\NetTermsModule;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * The account panel on an order placed on terms.
 *
 * Whoever opens an order wants three things without leaving the screen: what it
 * took off the customer's credit, whether it has been invoiced, and whether it
 * has been paid. Everything here is a link to somewhere that can act on it
 * rather than a control that acts from here — money moves on the accounts
 * screen, where the form asks for a reference and a note.
 */
final class OrderScreen {

	/**
	 * Constructor.
	 *
	 * @param NetTermsModule $module Net terms module.
	 */
	public function __construct( private readonly NetTermsModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 20, 2 );
	}

	/**
	 * Register the panel on whichever order screen this install uses.
	 *
	 * @param string $screen_id Current screen id.
	 * @param mixed  $post      The post or order object.
	 * @return void
	 */
	public function add_meta_box( $screen_id, $post = null ): void {
		$order = $this->order_from( $post );

		if ( ! $order instanceof WC_Order || Gateway::ID !== $order->get_payment_method() ) {
			return;
		}

		add_meta_box(
			'ofbcore-net-terms',
			__( 'Credit account', 'wpfy-b2b-wholesale' ),
			array( $this, 'render' ),
			$screen_id,
			'side',
			'default'
		);
	}

	/**
	 * Render the panel.
	 *
	 * @param mixed $post The post or order object.
	 * @return void
	 */
	public function render( $post ): void {
		$order = $this->order_from( $post );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$company     = $this->module->company_for_order( $order );
		$credit      = $this->module->credit();
		$invoices    = $this->module->invoices();
		$charged     = $credit->charged_amount( $order );
		$outstanding = $credit->outstanding_on( $order );

		echo '<table class="widefat" style="border:0"><tbody>';

		$this->row(
			__( 'Company', 'wpfy-b2b-wholesale' ),
			$company instanceof Company
				? sprintf( '<a href="%s">%s</a>', esc_url( AccountsAdmin::url( $company->id ) ), esc_html( $company->name ) )
				: esc_html__( 'None recorded', 'wpfy-b2b-wholesale' )
		);

		$this->row(
			__( 'Charged to credit', 'wpfy-b2b-wholesale' ),
			esc_html( $charged > 0 ? CompanyAdmin::money( $charged ) : __( 'Nothing', 'wpfy-b2b-wholesale' ) )
		);

		if ( $charged > 0 ) {
			$this->row(
				__( 'Still owed', 'wpfy-b2b-wholesale' ),
				$outstanding > 0.00005
					? '<strong>' . esc_html( CompanyAdmin::money( $outstanding ) ) . '</strong>'
					: '<strong>' . esc_html__( 'Paid in full', 'wpfy-b2b-wholesale' ) . '</strong>'
			);
		}

		$number = $invoices->number( $order );

		$this->row(
			__( 'Invoice', 'wpfy-b2b-wholesale' ),
			'' !== $number
				? sprintf(
					'%s<br /><a href="%s">%s</a>',
					esc_html( $number ),
					esc_url( $this->invoice_url( $order ) ),
					esc_html__( 'Download PDF', 'wpfy-b2b-wholesale' )
				)
				: esc_html(
					sprintf(
						/* translators: %s: an order status label. */
						__( 'Issued when the order becomes %s.', 'wpfy-b2b-wholesale' ),
						$this->status_label( $this->module->invoice_on_status() )
					)
				)
		);

		if ( '' !== $number ) {
			$this->row( __( 'Due', 'wpfy-b2b-wholesale' ), esc_html( CompanyAdmin::local_date( $invoices->due_at( $order ) ) ) );
		}

		$reference = $this->module->purchase_orders()->for_order( $order );

		if ( '' !== $reference ) {
			$this->row( __( 'Their PO', 'wpfy-b2b-wholesale' ), esc_html( $reference ) );
		}

		echo '</tbody></table>';

		if ( $company instanceof Company && $outstanding > 0.00005 ) {
			printf(
				'<p><a class="button button-primary" href="%s">%s</a></p>',
				esc_url( AccountsAdmin::url( $company->id ) ),
				esc_html__( 'Record a payment', 'wpfy-b2b-wholesale' )
			);
		}
	}

	/**
	 * The admin invoice link, nonced.
	 *
	 * @param WC_Order $order The order.
	 * @return string
	 */
	private function invoice_url( WC_Order $order ): string {
		return wp_nonce_url(
			add_query_arg(
				array(
					'action' => 'ofbcore_invoice',
					'order'  => (int) $order->get_id(),
				),
				admin_url( 'admin-post.php' )
			),
			'ofbcore_invoice_' . $order->get_id(),
			'invoice_nonce'
		);
	}

	/**
	 * One row of the panel.
	 *
	 * @param string $label Row label.
	 * @param string $value Escaped markup for the value.
	 * @return void
	 */
	private function row( string $label, string $value ): void {
		printf(
			'<tr><th scope="row" style="text-align:left;padding:4px 8px 4px 0">%s</th><td style="padding:4px 0">%s</td></tr>',
			esc_html( $label ),
			// Callers escape their own value: some rows are links and some are
			// plain text, and double-escaping the links would show the markup.
			wp_kses_post( $value )
		);
	}

	/**
	 * An order status slug, in words.
	 *
	 * @param string $status Status slug.
	 * @return string
	 */
	private function status_label( string $status ): string {
		$statuses = function_exists( 'wc_get_order_statuses' ) ? wc_get_order_statuses() : array();

		return (string) ( $statuses[ 'wc-' . $status ] ?? $status );
	}

	/**
	 * Get an order from whatever the screen handed us.
	 *
	 * HPOS passes the order; the legacy screen passes a post. Both happen on
	 * the same site depending on how it was configured.
	 *
	 * @param mixed $post Post or order.
	 * @return WC_Order|null
	 */
	private function order_from( $post ): ?WC_Order {
		if ( $post instanceof WC_Order ) {
			return $post;
		}

		if ( is_object( $post ) && isset( $post->ID ) ) {
			$order = wc_get_order( (int) $post->ID );

			return $order instanceof WC_Order ? $order : null;
		}

		return null;
	}
}
