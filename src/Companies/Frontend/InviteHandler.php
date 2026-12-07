<?php
/**
 * Invitation acceptance.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Companies\Frontend;

use OFB\Core\Companies\CompaniesModule;
use OFB\Core\Companies\Company;
use OFB\Core\Companies\CompanyUser;
use OFB\Core\Companies\InviteMailer;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * Turns an invitation link into a membership.
 *
 * The link lands on the account page and asks the signed-in visitor to confirm.
 * A signed-out visitor signs in through WooCommerce and returns here afterwards.
 *
 * Creating an account from an invitation is Phase 2's business — this phase
 * gets someone who already has an account, or who registers through the normal
 * WooCommerce form, attached to the right company with the right role.
 */
final class InviteHandler {

	/**
	 * Constructor.
	 *
	 * @param CompaniesModule $module Companies module.
	 */
	public function __construct( private readonly CompaniesModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_action( 'template_redirect', array( $this, 'maybe_accept' ), 5 );
		add_filter( 'woocommerce_login_redirect', array( $this, 'return_to_invitation' ), 10, 1 );
		add_filter( 'woocommerce_registration_redirect', array( $this, 'return_to_invitation' ), 10, 1 );
	}

	/**
	 * Act on an invitation token in the URL.
	 *
	 * @return void
	 */
	public function maybe_accept(): void {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- A bare email link may only display the invitation; writes also require a confirmation nonce below.
		$token = isset( $_GET[ InviteMailer::TOKEN_ARG ] )
			? sanitize_text_field( wp_unslash( (string) $_GET[ InviteMailer::TOKEN_ARG ] ) )
			: '';
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		if ( '' === $token ) {
			return;
		}

		$link = $this->module->memberships()->find_by_invite_token( $token );

		if ( ! $link instanceof CompanyUser ) {
			$this->notice( __( 'That invitation link is not valid. It may have already been used, or a newer one may have been sent.', 'wpfy-b2b-wholesale' ), 'error' );

			return;
		}

		$company = $this->module->companies()->find( $link->company_id );

		if ( ! $company instanceof Company ) {
			$this->notice( __( 'The company behind that invitation no longer exists.', 'wpfy-b2b-wholesale' ), 'error' );

			return;
		}

		if ( ! is_user_logged_in() ) {
			$this->prompt_sign_in( $link, $company );

			return;
		}

		$nonce = isset( $_GET['ofbcore_invite_nonce'] ) ? sanitize_key( wp_unslash( (string) $_GET['ofbcore_invite_nonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, 'ofbcore_accept_invite' ) ) {
			$url = add_query_arg( 'ofbcore_invite_nonce', wp_create_nonce( 'ofbcore_accept_invite' ), $this->module->mailer()->accept_url( $token ) );
			$this->notice(
				sprintf(
					/* translators: 1: company name, 2: opening link tag, 3: closing link tag. */
					__( 'You have been invited to join %1$s. %2$sAccept invitation%3$s.', 'wpfy-b2b-wholesale' ),
					esc_html( $company->name ),
					'<a href="' . esc_url( $url ) . '">',
					'</a>'
				),
				'notice'
			);
			return;
		}

		$result = $this->module->manager()->accept_invite( $token, get_current_user_id() );

		if ( $result instanceof WP_Error ) {
			$this->notice( $result->get_error_message(), 'error' );

			return;
		}

		$this->notice(
			sprintf(
				/* translators: %s: company name. */
				__( 'You are now part of %s.', 'wpfy-b2b-wholesale' ),
				$company->name
			)
		);

		wp_safe_redirect( wc_get_account_endpoint_url( MyCompanyPage::endpoint() ) );

		exit;
	}

	/**
	 * Explain the link to a signed-out visitor.
	 *
	 * @param CompanyUser $link    The invitation.
	 * @param Company     $company The company.
	 * @return void
	 */
	private function prompt_sign_in( CompanyUser $link, Company $company ): void {
		$this->notice(
			sprintf(
				/* translators: 1: company name, 2: the invited email address. */
				__( 'You have been invited to join %1$s. Sign in as %2$s to accept, or create an account with that address.', 'wpfy-b2b-wholesale' ),
				$company->name,
				$link->invite_email
			),
			'notice'
		);
	}

	/**
	 * Send a freshly signed-in visitor back to their invitation.
	 *
	 * WooCommerce falls back to the referer on its own, but only when nothing
	 * else has set a destination — a store with its own login redirect would
	 * otherwise swallow the invitation.
	 *
	 * @param string $redirect Redirect target chosen so far.
	 * @return string
	 */
	public function return_to_invitation( string $redirect ): string {
		$referer = wp_get_referer();

		if ( ! is_string( $referer ) || '' === $referer ) {
			return $redirect;
		}

		$query = (string) wp_parse_url( $referer, PHP_URL_QUERY );

		if ( '' === $query ) {
			return $redirect;
		}

		parse_str( $query, $args );

		$token = isset( $args[ InviteMailer::TOKEN_ARG ] ) ? sanitize_text_field( (string) $args[ InviteMailer::TOKEN_ARG ] ) : '';

		if ( '' === $token ) {
			return $redirect;
		}

		return $this->module->mailer()->accept_url( $token );
	}

	/**
	 * Show a message on the page being rendered.
	 *
	 * @param string $message Message text.
	 * @param string $type    WooCommerce notice type.
	 * @return void
	 */
	private function notice( string $message, string $type = 'success' ): void {
		if ( function_exists( 'wc_add_notice' ) && ! wc_has_notice( $message, $type ) ) {
			wc_add_notice( $message, $type );
		}
	}
}
