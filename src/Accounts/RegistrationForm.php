<?php
/**
 * Registration form fields.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Accounts;

use OFB\Core\Companies\CompanyUser;
use OFB\Core\Companies\InviteMailer;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Adds the customer-type selector to WooCommerce's registration form.
 *
 * Two paths: an individual registers exactly as they do on any WooCommerce
 * store, and a company additionally gives a name and a tax number, which
 * becomes a company record awaiting approval.
 *
 * Someone arriving on an invitation is a third case and gets neither: they are
 * joining a company that has already been vetted, so asking them to register a
 * new one would create a duplicate and put them in a queue they do not belong
 * in. The invitation token is carried through the form and the company path is
 * suppressed while it is present.
 */
final class RegistrationForm {

	public const TYPE_INDIVIDUAL = 'individual';
	public const TYPE_COMPANY    = 'company';

	/**
	 * Form field carrying an invitation token through registration.
	 */
	public const INVITE_FIELD = 'ofbcore_invite_token';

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
		add_action( 'woocommerce_register_form_start', array( $this, 'render' ) );
		add_filter( 'woocommerce_registration_errors', array( $this, 'validate' ), 10, 3 );
	}

	/**
	 * Render the extra fields.
	 *
	 * @return void
	 */
	public function render(): void {
		$this->module->templates()->render(
			'account/registration-fields.php',
			array(
				'types'          => self::types(),
				'selected'       => self::TYPE_INDIVIDUAL,
				'require_tax_id' => $this->module->tax_id_required(),
				'invite_token'   => $this->invite_token(),
				'invite_field'   => self::INVITE_FIELD,
			)
		);
	}

	/**
	 * Reject a submission that does not carry what the company path needs.
	 *
	 * @param WP_Error $errors   Errors so far.
	 * @param string   $username Submitted username.
	 * @param string   $email    Submitted email.
	 * @return WP_Error
	 */
	public function validate( $errors, $username = '', $email = '' ): WP_Error {
		if ( ! $errors instanceof WP_Error ) {
			$errors = new WP_Error();
		}

		if ( self::TYPE_COMPANY !== self::submitted_type() ) {
			return $errors;
		}

		$missing = array();

		if ( '' === self::submitted_company_name() ) {
			$missing[] = __( 'your company name', 'wpfy-b2b-wholesale' );
		}

		if ( $this->module->tax_id_required() && '' === self::submitted_tax_id() ) {
			$missing[] = __( 'your tax or VAT registration number', 'wpfy-b2b-wholesale' );
		}

		if ( array() !== $missing ) {
			// One error, not one per field. WooCommerce shows only the first
			// message of the first code, so adding them separately would tell
			// someone about one missing field, then the other on the next try.
			$errors->add(
				'ofbcore_company_details_required',
				sprintf(
					/* translators: %s: a list of the details that are missing, e.g. "your company name and your tax number". */
					__( 'Please give %s.', 'wpfy-b2b-wholesale' ),
					wp_sprintf_l( '%l', $missing )
				)
			);
		}

		/**
		 * Filters the validation of a company registration.
		 *
		 * @since 0.3.0
		 *
		 * @param WP_Error $errors   Errors so far.
		 * @param string   $username Submitted username.
		 * @param string   $email    Submitted email.
		 */
		return apply_filters( 'ofbcore_registration_errors', $errors, (string) $username, (string) $email );
	}

	/**
	 * The customer types on offer.
	 *
	 * @return array<string, string>
	 */
	public static function types(): array {
		/**
		 * Filters the customer types offered at registration.
		 *
		 * @since 0.3.0
		 *
		 * @param array<string, string> $types Type slug => label.
		 */
		return (array) apply_filters(
			'ofbcore_customer_types',
			array(
				self::TYPE_INDIVIDUAL => __( 'I am buying for myself', 'wpfy-b2b-wholesale' ),
				self::TYPE_COMPANY    => __( 'I am buying for a company', 'wpfy-b2b-wholesale' ),
			)
		);
	}

	/**
	 * Whether this request carries WooCommerce's registration nonce.
	 *
	 * WooCommerce checks the same nonce before it creates the customer, but
	 * that happens in code this class cannot see. Every reader of submitted
	 * registration fields asks again, so none of them can be reached with a
	 * forged request, however they are called.
	 *
	 * @return bool
	 */
	private static function has_valid_nonce(): bool {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- This is the nonce being read.
		$nonce = isset( $_POST['woocommerce-register-nonce'] ) ? sanitize_key( wp_unslash( (string) $_POST['woocommerce-register-nonce'] ) ) : '';

		return '' !== $nonce && false !== wp_verify_nonce( $nonce, 'woocommerce-register' );
	}

	/**
	 * The customer type this request is registering as.
	 *
	 * An invitation always wins: the invitee is joining a vetted company, not
	 * registering a new one.
	 *
	 * @return string
	 */
	public static function submitted_type(): string {
		if ( self::has_valid_invite() ) {
			return self::TYPE_INDIVIDUAL;
		}

		if ( ! self::has_valid_nonce() ) {
			return self::TYPE_INDIVIDUAL;
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by has_valid_nonce() above.
		$type = isset( $_POST['ofbcore_customer_type'] ) ? sanitize_key( wp_unslash( (string) $_POST['ofbcore_customer_type'] ) ) : '';

		return array_key_exists( $type, self::types() ) ? $type : self::TYPE_INDIVIDUAL;
	}

	/**
	 * The submitted company name.
	 *
	 * @return string
	 */
	public static function submitted_company_name(): string {
		if ( ! self::has_valid_nonce() ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by has_valid_nonce() above.
		return isset( $_POST['ofbcore_company_name'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['ofbcore_company_name'] ) ) ) : '';
	}

	/**
	 * The submitted tax number.
	 *
	 * @return string
	 */
	public static function submitted_tax_id(): string {
		if ( ! self::has_valid_nonce() ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by has_valid_nonce() above.
		return isset( $_POST['ofbcore_tax_id'] ) ? trim( sanitize_text_field( wp_unslash( (string) $_POST['ofbcore_tax_id'] ) ) ) : '';
	}

	/**
	 * The invitation token carried through the form, if any.
	 *
	 * @return string
	 */
	public static function submitted_invite_token(): string {
		if ( ! self::has_valid_nonce() ) {
			return '';
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by has_valid_nonce() above.
		return isset( $_POST[ self::INVITE_FIELD ] ) ? sanitize_text_field( wp_unslash( (string) $_POST[ self::INVITE_FIELD ] ) ) : '';
	}

	/**
	 * Whether the submission carries an invitation that actually resolves.
	 *
	 * Checked against storage rather than taken on trust. A token that does not
	 * resolve is treated as absent, so pasting a junk value into the form
	 * cannot quietly turn a company registration into an individual one.
	 *
	 * @return bool
	 */
	public static function has_valid_invite(): bool {
		static $valid = null;

		if ( null !== $valid ) {
			return $valid;
		}

		$token = self::submitted_invite_token();

		if ( '' === $token ) {
			$valid = false;

			return false;
		}

		$companies = ofbcore_companies();

		$valid = null !== $companies
			&& $companies->memberships()->find_by_invite_token( $token ) instanceof CompanyUser;

		return $valid;
	}

	/**
	 * An invitation token on the current page, if the visitor arrived on one.
	 *
	 * @return string
	 */
	private function invite_token(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; the token is validated against storage before it is used for anything.
		$token = isset( $_GET[ InviteMailer::TOKEN_ARG ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ InviteMailer::TOKEN_ARG ] ) ) : '';

		if ( '' === $token ) {
			// It may also be coming back round from a failed submission.
			$token = self::submitted_invite_token();
		}

		if ( '' === $token ) {
			return '';
		}

		$companies = $this->module->companies();

		if ( null === $companies ) {
			return '';
		}

		// Only carry a token that actually resolves, so a junk value in the URL
		// cannot suppress the company path for a genuine applicant.
		return $companies->memberships()->find_by_invite_token( $token ) instanceof CompanyUser ? $token : '';
	}
}
