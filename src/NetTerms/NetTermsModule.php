<?php
/**
 * Net terms module.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyContext;
use OFB\Core\Contracts\ProvidesCapabilities;
use OFB\Core\Contracts\ProvidesMigrations;
use OFB\Core\Contracts\ProvidesSettings;
use OFB\Core\Modules\AbstractModule;
use OFB\Core\NetTerms\Admin\AccountsAdmin;
use OFB\Core\NetTerms\Admin\OrderScreen;
use OFB\Core\NetTerms\Blocks\NetTermsBlockSupport;
use OFB\Core\NetTerms\Contracts\CreditEntryRepository;
use OFB\Core\NetTerms\Migrations\Migration0005Payments;
use OFB\Core\NetTerms\Repositories\WpdbCreditEntryRepository;
use OFB\Core\Settings\Field;
use OFB\Core\Settings\Section;
use OFB\Core\Support\Logger;
use OFB\Core\Template\TemplateLoader;
use WC_Order;

defined( 'ABSPATH' ) || exit;

/**
 * Selling on account: an agreed limit, an invoice, and a payment later.
 *
 * The oldest arrangement in trade, and the one thing a B2B store cannot do
 * without. Everything here follows from the fact that the money has not moved:
 * the order is real, the goods go out, and the shop is carrying the risk until
 * the customer pays. The credit limit is the only thing managing that risk,
 * which is why it is enforced in a single conditional statement rather than a
 * read followed by a write.
 */
final class NetTermsModule extends AbstractModule implements ProvidesCapabilities, ProvidesSettings, ProvidesMigrations {

	/**
	 * Module identifier. Permanent: it keys this module's settings group.
	 */
	public const ID = 'net_terms';

	/**
	 * Capability required to see and move money on a credit account.
	 */
	public const CAP_MANAGE = 'ofbcore_manage_credit';

	/**
	 * Order meta naming the company an order was placed for.
	 *
	 * Written at checkout rather than derived later, because a customer can be
	 * moved between companies and an old order must keep saying who it was for.
	 */
	public const COMPANY_META = CompanyContext::ORDER_COMPANY_META;

	/**
	 * Ledger repository.
	 *
	 * @var CreditEntryRepository|null
	 */
	private ?CreditEntryRepository $entries = null;

	/**
	 * Credit service.
	 *
	 * @var CreditAccount|null
	 */
	private ?CreditAccount $credit = null;

	/**
	 * Invoicing.
	 *
	 * @var Invoice|null
	 */
	private ?Invoice $invoices = null;

	/**
	 * Invoice rendering.
	 *
	 * @var InvoiceRenderer|null
	 */
	private ?InvoiceRenderer $renderer = null;

	/**
	 * Purchase order references.
	 *
	 * @var PurchaseOrders|null
	 */
	private ?PurchaseOrders $purchase_orders = null;

	/**
	 * {@inheritDoc}
	 */
	public function id(): string {
		return self::ID;
	}

	/**
	 * {@inheritDoc}
	 */
	public function name(): string {
		return __( 'Net terms', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 */
	public function description(): string {
		return __( 'Lets approved companies order against a credit limit and pay on invoice, with a ledger of every movement and a screen for recording payments.', 'wpfy-b2b-wholesale' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * Companies is not optional here. A credit limit belongs to a company, and
	 * without that module there is nothing to hold one.
	 */
	public function dependencies(): array {
		return array( CompaniesModule::ID );
	}

	/**
	 * {@inheritDoc}
	 */
	public function register(): void {
		add_filter( 'ofbcore_settings_defaults', array( $this, 'settings_defaults' ) );

		add_filter( 'woocommerce_payment_gateways', array( $this, 'register_gateway' ) );
		add_action( 'woocommerce_blocks_payment_method_type_registration', array( $this, 'register_block_support' ) );

		$this->purchase_orders()->register();
		$this->renderer()->register();

		// Invoicing, and putting credit back when an order goes away.
		add_action( 'woocommerce_order_status_' . $this->invoice_on_status(), array( $this, 'on_invoice_status' ), 20 );
		add_action( 'woocommerce_order_status_cancelled', array( $this, 'on_order_cancelled' ), 20 );
		add_action( 'woocommerce_order_status_refunded', array( $this, 'on_order_refunded' ), 20 );
		add_action( 'woocommerce_order_status_failed', array( $this, 'on_order_cancelled' ), 20 );

		add_action( 'woocommerce_thankyou_' . Gateway::ID, array( $this, 'thankyou' ) );
		add_action( 'woocommerce_email_before_order_table', array( $this, 'email_instructions' ), 10, 3 );

		// A deleted company must not leave its ledger behind for whatever is
		// created with that id next.
		add_action( 'ofbcore_after_company_delete', array( $this, 'on_company_deleted' ) );

		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'account_order_actions' ), 10, 2 );

		if ( is_admin() ) {
			( new AccountsAdmin( $this ) )->register();
			( new OrderScreen( $this ) )->register();
		}
	}

	/**
	 * {@inheritDoc}
	 */
	public function capabilities(): array {
		return array(
			self::CAP_MANAGE => array( 'administrator', 'shop_manager' ),
		);
	}

	/**
	 * {@inheritDoc}
	 */
	public function migrations(): array {
		return array( Migration0005Payments::class );
	}

	/**
	 * Add the gateway to WooCommerce's list.
	 *
	 * @param array<int, mixed> $gateways Registered gateways.
	 * @return array<int, mixed>
	 */
	public function register_gateway( $gateways ): array {
		$gateways   = (array) $gateways;
		$gateways[] = Gateway::class;

		return $gateways;
	}

	/**
	 * Add the gateway to the block checkout's list.
	 *
	 * @param mixed $registry The block payment method registry.
	 * @return void
	 */
	public function register_block_support( $registry ): void {
		if ( ! is_object( $registry ) || ! method_exists( $registry, 'register' ) ) {
			return;
		}

		if ( ! class_exists( '\Automattic\WooCommerce\Blocks\Payments\Integrations\AbstractPaymentMethodType' ) ) {
			return;
		}

		$registry->register( new NetTermsBlockSupport( $this ) );
	}

	/**
	 * {@inheritDoc}
	 */
	public function settings_sections(): array {
		return array(
			new Section(
				'terms',
				__( 'Terms', 'wpfy-b2b-wholesale' ),
				__( 'Defaults for companies that have not been given their own. A company’s own terms always win.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'terms_days',
						Field::TYPE_NUMBER,
						__( 'Days to pay', 'wpfy-b2b-wholesale' ),
						__( 'Net 30 is the usual arrangement. Zero means payment is due on receipt.', 'wpfy-b2b-wholesale' ),
						30,
						array(),
						array(
							'min'  => 0,
							'max'  => 365,
							'step' => 1,
						)
					),
					new Field(
						'order_status',
						Field::TYPE_SELECT,
						__( 'An order placed on account becomes', 'wpfy-b2b-wholesale' ),
						__( 'Not “paid”, whichever is chosen — nothing has been paid yet, and recording it as paid would make every revenue report in the shop wrong.', 'wpfy-b2b-wholesale' ),
						'processing',
						$this->order_status_choices()
					),
				)
			),
			new Section(
				'invoicing',
				__( 'Invoicing', 'wpfy-b2b-wholesale' ),
				__( 'Invoice numbers have to be sequential and gapless in most places a business sells, so the counter here is separate from order numbers and only ever moves forward.', 'wpfy-b2b-wholesale' ),
				array(
					new Field(
						'invoice_on',
						Field::TYPE_SELECT,
						__( 'Issue the invoice when an order becomes', 'wpfy-b2b-wholesale' ),
						__( 'Most shops invoice on despatch. Some invoice as soon as the order is taken.', 'wpfy-b2b-wholesale' ),
						'completed',
						$this->order_status_choices()
					),
					new Field(
						'invoice_format',
						Field::TYPE_TEXT,
						__( 'Invoice number format', 'wpfy-b2b-wholesale' ),
						__( 'Use {number} for the sequence, and {year} or {month} if you want them in it.', 'wpfy-b2b-wholesale' ),
						'INV-{number}'
					),
					new Field(
						'invoice_padding',
						Field::TYPE_NUMBER,
						__( 'Pad the sequence to', 'wpfy-b2b-wholesale' ),
						__( 'Digits. Five gives INV-00001.', 'wpfy-b2b-wholesale' ),
						5,
						array(),
						array(
							'min'  => 1,
							'max'  => 12,
							'step' => 1,
						)
					),
					new Field(
						'invoice_start',
						Field::TYPE_NUMBER,
						__( 'Start the sequence at', 'wpfy-b2b-wholesale' ),
						__( 'Only read before the first invoice is issued. Set it to carry on from an old system’s numbering.', 'wpfy-b2b-wholesale' ),
						1,
						array(),
						array(
							'min'  => 1,
							'step' => 1,
						)
					),
					new Field(
						'payment_instructions',
						Field::TYPE_TEXTAREA,
						__( 'Payment instructions', 'wpfy-b2b-wholesale' ),
						__( 'Printed at the foot of every invoice. Bank details go here.', 'wpfy-b2b-wholesale' ),
						''
					),
				)
			),
		);
	}

	/**
	 * The order statuses an admin may choose between.
	 *
	 * @return array<string, string>
	 */
	private function order_status_choices(): array {
		if ( ! function_exists( 'wc_get_order_statuses' ) ) {
			return array( 'processing' => 'processing' );
		}

		$choices = array();

		foreach ( wc_get_order_statuses() as $slug => $label ) {
			$choices[ (string) preg_replace( '/^wc-/', '', $slug ) ] = $label;
		}

		return $choices;
	}

	/**
	 * Contribute this module's defaults so they resolve on the front end too.
	 *
	 * @param array<string, mixed> $defaults Existing defaults.
	 * @return array<string, mixed>
	 */
	public function settings_defaults( array $defaults ): array {
		$defaults[ self::ID ] = array_merge(
			array(
				'terms_days'           => 30,
				'order_status'         => 'processing',
				'invoice_on'           => 'completed',
				'invoice_format'       => 'INV-{number}',
				'invoice_padding'      => 5,
				'invoice_start'        => 1,
				'payment_instructions' => '',
			),
			$defaults[ self::ID ] ?? array()
		);

		return $defaults;
	}

	/**
	 * Issue the invoice when an order reaches the configured status.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function on_invoice_status( $order_id ): void {
		$order = wc_get_order( (int) $order_id );

		if ( ! $order instanceof WC_Order || Gateway::ID !== $order->get_payment_method() ) {
			return;
		}

		$this->invoices()->issue( $order );
	}

	/**
	 * Put the credit back when an order is cancelled.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function on_order_cancelled( $order_id ): void {
		$order = wc_get_order( (int) $order_id );

		if ( $order instanceof WC_Order ) {
			$this->credit()->release( $order, __( 'Order cancelled.', 'wpfy-b2b-wholesale' ) );
		}
	}

	/**
	 * Put the credit back when an order is refunded.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function on_order_refunded( $order_id ): void {
		$order = wc_get_order( (int) $order_id );

		if ( $order instanceof WC_Order ) {
			$this->credit()->release( $order, __( 'Order refunded.', 'wpfy-b2b-wholesale' ) );
		}
	}

	/**
	 * Clean up after a deleted company.
	 *
	 * @param Company $company The company that went.
	 * @return void
	 */
	public function on_company_deleted( Company $company ): void {
		$this->entries()->delete_for_company( $company->id );
	}

	/**
	 * The gateway's instructions on the thank-you page.
	 *
	 * @param int $order_id Order id.
	 * @return void
	 */
	public function thankyou( $order_id ): void {
		$gateway = $this->gateway();

		if ( $gateway instanceof Gateway ) {
			$gateway->thankyou_page( (int) $order_id );
		}
	}

	/**
	 * The gateway's instructions in the order email.
	 *
	 * @param mixed $order         The order.
	 * @param bool  $sent_to_admin Whether this is the shop's copy.
	 * @param bool  $plain_text    Whether the email is plain text.
	 * @return void
	 */
	public function email_instructions( $order, $sent_to_admin = false, $plain_text = false ): void {
		$gateway = $this->gateway();

		if ( $gateway instanceof Gateway ) {
			$gateway->email_instructions( $order, (bool) $sent_to_admin, (bool) $plain_text );
		}
	}

	/**
	 * Offer the invoice from the customer's own orders list.
	 *
	 * @param array<string, array<string, string>> $actions Row actions.
	 * @param mixed                                $order   The order.
	 * @return array<string, array<string, string>>
	 */
	public function account_order_actions( $actions, $order = null ): array {
		$actions = (array) $actions;

		if ( ! $order instanceof WC_Order || ! $this->invoices()->exists( $order ) ) {
			return $actions;
		}

		$actions['ofbcore_invoice'] = array(
			'url'  => $this->renderer()->url( $order ),
			'name' => __( 'Invoice', 'wpfy-b2b-wholesale' ),
		);

		return $actions;
	}

	/**
	 * The company an order was placed for.
	 *
	 * @param WC_Order $order The order.
	 * @return int
	 */
	public function company_id_for_order( WC_Order $order ): int {
		$stored = (int) $order->get_meta( self::COMPANY_META );

		if ( $stored > 0 ) {
			return $stored;
		}

		// An order placed before this module existed, or through another
		// gateway: fall back to whichever company the customer belongs to now.
		$customer_id = (int) $order->get_customer_id();

		if ( $customer_id <= 0 || ! function_exists( 'ofbcore_get_company_for_user' ) ) {
			return 0;
		}

		$company = ofbcore_get_company_for_user( $customer_id );

		return $company instanceof Company ? $company->id : 0;
	}

	/**
	 * The company an order was placed for, as an entity.
	 *
	 * @param WC_Order $order The order.
	 * @return Company|null
	 */
	public function company_for_order( WC_Order $order ): ?Company {
		$company_id = $this->company_id_for_order( $order );

		return $company_id > 0 ? $this->companies()?->companies()->find( $company_id ) : null;
	}

	/**
	 * The company the current visitor is buying for.
	 *
	 * @return Company|null
	 */
	public function current_company(): ?Company {
		if ( ! function_exists( 'ofbcore_get_current_company' ) ) {
			return null;
		}

		return ofbcore_get_current_company();
	}

	/**
	 * A company's orders that still owe something.
	 *
	 * @param int $company_id Company id.
	 * @return WC_Order[]
	 */
	public function outstanding_orders( int $company_id ): array {
		if ( $company_id <= 0 || ! function_exists( 'wc_get_orders' ) ) {
			return array();
		}

		$orders = wc_get_orders(
			/**
			 * Filters the query for a company's unpaid orders.
			 *
			 * @since 0.7.0
			 *
			 * @param array<string, mixed> $args       Query arguments.
			 * @param int                  $company_id Company id.
			 */
			(array) apply_filters(
				'ofbcore_outstanding_orders_args',
				array(
					'limit'          => 100,
					'payment_method' => Gateway::ID,
					'meta_key'       => self::COMPANY_META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Indexed order meta; the alternative is loading every order the company ever placed.
					'meta_value'     => (string) $company_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value -- See above.
					'orderby'        => 'date',
					'order'          => 'ASC',
				),
				$company_id
			)
		);

		return array_values(
			array_filter(
				is_array( $orders ) ? $orders : array(),
				fn( $order ): bool => $order instanceof WC_Order && $this->credit()->outstanding_on( $order ) > 0.00005
			)
		);
	}

	/**
	 * Who the invoice is from.
	 *
	 * @return array{name: string, lines: string[]}
	 */
	public function seller_details(): array {
		$lines = array_filter(
			array(
				(string) get_option( 'woocommerce_store_address', '' ),
				(string) get_option( 'woocommerce_store_address_2', '' ),
				trim( (string) get_option( 'woocommerce_store_city', '' ) . ' ' . (string) get_option( 'woocommerce_store_postcode', '' ) ),
			),
			static fn( string $line ): bool => '' !== trim( $line )
		);

		/**
		 * Filters the seller details printed on an invoice.
		 *
		 * @since 0.7.0
		 *
		 * @param array{name: string, lines: string[]} $details Seller name and address lines.
		 */
		return (array) apply_filters(
			'ofbcore_invoice_seller',
			array(
				'name'  => (string) get_bloginfo( 'name' ),
				'lines' => array_values( $lines ),
			)
		);
	}

	/**
	 * Payment methods offered in the record-a-payment form.
	 *
	 * @return string[]
	 */
	public function payment_methods(): array {
		/**
		 * Filters the payment methods suggested when recording a payment.
		 *
		 * @since 0.7.0
		 *
		 * @param string[] $methods Method names.
		 */
		return (array) apply_filters(
			'ofbcore_payment_methods',
			array(
				__( 'Bank transfer', 'wpfy-b2b-wholesale' ),
				__( 'Cheque', 'wpfy-b2b-wholesale' ),
				__( 'Card', 'wpfy-b2b-wholesale' ),
				__( 'Cash', 'wpfy-b2b-wholesale' ),
				__( 'Direct debit', 'wpfy-b2b-wholesale' ),
			)
		);
	}

	/**
	 * The status an order placed on account becomes.
	 *
	 * @return string
	 */
	public function order_status(): string {
		return (string) $this->setting( 'order_status', 'processing' );
	}

	/**
	 * The status at which an invoice is issued.
	 *
	 * @return string
	 */
	public function invoice_on_status(): string {
		return (string) $this->setting( 'invoice_on', 'completed' );
	}

	/**
	 * Default days to pay.
	 *
	 * @return int
	 */
	public function default_terms_days(): int {
		return max( 0, (int) $this->setting( 'terms_days', 30 ) );
	}

	/**
	 * The invoice number pattern.
	 *
	 * @return string
	 */
	public function invoice_format(): string {
		$format = (string) $this->setting( 'invoice_format', 'INV-{number}' );

		return '' !== trim( $format ) ? $format : 'INV-{number}';
	}

	/**
	 * How many digits the sequence is padded to.
	 *
	 * @return int
	 */
	public function invoice_padding(): int {
		return max( 1, min( 12, (int) $this->setting( 'invoice_padding', 5 ) ) );
	}

	/**
	 * Where the sequence starts.
	 *
	 * @return int
	 */
	public function invoice_start(): int {
		return max( 1, (int) $this->setting( 'invoice_start', 1 ) );
	}

	/**
	 * Instructions printed at the foot of an invoice.
	 *
	 * @return string
	 */
	public function payment_instructions(): string {
		return trim( (string) $this->setting( 'payment_instructions', '' ) );
	}

	/**
	 * The gateway instance WooCommerce is holding, if any.
	 *
	 * @return Gateway|null
	 */
	public function gateway(): ?Gateway {
		if ( ! function_exists( 'WC' ) || null === WC()->payment_gateways() ) {
			return null;
		}

		$gateways = WC()->payment_gateways()->payment_gateways();

		return $gateways[ Gateway::ID ] ?? null;
	}

	/**
	 * Ledger repository.
	 *
	 * @return CreditEntryRepository
	 */
	public function entries(): CreditEntryRepository {
		if ( null === $this->entries ) {
			/**
			 * Filters the credit ledger repository implementation.
			 *
			 * @since 0.7.0
			 *
			 * @param CreditEntryRepository $repository Repository instance.
			 */
			$this->entries = apply_filters(
				'ofbcore_credit_entry_repository',
				new WpdbCreditEntryRepository( $this->plugin()->tables(), $this->plugin()->logger() )
			);
		}

		return $this->entries;
	}

	/**
	 * Credit service.
	 *
	 * @return CreditAccount
	 */
	public function credit(): CreditAccount {
		if ( null === $this->credit ) {
			$this->credit = new CreditAccount( $this, $this->entries() );
		}

		return $this->credit;
	}

	/**
	 * Invoicing.
	 *
	 * @return Invoice
	 */
	public function invoices(): Invoice {
		if ( null === $this->invoices ) {
			$this->invoices = new Invoice( $this );
		}

		return $this->invoices;
	}

	/**
	 * Invoice rendering.
	 *
	 * @return InvoiceRenderer
	 */
	public function renderer(): InvoiceRenderer {
		if ( null === $this->renderer ) {
			$this->renderer = new InvoiceRenderer( $this );
		}

		return $this->renderer;
	}

	/**
	 * Purchase order references.
	 *
	 * @return PurchaseOrders
	 */
	public function purchase_orders(): PurchaseOrders {
		if ( null === $this->purchase_orders ) {
			$this->purchase_orders = new PurchaseOrders();
		}

		return $this->purchase_orders;
	}

	/**
	 * The Companies module.
	 *
	 * @return CompaniesModule|null
	 */
	public function companies(): ?CompaniesModule {
		$module = $this->plugin()->modules()->get( CompaniesModule::ID );

		return $module instanceof CompaniesModule ? $module : null;
	}

	/**
	 * Template loader.
	 *
	 * @return TemplateLoader
	 */
	public function templates(): TemplateLoader {
		return $this->plugin()->templates();
	}

	/**
	 * Logger.
	 *
	 * @return Logger
	 */
	public function logger(): Logger {
		return $this->plugin()->logger();
	}
}
