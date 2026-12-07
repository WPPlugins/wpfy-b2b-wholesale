<?php
/**
 * Credit accounts admin.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\NetTerms\Admin;

use OFB\Core\Companies\Admin\CompanyAdmin;
use OFB\Core\Companies\Company;
use OFB\Core\NetTerms\CreditEntry;
use OFB\Core\NetTerms\NetTermsModule;
use WC_Order;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Where the shop sees what is owed and records what has been paid.
 *
 * Two screens in one: a list of every company with a credit account and what it
 * owes, and a ledger for one company with the form that records a payment
 * against it. Recording a payment is the single most important write in this
 * module — it is the one a person does by hand, from a bank statement, and
 * getting it wrong means a customer is either chased for money they have paid
 * or allowed to spend money they have not.
 *
 * So the form is deliberately dull: an amount, how it arrived, their reference,
 * and a note. No bulk actions, no inline editing, nothing that lets a stray
 * click move money.
 */
final class AccountsAdmin {

	/**
	 * Submenu slug.
	 */
	public const PAGE_SLUG = 'ofb-core-accounts';

	/**
	 * Nonce action for writes on these screens.
	 */
	private const NONCE = 'ofbcore_credit_admin';

	/**
	 * The only markup the two option-list helpers are allowed to produce.
	 *
	 * They build their own strings, so their output is checked on the way out
	 * rather than trusted because of where it came from.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private const SELECT_MARKUP = array(
		'select'   => array(
			'id'   => true,
			'name' => true,
		),
		'option'   => array( 'value' => true ),
		'datalist' => array( 'id' => true ),
	);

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
		add_action( 'ofbcore_admin_menu', array( $this, 'add_page' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'enqueue' ) );
		add_action( 'admin_post_ofbcore_record_payment', array( $this, 'handle_payment' ) );
		add_action( 'admin_post_ofbcore_delete_credit_entry', array( $this, 'handle_delete' ) );
	}

	/**
	 * Register the submenu.
	 *
	 * @param string $parent_slug Parent menu slug.
	 * @return void
	 */
	public function add_page( string $parent_slug ): void {
		add_submenu_page(
			$parent_slug,
			__( 'Credit accounts', 'wpfy-b2b-wholesale' ),
			__( 'Credit accounts', 'wpfy-b2b-wholesale' ),
			NetTermsModule::CAP_MANAGE,
			self::PAGE_SLUG,
			array( $this, 'render' )
		);
	}

	/**
	 * Load the shared admin styles on this screen.
	 *
	 * @param string $hook_suffix Current admin page.
	 * @return void
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( ! str_contains( $hook_suffix, self::PAGE_SLUG ) ) {
			return;
		}

		wp_enqueue_style( 'ofbcore-companies-admin', OFBCORE_URL . 'assets/css/companies-admin.css', array(), OFBCORE_VERSION );
	}

	/**
	 * The screen URL.
	 *
	 * @param int $company_id Company to open, or 0 for the list.
	 * @return string
	 */
	public static function url( int $company_id = 0 ): string {
		$args = array( 'page' => self::PAGE_SLUG );

		if ( $company_id > 0 ) {
			$args['company'] = $company_id;
		}

		return add_query_arg( $args, admin_url( 'admin.php' ) );
	}

	/**
	 * Render whichever view was asked for.
	 *
	 * @return void
	 */
	public function render(): void {
		if ( ! current_user_can( NetTermsModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to manage credit accounts.', 'wpfy-b2b-wholesale' ), 403 );
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only navigation between two views of the same screen.
		$company_id = isset( $_GET['company'] ) ? absint( wp_unslash( $_GET['company'] ) ) : 0;

		echo '<div class="wrap ofbcore-admin">';

		$this->render_notices();

		if ( $company_id > 0 ) {
			$this->render_account( $company_id );
		} else {
			$this->render_list();
		}

		echo '</div>';
	}

	/**
	 * Every company with a credit account.
	 *
	 * @return void
	 */
	private function render_list(): void {
		printf( '<h1>%s</h1>', esc_html__( 'Credit accounts', 'wpfy-b2b-wholesale' ) );

		$companies = array_filter(
			$this->module->companies()->companies()->query( array( 'per_page' => 200 ) ),
			static fn( Company $company ): bool => $company->has_credit_account()
		);

		if ( array() === $companies ) {
			printf(
				'<p>%s</p>',
				esc_html__( 'No company has a credit limit yet. Set one on a company to let it order on account.', 'wpfy-b2b-wholesale' )
			);

			return;
		}

		echo '<table class="widefat striped"><thead><tr>';

		foreach ( array(
			__( 'Company', 'wpfy-b2b-wholesale' ),
			__( 'Limit', 'wpfy-b2b-wholesale' ),
			__( 'Owed', 'wpfy-b2b-wholesale' ),
			__( 'Available', 'wpfy-b2b-wholesale' ),
			__( 'Terms', 'wpfy-b2b-wholesale' ),
			__( 'Status', 'wpfy-b2b-wholesale' ),
		) as $heading ) {
			printf( '<th scope="col">%s</th>', esc_html( $heading ) );
		}

		echo '</tr></thead><tbody>';

		foreach ( $companies as $company ) {
			$gap = $this->module->credit()->reconciliation_gap( $company );

			printf(
				'<tr><td><strong><a href="%1$s">%2$s</a></strong>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td><td>%8$s</td></tr>',
				esc_url( self::url( $company->id ) ),
				esc_html( $company->name ),
				// Surfaced rather than hidden: a balance that disagrees with its
				// own ledger means something wrote it directly, and the shop
				// should hear that from this screen and not from a customer.
				abs( $gap ) > 0.005
					? '<br /><span class="ofbcore-warning">' . esc_html(
						sprintf(
							/* translators: %s: an amount of money. */
							__( 'Ledger disagrees by %s', 'wpfy-b2b-wholesale' ),
							CompanyAdmin::money( $gap )
						)
					) . '</span>'
					: '',
				esc_html( CompanyAdmin::money( $company->credit_limit ) ),
				esc_html( CompanyAdmin::money( $company->credit_used ) ),
				esc_html( CompanyAdmin::money( $company->available_credit() ) ),
				esc_html(
					$this->module->invoices()->terms_days( $company ) > 0
						? sprintf(
							/* translators: %d: a number of days. */
							_n( '%d day', '%d days', $this->module->invoices()->terms_days( $company ), 'wpfy-b2b-wholesale' ),
							$this->module->invoices()->terms_days( $company )
						)
						: __( 'On receipt', 'wpfy-b2b-wholesale' )
				),
				esc_html( $company->status_label() )
			);
		}

		echo '</tbody></table>';
	}

	/**
	 * One company's ledger, and the form that adds to it.
	 *
	 * @param int $company_id Company id.
	 * @return void
	 */
	private function render_account( int $company_id ): void {
		$company = $this->module->companies()->companies()->find( $company_id );

		if ( ! $company instanceof Company ) {
			printf( '<h1>%s</h1><p>%s</p>', esc_html__( 'Credit accounts', 'wpfy-b2b-wholesale' ), esc_html__( 'That company no longer exists.', 'wpfy-b2b-wholesale' ) );

			return;
		}

		printf(
			'<h1>%s</h1><p><a href="%s">&larr; %s</a></p>',
			esc_html( $company->name ),
			esc_url( self::url() ),
			esc_html__( 'All credit accounts', 'wpfy-b2b-wholesale' )
		);

		$this->render_summary( $company );
		$this->render_payment_form( $company );
		$this->render_ledger( $company );
	}

	/**
	 * The figures at the top of an account.
	 *
	 * @param Company $company The company.
	 * @return void
	 */
	private function render_summary( Company $company ): void {
		$gap = $this->module->credit()->reconciliation_gap( $company );

		echo '<table class="form-table" role="presentation"><tbody>';

		foreach ( array(
			__( 'Credit limit', 'wpfy-b2b-wholesale' )   => CompanyAdmin::money( $company->credit_limit ),
			__( 'Currently owed', 'wpfy-b2b-wholesale' ) => CompanyAdmin::money( $company->credit_used ),
			__( 'Available', 'wpfy-b2b-wholesale' )      => CompanyAdmin::money( $company->available_credit() ),
		) as $label => $value ) {
			printf( '<tr><th scope="row">%s</th><td>%s</td></tr>', esc_html( $label ), esc_html( $value ) );
		}

		if ( abs( $gap ) > 0.005 ) {
			printf(
				'<tr><th scope="row">%s</th><td><span class="ofbcore-warning">%s</span></td></tr>',
				esc_html__( 'Ledger check', 'wpfy-b2b-wholesale' ),
				esc_html(
					sprintf(
						/* translators: %s: an amount of money. */
						__( 'The balance is %s away from the sum of the entries below. Something changed it without going through this screen.', 'wpfy-b2b-wholesale' ),
						CompanyAdmin::money( $gap )
					)
				)
			);
		}

		echo '</tbody></table>';
	}

	/**
	 * The record-a-payment form.
	 *
	 * @param Company $company The company.
	 * @return void
	 */
	private function render_payment_form( Company $company ): void {
		printf( '<h2>%s</h2>', esc_html__( 'Record a payment', 'wpfy-b2b-wholesale' ) );

		if ( $company->credit_used <= 0.00005 ) {
			printf( '<p>%s</p>', esc_html__( 'Nothing is outstanding on this account.', 'wpfy-b2b-wholesale' ) );

			return;
		}

		printf( '<form method="post" action="%s">', esc_url( admin_url( 'admin-post.php' ) ) );

		wp_nonce_field( self::NONCE );

		echo '<input type="hidden" name="action" value="ofbcore_record_payment" />';
		printf( '<input type="hidden" name="company_id" value="%d" />', (int) $company->id );

		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="ofbcore-payment-amount">%1$s</label></th><td><input type="number" step="0.01" min="0.01" max="%2$s" id="ofbcore-payment-amount" name="amount" required="required" class="regular-text" /><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Amount received', 'wpfy-b2b-wholesale' ),
			esc_attr( (string) $company->credit_used ),
			esc_html(
				sprintf(
					/* translators: %s: an amount of money. */
					__( 'At most %s, which is what is outstanding.', 'wpfy-b2b-wholesale' ),
					CompanyAdmin::money( $company->credit_used )
				)
			)
		);

		printf(
			'<tr><th scope="row"><label for="ofbcore-payment-order">%1$s</label></th><td>%2$s<p class="description">%3$s</p></td></tr>',
			esc_html__( 'Against which invoice', 'wpfy-b2b-wholesale' ),
			wp_kses( $this->order_options( $company ), self::SELECT_MARKUP ),
			esc_html__( 'Leave as a payment on account when it does not settle one invoice in particular.', 'wpfy-b2b-wholesale' )
		);

		printf(
			'<tr><th scope="row"><label for="ofbcore-payment-method">%1$s</label></th><td><input type="text" id="ofbcore-payment-method" name="method" class="regular-text" list="ofbcore-payment-methods" /><datalist id="ofbcore-payment-methods">%2$s</datalist></td></tr>',
			esc_html__( 'How it arrived', 'wpfy-b2b-wholesale' ),
			wp_kses(
				implode(
					'',
					array_map(
						static fn( string $method ): string => '<option value="' . esc_attr( $method ) . '"></option>',
						$this->module->payment_methods()
					)
				),
				self::SELECT_MARKUP
			)
		);

		printf(
			'<tr><th scope="row"><label for="ofbcore-payment-reference">%1$s</label></th><td><input type="text" id="ofbcore-payment-reference" name="reference" class="regular-text" /><p class="description">%2$s</p></td></tr>',
			esc_html__( 'Their reference', 'wpfy-b2b-wholesale' ),
			esc_html__( 'A cheque number or transfer reference, so this can be matched to the bank statement later.', 'wpfy-b2b-wholesale' )
		);

		printf(
			'<tr><th scope="row"><label for="ofbcore-payment-notes">%1$s</label></th><td><textarea id="ofbcore-payment-notes" name="notes" rows="3" class="large-text"></textarea></td></tr>',
			esc_html__( 'Notes', 'wpfy-b2b-wholesale' )
		);

		echo '</tbody></table>';

		submit_button( __( 'Record this payment', 'wpfy-b2b-wholesale' ) );

		echo '</form>';
	}

	/**
	 * A select of this company's unpaid orders.
	 *
	 * @param Company $company The company.
	 * @return string
	 */
	private function order_options( Company $company ): string {
		$out = '<select id="ofbcore-payment-order" name="order_id"><option value="0">' . esc_html__( 'Payment on account', 'wpfy-b2b-wholesale' ) . '</option>';

		foreach ( $this->module->outstanding_orders( $company->id ) as $order ) {
			$number = $this->module->invoices()->number( $order );

			$out .= sprintf(
				'<option value="%1$d">%2$s</option>',
				(int) $order->get_id(),
				esc_html(
					sprintf(
						/* translators: 1: an invoice number or order number, 2: the amount still owed. */
						__( '%1$s — %2$s outstanding', 'wpfy-b2b-wholesale' ),
						'' !== $number ? $number : '#' . $order->get_order_number(),
						CompanyAdmin::money( $this->module->credit()->outstanding_on( $order ) )
					)
				)
			);
		}

		return $out . '</select>';
	}

	/**
	 * Every movement on the account.
	 *
	 * @param Company $company The company.
	 * @return void
	 */
	private function render_ledger( Company $company ): void {
		printf( '<h2>%s</h2>', esc_html__( 'Account history', 'wpfy-b2b-wholesale' ) );

		$entries = $this->module->entries()->query(
			array(
				'company_id' => $company->id,
				'per_page'   => 100,
			)
		);

		if ( array() === $entries ) {
			printf( '<p>%s</p>', esc_html__( 'Nothing has moved on this account yet.', 'wpfy-b2b-wholesale' ) );

			return;
		}

		echo '<table class="widefat striped"><thead><tr>';

		foreach ( array(
			__( 'When', 'wpfy-b2b-wholesale' ),
			__( 'What', 'wpfy-b2b-wholesale' ),
			__( 'Order', 'wpfy-b2b-wholesale' ),
			__( 'Reference', 'wpfy-b2b-wholesale' ),
			__( 'Amount', 'wpfy-b2b-wholesale' ),
			__( 'By', 'wpfy-b2b-wholesale' ),
			'',
		) as $heading ) {
			printf( '<th scope="col">%s</th>', esc_html( $heading ) );
		}

		echo '</tr></thead><tbody>';

		foreach ( $entries as $entry ) {
			$this->render_ledger_row( $entry );
		}

		echo '</tbody></table>';
	}

	/**
	 * One ledger row.
	 *
	 * @param CreditEntry $entry The entry.
	 * @return void
	 */
	private function render_ledger_row( CreditEntry $entry ): void {
		$user = $entry->recorded_by > 0 ? get_userdata( $entry->recorded_by ) : null;

		printf(
			'<tr><td>%1$s</td><td>%2$s</td><td>%3$s</td><td>%4$s</td><td>%5$s</td><td>%6$s</td><td>%7$s</td></tr>',
			esc_html( CompanyAdmin::local_date( $entry->created_at ) ),
			esc_html( $entry->type_label() ) . ( '' !== $entry->notes ? '<br /><span class="description">' . esc_html( $entry->notes ) . '</span>' : '' ),
			$entry->order_id > 0
				? sprintf(
					'<a href="%s">#%s</a>',
					esc_url( (string) get_edit_post_link( $entry->order_id ) ),
					esc_html( (string) $entry->order_id )
				)
				: '—',
			esc_html( '' !== $entry->reference ? $entry->reference : ( '' !== $entry->method ? $entry->method : '—' ) ),
			sprintf(
				'<span class="%s">%s</span>',
				$entry->is_credit() ? 'ofbcore-amount-credit' : 'ofbcore-amount-debit',
				esc_html( CompanyAdmin::money( $entry->amount ) )
			),
			esc_html( $user ? $user->display_name : __( 'System', 'wpfy-b2b-wholesale' ) ),
			// Only a recorded payment can be undone here. A charge belongs to an
			// order and is reversed by cancelling that order, not by deleting the
			// line that says it happened.
			CreditEntry::PAYMENT === $entry->type ? wp_kses_post( $this->delete_link( $entry ) ) : ''
		);
	}

	/**
	 * The link that undoes a recorded payment.
	 *
	 * @param CreditEntry $entry The entry.
	 * @return string
	 */
	private function delete_link( CreditEntry $entry ): string {
		return sprintf(
			'<a class="submitdelete" href="%s" onclick="return confirm(%s);">%s</a>',
			esc_url(
				wp_nonce_url(
					add_query_arg(
						array(
							'action' => 'ofbcore_delete_credit_entry',
							'entry'  => $entry->id,
						),
						admin_url( 'admin-post.php' )
					),
					self::NONCE
				)
			),
			esc_attr( wp_json_encode( __( 'Undo this payment? The amount goes back onto what the company owes.', 'wpfy-b2b-wholesale' ) ) ),
			esc_html__( 'Undo', 'wpfy-b2b-wholesale' )
		);
	}

	/**
	 * Take a recorded payment.
	 *
	 * @return void
	 */
	public function handle_payment(): void {
		// Capability first, nonce second.
		if ( ! current_user_can( NetTermsModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to record payments.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE );

		$company_id = isset( $_POST['company_id'] ) ? absint( wp_unslash( $_POST['company_id'] ) ) : 0;
		$amount     = isset( $_POST['amount'] ) ? (float) sanitize_text_field( wp_unslash( (string) $_POST['amount'] ) ) : 0.0;

		$result = $this->module->credit()->record_payment(
			$company_id,
			$amount,
			array(
				'order_id'  => isset( $_POST['order_id'] ) ? absint( wp_unslash( $_POST['order_id'] ) ) : 0,
				'method'    => isset( $_POST['method'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['method'] ) ) : '',
				'reference' => isset( $_POST['reference'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['reference'] ) ) : '',
				'notes'     => isset( $_POST['notes'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['notes'] ) ) : '',
			)
		);

		$this->bounce( $company_id, $result instanceof WP_Error ? $result : 'recorded' );
	}

	/**
	 * Undo a recorded payment.
	 *
	 * @return void
	 */
	public function handle_delete(): void {
		if ( ! current_user_can( NetTermsModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to change credit accounts.', 'wpfy-b2b-wholesale' ), 403 );
		}

		check_admin_referer( self::NONCE );

		$entry_id = isset( $_GET['entry'] ) ? absint( wp_unslash( $_GET['entry'] ) ) : 0;
		$entry    = $this->module->entries()->find( $entry_id );

		if ( ! $entry instanceof CreditEntry || CreditEntry::PAYMENT !== $entry->type ) {
			$this->bounce( 0, new WP_Error( 'ofbcore_entry_not_found', __( 'That entry cannot be undone.', 'wpfy-b2b-wholesale' ) ) );
		}

		// Put the money back on the account, then remove the line. In that
		// order: if the delete failed after the balance moved, the ledger would
		// still show why.
		$this->module->credit()->adjust(
			$entry->company_id,
			abs( $entry->amount ),
			sprintf(
				/* translators: %d: a ledger entry id. */
				__( 'Undid recorded payment #%d.', 'wpfy-b2b-wholesale' ),
				$entry->id
			)
		);

		$this->module->entries()->delete( $entry->id );

		$this->bounce( $entry->company_id, 'undone' );
	}

	/**
	 * Show whatever the last write had to say.
	 *
	 * @return void
	 */
	private function render_notices(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Read-only display of the result of a request that was itself verified.
		$notice = isset( $_GET['ofbcore_notice'] ) ? sanitize_key( wp_unslash( (string) $_GET['ofbcore_notice'] ) ) : '';
		$error  = isset( $_GET['ofbcore_error'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['ofbcore_error'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' !== $error ) {
			printf( '<div class="notice notice-error"><p>%s</p></div>', esc_html( $error ) );

			return;
		}

		$messages = array(
			'recorded' => __( 'Payment recorded.', 'wpfy-b2b-wholesale' ),
			'undone'   => __( 'That payment was undone and the amount is owed again.', 'wpfy-b2b-wholesale' ),
		);

		if ( isset( $messages[ $notice ] ) ) {
			printf( '<div class="notice notice-success"><p>%s</p></div>', esc_html( $messages[ $notice ] ) );
		}
	}

	/**
	 * Back to the account screen with something to say.
	 *
	 * @param int             $company_id Company id.
	 * @param WP_Error|string $result     An error, or a notice key.
	 * @return never
	 */
	private function bounce( int $company_id, WP_Error|string $result ): void {
		$url = self::url( $company_id );

		$url = $result instanceof WP_Error
			? add_query_arg( 'ofbcore_error', rawurlencode( $result->get_error_message() ), $url )
			: add_query_arg( 'ofbcore_notice', $result, $url );

		wp_safe_redirect( $url );

		exit;
	}
}
