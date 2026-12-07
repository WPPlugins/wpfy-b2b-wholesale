<?php
/**
 * The customer-facing quote.
 *
 * @package OFB\Core
 */

declare( strict_types=1 );

namespace OFB\Core\Quotes\Frontend;

use OFB\Core\Quotes\Quote;
use OFB\Core\Quotes\QuotesModule;
use WP_Error;

defined( 'ABSPATH' ) || exit;

/**
 * One quote, as the customer sees it — and where they accept or decline it.
 *
 * Reached two ways: signed in, from the account area; or by the signed link a
 * guest was emailed. Both land here, and both are checked here. Nothing trusts
 * that a link was only ever given to the right person: the key is compared
 * against storage on every single request.
 */
final class QuoteViewPage {

	/**
	 * Nonce action for the actions on this page.
	 */
	private const NONCE = 'ofbcore_quote_action';

	/**
	 * Constructor.
	 *
	 * @param QuotesModule $module Quotes module.
	 */
	public function __construct( private readonly QuotesModule $module ) {
	}

	/**
	 * Wire the hooks.
	 *
	 * @return void
	 */
	public function register(): void {
		add_shortcode( 'ofbcore_quote', array( $this, 'render' ) );
		add_action( 'template_redirect', array( $this, 'handle' ) );
	}

	/**
	 * Render the quote.
	 *
	 * @return string
	 */
	public function render(): string {
		$quote = $this->requested_quote();

		if ( ! $quote instanceof Quote ) {
			return $this->module->templates()->get( 'quotes/not-found.php' );
		}

		$key = $this->requested_key();

		if ( ! $this->module->access()->can_view( $quote, $key ) ) {
			return $this->module->templates()->get( 'quotes/not-found.php' );
		}

		$attachments = array();

		foreach ( $quote->attachments as $record ) {
			$attachments[] = array(
				'name' => (string) ( $record['name'] ?? '' ),
				'size' => (int) ( $record['size'] ?? 0 ),
				'url'  => $this->module->attachments()->url( $quote, $record ),
			);
		}

		return $this->module->templates()->get(
			'quotes/quote.php',
			array(
				'quote'                => $quote,
				'attachments'          => $attachments,
				'can_act'              => $quote->is_actionable() && $this->module->access()->can_act( $quote, $key ),
				'can_claim'            => $quote->is_guest() && '' !== $key,
				'claim_signed_in'      => is_user_logged_in(),
				'claim_email_matches'  => $this->current_user_email_matches( $quote ),
				'registration_enabled' => 'yes' === get_option( 'woocommerce_enable_myaccount_registration', 'no' ),
				'account_url'          => $this->account_url(),
				'access_key'           => $key,
				'nonce_action'         => self::NONCE,
				'form_action'          => $this->module->quote_url( $quote, $key ),
			)
		);
	}

	/**
	 * Handle accept, decline, or linking the quote to an existing account.
	 *
	 * @return void
	 */
	public function handle(): void {
		if ( ! isset( $_POST['ofbcore_quote_action'] ) ) {
			return;
		}

		check_admin_referer( self::NONCE );

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- Verified above.
		$action = sanitize_key( wp_unslash( (string) $_POST['ofbcore_quote_action'] ) );
		$id     = isset( $_POST['quote'] ) ? absint( wp_unslash( $_POST['quote'] ) ) : 0;
		$key    = isset( $_POST['key'] ) ? sanitize_text_field( wp_unslash( (string) $_POST['key'] ) ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$quote = $this->module->quotes()->find( $id );

		// The id came from the request, so entitlement is established here
		// rather than assumed from the page having rendered.
		if ( ! $quote instanceof Quote || ! $this->module->access()->can_view( $quote, $key ) ) {
			$this->notice( __( 'That quote could not be found.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce( home_url( '/' ) );
		}

		if ( 'claim' === $action ) {
			$this->claim( $quote, $key );
		}

		if ( ! $this->module->access()->can_act( $quote, $key ) ) {
			$this->notice( __( 'You do not have permission to act on this quote.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce( $this->module->quote_url( $quote, $key ) );
		}

		match ( $action ) {
			'accept'  => $this->accept( $quote, $key ),
			'decline' => $this->decline( $quote, $key ),
			default   => $this->bounce( $this->module->quote_url( $quote, $key ) ),
		};
	}

	/**
	 * Accept, and send the customer to pay.
	 *
	 * @param Quote  $quote The quote.
	 * @param string $key   Access key, if the customer is a guest.
	 * @return never
	 */
	private function accept( Quote $quote, string $key ): void {
		$order_id = $this->module->manager()->accept( $quote );

		if ( $order_id instanceof WP_Error ) {
			$this->notice( $order_id->get_error_message(), 'error' );

			$this->bounce( $this->module->quote_url( $quote, $key ) );
		}

		$order = function_exists( 'wc_get_order' ) ? wc_get_order( $order_id ) : null;

		$this->notice(
			sprintf(
				/* translators: %s: a quote reference. */
				__( 'Thank you — quote %s is now an order at the prices we quoted.', 'wpfy-b2b-wholesale' ),
				$quote->reference()
			)
		);

		// Straight to payment: the customer has just said yes, and making them
		// hunt for the order is how a confirmed sale turns into an abandoned one.
		$this->bounce( $order ? (string) $order->get_checkout_payment_url() : $this->module->quote_url( $quote, $key ) );
	}

	/**
	 * Decline.
	 *
	 * @param Quote  $quote The quote.
	 * @param string $key   Access key, if the customer is a guest.
	 * @return never
	 */
	private function decline( Quote $quote, string $key ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- Verified by the caller.
		$reason = isset( $_POST['reason'] ) ? sanitize_textarea_field( wp_unslash( (string) $_POST['reason'] ) ) : '';

		$result = $this->module->manager()->decline( $quote, $reason );

		$this->notice(
			$result instanceof WP_Error
				? $result->get_error_message()
				: __( 'Thank you for letting us know. Get in touch any time if things change.', 'wpfy-b2b-wholesale' ),
			$result instanceof WP_Error ? 'error' : 'success'
		);

		$this->bounce( $this->module->quote_url( $quote, $key ) );
	}

	/**
	 * Link a guest quote to the signed-in customer's account.
	 *
	 * @param Quote  $quote The quote.
	 * @param string $key   Access key.
	 * @return never
	 */
	private function claim( Quote $quote, string $key ): void {
		if ( ! is_user_logged_in() ) {
			$this->notice( __( 'Please sign in before saving this quote to your account.', 'wpfy-b2b-wholesale' ), 'error' );

			$this->bounce( $this->module->quote_url( $quote, $key ) );
		}

		$result = $this->module->manager()->claim( $quote );

		if ( $result instanceof WP_Error ) {
			$this->notice( $result->get_error_message(), 'error' );

			$this->bounce( $this->module->quote_url( $quote, $key ) );
		}

		$this->notice( __( 'This quote is now saved to your account.', 'wpfy-b2b-wholesale' ) );

		$this->bounce( $this->module->quote_url( $quote ) );
	}

	/**
	 * Whether the signed-in account uses the email address on this guest quote.
	 *
	 * @param Quote $quote The quote.
	 * @return bool
	 */
	private function current_user_email_matches( Quote $quote ): bool {
		if ( ! is_user_logged_in() ) {
			return false;
		}

		$user = wp_get_current_user();

		$quote_email = strtolower( sanitize_email( $quote->guest_email ) );
		$user_email  = strtolower( sanitize_email( $user->user_email ) );

		return $user instanceof \WP_User
			&& '' !== $quote_email
			&& is_email( $quote_email )
			&& '' !== $user_email
			&& $quote_email === $user_email;
	}

	/**
	 * The store's WooCommerce account page, or the WordPress login fallback.
	 *
	 * @return string
	 */
	private function account_url(): string {
		if ( function_exists( 'wc_get_page_id' ) && function_exists( 'wc_get_page_permalink' ) && wc_get_page_id( 'myaccount' ) > 0 ) {
			return (string) wc_get_page_permalink( 'myaccount' );
		}

		return wp_login_url();
	}

	/**
	 * The quote this request is about.
	 *
	 * @return Quote|null
	 */
	private function requested_quote(): ?Quote {
		$key = $this->requested_key();

		// A key on its own is enough: a guest's emailed link need not carry an
		// id as well, and looking it up by key means a wrong id cannot matter.
		if ( '' !== $key ) {
			$quote = $this->module->quotes()->find_by_access_key( $key );

			if ( $quote instanceof Quote ) {
				return $quote;
			}
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; entitlement is checked before anything is shown.
		$id = isset( $_GET['quote'] ) ? absint( wp_unslash( $_GET['quote'] ) ) : 0;

		return $id > 0 ? $this->module->quotes()->find( $id ) : null;
	}

	/**
	 * The access key on this request, if any.
	 *
	 * @return string
	 */
	private function requested_key(): string {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only; compared against storage before it grants anything.
		return isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( (string) $_GET['key'] ) ) : '';
	}

	/**
	 * Show a message on the next page.
	 *
	 * @param string $message Message.
	 * @param string $type    WooCommerce notice type.
	 * @return void
	 */
	private function notice( string $message, string $type = 'success' ): void {
		if ( function_exists( 'wc_add_notice' ) ) {
			wc_add_notice( $message, $type );
		}
	}

	/**
	 * Redirect, so a refresh does not resubmit.
	 *
	 * @param string $url Where to go.
	 * @return never
	 */
	private function bounce( string $url ): void {
		wp_safe_redirect( $url );

		exit;
	}
}
