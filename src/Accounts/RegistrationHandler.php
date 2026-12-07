<?php
/**
 * Company registration.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Accounts;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyRoles;
use WP_Error;
use WP_User;

defined( 'ABSPATH' ) || exit;

/**
 * Turns a company registration into a company record awaiting approval.
 *
 * Runs on `woocommerce_created_customer`, so the account already exists by the
 * time this fires. Everything it does afterwards is additive: if creating the
 * company fails, the customer still has a working retail account rather than a
 * half-made one they cannot sign into.
 */
final class RegistrationHandler {

	/**
	 * Constructor.
	 *
	 * @param AccountsModule $module Accounts module.
	 */
	public function __construct( private readonly AccountsModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'woocommerce_created_customer', array( $this, 'on_customer_created' ), 10, 1 );
	}

	/**
	 * Create the company behind a company registration.
	 *
	 * @param int $customer_id New customer's user id.
	 * @return void
	 */
	public function on_customer_created( $customer_id ): void {
		$customer_id = (int) $customer_id;

		// WooCommerce also fires this hook for customer creation outside its
		// registration form. Only that form carries a trade application.
		$nonce = isset( $_POST['woocommerce-register-nonce'] ) ? sanitize_key( wp_unslash( (string) $_POST['woocommerce-register-nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'woocommerce-register' ) ) {
			return;
		}

		if ( $customer_id <= 0 || RegistrationForm::TYPE_COMPANY !== RegistrationForm::submitted_type() ) {
			return;
		}

		$companies = $this->module->companies();
		$user      = get_user_by( 'id', $customer_id );

		if ( null === $companies || ! $user instanceof WP_User ) {
			return;
		}

		$company                  = new Company();
		$company->name            = RegistrationForm::submitted_company_name();
		$company->tax_id          = RegistrationForm::submitted_tax_id();
		$company->status          = $this->module->auto_approve() ? Company::STATUS_ACTIVE : Company::STATUS_PENDING;
		$company->billing_address = \OFB\Core\Companies\Address::from(
			array(
				'company'    => $company->name,
				'first_name' => $user->first_name,
				'last_name'  => $user->last_name,
				'email'      => $user->user_email,
			)
		);

		/**
		 * Filters a company about to be created from a registration.
		 *
		 * @since 0.3.0
		 *
		 * @param Company $company The company as it will be stored.
		 * @param WP_User $user    The person who registered.
		 */
		$company = apply_filters( 'ofbcore_registration_company', $company, $user );

		$company_id = $companies->manager()->create_company( $company );

		if ( $company_id instanceof WP_Error ) {
			$this->module->logger()->error(
				'Company registration failed; the customer account was kept.',
				array(
					'user'  => $customer_id,
					'error' => $company_id->get_error_code(),
				)
			);

			return;
		}

		$membership = $companies->manager()->add_member( (int) $company_id, $customer_id, CompanyRoles::OWNER );

		if ( $membership instanceof WP_Error ) {
			$this->module->logger()->error(
				'Registered company created but its owner could not be attached.',
				array(
					'company' => $company_id,
					'user'    => $customer_id,
					'error'   => $membership->get_error_code(),
				)
			);
		}

		if ( ! $company->is_active() ) {
			$this->module->hold_account( $user );
		}

		/**
		 * Fires once a company registration has been recorded.
		 *
		 * @since 0.3.0
		 *
		 * @param Company $company The company.
		 * @param WP_User $user    The person who registered.
		 */
		do_action( 'ofbcore_after_company_registration', $company, $user );

		$this->notify( $company, $user );
	}

	/**
	 * Send the "we have it" email, and tell the shop.
	 *
	 * @param Company $company The company.
	 * @param WP_User $user    The applicant.
	 * @return void
	 */
	private function notify( Company $company, WP_User $user ): void {
		$mailer = $this->module->mailer();

		if ( $company->is_active() ) {
			$mailer->send_approved( $company, $user );

			return;
		}

		$mailer->send_received( $company, $user );

		if ( ! $this->module->notify_admin() ) {
			return;
		}

		$mailer->send_admin_notice(
			$company,
			$user,
			$this->module->admin_notification_address(),
			admin_url( 'admin.php?page=' . Admin\RegistrationsScreen::PAGE_SLUG )
		);
	}
}
