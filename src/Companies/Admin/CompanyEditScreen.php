<?php
/**
 * Company add/edit screen.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Admin;

use OFB\Core\Companies\Address;
use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;

defined( 'ABSPATH' ) || exit;

/**
 * The form for creating and editing a company.
 *
 * Renders only. Everything it submits goes to
 * {@see CompanyAdmin::handle_save_company()}, which is where the capability and
 * nonce are checked.
 */
final class CompanyEditScreen {

	/**
	 * Constructor.
	 *
	 * @param CompaniesModule $module Companies module.
	 */
	public function __construct( private readonly CompaniesModule $module ) {
	}

	/**
	 * Render the screen.
	 *
	 * @param int $company_id Company id, or 0 for a new company.
	 * @return void
	 */
	public function render( int $company_id ): void {
		if ( ! current_user_can( CompaniesModule::CAP_MANAGE ) ) {
			wp_die( esc_html__( 'You do not have permission to edit companies.', 'wpfy-b2b-wholesale' ), 403 );
		}

		$company = $company_id > 0 ? $this->module->companies()->find( $company_id ) : new Company();

		if ( ! $company instanceof Company ) {
			wp_die( esc_html__( 'That company no longer exists.', 'wpfy-b2b-wholesale' ), 404 );
		}

		$is_new = $company->id <= 0;

		echo '<div class="wrap ofbcore-admin">';

		printf(
			'<h1 class="wp-heading-inline">%s</h1>',
			esc_html( $is_new ? __( 'Add company', 'wpfy-b2b-wholesale' ) : __( 'Edit company', 'wpfy-b2b-wholesale' ) )
		);

		if ( ! $is_new ) {
			printf(
				' <a href="%1$s" class="page-title-action">%2$s</a>',
				esc_url( CompanyAdmin::url( 'members', $company->id ) ),
				esc_html__( 'Manage people', 'wpfy-b2b-wholesale' )
			);
		}

		echo '<hr class="wp-header-end" />';

		printf( '<form method="post" action="%s" class="ofbcore-company-form">', esc_url( admin_url( 'admin-post.php' ) ) );

		wp_nonce_field( CompanyAdmin::company_nonce() );

		echo '<input type="hidden" name="action" value="ofbcore_save_company" />';
		printf( '<input type="hidden" name="company_id" value="%d" />', (int) $company->id );

		$this->render_details( $company );
		$this->render_credit( $company );
		$this->render_billing( $company );
		$this->render_shipping( $company );

		submit_button( $is_new ? __( 'Create company', 'wpfy-b2b-wholesale' ) : __( 'Save company', 'wpfy-b2b-wholesale' ) );

		echo '</form></div>';
	}

	/**
	 * Name, status and tax registration.
	 *
	 * @param Company $company The company.
	 * @return void
	 */
	private function render_details( Company $company ): void {
		printf( '<h2>%s</h2>', esc_html__( 'Details', 'wpfy-b2b-wholesale' ) );

		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="ofbcore-company-name">%1$s</label></th><td><input type="text" id="ofbcore-company-name" name="name" value="%2$s" class="regular-text" required /></td></tr>',
			esc_html__( 'Company name', 'wpfy-b2b-wholesale' ),
			esc_attr( $company->name )
		);

		echo '<tr><th scope="row"><label for="ofbcore-company-status">' . esc_html__( 'Status', 'wpfy-b2b-wholesale' ) . '</label></th><td>';
		echo '<select id="ofbcore-company-status" name="status">';

		foreach ( Company::statuses() as $status => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( $status ),
				selected( $company->status, $status, false ),
				esc_html( $label )
			);
		}

		echo '</select>';
		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Only an active company can place orders. Suspending one leaves every record intact.', 'wpfy-b2b-wholesale' )
		);
		echo '</td></tr>';

		printf(
			'<tr><th scope="row"><label for="ofbcore-company-tax">%1$s</label></th><td><input type="text" id="ofbcore-company-tax" name="tax_id" value="%2$s" class="regular-text" /></td></tr>',
			esc_html__( 'Tax / VAT number', 'wpfy-b2b-wholesale' ),
			esc_attr( $company->tax_id )
		);

		$this->render_price_tier( $company );

		echo '</tbody></table>';
	}

	/**
	 * The default price tier, once something offers tiers to choose from.
	 *
	 * @param Company $company The company.
	 * @return void
	 */
	private function render_price_tier( Company $company ): void {
		/**
		 * Filters the price tiers a company can be assigned to.
		 *
		 * Empty until the pricing module lands in Phase 3, at which point this
		 * control appears on its own.
		 *
		 * @since 0.2.0
		 *
		 * @param array<string, string> $tiers Tier identifier => label.
		 */
		$tiers = (array) apply_filters( 'ofbcore_price_tiers', array() );

		if ( array() === $tiers ) {
			printf(
				'<input type="hidden" name="default_price_tier_id" value="%s" />',
				esc_attr( $company->default_price_tier_id )
			);

			return;
		}

		echo '<tr><th scope="row"><label for="ofbcore-company-tier">' . esc_html__( 'Default price tier', 'wpfy-b2b-wholesale' ) . '</label></th><td>';
		echo '<select id="ofbcore-company-tier" name="default_price_tier_id">';

		printf( '<option value="">%s</option>', esc_html__( 'No tier', 'wpfy-b2b-wholesale' ) );

		foreach ( $tiers as $tier => $label ) {
			printf(
				'<option value="%1$s" %2$s>%3$s</option>',
				esc_attr( (string) $tier ),
				selected( $company->default_price_tier_id, (string) $tier, false ),
				esc_html( (string) $label )
			);
		}

		echo '</select></td></tr>';
	}

	/**
	 * Credit limit and consumed credit.
	 *
	 * @param Company $company The company.
	 * @return void
	 */
	private function render_credit( Company $company ): void {
		printf( '<h2>%s</h2>', esc_html__( 'Credit account', 'wpfy-b2b-wholesale' ) );

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'Leave the limit at zero for a company that pays up front. A company with a limit and an active status can choose “Pay on account” at checkout.', 'wpfy-b2b-wholesale' )
		);

		echo '<table class="form-table" role="presentation"><tbody>';

		printf(
			'<tr><th scope="row"><label for="ofbcore-credit-limit">%1$s</label></th><td><input type="number" step="0.01" min="0" id="ofbcore-credit-limit" name="credit_limit" value="%2$s" class="regular-text" /></td></tr>',
			esc_html__( 'Credit limit', 'wpfy-b2b-wholesale' ),
			esc_attr( (string) $company->credit_limit )
		);

		printf(
			'<tr><th scope="row"><label for="ofbcore-credit-used">%1$s</label></th><td><input type="number" step="0.01" min="0" id="ofbcore-credit-used" name="credit_used" value="%2$s" class="regular-text" /><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Credit used', 'wpfy-b2b-wholesale' ),
			esc_attr( (string) $company->credit_used ),
			esc_html__( 'Maintained automatically once net terms are in use. Editable here so an opening balance can be set — but a payment is better recorded under Credit accounts, which keeps a ledger entry for it.', 'wpfy-b2b-wholesale' )
		);

		printf(
			'<tr><th scope="row"><label for="ofbcore-terms-days">%1$s</label></th><td><input type="number" step="1" min="0" max="365" id="ofbcore-terms-days" name="payment_terms_days" value="%2$s" class="small-text" /><p class="description">%3$s</p></td></tr>',
			esc_html__( 'Days to pay', 'wpfy-b2b-wholesale' ),
			esc_attr( (string) $company->payment_terms_days ),
			esc_html__( 'Zero uses the store default. Sets the due date on this company’s invoices.', 'wpfy-b2b-wholesale' )
		);

		printf(
			'<tr><th scope="row">%1$s</th><td><label><input type="checkbox" name="po_required" value="1" %2$s /> %3$s</label><p class="description">%4$s</p></td></tr>',
			esc_html__( 'Purchase order', 'wpfy-b2b-wholesale' ),
			checked( $company->po_required, true, false ),
			esc_html__( 'This company must give a PO reference on every order', 'wpfy-b2b-wholesale' ),
			esc_html__( 'Some buyers’ finance departments will not pay an invoice without one. Leave it off for customers who have no PO system.', 'wpfy-b2b-wholesale' )
		);

		echo '</tbody></table>';
	}

	/**
	 * Billing address.
	 *
	 * @param Company $company The company.
	 * @return void
	 */
	private function render_billing( Company $company ): void {
		printf( '<h2>%s</h2>', esc_html__( 'Billing address', 'wpfy-b2b-wholesale' ) );

		echo '<table class="form-table" role="presentation"><tbody>';

		foreach ( self::address_labels() as $field => $label ) {
			if ( 'label' === $field ) {
				continue;
			}

			printf(
				'<tr><th scope="row"><label for="ofbcore-billing-%1$s">%2$s</label></th><td><input type="%3$s" id="ofbcore-billing-%1$s" name="billing_address[%1$s]" value="%4$s" class="regular-text" /></td></tr>',
				esc_attr( $field ),
				esc_html( $label ),
				esc_attr( self::input_type( $field ) ),
				esc_attr( $company->billing_address->get( $field ) )
			);
		}

		echo '</tbody></table>';
	}

	/**
	 * Shipping addresses, as a repeater.
	 *
	 * @param Company $company The company.
	 * @return void
	 */
	private function render_shipping( Company $company ): void {
		printf( '<h2>%s</h2>', esc_html__( 'Shipping addresses', 'wpfy-b2b-wholesale' ) );

		printf(
			'<p class="description">%s</p>',
			esc_html__( 'A company can deliver to several sites. Give each one a label its buyers will recognise.', 'wpfy-b2b-wholesale' )
		);

		echo '<div class="ofbcore-repeater" data-ofbcore-repeater>';
		echo '<div class="ofbcore-repeater__items" data-ofbcore-repeater-items>';

		foreach ( $company->shipping_addresses as $index => $address ) {
			$this->render_address_block( (string) $index, $address );
		}

		echo '</div>';

		printf(
			'<p><button type="button" class="button" data-ofbcore-repeater-add>%s</button></p>',
			esc_html__( 'Add a shipping address', 'wpfy-b2b-wholesale' )
		);

		// The blank row lives in a <template>, so its inputs are never part of
		// the form until the row is actually added.
		echo '<template data-ofbcore-repeater-template>';
		$this->render_address_block( '__index__', new Address() );
		echo '</template>';

		echo '</div>';
	}

	/**
	 * One shipping address block.
	 *
	 * @param string  $index   Row index, or the placeholder used in the template.
	 * @param Address $address The address.
	 * @return void
	 */
	private function render_address_block( string $index, Address $address ): void {
		printf( '<fieldset class="ofbcore-repeater__item" data-ofbcore-repeater-item><legend class="screen-reader-text">%s</legend>', esc_html__( 'Shipping address', 'wpfy-b2b-wholesale' ) );

		echo '<table class="form-table" role="presentation"><tbody>';

		foreach ( self::address_labels() as $field => $label ) {
			printf(
				'<tr><th scope="row">%1$s</th><td><input type="%2$s" name="shipping_addresses[%3$s][%4$s]" value="%5$s" class="regular-text" /></td></tr>',
				esc_html( $label ),
				esc_attr( self::input_type( $field ) ),
				esc_attr( $index ),
				esc_attr( $field ),
				esc_attr( $address->get( $field ) )
			);
		}

		echo '</tbody></table>';

		printf(
			'<p><button type="button" class="button-link delete" data-ofbcore-repeater-remove>%s</button></p>',
			esc_html__( 'Remove this address', 'wpfy-b2b-wholesale' )
		);

		echo '</fieldset>';
	}

	/**
	 * Translated labels for the address fields.
	 *
	 * @return array<string, string>
	 */
	public static function address_labels(): array {
		$labels = array(
			'label'      => __( 'Label', 'wpfy-b2b-wholesale' ),
			'first_name' => __( 'First name', 'wpfy-b2b-wholesale' ),
			'last_name'  => __( 'Last name', 'wpfy-b2b-wholesale' ),
			'company'    => __( 'Company', 'wpfy-b2b-wholesale' ),
			'address_1'  => __( 'Address line 1', 'wpfy-b2b-wholesale' ),
			'address_2'  => __( 'Address line 2', 'wpfy-b2b-wholesale' ),
			'city'       => __( 'Town or city', 'wpfy-b2b-wholesale' ),
			'state'      => __( 'County or state', 'wpfy-b2b-wholesale' ),
			'postcode'   => __( 'Postcode', 'wpfy-b2b-wholesale' ),
			'country'    => __( 'Country code', 'wpfy-b2b-wholesale' ),
			'phone'      => __( 'Phone', 'wpfy-b2b-wholesale' ),
			'email'      => __( 'Email', 'wpfy-b2b-wholesale' ),
		);

		return array_intersect_key( $labels, array_flip( Address::fields() ) );
	}

	/**
	 * The input type an address field wants.
	 *
	 * @param string $field Field name.
	 * @return string
	 */
	private static function input_type( string $field ): string {
		return match ( $field ) {
			'email' => 'email',
			'phone' => 'tel',
			default => 'text',
		};
	}
}
